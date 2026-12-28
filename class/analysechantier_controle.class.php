<?php

class AnalyseChantierControle
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    /**
     * Collecte tous les couples (projet_id, mois) actifs sur l'année demandée
     * @return array<int, array{ref: string, titre: string, months: string[]}>
     */
    private function collectActiveProjectMonths(int $year, int $project_id): array
    {
        global $conf;
        $ent   = (int) $conf->entity;
        $found = array();

        $register = static function (int $pid, string $ym, ?string $ref = null, ?string $titre = null) use (&$found): void {
            if ($ym === '') {
                return;
            }
            if (!isset($found[$pid])) {
                $found[$pid] = array(
                    'ref'    => $ref ?: 'SANS-PROJ',
                    'titre'  => $titre ?: 'Sans projet rattaché',
                    'months' => array(),
                );
            }
            $found[$pid]['months'][$ym] = $ym;
        };

        // 1. Ventes (an_facdet_task)
        $sql1  = "SELECT projet, projet_ref, projet_titre, mois, is_same_tier FROM ".MAIN_DB_PREFIX."an_facdet_task ";
        $sql1 .= "WHERE YEAR(datef) = ".$year." AND entity = ".$ent;
        if ($project_id > 0) {
            $sql1 .= " AND projet = ".$project_id;
        }
        $res1 = $this->db->query($sql1);
        if ($res1) {
            while ($o = $this->db->fetch_object($res1)) {
                $pid = (int) $o->projet;
                if ($pid > 0 && (int) $o->is_same_tier !== 1) {
                    continue;
                }
                $register($pid, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        // 2. Achats (an_fafdet_task)
        $sql2  = "SELECT projet, projet_ref, projet_titre, mois FROM ".MAIN_DB_PREFIX."an_fafdet_task ";
        $sql2 .= "WHERE YEAR(datef) = ".$year." AND entity = ".$ent;
        if ($project_id > 0) {
            $sql2 .= " AND projet = ".$project_id;
        }
        $res2 = $this->db->query($sql2);
        if ($res2) {
            while ($o = $this->db->fetch_object($res2)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        // 3. Compta (accounting_bookkeeping)
        $sql3  = "SELECT DATE_FORMAT(b.doc_date, '%Y-%m') AS mois, COALESCE(f.fk_projet, ff.fk_projet, 0) AS projet, ";
        $sql3 .= "COALESCE(p1.ref, p2.ref) AS projet_ref, COALESCE(p1.title, p2.title) AS projet_titre ";
        $sql3 .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping b ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."facture f ON (b.doc_type = 'customer_invoice' AND f.rowid = b.fk_doc) ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON (b.doc_type = 'supplier_invoice' AND ff.rowid = b.fk_doc) ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p1 ON p1.rowid = f.fk_projet ";
        $sql3 .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p2 ON p2.rowid = ff.fk_projet ";
        $sql3 .= "WHERE YEAR(b.doc_date) = ".$year." AND b.entity = ".$ent." AND b.doc_type IN ('customer_invoice', 'supplier_invoice')";
        if ($project_id > 0) {
            $sql3 .= " AND COALESCE(f.fk_projet, ff.fk_projet, 0) = ".$project_id;
        }
        $res3 = $this->db->query($sql3);
        if ($res3) {
            while ($o = $this->db->fetch_object($res3)) {
                $register((int) $o->projet, (string) $o->mois, $o->projet_ref, $o->projet_titre);
            }
        }

        return $found;
    }

    /** @return array{projets: array<int, mixed>, has_compta: bool} */
    public function getConsolidatedData(int $year, int $project_id = 0, string $status_filter = ''): array
    {
        global $conf;
        $cat     = $this->parent->categorie;
        $projets = array();
        $seuil   = $this->parent->getSeuilEcart();

        $sql_cpt = "SELECT 1 FROM ".MAIN_DB_PREFIX."accounting_bookkeeping WHERE YEAR(doc_date) = ".$year." AND entity = ".((int) $conf->entity)." LIMIT 1";
        $res_cpt = $this->db->query($sql_cpt);
        $has_compta = ($res_cpt && $this->db->num_rows($res_cpt) > 0);

        $active_map = $this->collectActiveProjectMonths($year, $project_id);
        foreach ($active_map as $pid => $info) {
            // 1. Évaluation précoce du statut et des lots de marché avant tout calcul mensuel
            $st = array('label' => 'Non démarré', 'badge' => 'badge-status0', 'pct' => 0.0);
            $mv = null;
            if ($pid > 0) {
                $proj_obj = new Project($this->db);
                if ($proj_obj->fetch((int) $pid) > 0) {
                    $mv = $this->parent->calcul->computeProjectMarketValues($proj_obj);
                    $tot_marc = (float) ($mv['totals']['grand_total_ht'] ?? 0.0);
                    $tot_fac  = (float) ($mv['totals']['fac_ht'] ?? 0.0);
                    if ($tot_marc > 0.0 || $tot_fac > 0.0) {
                        $pct = ($tot_marc > 0.0) ? round(($tot_fac / $tot_marc) * 100.0, 1) : 100.0;
                        if ($pct >= 100.0) {
                            $st = array('label' => 'Terminé', 'badge' => 'badge-status6', 'pct' => $pct);
                        } elseif ($pct >= 95.0) {
                            $st = array('label' => 'FAE', 'badge' => 'badge-status4', 'pct' => $pct);
                        } elseif ($pct > 0.0) {
                            $st = array('label' => 'En cours', 'badge' => 'badge-status1', 'pct' => $pct);
                        }
                    }
                }
            }

            // Filtrage immédiat avant le calcul coûteux des colonnes par mois
            if ($status_filter !== '' && $st['label'] !== $status_filter) {
                continue;
            }

            ksort($info['months']);
            foreach ($info['months'] as $ym) {
                $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $info['ref'], $info['titre']);
                $m = &$projets[$pid]['months'][$ym];

                $m['disp_fac']        = $cat->calcDispFac($pid, $ym)['total'];
                $m['cotraitance_fac'] = $cat->calcCotraitanceFac($pid, $ym)['total'];
                $m['cotraitance']     = $cat->calcCotraitanceFaf($pid, $ym)['total'];
                $m['penalite']        = $cat->calcPenalite($pid, $ym)['total'];
                $m['cie']             = $cat->calcCie($pid, $ym)['total'];
                $m['revision']        = $cat->calcRevision($pid, $ym)['total'];
                $m['orph_fac']        = $cat->calcOrphFac($pid, $ym)['total'];
                $m['tab_fac']         = $cat->calcTabFac($pid, $ym)['total'];
                $m['cpt_fac']         = $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_fac')['total'], 2) : 0.0;

                $m['wec_fae']         = $cat->calcWecFae($pid, $ym)['total'];
                $m['rg']              = $cat->calcRg($pid, $ym)['total'];
                $m['prorata']         = $cat->calcProrata($pid, $ym)['total'];

                $m['disp_faf']        = $cat->calcDispFaf($pid, $ym)['total'];
                $m['orph_faf']        = $cat->calcOrphFaf($pid, $ym)['total'];
                $m['tab_faf']         = $cat->calcTabFaf($pid, $ym)['total'];
                $m['cpt_faf']         = $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_faf')['total'], 2) : 0.0;

                $somme_bloc_fac     = $m['disp_fac'] + $m['cotraitance_fac'] + $m['cotraitance'] + $m['penalite'] + $m['cie'] + $m['revision'] + $m['orph_fac'];
                $m['ecart_fac_tab'] = round($somme_bloc_fac - $m['tab_fac'], 2);
                $m['ecart_fac_cpt'] = $has_compta ? round($m['tab_fac'] - $m['cpt_fac'], 2) : 0.0;
                $m['has_alert_fac'] = (abs($m['orph_fac']) >= $seuil || abs($m['ecart_fac_tab']) >= $seuil || abs($m['ecart_fac_cpt']) >= $seuil);

                $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
                $m['ecart_faf_cpt'] = $has_compta ? round($m['tab_faf'] - $m['cpt_faf'], 2) : 0.0;
                $m['has_alert_faf'] = (abs($m['orph_faf']) >= $seuil || abs($m['ecart_faf_tab']) >= $seuil || abs($m['ecart_faf_cpt']) >= $seuil);

                foreach (array('disp_fac', 'cotraitance_fac', 'cotraitance', 'penalite', 'cie', 'revision', 'orph_fac', 'tab_fac', 'cpt_fac', 'wec_fae', 'rg', 'prorata', 'disp_faf', 'orph_faf', 'tab_faf', 'cpt_faf') as $k) {
                    $projets[$pid]['tot_'.$k] += $m[$k];
                }
                unset($m);
            }

            $projets[$pid]['status_label']          = $st['label'];
            $projets[$pid]['status_badge']          = $st['badge'];
            $projets[$pid]['progress_pct']          = $st['pct'];
            $projets[$pid]['tot_cpt_fac']           = round((float) $projets[$pid]['tot_cpt_fac'], 2);
            $projets[$pid]['tot_cpt_faf']           = round((float) $projets[$pid]['tot_cpt_faf'], 2);
            if ($mv !== null) {
                $projets[$pid]['market_lots']           = $mv['lots'];
                $projets[$pid]['market_devis_ht']       = $mv['totals']['devis_ht'];
                $projets[$pid]['market_os_ht']          = $mv['totals']['os_ht'];
                $projets[$pid]['market_fac_ht']         = $mv['totals']['fac_ht'];
                $projets[$pid]['market_cotraitance_ht'] = $mv['totals']['cotraitance_ht'];
            }
        }

        uasort($projets, static fn(array $a, array $b): int => strcmp((string) $a['ref'], (string) $b['ref']));
        return array('projets' => $projets, 'has_compta' => $has_compta);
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

        $res = match (true) {
            $type === 'disp_fac'                     => $cat->calcDispFac($projet_id, $mois),
            $type === 'cotraitance_fac'              => $cat->calcCotraitanceFac($projet_id, $mois),
            $type === 'cotraitance'                  => $cat->calcCotraitanceFaf($projet_id, $mois),
            $type === 'penalite'                     => $cat->calcPenalite($projet_id, $mois),
            $type === 'cie'                          => $cat->calcCie($projet_id, $mois),
            $type === 'revision'                     => $cat->calcRevision($projet_id, $mois),
            $type === 'orph_fac'                     => $cat->calcOrphFac($projet_id, $mois),
            $type === 'tab_fac'                      => $cat->calcTabFac($projet_id, $mois),
            $type === 'cpt_fac'                      => $cat->calcComptaColumn($projet_id, $mois, 'cpt_fac'),
            $type === 'wec_fae'                      => $cat->calcWecFae($projet_id, $mois),
            $type === 'rg'                           => $cat->calcRg($projet_id, $mois),
            $type === 'prorata'                      => $cat->calcProrata($projet_id, $mois),
            $type === 'disp_faf'                     => $cat->calcDispFaf($projet_id, $mois),
            str_starts_with($type, 'disp_faf_prod_') => $cat->calcDispFaf($projet_id, $mois, substr($type, 14)),
            $type === 'orph_faf'                     => $cat->calcOrphFaf($projet_id, $mois),
            $type === 'tab_faf'                      => $cat->calcTabFaf($projet_id, $mois),
            $type === 'cpt_faf'                      => $cat->calcComptaColumn($projet_id, $mois, 'cpt_faf'),
            default                                  => array('total' => 0.0, 'items' => array()),
        };
        return $res['items'];
    }
    /**
     * Retourne la liste légère des projets candidats (filtrée sur project_id et status_filter avant calcul mensuel)
     * @return array{projects: array<int, array{id: int, ref: string, titre: string, months: string[], st: array, mv: ?array}>, has_compta: bool}
     */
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
                    $mv       = $this->parent->calcul->computeProjectMarketValues($proj_obj);
                    $tot_marc = (float) ($mv['totals']['grand_total_ht'] ?? 0.0);
                    $tot_fac  = (float) ($mv['totals']['fac_ht'] ?? 0.0);
                    if ($tot_marc > 0.0 || $tot_fac > 0.0) {
                        $pct = ($tot_marc > 0.0) ? round(($tot_fac / $tot_marc) * 100.0, 1) : 100.0;
                        if ($pct >= 100.0) { $st = array('label' => 'Terminé', 'badge' => 'badge-status6', 'pct' => $pct); }
                        elseif ($pct >= 95.0) { $st = array('label' => 'FAE', 'badge' => 'badge-status4', 'pct' => $pct); }
                        elseif ($pct > 0.0) { $st = array('label' => 'En cours', 'badge' => 'badge-status1', 'pct' => $pct); }
                    }
                }
            }
            if ($status_filter !== '' && $st['label'] !== $status_filter) {
                continue;
            }
            ksort($info['months']);
            $projects[] = array(
                'id'     => (int) $pid,
                'ref'    => (string) $info['ref'],
                'titre'  => (string) $info['titre'],
                'months' => array_values($info['months']),
                'st'     => $st,
                'mv'     => $mv,
            );
        }

        usort($projects, static fn(array $a, array $b): int => strcmp($a['ref'], $b['ref']));
        return array('projects' => $projects, 'has_compta' => $has_compta);
    }

    /** Calcule uniquement les données consolidées d'un seul projet sur l'année */
    public function getSingleProjectConsolidatedData(int $year, int $pid, bool $has_compta): ?array
    {
        $cand = $this->getCandidateProjects($year, $pid, '');
        if (empty($cand['projects'])) {
            return null;
        }
        $info    = $cand['projects'][0];
        $cat     = $this->parent->categorie;
        $projets = array();
        $seuil   = $this->parent->getSeuilEcart();
        $has_pb  = false;

        foreach ($info['months'] as $ym) {
            $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $info['ref'], $info['titre']);
            $m = &$projets[$pid]['months'][$ym];

            $m['disp_fac']        = $cat->calcDispFac($pid, $ym)['total'];
            $m['cotraitance_fac'] = $cat->calcCotraitanceFac($pid, $ym)['total'];
            $m['cotraitance']     = $cat->calcCotraitanceFaf($pid, $ym)['total'];
            $m['penalite']        = $cat->calcPenalite($pid, $ym)['total'];
            $m['cie']             = $cat->calcCie($pid, $ym)['total'];
            $m['revision']        = $cat->calcRevision($pid, $ym)['total'];
            $m['orph_fac']        = $cat->calcOrphFac($pid, $ym)['total'];
            $m['tab_fac']         = $cat->calcTabFac($pid, $ym)['total'];
            $m['cpt_fac']         = $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_fac')['total'], 2) : 0.0;
            $m['wec_fae']         = $cat->calcWecFae($pid, $ym)['total'];
            $m['rg']              = $cat->calcRg($pid, $ym)['total'];
            $m['prorata']         = $cat->calcProrata($pid, $ym)['total'];
            $m['disp_faf']        = $cat->calcDispFaf($pid, $ym)['total'];
            $m['orph_faf']        = $cat->calcOrphFaf($pid, $ym)['total'];
            $m['tab_faf']         = $cat->calcTabFaf($pid, $ym)['total'];
            $m['cpt_faf']         = $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_faf')['total'], 2) : 0.0;

            $somme_bloc_fac     = $m['disp_fac'] + $m['cotraitance_fac'] + $m['cotraitance'] + $m['penalite'] + $m['cie'] + $m['revision'] + $m['orph_fac'];
            $m['ecart_fac_tab'] = round($somme_bloc_fac - $m['tab_fac'], 2);
            $m['ecart_fac_cpt'] = $has_compta ? round($m['tab_fac'] - $m['cpt_fac'], 2) : 0.0;
            $m['has_alert_fac'] = (abs($m['orph_fac']) >= $seuil || abs($m['ecart_fac_tab']) >= $seuil || abs($m['ecart_fac_cpt']) >= $seuil);

            $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
            $m['ecart_faf_cpt'] = $has_compta ? round($m['tab_faf'] - $m['cpt_faf'], 2) : 0.0;
            $m['has_alert_faf'] = (abs($m['orph_faf']) >= $seuil || abs($m['ecart_faf_tab']) >= $seuil || abs($m['ecart_faf_cpt']) >= $seuil);

            if ($m['has_alert_fac'] || $m['has_alert_faf']) {
                $has_pb = true;
            }
            foreach (array('disp_fac', 'cotraitance_fac', 'cotraitance', 'penalite', 'cie', 'revision', 'orph_fac', 'tab_fac', 'cpt_fac', 'wec_fae', 'rg', 'prorata', 'disp_faf', 'orph_faf', 'tab_faf', 'cpt_faf') as $k) {
                $projets[$pid]['tot_'.$k] += $m[$k];
            }
            unset($m);
        }

        $projets[$pid]['has_problem']           = $has_pb;
        $projets[$pid]['status_label']          = $info['st']['label'];
        $projets[$pid]['status_badge']          = $info['st']['badge'];
        $projets[$pid]['progress_pct']          = $info['st']['pct'];
        $projets[$pid]['tot_cpt_fac']           = round((float) $projets[$pid]['tot_cpt_fac'], 2);
        $projets[$pid]['tot_cpt_faf']           = round((float) $projets[$pid]['tot_cpt_faf'], 2);
        if ($info['mv'] !== null) {
            $projets[$pid]['market_lots']           = $info['mv']['lots'];
            $projets[$pid]['market_devis_ht']       = $info['mv']['totals']['devis_ht'];
            $projets[$pid]['market_os_ht']          = $info['mv']['totals']['os_ht'];
            $projets[$pid]['market_fac_ht']         = $info['mv']['totals']['fac_ht'];
            $projets[$pid]['market_cotraitance_ht'] = $info['mv']['totals']['cotraitance_ht'];
        }
        return $projets[$pid];
    }
    /** Retourne uniquement l'en-tête d'un projet (statut + tableau des lots de marché) sans calcul mensuel */
    public function getSingleProjectHeaderData(int $pid): ?array
    {
        $cand = $this->getCandidateProjects($pid, '');
        if (empty($cand['projects'])) {
            return null;
        }
        $info = $cand['projects'][0];
        return array(
            'id'                    => $pid,
            'ref'                   => $info['ref'],
            'titre'                 => $info['titre'],
            'months'                => $info['months'],
            'status_label'          => $info['st']['label'],
            'status_badge'          => $info['st']['badge'],
            'progress_pct'          => $info['st']['pct'],
            'market_lots'           => $info['mv']['lots'] ?? array(),
            'market_devis_ht'       => $info['mv']['totals']['devis_ht'] ?? 0.0,
            'market_os_ht'          => $info['mv']['totals']['os_ht'] ?? 0.0,
            'market_fac_ht'         => $info['mv']['totals']['fac_ht'] ?? 0.0,
            'market_cotraitance_ht' => $info['mv']['totals']['cotraitance_ht'] ?? 0.0,
        );
    }

    /** Calcule uniquement une seule ligne mensuelle (projet_id, ym) */
    public function getSingleMonthRowData(int $pid, string $ym, bool $has_compta): array
    {
        $cat   = $this->parent->categorie;
        $seuil = $this->parent->getSeuilEcart();

        $m = array(
            'disp_fac'        => $cat->calcDispFac($pid, $ym)['total'],
            'cotraitance_fac' => $cat->calcCotraitanceFac($pid, $ym)['total'],
            'cotraitance'     => $cat->calcCotraitanceFaf($pid, $ym)['total'],
            'penalite'        => $cat->calcPenalite($pid, $ym)['total'],
            'cie'             => $cat->calcCie($pid, $ym)['total'],
            'revision'        => $cat->calcRevision($pid, $ym)['total'],
            'orph_fac'        => $cat->calcOrphFac($pid, $ym)['total'],
            'tab_fac'         => $cat->calcTabFac($pid, $ym)['total'],
            'cpt_fac'         => $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_fac')['total'], 2) : 0.0,
            'wec_fae'         => $cat->calcWecFae($pid, $ym)['total'],
            'rg'              => $cat->calcRg($pid, $ym)['total'],
            'prorata'         => $cat->calcProrata($pid, $ym)['total'],
            'disp_faf'        => $cat->calcDispFaf($pid, $ym)['total'],
            'orph_faf'        => $cat->calcOrphFaf($pid, $ym)['total'],
            'tab_faf'         => $cat->calcTabFaf($pid, $ym)['total'],
            'cpt_faf'         => $has_compta ? round($cat->calcComptaColumn($pid, $ym, 'cpt_faf')['total'], 2) : 0.0,
        );

        $somme_bloc_fac     = $m['disp_fac'] + $m['cotraitance_fac'] + $m['cotraitance'] + $m['penalite'] + $m['cie'] + $m['revision'] + $m['orph_fac'];
        $m['ecart_fac_tab'] = round($somme_bloc_fac - $m['tab_fac'], 2);
        $m['ecart_fac_cpt'] = $has_compta ? round($m['tab_fac'] - $m['cpt_fac'], 2) : 0.0;
        $m['has_alert_fac'] = (abs($m['orph_fac']) >= $seuil || abs($m['ecart_fac_tab']) >= $seuil || abs($m['ecart_fac_cpt']) >= $seuil);

        $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
        $m['ecart_faf_cpt'] = $has_compta ? round($m['tab_faf'] - $m['cpt_faf'], 2) : 0.0;
        $m['has_alert_faf'] = (abs($m['orph_faf']) >= $seuil || abs($m['ecart_faf_tab']) >= $seuil || abs($m['ecart_faf_cpt']) >= $seuil);

        return $m;
    }

}