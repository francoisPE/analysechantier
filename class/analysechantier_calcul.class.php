<?php

class AnalyseChantierCalcul
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    /** @return string[] */
    public function buildMonthsWindow(string $end_ym, int $nb_prev_months, bool $asc = true): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $end_ym, $m)) {
            return array();
        }
        $ts = dol_mktime(12, 0, 0, (int) $m[2], 1, (int) $m[1]);
        $months = array();
        for ($i = 0; $i <= $nb_prev_months; $i++) {
            $months[] = dol_print_date(dol_time_plus_duree($ts, -$i, 'm'), '%Y-%m');
        }
        return $asc ? array_reverse($months) : $months;
    }

    public function ensureProjetMonth(array &$projets, int $pid, string $ym, ?string $ref = null, ?string $titre = null): void
    {
        if (!isset($projets[$pid])) {
            $projets[$pid] = array(
                'id'                  => $pid,
                'ref'                 => $ref ?: 'SANS-PROJ',
                'titre'               => $titre ?: 'Sans projet rattaché',
                'months'              => array(),
                'tot_disp_fac'        => 0.0,
                'tot_cotraitance'     => 0.0,
                'tot_cotraitance_fac' => 0.0,
                'tot_penalite'        => 0.0,
                'tot_cie'             => 0.0,
                'tot_revision'        => 0.0,
                'tot_orph_fac'        => 0.0,
                'tot_tab_fac'         => 0.0,
                'tot_cpt_fac'         => 0.0,
                'tot_wec_fae'         => 0.0,
                'tot_rg'              => 0.0,
                'tot_prorata'         => 0.0,
                'tot_disp_faf'        => 0.0,
                'tot_orph_faf'        => 0.0,
                'tot_tab_faf'         => 0.0,
                'tot_cpt_faf'         => 0.0,
            );
        }
        if (!isset($projets[$pid]['months'][$ym])) {
            $projets[$pid]['months'][$ym] = array(
                'disp_fac'        => 0.0,
                'cotraitance'     => 0.0,
                'cotraitance_fac' => 0.0,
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

    public function loadFacValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql  = "SELECT projet, projet_ref, projet_titre, mois, facdet, fac_type, account_number, is_same_tier, statut_lien, total_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE YEAR(datef) = ".$year." AND entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql .= " AND projet = ".$project_id;
        }
        $res = $this->db->query($sql);
        if (!$res) {
            return;
        }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            if ($pid > 0 && (int) $obj->is_same_tier !== 1) {
                continue;
            }
            $ym   = (string) $obj->mois;
            $acc  = (string) $obj->account_number;
            $net  = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $spec = $this->parent->getFacSpecialType($acc);

            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($spec !== null) {
                $projets[$pid]['months'][$ym][$spec] += $net;
                $projets[$pid]['tot_'.$spec]         += $net;
            } elseif (str_starts_with($acc, '7')) {
                $col = ($obj->statut_lien === 'ORPHELIN') ? 'orph_fac' : 'disp_fac';
                $projets[$pid]['months'][$ym][$col] += $net;
                $projets[$pid]['tot_'.$col]         += $net;
            }
        }
    }
    public function loadFafValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql  = "SELECT projet, projet_ref, projet_titre, mois, account_number, statut_lien, total_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE YEAR(datef) = ".$year." AND entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql .= " AND projet = ".$project_id;
        }
        $res = $this->db->query($sql);
        if (!$res) {
            return;
        }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = (string) $obj->mois;
            $acc = (string) $obj->account_number;
            $net = (float) $obj->total_ht;

            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($this->parent->isCotraitanceAccount($acc)) {
                $projets[$pid]['months'][$ym]['cotraitance'] -= $net;
                $projets[$pid]['tot_cotraitance']            -= $net;
            } elseif ($this->parent->getFacSpecialType($acc) === 'cie') {
                $projets[$pid]['months'][$ym]['cie'] += $net;
                $projets[$pid]['tot_cie']            += $net;
            } elseif (str_starts_with($acc, '6')) {
                $col = ($obj->statut_lien === 'ORPHELIN') ? 'orph_faf' : 'disp_faf';
                $projets[$pid]['months'][$ym][$col] += $net;
                $projets[$pid]['tot_'.$col]         += $net;
            }
        }
    }

    public function loadWecFaeValues(array &$projets, int $year, int $project_id): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            foreach ($this->computeProjectSituationDeltas($proj) as $row) {
                if ((int) substr($row['ym'], 0, 4) !== $year) {
                    continue;
                }
                $this->ensureProjetMonth($projets, $pid, $row['ym'], $proj->ref, $proj->title);
                $projets[$pid]['months'][$row['ym']]['wec_fae'] += $row['wec_fae'];
                $projets[$pid]['tot_wec_fae']                   += $row['wec_fae'];
                $projets[$pid]['months'][$row['ym']]['prorata'] += $row['prorata'];
                $projets[$pid]['tot_prorata']                   += $row['prorata'];
            }
        }
    }

    public function loadRollingWecFaeData(array &$synthese, array &$projets, array $months, int $project_id): void
    {
        $months_set = array_flip($months);
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            foreach ($this->computeProjectSituationDeltas($proj) as $row) {
                $ym = $row['ym'];
                if (!isset($months_set[$ym])) {
                    continue;
                }
                if (!isset($projets[$pid])) {
                    $projets[$pid] = array('id' => $pid, 'ref' => $proj->ref ?: 'SANS-PROJ', 'titre' => $proj->title ?: 'Sans projet rattaché', 'data' => array('fac' => array_fill_keys($months, 0.0), 'penalite' => array_fill_keys($months, 0.0), 'revision' => array_fill_keys($months, 0.0), 'rg' => array_fill_keys($months, 0.0), 'cie' => array_fill_keys($months, 0.0), 'wec_fae' => array_fill_keys($months, 0.0), 'heures' => array_fill_keys($months, 0.0), 'cout_mo' => array_fill_keys($months, 0.0), 'faf_products' => array(), 'alerts' => array()));
                }
                $synthese['wec_fae'][$ym]              += $row['wec_fae'];
                $projets[$pid]['data']['wec_fae'][$ym] += $row['wec_fae'];
            }
        }
    }
    /** @return array<int, array{ym: string, ref: string, id: int, wec_fae: float, prorata: float}> */
    public function computeProjectSituationDeltas(Project $proj): array
    {
        $rows = array();
        $fac_ids = $proj->get_element_list('facture', 'facture');
        if (!is_array($fac_ids)) {
            return $rows;
        }

        $situations = array();
        foreach ($fac_ids as $fid) {
            $fac = new Facture($this->db);
            if ($fac->fetch((int) $fid) <= 0) { continue; }
            if ((int) $fac->statut <= 0 || (int) $fac->type !== Facture::TYPE_SITUATION) { continue; }
            if ((int) $proj->socid > 0 && (int) $fac->socid !== (int) $proj->socid) { continue; }
            $situations[(int) $fac->id] = $fac;
        }

        uasort($situations, static fn(Facture $a, Facture $b): int => ($a->date <=> $b->date) ?: ($a->id <=> $b->id));

        $prev_wec_by_cycle = array();
        foreach ($situations as $fac) {
            $cycle = !empty($fac->situation_cycle_ref) ? (string) $fac->situation_cycle_ref : 'CYCLE_'.$fac->id;
            $fac->fetch_lines();

            $cumul_marche_av = 0.0;
            $cumul_marche_tot = 0.0;
            if (is_array($fac->lines)) {
                foreach ($fac->lines as $l) {
                    if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                    if (!empty($l->fk_remise_except) && (int) $l->fk_remise_except > 0) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                    if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }

                    $line_tot = ((float) $l->qty) * ((float) $l->subprice) * (1.0 - (((float) ($l->remise_percent ?? 0.0)) / 100.0));
                    $pct      = (float) ($l->situation_percent ?? 100.0);
                    $cumul_marche_tot += $line_tot;
                    $cumul_marche_av  += ($line_tot * $pct / 100.0);
                }
            }

            $pct_global = ($cumul_marche_tot > 0.0) ? ($cumul_marche_av / $cumul_marche_tot * 100.0) : 0.0;
            $cur_wec    = ($pct_global >= 95.0 && $pct_global < 100.0) ? round($cumul_marche_tot - $cumul_marche_av, 2) : 0.0;
            $prev_wec   = $prev_wec_by_cycle[$cycle] ?? 0.0;
            $delta_wec  = round($cur_wec - $prev_wec, 2);
            $prev_wec_by_cycle[$cycle] = $cur_wec;

            $prorata_pct = (float) ($fac->prorata_discount ?? 0.0);
            $prorata_val = ($prorata_pct > 0.0) ? -round(((float) $fac->total_ht) * $prorata_pct / 100.0, 2) : 0.0;

            if (abs($delta_wec) >= 0.005 || abs($prorata_val) >= 0.005) {
                $rows[] = array(
                    'ym'      => dol_print_date($fac->date, '%Y-%m'),
                    'ref'     => (string) $fac->ref,
                    'id'      => (int) $fac->id,
                    'wec_fae' => $delta_wec,
                    'prorata' => $prorata_val,
                );
            }
        }
        return $rows;
    }

    /** @return array{label: string, badge: string, pct: float} */
    public function classifyProjectProgress(Project $proj): array
    {
        $mv       = $this->computeProjectMarketValues($proj);
        $tot_marc = (float) ($mv['totals']['grand_total_ht'] ?? 0.0);
        $tot_fac  = (float) ($mv['totals']['fac_ht'] ?? 0.0);

        if ($tot_marc <= 0.0 && $tot_fac <= 0.0) {
            return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
        }
        $pct = ($tot_marc > 0.0) ? round(($tot_fac / $tot_marc) * 100.0, 1) : 100.0;
        if ($pct <= 0.0) {
            return array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
        }
        if ($pct >= 100.0) {
            return array('label' => 'Terminé', 'badge' => 'badge-status6', 'pct' => $pct);
        }
        if ($pct >= 95.0) {
            return array('label' => 'FAE', 'badge' => 'badge-status4', 'pct' => $pct);
        }
        return array('label' => 'En cours', 'badge' => 'badge-status1', 'pct' => $pct);
    }
    /** @return array{lots: array<int, array<string, mixed>>, totals: array<string, float>} */
    public function computeProjectMarketValues(Project $proj): array
    {
        global $conf;
        $lots = array();
        $tot_devis = 0.0;
        $tot_os    = 0.0;
        $tot_fac   = 0.0;
        $grand_tot = 0.0;

        $sql = "SELECT * FROM ".MAIN_DB_PREFIX."an_marche_lots WHERE projet_id = ".((int) $proj->id)." AND entity = ".((int) $conf->entity)." ORDER BY last_fac_date ASC, cycle_ref ASC";
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $d_sum = 0.0;
                $o_sum = 0.0;
                $f_sum = 0.0;

                foreach (array_filter(array_map('intval', explode(',', (string) $obj->devis_ids))) as $did) {
                    $p = new Propal($this->db);
                    if ($p->fetch($did) > 0 && ((int) $proj->socid <= 0 || (int) $p->socid === (int) $proj->socid)) {
                        $d_sum += (float) $p->total_ht;
                    }
                }
                foreach (array_filter(array_map('intval', explode(',', (string) $obj->os_ids))) as $oid) {
                    $c = new Commande($this->db);
                    if ($c->fetch($oid) > 0 && ((int) $proj->socid <= 0 || (int) $c->socid === (int) $proj->socid)) {
                        $o_sum += (float) $c->total_ht;
                    }
                }
                foreach (array_filter(array_map('intval', explode(',', (string) $obj->fac_ids))) as $fid) {
                    $f = new Facture($this->db);
                    if ($f->fetch($fid) > 0 && ((int) $proj->socid <= 0 || (int) $f->socid === (int) $proj->socid)) {
                        $f->fetch_lines();
                        if (is_array($f->lines)) {
                            foreach ($f->lines as $l) {
                                if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                                if (!empty($l->fk_remise_except) && (int) $l->fk_remise_except > 0) { continue; }
                                $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                                $val = ((float) $l->qty) * ((float) $l->subprice) * (1.0 - (((float) ($l->remise_percent ?? 0.0)) / 100.0));
                                $f_sum += ((int) $f->type === Facture::TYPE_CREDIT_NOTE && $val > 0.0) ? -$val : $val;
                            }
                        }
                    }
                }

                $lot_val = ($f_sum != 0.0) ? $f_sum : (($o_sum != 0.0) ? $o_sum : $d_sum);
                $tot_devis += $d_sum;
                $tot_os    += $o_sum;
                $tot_fac   += $f_sum;
                $grand_tot += $lot_val;

                $lots[] = array(
                    'cycle_ref'  => (string) $obj->cycle_ref,
                    'lot_type'   => (string) $obj->lot_type,
                    'devis_refs' => (string) $obj->devis_refs,
                    'os_refs'    => (string) $obj->os_refs,
                    'fac_refs'   => (string) $obj->fac_refs,
                    'devis_ht'   => $d_sum,
                    'os_ht'      => $o_sum,
                    'fac_ht'     => $f_sum,
                    'retained'   => $lot_val,
                );
            }
        }

        // Cotraitance FAF sur le chantier
        $cotraitance_ht = 0.0;
        $sql_cot = "SELECT account_number, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet = ".((int) $proj->id)." AND entity = ".((int) $conf->entity);
        $res_cot = $this->db->query($sql_cot);
        if ($res_cot) {
            while ($obj = $this->db->fetch_object($res_cot)) {
                if ($this->parent->isCotraitanceAccount((string) $obj->account_number)) {
                    $cotraitance_ht += (float) $obj->total_ht;
                }
            }
        }

        return array(
            'lots'   => $lots,
            'totals' => array(
                'devis_ht'       => $tot_devis,
                'os_ht'          => $tot_os,
                'fac_ht'         => $tot_fac,
                'cotraitance_ht' => $cotraitance_ht,
                'grand_total_ht' => $grand_tot - $cotraitance_ht,
            ),
        );
    }

    public function attachProjectsStatus(array &$projets, int $project_id = 0): void
    {
        foreach ($projets as $pid => &$p) {
            if ($pid <= 0) {
                $p['status_label'] = 'Non démarré';
                $p['status_badge'] = 'badge-status0';
                $p['progress_pct'] = 0.0;
                continue;
            }
            $proj = new Project($this->db);
            if ($proj->fetch((int) $pid) > 0) {
                $st = $this->classifyProjectProgress($proj);
                $p['status_label'] = $st['label'];
                $p['status_badge'] = $st['badge'];
                $p['progress_pct'] = $st['pct'];
            }
        }
        unset($p);
    }

    public function attachProjectsMarketValues(array &$projets, int $project_id = 0): void
    {
        foreach ($projets as $pid => &$p) {
            if ($pid <= 0) { continue; }
            $proj = new Project($this->db);
            if ($proj->fetch((int) $pid) > 0) {
                $mv = $this->computeProjectMarketValues($proj);
                $p['market_lots']           = $mv['lots'];
                $p['market_devis_ht']       = $mv['totals']['devis_ht'];
                $p['market_os_ht']          = $mv['totals']['os_ht'];
                $p['market_fac_ht']         = $mv['totals']['fac_ht'];
                $p['market_cotraitance_ht'] = $mv['totals']['cotraitance_ht'];
            }
        }
        unset($p);
    }
}
