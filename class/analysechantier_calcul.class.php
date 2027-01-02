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

    /** @return array{mode: string, lots: array<int, array<string, mixed>>, totals: array<string, mixed>} */
    public function computeProjectMarketValues(Project $proj): array
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
        require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

        $cat   = $this->parent->categorie;
        $seuil = $this->parent->getSeuilEcart();

        $makeItem = static function (object $doc, float $ht, string $suffix = '', string $badge = ''): array {
            return array(
                'id'         => (int) $doc->id,
                'ref'        => (string) $doc->ref.$suffix,
                'ref_client' => trim((string) ($doc->ref_client ?? '')),
                'ht'         => $ht,
                'badge'      => $badge,
            );
        };

        $commandes      = array();
        $draft_os_items = array();
        $draft_os_ht    = 0.0;
        foreach (($proj->get_element_list('commande', 'commande') ?: array()) as $cid) {
            $c = new Commande($this->db);
            if ($c->fetch((int) $cid) > 0) {
                if ((int) $c->statut > 0) {
                    $c->array_options['options_marche'] = $cat->getOsMarcheType((int) $c->id);
                    $commandes[(int) $c->id] = $c;
                } elseif ((int) $c->statut === 0) {
                    $amt = $cat->calcDocumentNetMarketHT($c, false);
                    $draft_os_ht += $amt;
                    $draft_os_items[(int) $c->id] = $makeItem($c, $amt, '', 'Brouillon');
                }
            }
        }

        $last_sit_by_cycle = array();
        $all_facs          = array();
        $draft_fac_items   = array();
        $draft_fac_ht      = 0.0;
        foreach (($proj->get_element_list('facture', 'facture') ?: array()) as $fid) {
            $f = new Facture($this->db);
            if ($f->fetch((int) $fid) > 0 && (int) $f->type !== Facture::TYPE_DEPOSIT) {
                if ((int) $f->statut > 0) {
                    $all_facs[(int) $f->id] = $f;
                    if ((int) $f->type === Facture::TYPE_SITUATION) {
                        $cyc = trim((string) ($f->situation_cycle_ref ?? '')) ?: 'CYCLE_FAC_'.$f->id;
                        if (!isset($last_sit_by_cycle[$cyc]) || $f->date > $last_sit_by_cycle[$cyc]->date || ($f->date === $last_sit_by_cycle[$cyc]->date && $f->id > $last_sit_by_cycle[$cyc]->id)) {
                            $last_sit_by_cycle[$cyc] = $f;
                        }
                    }
                } elseif ((int) $f->statut === 0) {
                    $is_sit = ((int) $f->type === Facture::TYPE_SITUATION);
                    $amt    = $cat->calcDocumentNetMarketHT($f, $is_sit);
                    $draft_fac_ht += $amt;
                    $draft_fac_items[(int) $f->id] = $makeItem($f, $amt, $is_sit ? ' (100%)' : '', 'Brouillon');
                }
            }
        }

        $pending_devis_items = array();
        $pending_devis_ht    = 0.0;
        $signed_propals      = array();
        foreach (($proj->get_element_list('propal', 'propal') ?: array()) as $pid_prop) {
            $prop = new Propal($this->db);
            if ($prop->fetch((int) $pid_prop) > 0) {
                $st = (int) $prop->statut;
                if (in_array($st, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) {
                    $signed_propals[(int) $prop->id] = $prop;
                } elseif (in_array($st, array(Propal::STATUS_DRAFT, Propal::STATUS_VALIDATED), true)) {
                    $amt = $cat->calcDocumentNetMarketHT($prop, false);
                    $pending_devis_ht += $amt;
                    $pending_devis_items[(int) $prop->id] = $makeItem($prop, $amt, '', ($st === Propal::STATUS_DRAFT) ? 'Brouillon' : 'Ouvert');
                }
            }
        }

        $pending_docs = array(
            'devis_items' => array_values($pending_devis_items),
            'devis_ht'    => round($pending_devis_ht, 2),
            'os_items'    => array_values($draft_os_items),
            'os_ht'       => round($draft_os_ht, 2),
            'fac_items'   => array_values($draft_fac_items),
            'fac_ht'      => round($draft_fac_ht, 2),
        );
        if (empty($commandes)) {
            $devis_ht    = 0.0;
            $devis_items = array();
            foreach ($signed_propals as $prop) {
                $amt = $cat->calcDocumentNetMarketHT($prop, false);
                $devis_ht += $amt;
                $devis_items[(int) $prop->id] = $makeItem($prop, $amt);
            }

            $fac_100   = 0.0;
            $fac_items = array();
            if (!empty($last_sit_by_cycle)) {
                foreach ($last_sit_by_cycle as $sf) {
                    $amt = $cat->calcDocumentNetMarketHT($sf, true);
                    $fac_100 += $amt;
                    $fac_items[(int) $sf->id] = $makeItem($sf, $amt, ' (100%)');
                }
            } else {
                foreach ($all_facs as $af) {
                    $amt = $cat->calcDocumentNetMarketHT($af, false);
                    $fac_100 += $amt;
                    $fac_items[(int) $af->id] = $makeItem($af, $amt);
                }
            }

            $devis_ht = round($devis_ht, 2);
            $fac_100  = round($fac_100, 2);
            $totals   = array(
                'devis_ht'       => $devis_ht,
                'devis_items'    => array_values($devis_items),
                'os_ht'          => 0.0,
                'fac_ht'         => $fac_100,
                'fac_items'      => array_values($fac_items),
                'ecart_devis_os' => round($devis_ht - $fac_100, 2),
                'cotraitance_ht' => 0.0,
                'grand_total_ht' => $devis_ht,
                'pending'        => $pending_docs,
            );
            return array('mode' => 'devis_seul', 'lots' => array(), 'totals' => $totals);
        }

        uasort($commandes, static fn(Commande $a, Commande $b): int => ($a->date_commande <=> $b->date_commande) ?: strcmp((string) $a->ref, (string) $b->ref));
        $cat->resolveProjectOsLots($commandes);

        $lots_map        = array();
        $propal_objs     = array();
        $std_facs_by_lot = array();
        foreach ($commandes as $cde) {
            if (!in_array((string) ($cde->array_options['options_marche'] ?? ''), array('osmarche', 'osavenant'), true)) { continue; }
            $lot_name = trim((string) ($cde->array_options['options_lot'] ?? '')) ?: 'sansnom';
            if (!isset($lots_map[$lot_name])) {
                $lots_map[$lot_name] = array('cycle_ref' => $lot_name, 'devis_items' => array(), 'os_items' => array(), 'fac_items' => array(), 'devis_ht' => 0.0, 'os_ht' => 0.0, 'fac_ht' => 0.0, 'cycles' => array());
            }
            $os_amt = $cat->calcDocumentNetMarketHT($cde, false);
            $lots_map[$lot_name]['os_items'][(int) $cde->id] = $makeItem($cde, $os_amt);
            $lots_map[$lot_name]['os_ht'] += $os_amt;

            $cde->fetchObjectLinked();
            foreach (($cde->linkedObjects['propal'] ?? array()) as $lp) {
                $pid_p = (int) $lp->id;
                if (!isset($propal_objs[$pid_p])) {
                    $p_full = new Propal($this->db);
                    $propal_objs[$pid_p] = ($p_full->fetch($pid_p) > 0 && in_array((int) $p_full->statut, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) ? $p_full : null;
                }
                if ($propal_objs[$pid_p] !== null && !isset($lots_map[$lot_name]['devis_items'][$pid_p])) {
                    $d_amt = $cat->calcDocumentNetMarketHT($propal_objs[$pid_p], false);
                    $lots_map[$lot_name]['devis_items'][$pid_p] = $makeItem($propal_objs[$pid_p], $d_amt);
                    $lots_map[$lot_name]['devis_ht'] += $d_amt;
                }
            }
            foreach (($cde->linkedObjects['facture'] ?? array()) as $lf) {
                $f_obj = $all_facs[(int) $lf->id] ?? null;
                if ($f_obj === null) continue;
                if ((int) $f_obj->type === Facture::TYPE_SITUATION) {
                    $cyc = trim((string) ($f_obj->situation_cycle_ref ?? '')) ?: 'CYCLE_FAC_'.$f_obj->id;
                    $lots_map[$lot_name]['cycles'][$cyc] = $cyc;
                } else {
                    $std_facs_by_lot[$lot_name][(int) $f_obj->id] = $f_obj;
                }
            }
        }
        $lots   = array();
        $totals = array('devis_ht' => 0.0, 'os_ht' => 0.0, 'fac_ht' => 0.0, 'ecart_devis_os' => 0.0, 'cotraitance_ht' => 0.0, 'grand_total_ht' => 0.0, 'pending' => $pending_docs);
        foreach ($lots_map as $lot_name => $ldata) {
            $fac_100          = 0.0;
            $std_fac_warnings = array();
            if (!empty($ldata['cycles'])) {
                foreach ($ldata['cycles'] as $cyc) {
                    if (isset($last_sit_by_cycle[$cyc])) {
                        $sf    = $last_sit_by_cycle[$cyc];
                        $f_amt = $cat->calcDocumentNetMarketHT($sf, true);
                        $ldata['fac_items'][(int) $sf->id] = $makeItem($sf, $f_amt, ' (100%)');
                        $fac_100 += $f_amt;
                    }
                }
                foreach (($std_facs_by_lot[$lot_name] ?? array()) as $stdf) {
                    if ((int) $stdf->type === Facture::TYPE_STANDARD) {
                        $std_fac_warnings[] = $makeItem($stdf, $cat->calcDocumentNetMarketHT($stdf, false));
                    }
                }
            } else {
                foreach (($std_facs_by_lot[$lot_name] ?? array()) as $stdf) {
                    $f_amt = $cat->calcDocumentNetMarketHT($stdf, false);
                    $ldata['fac_items'][(int) $stdf->id] = $makeItem($stdf, $f_amt);
                    $fac_100 += $f_amt;
                }
            }
            $os_val  = round($ldata['os_ht'], 2);
            $fac_val = round($fac_100, 2);
            $ecart   = round($os_val - $fac_val, 2);
            $lots[]  = array('cycle_ref' => $lot_name, 'devis_items' => array_values($ldata['devis_items']), 'os_items' => array_values($ldata['os_items']), 'fac_items' => array_values($ldata['fac_items']), 'std_fac_warnings' => $std_fac_warnings, 'devis_ht' => round($ldata['devis_ht'], 2), 'os_ht' => $os_val, 'fac_ht' => $fac_val, 'ecart_ht' => $ecart, 'is_ok' => (abs($ecart) < $seuil), 'retained' => $os_val);
            $totals['os_ht']          += $os_val;
            $totals['fac_ht']         += $fac_val;
            $totals['grand_total_ht'] += $os_val;
        }

        foreach ($propal_objs as $p_uniq) {
            if ($p_uniq !== null) { $totals['devis_ht'] += $cat->calcDocumentNetMarketHT($p_uniq, false); }
        }

        $unique_devis_items = array();
        $devis_lot_count    = array();
        foreach ($lots as $l_chk) {
            foreach (($l_chk['devis_items'] ?? array()) as $di) {
                $did = (int) $di['id'];
                $unique_devis_items[$did] = $di;
                $devis_lot_count[$did]    = ($devis_lot_count[$did] ?? 0) + 1;
            }
        }
        $has_shared_devis = false;
        foreach ($devis_lot_count as $cnt_l) {
            if ($cnt_l > 1) {
                $has_shared_devis = true;
                break;
            }
        }

        $totals['devis_items']      = array_values($unique_devis_items);
        $totals['has_shared_devis'] = $has_shared_devis;
        $totals['devis_ht']         = round($totals['devis_ht'], 2);
        $totals['os_ht']            = round($totals['os_ht'], 2);
        $totals['fac_ht']           = round($totals['fac_ht'], 2);
        $totals['ecart_devis_os']   = round($totals['devis_ht'] - $totals['os_ht'], 2);
        $totals['grand_total_ht']   = round($totals['os_ht'], 2);

        $disp_bd = $this->getProjectDispFacBreakdown($proj, $lots);
        foreach ($lots as &$lot_ref) {
            $lname   = (string) $lot_ref['cycle_ref'];
            $df_lot  = (float) ($disp_bd['disp_by_lot'][$lname] ?? 0.0);
            $ret_lot = (float) ($lot_ref['retained'] ?? 0.0);
            $lot_ref['disp_fac_ht']  = $df_lot;
            $lot_ref['orphan_ht']    = (float) ($disp_bd['orph_by_lot'][$lname] ?? 0.0);
            $lot_ref['progress_pct'] = ($ret_lot > 0.0) ? round(($df_lot / $ret_lot) * 100.0, 1) : ($df_lot > 0.0 ? 100.0 : 0.0);
        }
        unset($lot_ref);

        return array('mode' => 'os', 'lots' => $lots, 'totals' => $totals);
    }

    /** @return array{disp_total: float, disp_by_month: array<string, float>, disp_by_lot: array<string, float>} */
    public function getProjectDispFacBreakdown(Project $proj, array $lots = array()): array
    {
        global $conf;
        $pid = (int) $proj->id;
        if ($pid <= 0) {
            return array('disp_total' => 0.0, 'disp_by_month' => array(), 'disp_by_lot' => array());
        }

        $fac_to_lot = array();
        $cyc_to_lot = array();
        $os_to_lot  = array();
        foreach ($lots as $lot) {
            $lname = (string) ($lot['cycle_ref'] ?? '');
            if ($lname === '') { continue; }
            foreach (($lot['fac_items'] ?? array()) as $fi) { $fac_to_lot[(int) $fi['id']] = $lname; }
            foreach (($lot['os_items'] ?? array()) as $oi) { $os_to_lot[(int) $oi['id']] = $lname; }
        }

        $sql_f = "SELECT f.rowid, f.situation_cycle_ref, ee.fk_source AS os_id FROM ".MAIN_DB_PREFIX."facture f "
               . "LEFT JOIN ".MAIN_DB_PREFIX."element_element ee ON (ee.targettype = 'facture' AND ee.sourcetype = 'commande' AND ee.fk_target = f.rowid) "
               . "WHERE f.entity = ".((int) $conf->entity)." AND f.fk_projet = ".$pid." AND f.fk_statut > 0 AND f.type != 3";
        if (($res_f = $this->db->query($sql_f))) {
            $rows_f = array();
            while ($of = $this->db->fetch_object($res_f)) {
                $rows_f[] = $of;
                $cyc = trim((string) ($of->situation_cycle_ref ?? ''));
                if ($cyc !== '' && isset($fac_to_lot[(int) $of->rowid])) { $cyc_to_lot[$cyc] = $fac_to_lot[(int) $of->rowid]; }
            }
            foreach ($rows_f as $of) {
                $fid = (int) $of->rowid;
                $cyc = trim((string) ($of->situation_cycle_ref ?? ''));
                if ($cyc !== '' && isset($cyc_to_lot[$cyc])) { $fac_to_lot[$fid] = $cyc_to_lot[$cyc]; }
                elseif (!empty($of->os_id) && isset($os_to_lot[(int) $of->os_id])) { $fac_to_lot[$fid] = $os_to_lot[(int) $of->os_id]; }
            }
        }

        $disp_total    = 0.0;
        $orph_total    = 0.0;
        $disp_by_month = array();
        $disp_by_lot   = array();
        $orph_by_lot   = array();
        $sql_c = "SELECT fac, facdet, fac_type, mois, account_number, is_same_tier, statut_lien, total_ht "
               . "FROM ".MAIN_DB_PREFIX."an_cache_facdet_task WHERE projet = ".$pid." AND entity = ".((int) $conf->entity);
        if (($res_c = $this->db->query($sql_c))) {
            while ($o = $this->db->fetch_object($res_c)) {
                if ((int) $o->is_same_tier !== 1) { continue; }
                $acc = (string) $o->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                $net   = $this->parent->getNetLineTotalHT((int) $o->facdet, (int) $o->fac_type, (float) $o->total_ht);
                $ym    = (string) $o->mois;
                $lname = $fac_to_lot[(int) $o->fac] ?? '';

                if ((string) $o->statut_lien === 'ORPHELIN') {
                    $orph_total += $net;
                    if ($lname !== '') { $orph_by_lot[$lname] = ($orph_by_lot[$lname] ?? 0.0) + $net; }
                    continue;
                }

                $disp_total += $net;
                $disp_by_month[$ym] = ($disp_by_month[$ym] ?? 0.0) + $net;
                if ($lname !== '') { $disp_by_lot[$lname] = ($disp_by_lot[$lname] ?? 0.0) + $net; }
            }
        }

        ksort($disp_by_month);
        foreach ($disp_by_month as $k => $v) { $disp_by_month[$k] = round($v, 2); }
        foreach ($disp_by_lot as $k => $v) { $disp_by_lot[$k] = round($v, 2); }
        foreach ($orph_by_lot as $k => $v) { $orph_by_lot[$k] = round($v, 2); }
        return array(
            'disp_total'    => round($disp_total, 2),
            'orph_total'    => round($orph_total, 2),
            'disp_by_month' => $disp_by_month,
            'disp_by_lot'   => $disp_by_lot,
            'orph_by_lot'   => $orph_by_lot,
        );
    }

    /** @return array{label: string, badge: string, pct: float, orphan_ht: float} */
    public function classifyProjectProgress(Project $proj, ?array $mv = null): array
    {
        $mv       = $mv ?? $this->computeProjectMarketValues($proj);
        $tot_marc = (float) ($mv['totals']['grand_total_ht'] ?? 0.0);
        $disp     = $this->getProjectDispFacBreakdown($proj, $mv['lots'] ?? array());
        $tot_disp = (float) $disp['disp_total'];
        $tot_orph = (float) $disp['orph_total'];
        if ($tot_marc <= 0.0 && $tot_disp <= 0.0) {
            return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0, 'orphan_ht' => $tot_orph);
        }
        $pct = ($tot_marc > 0.0) ? round(($tot_disp / $tot_marc) * 100.0, 1) : 100.0;
        if ($pct >= 100.0) { return array('label' => 'Terminé', 'badge' => 'badge-status6', 'pct' => $pct, 'orphan_ht' => $tot_orph); }
        if ($pct >= 95.0)  { return array('label' => 'FAE', 'badge' => 'badge-status4', 'pct' => $pct, 'orphan_ht' => $tot_orph); }
        if ($pct > 0.0)    { return array('label' => 'En cours', 'badge' => 'badge-status1', 'pct' => $pct, 'orphan_ht' => $tot_orph); }
        return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0, 'orphan_ht' => $tot_orph);
    }

    public function attachProjectsStatus(array &$projets, int $project_id = 0): void
    {
            foreach ($this->parent->getEntityProjects($project_id, $projets) as $pid => $proj) {            if (isset($projets[$pid])) {
                $st = $this->classifyProjectProgress($proj);
                $projets[$pid]['status_label'] = $st['label'];
                $projets[$pid]['status_badge'] = $st['badge'];
                $projets[$pid]['progress_pct'] = $st['pct'];
            }
        }
    }

    public function attachProjectsMarketValues(array &$projets, int $project_id = 0): void
    {
        foreach ($this->parent->getEntityProjects($project_id, $projets) as $pid => $proj) {            if (isset($projets[$pid])) {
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
