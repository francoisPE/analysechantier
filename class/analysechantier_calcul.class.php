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

    /** @return array{lots: array<int, array<string, mixed>>, totals: array<string, float>} */
    public function computeProjectMarketValues(Project $proj): array
    {
        global $conf;
        $pid    = (int) $proj->id;
        $ent    = (int) $conf->entity;
        $lots   = array();
        $totals = array('devis_ht' => 0.0, 'os_ht' => 0.0, 'fac_ht' => 0.0, 'cotraitance_ht' => 0.0, 'grand_total_ht' => 0.0);

        $sql  = "SELECT cycle_ref, devis_refs, os_refs, fac_refs, devis_ht, os_ht, fac_ht, retained_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_marche_lots WHERE projet = ".$pid." AND entity = ".$ent." ORDER BY cycle_ref ASC";
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $ret    = round((float) $obj->retained_ht, 2);
                $lots[] = array(
                    'cycle_ref'  => (string) $obj->cycle_ref,
                    'devis_refs' => (string) ($obj->devis_refs ?? ''),
                    'os_refs'    => (string) ($obj->os_refs ?? ''),
                    'fac_refs'   => (string) ($obj->fac_refs ?? ''),
                    'devis_ht'   => round((float) $obj->devis_ht, 2),
                    'os_ht'      => round((float) $obj->os_ht, 2),
                    'fac_ht'     => round((float) $obj->fac_ht, 2),
                    'retained'   => $ret,
                );
                $totals['devis_ht']       += (float) $obj->devis_ht;
                $totals['os_ht']          += (float) $obj->os_ht;
                $totals['fac_ht']         += (float) $obj->fac_ht;
                $totals['grand_total_ht'] += $ret;
            }
        }

        // Déduction de la cotraitance FAF (depuis la table de cache indexée)
        $sql_ct = "SELECT SUM(total_ht) AS sum_ct FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE projet = ".$pid." AND entity = ".$ent;
        $res_ct = $this->db->query($sql_ct, 1);
        if (!$res_ct) {
            $res_ct = $this->db->query("SELECT SUM(total_ht) AS sum_ct FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet = ".$pid." AND entity = ".$ent);
        }
        if ($res_ct) {
            // Somme uniquement des lignes dont le compte est cotraitance
            $sql_ct_det = "SELECT account_number, total_ht FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE projet = ".$pid." AND entity = ".$ent;
            $res_ct_det = $this->db->query($sql_ct_det, 1) ?: $this->db->query("SELECT account_number, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet = ".$pid." AND entity = ".$ent);
            if ($res_ct_det) {
                while ($rct = $this->db->fetch_object($res_ct_det)) {
                    if ($this->parent->isCotraitanceAccount((string) $rct->account_number)) {
                        $totals['cotraitance_ht'] += (float) $rct->total_ht;
                    }
                }
            }
        }

        $totals['cotraitance_ht'] = round($totals['cotraitance_ht'], 2);
        $totals['grand_total_ht'] = round($totals['grand_total_ht'] - $totals['cotraitance_ht'], 2);
        return array('lots' => $lots, 'totals' => $totals);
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
