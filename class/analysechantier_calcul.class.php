<?php

class AnalyseChantierCalcul
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    public function ensureProjetMonth(array &$projets, int $pid, string $ym, ?string $ref = null, ?string $titre = null): void
    {
        if (!isset($projets[$pid])) {
            $projets[$pid] = array(
                'id'                    => $pid,
                'ref'                   => $ref ?: 'SANS-PROJ',
                'titre'                 => $titre ?: 'Sans projet rattaché',
                'status_label'          => 'Non démarré',
                'status_badge'          => 'badge-status0',
                'progress_pct'          => 0.0,
                'market_lots'           => array(),
                'market_devis_ht'       => 0.0,
                'market_os_ht'          => 0.0,
                'market_fac_ht'         => 0.0,
                'market_cotraitance_ht' => 0.0,
                'months'                => array(),
                'tot_disp_fac'          => 0.0,
                'tot_cotraitance_fac'   => 0.0,
                'tot_cotraitance'       => 0.0,
                'tot_penalite'          => 0.0,
                'tot_cie'               => 0.0,
                'tot_revision'          => 0.0,
                'tot_orph_fac'          => 0.0,
                'tot_tab_fac'           => 0.0,
                'tot_cpt_fac'           => 0.0,
                'tot_wec_fae'           => 0.0,
                'tot_rg'                => 0.0,
                'tot_prorata'           => 0.0,
                'tot_disp_faf'          => 0.0,
                'tot_orph_faf'          => 0.0,
                'tot_tab_faf'           => 0.0,
                'tot_cpt_faf'           => 0.0,
            );
        }
        if (!isset($projets[$pid]['months'][$ym])) {
            $projets[$pid]['months'][$ym] = array(
                'disp_fac'        => 0.0,
                'cotraitance_fac' => 0.0,
                'cotraitance'     => 0.0,
                'penalite'        => 0.0,
                'cie'             => 0.0,
                'revision'        => 0.0,
                'orph_fac'        => 0.0,
                'tab_fac'         => 0.0,
                'cpt_fac'         => 0.0,
                'ecart_fac_tab'   => 0.0,
                'ecart_fac_cpt'   => 0.0,
                'has_alert_fac'   => false,
                'wec_fae'         => 0.0,
                'rg'              => 0.0,
                'prorata'         => 0.0,
                'disp_faf'        => 0.0,
                'orph_faf'        => 0.0,
                'tab_faf'         => 0.0,
                'cpt_faf'         => 0.0,
                'ecart_faf_tab'   => 0.0,
                'ecart_faf_cpt'   => 0.0,
                'has_alert_faf'   => false,
            );
        }
    }

    /** @return string[] */
    public function buildMonthsWindow(string $end_ym, int $nb_prev_months, bool $ascending = true): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $end_ym, $m)) {
            $end_ym = dol_print_date(dol_now(), '%Y-%m');
            preg_match('/^(\d{4})-(\d{2})$/', $end_ym, $m);
        }
        $ts_end = dol_mktime(12, 0, 0, (int) $m[2], 1, (int) $m[1]);
        $list   = array();
        for ($i = 0; $i <= $nb_prev_months; $i++) {
            $list[] = dol_print_date(dol_time_plus_duree($ts_end, -$i, 'm'), '%Y-%m');
        }
        return $ascending ? array_reverse($list) : $list;
    }

    /** @return array{mode: string, lots: array<int, array<string, mixed>>, totals: array<string, float>} */
    public function computeProjectMarketValues(Project $proj): array
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

        $cat   = $this->parent->categorie;
        $seuil = $this->parent->getSeuilEcart();

        $commandes = array();
        foreach (($proj->get_element_list('commande', 'commande') ?: array()) as $cid) {
            $c = new Commande($this->db);
            if ($c->fetch((int) $cid) > 0 && (int) $c->statut > 0) {
                $c->array_options['options_marche'] = $cat->getOsMarcheType((int) $c->id);
                $commandes[(int) $c->id] = $c;
            }
        }

        // Récupération des factures et repérage de la dernière situation à 100 % par cycle
        $last_sit_by_cycle = array();
        $all_facs          = array();
        foreach (($proj->get_element_list('facture', 'facture') ?: array()) as $fid) {
            $f = new Facture($this->db);
            if ($f->fetch((int) $fid) > 0 && (int) $f->statut > 0 && (int) $f->type !== Facture::TYPE_DEPOSIT) {
                $all_facs[(int) $f->id] = $f;
                if ((int) $f->type === Facture::TYPE_SITUATION) {
                    $cyc = trim((string) ($f->situation_cycle_ref ?? '')) ?: 'CYCLE_FAC_'.$f->id;
                    if (!isset($last_sit_by_cycle[$cyc]) || $f->date > $last_sit_by_cycle[$cyc]->date || ($f->date === $last_sit_by_cycle[$cyc]->date && $f->id > $last_sit_by_cycle[$cyc]->id)) {
                        $last_sit_by_cycle[$cyc] = $f;
                    }
                }
            }
        }

        // =====================================================================
        // CAS 1 : AUCUN OS -> Pas de marché, somme des devis signés ou facturés
        // =====================================================================
        if (empty($commandes)) {
            $devis_ht   = 0.0;
            $devis_refs = array();
            foreach (($proj->get_element_list('propal', 'propal') ?: array()) as $pid_prop) {
                $prop = new Propal($this->db);
                if ($prop->fetch((int) $pid_prop) > 0 && in_array((int) $prop->statut, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) {
                    $devis_ht    += $cat->calcDocumentNetMarketHT($prop, false);
                    $devis_refs[] = (string) $prop->ref;
                }
            }

            // Somme facturée à 100 % (dernière situation par cycle + factures standard)
            $fac_100  = 0.0;
            $fac_refs = array();
            foreach ($last_sit_by_cycle as $sf) {
                $fac_100   += $cat->calcDocumentNetMarketHT($sf, true);
                $fac_refs[] = (string) $sf->ref.' (100%)';
            }
            foreach ($all_facs as $af) {
                if ((int) $af->type !== Facture::TYPE_SITUATION) {
                    $fac_100   += $cat->calcDocumentNetMarketHT($af, false);
                    $fac_refs[] = (string) $af->ref;
                }
            }

            $devis_ht = round($devis_ht, 2);
            $fac_100  = round($fac_100, 2);
            $ecart_df = round($devis_ht - $fac_100, 2);

            $totals = array(
                'devis_ht'       => $devis_ht,
                'devis_refs'     => implode(', ', $devis_refs),
                'os_ht'          => 0.0,
                'fac_ht'         => $fac_100,
                'fac_refs'       => implode(', ', $fac_refs),
                'ecart_os_fac'   => 0.0,
                'ecart_devis_os' => $ecart_df,
                'cotraitance_ht' => 0.0,
                'grand_total_ht' => $devis_ht,
            );
            return array('mode' => 'devis_seul', 'lots' => array(), 'totals' => $totals);
        }

        // =====================================================================
        // CAS 2 : AVEC OS -> Marché = osmarche + osavenant par lot
        // =====================================================================
        uasort($commandes, static fn(Commande $a, Commande $b): int => ($a->date_commande <=> $b->date_commande) ?: strcmp((string) $a->ref, (string) $b->ref));
        $cat->resolveProjectOsLots($commandes);

        $lots_map        = array();
        $propal_ids      = array();
        $std_facs_by_cde = array();
        foreach ($commandes as $cde) {
            if (!in_array((string) ($cde->array_options['options_marche'] ?? ''), array('osmarche', 'osavenant'), true)) {
                continue;
            }
            $lot_name = trim((string) ($cde->array_options['options_lot'] ?? '')) ?: 'sansnom';
            if (!isset($lots_map[$lot_name])) {
                $lots_map[$lot_name] = array('cycle_ref' => $lot_name, 'devis_refs' => array(), 'os_refs' => array(), 'fac_refs' => array(), 'os_ht' => 0.0, 'fac_ht' => 0.0, 'cycles' => array());
            }
            $lots_map[$lot_name]['os_refs'][] = (string) $cde->ref;
            $lots_map[$lot_name]['os_ht']    += $cat->calcDocumentNetMarketHT($cde, false);

            $cde->fetchObjectLinked();
            foreach (($cde->linkedObjects['propal'] ?? array()) as $lp) {
                $propal_ids[(int) $lp->id] = (int) $lp->id;
                $lots_map[$lot_name]['devis_refs'][(int) $lp->id] = (string) $lp->ref;
            }
            foreach (($cde->linkedObjects['facture'] ?? array()) as $lf) {
                $f_obj = $all_facs[(int) $lf->id] ?? null;
                if ($f_obj === null) continue;
                if ((int) $f_obj->type === Facture::TYPE_SITUATION) {
                    $cyc = trim((string) ($f_obj->situation_cycle_ref ?? '')) ?: 'CYCLE_FAC_'.$f_obj->id;
                    $lots_map[$lot_name]['cycles'][$cyc] = $cyc;
                } else {
                    $std_facs_by_cde[$lot_name][(int) $f_obj->id] = $f_obj;
                }
            }
        }

        $lots   = array();
        $totals = array('devis_ht' => 0.0, 'os_ht' => 0.0, 'fac_ht' => 0.0, 'ecart_os_fac' => 0.0, 'ecart_devis_os' => 0.0, 'cotraitance_ht' => 0.0, 'grand_total_ht' => 0.0);
        foreach ($lots_map as $lot_name => $ldata) {
            $fac_100 = 0.0;
            foreach ($ldata['cycles'] as $cyc) {
                if (isset($last_sit_by_cycle[$cyc])) {
                    $sf = $last_sit_by_cycle[$cyc];
                    $ldata['fac_refs'][$sf->id] = (string) $sf->ref.' (100%)';
                    $fac_100 += $cat->calcDocumentNetMarketHT($sf, true);
                }
            }
            foreach (($std_facs_by_cde[$lot_name] ?? array()) as $stdf) {
                $ldata['fac_refs'][$stdf->id] = (string) $stdf->ref;
                $fac_100 += $cat->calcDocumentNetMarketHT($stdf, false);
            }
            $os_val  = round($ldata['os_ht'], 2);
            $fac_val = round($fac_100, 2);
            $ecart   = round($os_val - $fac_val, 2);
            $lots[]  = array('cycle_ref' => $lot_name, 'devis_refs' => implode(', ', $ldata['devis_refs']), 'os_refs' => implode(', ', $ldata['os_refs']), 'fac_refs' => implode(', ', $ldata['fac_refs']), 'devis_ht' => 0.0, 'os_ht' => $os_val, 'fac_ht' => $fac_val, 'ecart_ht' => $ecart, 'is_ok' => (abs($ecart) < $seuil), 'retained' => $os_val);
            $totals['os_ht']          += $os_val;
            $totals['fac_ht']         += $fac_val;
            $totals['grand_total_ht'] += $os_val;
        }

        foreach ($propal_ids as $pid_prop) {
            $prop = new Propal($this->db);
            if ($prop->fetch($pid_prop) > 0 && in_array((int) $prop->statut, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) {
                $totals['devis_ht'] += $cat->calcDocumentNetMarketHT($prop, false);
            }
        }
        $totals['devis_ht']       = round($totals['devis_ht'], 2);
        $totals['os_ht']          = round($totals['os_ht'], 2);
        $totals['fac_ht']         = round($totals['fac_ht'], 2);
        $totals['ecart_os_fac']   = round($totals['os_ht'] - $totals['fac_ht'], 2);
        $totals['ecart_devis_os'] = round($totals['devis_ht'] - $totals['os_ht'], 2);
        $totals['grand_total_ht'] = round($totals['os_ht'], 2);

        return array('mode' => 'os', 'lots' => $lots, 'totals' => $totals);
    }

    /** @return array{label: string, badge: string, pct: float} */
    public function classifyProjectProgress(Project $proj): array
    {
        $mv       = $this->computeProjectMarketValues($proj);
        $tot_marc = (float) $mv['totals']['grand_total_ht'];
        $tot_fac  = (float) $mv['totals']['fac_ht'];
        if ($tot_marc <= 0.0 && $tot_fac <= 0.0) {
            return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
        }
        $pct = ($tot_marc > 0.0) ? round(($tot_fac / $tot_marc) * 100.0, 1) : 100.0;
        if ($pct >= 100.0) { return array('label' => 'Terminé', 'badge' => 'badge-status6', 'pct' => $pct); }
        if ($pct >= 95.0)  { return array('label' => 'FAE', 'badge' => 'badge-status4', 'pct' => $pct); }
        if ($pct > 0.0)    { return array('label' => 'En cours', 'badge' => 'badge-status1', 'pct' => $pct); }
        return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
    }

    public function attachProjectsStatus(array &$projets, int $project_id = 0): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            if (isset($projets[$pid])) {
                $st = $this->classifyProjectProgress($proj);
                $projets[$pid]['status_label'] = $st['label'];
                $projets[$pid]['status_badge'] = $st['badge'];
                $projets[$pid]['progress_pct'] = $st['pct'];
            }
        }
    }

    public function attachProjectsMarketValues(array &$projets, int $project_id = 0): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            if (isset($projets[$pid])) {
                $mv = $this->computeProjectMarketValues($proj);
                $projets[$pid]['market_lots']           = $mv['lots'];
                $projets[$pid]['market_devis_ht']       = $mv['totals']['devis_ht'];
                $projets[$pid]['market_os_ht']          = $mv['totals']['os_ht'];
                $projets[$pid]['market_fac_ht']         = $mv['totals']['fac_ht'];
                $projets[$pid]['market_cotraitance_ht'] = $mv['totals']['cotraitance_ht'];
            }
        }
    }
}
