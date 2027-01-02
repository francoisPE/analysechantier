<?php

class AnalyseChantierControle
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    /** @return array<int, array{ref: string, titre: string, months: string[]}> */
    private function collectActiveProjectMonths(int $project_id): array
    {
        global $conf;
        $ent   = (int) $conf->entity;
        $found = array();

        $register = static function (int $pid, string $ym, ?string $ref = null, ?string $titre = null) use (&$found): void {
            if ($ym === '') { return; }
            if (!isset($found[$pid])) {
                $found[$pid] = array('ref' => $ref ?: 'SANS-PROJ', 'titre' => $titre ?: 'Sans projet rattaché', 'months' => array());
            }
            $found[$pid]['months'][$ym] = $ym;
        };

        $sql1  = "SELECT DISTINCT projet, projet_ref, projet_titre, mois, is_same_tier FROM ".MAIN_DB_PREFIX."an_cache_facdet_task WHERE entity = ".$ent;
        if ($project_id > 0) { $sql1 .= " AND projet = ".$project_id; }
        $res1 = $this->db->query($sql1);
        if ($res1) {
            while ($o = $this->db->fetch_object($res1)) {
                $pid = (int) $o->projet;
                if ($pid > 0 && (int) $o->is_same_tier !== 1) { continue; }
                $register($pid, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        $sql2  = "SELECT DISTINCT projet, projet_ref, projet_titre, mois FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE entity = ".$ent;
        if ($project_id > 0) { $sql2 .= " AND projet = ".$project_id; }
        $res2 = $this->db->query($sql2);
        if ($res2) {
            while ($o = $this->db->fetch_object($res2)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        $sql3  = "SELECT DISTINCT DATE_FORMAT(b.doc_date, '%Y-%m') AS mois, COALESCE(f.fk_projet, ff.fk_projet, 0) AS projet, ";
        $sql3 .= "COALESCE(p1.ref, p2.ref) AS projet_ref, COALESCE(p1.title, p2.title) AS projet_titre ";
        $sql3 .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping b ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."facture f ON (b.doc_type = 'customer_invoice' AND f.rowid = b.fk_doc) ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON (b.doc_type = 'supplier_invoice' AND ff.rowid = b.fk_doc) ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p1 ON p1.rowid = f.fk_projet ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p2 ON p2.rowid = ff.fk_projet ";
        $sql3 .= "WHERE b.entity = ".$ent." AND b.doc_type IN ('customer_invoice', 'supplier_invoice')";
        if ($project_id > 0) { $sql3 .= " AND COALESCE(f.fk_projet, ff.fk_projet, 0) = ".$project_id; }
        $res3 = $this->db->query($sql3);
        if ($res3) {
            while ($o = $this->db->fetch_object($res3)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        // Factures clients brouillons (fk_statut = 0, hors acomptes)
        $sql4  = "SELECT DISTINCT COALESCE(f.fk_projet, 0) AS projet, p.ref AS projet_ref, p.title AS projet_titre, DATE_FORMAT(f.datef, '%Y-%m') AS mois ";
        $sql4 .= "FROM ".MAIN_DB_PREFIX."facture f LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = f.fk_projet ";
        $sql4 .= "WHERE f.entity = ".$ent." AND f.fk_statut = 0 AND f.type != 3 AND f.datef IS NOT NULL ";
        $sql4 .= "AND (COALESCE(p.fk_soc, 0) = 0 OR f.fk_soc = p.fk_soc)";
        if ($project_id > 0) { $sql4 .= " AND COALESCE(f.fk_projet, 0) = ".$project_id; }
        $res4 = $this->db->query($sql4);
        if ($res4) {
            while ($o = $this->db->fetch_object($res4)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        // Factures fournisseurs brouillons (fk_statut = 0, hors acomptes)
        $sql5  = "SELECT DISTINCT COALESCE(ff.fk_projet, 0) AS projet, p.ref AS projet_ref, p.title AS projet_titre, DATE_FORMAT(ff.datef, '%Y-%m') AS mois ";
        $sql5 .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = ff.fk_projet ";
        $sql5 .= "WHERE ff.entity = ".$ent." AND ff.fk_statut = 0 AND ff.type != 3 AND ff.datef IS NOT NULL";
        if ($project_id > 0) { $sql5 .= " AND COALESCE(ff.fk_projet, 0) = ".$project_id; }
        $res5 = $this->db->query($sql5);
        if ($res5) {
            while ($o = $this->db->fetch_object($res5)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        return $found;
    }

    public function getCandidateProjects(int $project_id = 0, string $status_filter = ''): array
    {
        global $conf;
        $sql_cpt    = "SELECT 1 FROM ".MAIN_DB_PREFIX."accounting_bookkeeping WHERE entity = ".((int) $conf->entity)." LIMIT 1";
        $res_cpt    = $this->db->query($sql_cpt);
        $has_compta = ($res_cpt && $this->db->num_rows($res_cpt) > 0);

        $active_map = $this->collectActiveProjectMonths($project_id);
        $projects   = array();

        foreach ($active_map as $pid => $info) {
            $st = array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
            $mv = null;
            if ($pid > 0) {
                $proj_obj = new Project($this->db);
                if ($proj_obj->fetch((int) $pid) > 0) {
                    $mv = $this->parent->calcul->computeProjectMarketValues($proj_obj);
                    $st = $this->parent->calcul->classifyProjectProgress($proj_obj, $mv);
                }
            }
            if ($status_filter !== '' && $st['label'] !== $status_filter) {
                continue;
            }
            ksort($info['months']);
            $projects[] = array('id' => (int) $pid, 'ref' => (string) $info['ref'], 'titre' => (string) $info['titre'], 'months' => array_values($info['months']), 'st' => $st, 'mv' => $mv);
        }

        usort($projects, static fn(array $a, array $b): int => strcmp($a['ref'], $b['ref']));
        return array('projects' => $projects, 'has_compta' => $has_compta);
    }

    public function getSingleProjectHeaderData(int $pid): ?array
    {
        $cand = $this->getCandidateProjects($pid, '');
        if (empty($cand['projects'])) { return null; }
        $info   = $cand['projects'][0];
        $mv     = $info['mv'] ?? array();
        $totals = $mv['totals'] ?? array();
        return array(
            'id'                    => $pid,
            'ref'                   => $info['ref'],
            'titre'                 => $info['titre'],
            'months'                => $info['months'],
            'status_label'          => $info['st']['label'],
            'status_badge'          => $info['st']['badge'],
            'progress_pct'          => $info['st']['pct'],
            'orphan_ht'             => (float) ($info['st']['orphan_ht'] ?? 0.0),
            'market_mode'           => $mv['mode'] ?? 'os',
            'market_lots'           => $mv['lots'] ?? array(),
            'market_totals'         => $totals,
            'market_devis_ht'       => $totals['devis_ht'] ?? 0.0,
            'market_os_ht'          => $totals['os_ht'] ?? 0.0,
            'market_fac_ht'         => $totals['fac_ht'] ?? 0.0,
            'market_cotraitance_ht' => $totals['cotraitance_ht'] ?? 0.0,
        );
    }

    public function getSingleMonthRowData(int $pid, string $ym, bool $has_compta): array
    {
        $cat   = $this->parent->categorie;
        $seuil = $this->parent->getSeuilEcart();

        $m = array(
            'disp_fac'            => $cat->calcDispFac($pid, $ym)['total'],
            'cotraitance_fac'     => $cat->calcCotraitanceFac($pid, $ym)['total'],
            'cotraitance'         => $cat->calcCotraitanceFaf($pid, $ym)['total'],
            'penalite'            => $cat->calcPenalite($pid, $ym)['total'],
            'cie'                 => $cat->calcCie($pid, $ym)['total'],
            'revision'            => $cat->calcRevision($pid, $ym)['total'],
            'autre_tiers'         => $cat->calcAutreTiers($pid, $ym)['total'],
            'orph_fac'            => $cat->calcOrphFac($pid, $ym)['total'],
            'tab_fac'             => $cat->calcTabFac($pid, $ym)['total'],
            'tab_fac_brouillon'   => $cat->calcTabFacBrouillon($pid, $ym)['total'],
            'tab_fac_autre_tiers' => $cat->calcTabFacAutreTiers($pid, $ym)['total'],
            'cpt_fac'             => $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_fac')['total'], 2) : 0.0,
            'wec_fae'             => $cat->calcWecFae($pid, $ym)['total'],
            'rg'                  => $cat->calcRg($pid, $ym)['total'],
            'prorata'             => $cat->calcProrata($pid, $ym)['total'],
            'disp_faf'            => $cat->calcDispFaf($pid, $ym)['total'],
            'orph_faf'            => $cat->calcOrphFaf($pid, $ym)['total'],
            'tab_faf'             => $cat->calcTabFaf($pid, $ym)['total'],
            'tab_faf_brouillon'   => $cat->calcTabFafBrouillon($pid, $ym)['total'],
            'cpt_faf'             => $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_faf')['total'], 2) : 0.0,
        );

        $somme_bloc_fac     = $m['disp_fac'] + $m['cotraitance_fac'] + $m['cotraitance'] + $m['penalite'] + $m['cie'] + $m['revision'] + $m['autre_tiers'] + $m['orph_fac'];
        $total_depuis_fac   = $m['tab_fac'] + $m['tab_fac_autre_tiers'];
        $m['ecart_fac_tab'] = round($somme_bloc_fac - $total_depuis_fac, 2);
        $m['ecart_fac_cpt'] = $has_compta ? round($total_depuis_fac - $m['cpt_fac'], 2) : 0.0;
        $m['has_alert_fac'] = (abs($m['orph_fac']) >= $seuil || abs($m['ecart_fac_tab']) >= $seuil || abs($m['ecart_fac_cpt']) >= $seuil);

        $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
        $m['ecart_faf_cpt'] = $has_compta ? round($m['tab_faf'] - $m['cpt_faf'], 2) : 0.0;
        $m['has_alert_faf'] = (abs($m['orph_faf']) >= $seuil || abs($m['ecart_faf_tab']) >= $seuil || abs($m['ecart_faf_cpt']) >= $seuil);

        return $m;
    }

    /** @return array<int, array{label: string, url: string}> */
    public function getControleDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array
    {
        $cat = $this->parent->categorie;

        if ($type === 'disp_fac' && $task_id !== null) {
            $by_task = $cat->calcDispFacByTask($projet_id, $mois);
            return array_map(static fn(array $x): array => array('label' => $x['label'], 'url' => $x['url']), $by_task[$task_id]['items'] ?? array());
        }
        if (($type === 'disp_faf' || str_starts_with($type, 'disp_faf_prod_')) && $task_id !== null) {
            $pkey    = str_starts_with($type, 'disp_faf_prod_') ? substr($type, 14) : null;
            $by_task = $cat->calcDispFafByTask($projet_id, $mois, $pkey);
            return array_map(static fn(array $x): array => array('label' => $x['label'], 'url' => $x['url']), $by_task[$task_id]['items'] ?? array());
        }

        if ($type === 'faf_prod_Z_INTERIM') {
            $res = $cat->calcInterimFaf($projet_id, $mois);
        } elseif (str_starts_with($type, 'faf_prod_')) {
            $pkey    = substr($type, 9);
            $fk_prod = ($pkey === 'P_LIBRE') ? 0 : (int) str_replace('P_', '', $pkey);
            $res     = $cat->calcFafByProduct($projet_id, $mois, $fk_prod);
        } else {
            $res = match (true) {
            $type === 'fac_brute'                    => array('total' => 0.0, 'items' => array_merge(
                $cat->calcDispFac($projet_id, $mois)['items'],
                $cat->calcOrphFac($projet_id, $mois)['items'],
                $cat->calcCotraitanceFac($projet_id, $mois)['items'],
                $cat->calcAutreTiers($projet_id, $mois)['items']
            )),
            $type === 'disp_fac'                     => $cat->calcDispFac($projet_id, $mois),
            $type === 'cotraitance_fac'              => $cat->calcCotraitanceFac($projet_id, $mois),
            $type === 'cotraitance'                  => $cat->calcCotraitanceFaf($projet_id, $mois),
            $type === 'penalite'                     => $cat->calcPenalite($projet_id, $mois),
            $type === 'cie'                          => $cat->calcCie($projet_id, $mois),
            $type === 'revision'                     => $cat->calcRevision($projet_id, $mois),
            $type === 'orph_fac'                     => $cat->calcOrphFac($projet_id, $mois),
            $type === 'tab_fac'                      => ($projet_id > 0)
                ? array('total' => 0.0, 'items' => array_merge($cat->calcTabFac($projet_id, $mois)['items'], $cat->calcTabFacBrouillon($projet_id, $mois)['items']))
                : array('total' => 0.0, 'items' => array_merge(
                    $cat->calcDispFac(0, $mois)['items'],
                    $cat->calcOrphFac(0, $mois)['items'],
                    $cat->calcCotraitanceFac(0, $mois)['items'],
                    $cat->calcAutreTiers(0, $mois)['items'],
                    $cat->calcCotraitanceFaf(0, $mois)['items'],
                    $cat->calcRevision(0, $mois)['items'],
                    $cat->calcPenalite(0, $mois)['items'],
                    $cat->calcCie(0, $mois)['items']
                )),
            $type === 'tab_fac_brouillon'            => $cat->calcTabFacBrouillon($projet_id, $mois),
            $type === 'cpt_fac'                      => $cat->calcComptaColumn($projet_id, $mois, 'cpt_fac'),
            $type === 'wec_fae'                      => $cat->calcWecFae($projet_id, $mois),
            $type === 'rg'                           => $cat->calcRg($projet_id, $mois),
            $type === 'prorata'                      => $cat->calcProrata($projet_id, $mois),
            $type === 'disp_faf'                     => $cat->calcDispFaf($projet_id, $mois),
            str_starts_with($type, 'disp_faf_prod_') => $cat->calcDispFaf($projet_id, $mois, substr($type, 14)),
            $type === 'orph_faf'                     => $cat->calcOrphFaf($projet_id, $mois),
            $type === 'tab_faf'                      => array('total' => 0.0, 'items' => array_merge($cat->calcTabFaf($projet_id, $mois)['items'], $cat->calcTabFafBrouillon($projet_id, $mois)['items'])),
            $type === 'tab_faf_brouillon'            => $cat->calcTabFafBrouillon($projet_id, $mois),
            $type === 'cpt_faf'                      => $cat->calcComptaColumn($projet_id, $mois, 'cpt_faf'),
            $type === 'autre_tiers'                  => $cat->calcAutreTiers($projet_id, $mois),
            $type === 'tab_fac_autre_tiers'          => $cat->calcTabFacAutreTiers($projet_id, $mois),
            $type === 'faf_cat_chantier'             => $cat->calcFafByCategory($projet_id, $mois, 'chantier'),
            $type === 'faf_cat_stock'                => $cat->calcFafByCategory($projet_id, $mois, 'stock'),
            $type === 'faf_cat_fg'                   => $cat->calcFafByCategory($projet_id, $mois, 'fg'),
            $type === 'faf_cat_st'                   => $cat->calcFafByCategory($projet_id, $mois, 'st'),            $type === 'time_internal_chantier'       => $cat->calcTimeSpentDetails($projet_id, $mois, 'internal_chantier'),
            $type === 'time_internal_fg'             => $cat->calcTimeSpentDetails($projet_id, $mois, 'internal_fg'),
            $type === 'time_interim_chantier'        => $cat->calcTimeSpentDetails($projet_id, $mois, 'interim_chantier'),
            $type === 'time_interim_fg'              => $cat->calcTimeSpentDetails($projet_id, $mois, 'interim_fg'),
            default                                  => array('total' => 0.0, 'items' => array()),
            };
        }

        return $res['items'];
    }
}
