<?php

class AnalyseChantierRecap
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    /** @return array<string, mixed> */
    private function initRollingBlock(array $months): array
    {
        $zero = array_fill_keys($months, 0.0);
        return array(
            'fac_brute'       => $zero,
            'autre_tiers'     => $zero,
            'cotraitance_fac' => $zero,
            'cotraitance'     => $zero,
            'revision'        => $zero,
            'penalite'        => $zero,
            'cie'             => $zero,
            'fac'             => $zero,
            'wec_fae'         => $zero,
            'heures'          => $zero,
            'cout_mo'         => $zero,
            'heures_interim'  => $zero,
            'faf_products'    => array(),
            'alerts'          => array(),
            'frais_generaux'  => $zero,
        );
    }

    private function loadRollingLaborData(array &$synthese, array &$projets, array $months, int $project_id): void
    {
        $months_set   = array_flip($months);
        $cout_horaire = $this->parent->getCoutHoraireMoyen();

        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            $split = $this->parent->getProjectTasksTimeSpentSplit((int) $pid);

            foreach ($split['internal'] as $times) {
                foreach ($times as $ts) {
                    $ym_t = dol_print_date($ts['date'], '%Y-%m');
                    if (!isset($months_set[$ym_t])) { continue; }
                    $h    = ((float) $ts['duration']) / 3600.0;
                    $cost = $h * $cout_horaire;

                    $this->ensureRollingProject($projets, (int) $pid, $proj->ref, $proj->title, $months);
                    $synthese['heures'][$ym_t]               += $h;
                    $synthese['cout_mo'][$ym_t]              += $cost;
                    $projets[$pid]['data']['heures'][$ym_t]  += $h;
                    $projets[$pid]['data']['cout_mo'][$ym_t] += $cost;
                }
            }

            foreach ($split['interim'] as $times) {
                foreach ($times as $ts) {
                    $ym_t = dol_print_date($ts['date'], '%Y-%m');
                    if (!isset($months_set[$ym_t])) { continue; }
                    $h = ((float) $ts['duration']) / 3600.0;

                    $this->ensureRollingProject($projets, (int) $pid, $proj->ref, $proj->title, $months);
                    $synthese['heures_interim'][$ym_t]               += $h;
                    $projets[$pid]['data']['heures_interim'][$ym_t]  += $h;
                }
            }
        }
    }

    private function ensureRollingProject(array &$projets, int $pid, ?string $ref, ?string $titre, array $months): void
    {
        if (!isset($projets[$pid])) {
            $projets[$pid] = array(
                'id'    => $pid,
                'ref'   => $ref ?: 'SANS-PROJ',
                'titre' => $titre ?: 'Sans projet rattaché',
                'data'  => $this->initRollingBlock($months),
            );
        }
    }

    /** @return array<string, mixed> */
    public function getRollingMonthsReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array
    {
        global $conf, $langs;
        $langs->load('analysechantier@analysechantier');

        $months = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, true);
        if (empty($months)) {
            $months = array(dol_print_date(dol_now(), '%Y-%m'));
        }
        $ent          = (int) $conf->entity;
        $in_months    = "'".implode("','", array_map(fn(string $m): string => $this->db->escape($m), $months))."'";
        $synthese     = $this->initRollingBlock($months);
        $projets      = array();
        $faf_products = array();
        $active_ym    = array();
        // 1. Collecte des couples (projet, mois) actifs et alertes orphelines sur la fenêtre glissante
        $sql_fac  = "SELECT projet, projet_ref, projet_titre, mois, is_same_tier, statut_lien FROM ".MAIN_DB_PREFIX."an_cache_facdet_task ";        $sql_fac .= "WHERE mois IN (".$in_months.") AND entity = ".$ent;
        if ($project_id > 0) { $sql_fac .= " AND projet = ".$project_id; }
        // Étape 1 : retirer "if ($pid > 0 && (int) $obj->is_same_tier !== 1) { continue; }"
        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $pid = (int) $obj->projet;
                $ym  = (string) $obj->mois;
                $this->ensureRollingProject($projets, $pid, $obj->projet_ref, $obj->projet_titre, $months);
                $active_ym[$pid][$ym] = true;
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['data']['alerts'][$ym]['has_alert_fac'] = true;
                }
            }
        }

        // 2. Achats FAF par produit + détection des mois actifs achats
        $sql_faf  = "SELECT projet, projet_ref, projet_titre, mois, prod_id, prod_ref, prod_label, account_number, statut_lien, total_ht ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE mois IN (".$in_months.") AND entity = ".$ent;
        if ($project_id > 0) { $sql_faf .= " AND projet = ".$project_id; }
        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $pid = (int) $obj->projet;
                $ym  = (string) $obj->mois;
                $acc = (string) $obj->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null) { continue; }

                $net = (float) $obj->total_ht;
                $this->ensureRollingProject($projets, $pid, $obj->projet_ref, $obj->projet_titre, $months);
                $active_ym[$pid][$ym] = true;
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['data']['alerts'][$ym]['has_alert_faf'] = true;
                }

                if (!$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
                    if ($this->parent->isInterimAccount($acc)) {
                        $pkey   = 'Z_INTERIM';
                        $plabel = 'Intérimaires';
                    } else {
                        $fk_prod = (int) ($obj->prod_id ?? 0);
                        $pkey    = ($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE';
                        $plabel  = ($fk_prod > 0) ? (trim(($obj->prod_ref ?? '').' - '.($obj->prod_label ?? ''), ' -') ?: 'Produit #'.$fk_prod) : $langs->trans('PurchasesWithoutProduct');
                    }

                    $faf_products[$pkey] = $plabel;
                    if (!isset($synthese['faf_products'][$pkey])) {
                        $synthese['faf_products'][$pkey] = array('label' => $plabel, 'months' => array_fill_keys($months, 0.0));
                    }
                    if (!isset($projets[$pid]['data']['faf_products'][$pkey])) {
                        $projets[$pid]['data']['faf_products'][$pkey] = array('label' => $plabel, 'months' => array_fill_keys($months, 0.0));
                    }
                    $synthese['faf_products'][$pkey]['months'][$ym]              += $net;
                    $projets[$pid]['data']['faf_products'][$pkey]['months'][$ym] += $net;
                }
            }
        }

        // 3. Alimentation unifiée via AnalyseChantierCategorie ($this->parent->categorie)
        $cat = $this->parent->categorie;
        foreach ($active_ym as $pid => $ym_list) {
            $query_pid = ($pid === 0) ? -1 : (int) $pid;
            foreach (array_keys($ym_list) as $ym) {
                $v_ctf       = $cat->calcCotraitanceFac($query_pid, $ym)['total'];
                $v_autre     = $cat->calcAutreTiers($query_pid, $ym)['total'];
                $v_fac_brute = round($cat->calcDispFac($query_pid, $ym)['total'] + $cat->calcOrphFac($query_pid, $ym)['total'] + $v_ctf + $v_autre, 2);
                $v_cot       = $cat->calcCotraitanceFaf($query_pid, $ym)['total'];
                $v_rev       = $cat->calcRevision($query_pid, $ym)['total'];
                $v_pen       = $cat->calcPenalite($query_pid, $ym)['total'];
                $v_cie       = $cat->calcCie($query_pid, $ym)['total'];
                $v_fac_nette = round($v_fac_brute + $v_cot + $v_rev + $v_pen + $v_cie, 2);
                $v_wec       = $cat->calcWecFae($query_pid, $ym)['total'];

                $synthese['fac_brute'][$ym]       += $v_fac_brute;
                $synthese['cotraitance_fac'][$ym] += $v_ctf;
                $synthese['autre_tiers'][$ym]     += $v_autre;
                $synthese['cotraitance'][$ym]     += $v_cot;
                $synthese['revision'][$ym]        += $v_rev;
                $synthese['penalite'][$ym]        += $v_pen;
                $synthese['cie'][$ym]             += $v_cie;
                $synthese['fac'][$ym]             += $v_fac_nette;
                $synthese['wec_fae'][$ym]         += $v_wec;

                $projets[$pid]['data']['fac_brute'][$ym]       += $v_fac_brute;
                $projets[$pid]['data']['cotraitance_fac'][$ym] += $v_ctf;
                $projets[$pid]['data']['autre_tiers'][$ym]     += $v_autre;
                $projets[$pid]['data']['cotraitance'][$ym]     += $v_cot;
                $projets[$pid]['data']['revision'][$ym]        += $v_rev;
                $projets[$pid]['data']['penalite'][$ym]        += $v_pen;
                $projets[$pid]['data']['cie'][$ym]             += $v_cie;
                $projets[$pid]['data']['fac'][$ym]             += $v_fac_nette;
                $projets[$pid]['data']['wec_fae'][$ym]         += $v_wec;
            }
        }

        // 4. Temps / Main-d'œuvre
        $this->loadRollingLaborData($synthese, $projets, $months, $project_id);

        asort($faf_products);
        $this->parent->calcul->attachProjectsStatus($projets, $project_id);
        $this->parent->calcul->attachProjectsMarketValues($projets, $project_id);
        uasort($projets, static fn(array $a, array $b): int => strcmp((string) $a['ref'], (string) $b['ref']));

        return array('months' => $months, 'synthese' => $synthese, 'projets' => $projets, 'faf_products' => $faf_products);
    }
    /** @return array{devis_unassigned: stdClass[], devis_by_task: array<int, stdClass[]>} */
    private function loadProjectQuotesByTask(int $project_id, int $nb_project_tasks = 0, ?int $unique_task_id = null): array
    {
        global $conf;
        $devis_unassigned = array();
        $devis_by_task    = array();
        if (empty($project_id)) {
            return array('devis_unassigned' => $devis_unassigned, 'devis_by_task' => $devis_by_task);
        }

        $ent  = (int) $conf->entity;
        $sql  = "SELECT p.rowid AS propal_id, p.ref AS propal_ref, p.ref_client AS propal_ref_client, ";
        $sql .= "p.fk_statut AS propal_statut, p.fk_soc AS propal_socid, soc.nom AS propal_socname, ";
        $sql .= "pd.rowid AS propaldet_id, pd.rang, pd.product_type, pd.special_code, ";
        $sql .= "pd.description, pd.qty, pd.subprice, pd.total_ht, prod.ref AS prod_ref, prod.label AS prod_label, ";
        $sql .= "COALESCE(pde.linktask, 0) AS raw_linktask ";
        $sql .= "FROM ".MAIN_DB_PREFIX."propal p ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet proj ON proj.rowid = p.fk_projet ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."societe soc ON soc.rowid = p.fk_soc ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
        $sql .= "WHERE p.fk_projet = ".$project_id." AND p.entity = ".$ent." AND pd.product_type IN (0, 1) ";
        $sql .= "ORDER BY (CASE WHEN p.fk_soc = proj.fk_soc THEN 0 ELSE 1 END) ASC, soc.nom ASC, p.ref ASC, pd.rang ASC, pd.rowid ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $raw_tid = (int) $obj->raw_linktask;
                if ($raw_tid === 0 && $nb_project_tasks === 1 && $unique_task_id !== null && $unique_task_id > 0) {
                    $obj->raw_linktask = $unique_task_id;
                    $devis_by_task[$unique_task_id][] = $obj;
                } elseif ($raw_tid > 0 || $raw_tid === -1) {
                    $devis_by_task[$raw_tid][] = $obj;
                } else {
                    $devis_unassigned[] = $obj;
                }
            }
        }
        return array('devis_unassigned' => $devis_unassigned, 'devis_by_task' => $devis_by_task);
    }

    /** @return array<string, mixed> */
    public function getProjectRecapWithToBeDone(int $project_id, string $end_ym, int $nb_prev_months = 6): array
    {
        global $conf, $langs;
        $langs->load('analysechantier@analysechantier');

        $ent        = (int) $conf->entity;
        $months     = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, false);
        $months_set = array_flip($months);
        $first_ym   = end($months) ?: $end_ym;

        $proj = new Project($this->db);
        $proj->fetch($project_id);

        $tasks_list  = array();
        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) { $tasks_list[(int) $t->id] = trim($t->ref.' - '.$t->label); }
        }
        $nb_tasks       = count($tasks_list);
        $unique_task_id = ($nb_tasks === 1) ? (int) array_key_first($tasks_list) : null;
        $tasks_list[-1] = 'Hors tâche (Affecté directement au projet)';

        $initHours  = static fn(): array => array('cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0);
        $initRow    = static fn(): array => array('budget' => 0.0, 'raf' => 0.0, 'acompte' => 0.0, 'brouillon' => 0.0, 'cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0);
        $catalog    = array(0 => array());
        $complet    = array();
        $by_task    = array();
        $heures_all = $initHours();
        $heures_tsk = array();

        foreach (array_keys($tasks_list) as $tid_init) {
            $catalog[$tid_init]    = array();
            $heures_tsk[$tid_init] = $initHours();
        }

        foreach ($this->parent->getProjectTasksTimeSpent($project_id) as $tid => $times) {
            if (!isset($heures_tsk[$tid])) {
                continue;
            }
            foreach ($times as $ts) {
                $h    = $ts['duration'] / 3600.0;
                $ym_t = dol_print_date($ts['date'], '%Y-%m');
                $heures_all['cumul_total']       += $h;
                $heures_tsk[$tid]['cumul_total'] += $h;
                if (isset($months_set[$ym_t])) {
                    $heures_all['months'][$ym_t]       += $h;
                    $heures_tsk[$tid]['months'][$ym_t] += $h;
                } elseif ($ym_t < $first_ym) {
                    $heures_all['avant_debut']       += $h;
                    $heures_tsk[$tid]['avant_debut'] += $h;
                }
            }
        }

        $deb_budget = $this->parent->debours->getProjectBudgetFromPropalDetDet($project_id, $nb_tasks, $unique_task_id);
        foreach ($deb_budget['by_task'] as $tid => $prods) {
            if (!isset($tasks_list[$tid])) { $tid = -1; }
            foreach ($prods as $pkey => $amt) {
                $plabel = $deb_budget['catalog'][$pkey] ?? $pkey;
                $catalog[0][$pkey]    = $plabel;
                $catalog[$tid][$pkey] = $plabel;
                if (!isset($complet[$pkey])) { $complet[$pkey] = $initRow(); }
                if (!isset($by_task[$tid][$pkey])) { $by_task[$tid][$pkey] = $initRow(); }
                $complet[$pkey]['budget']       += $amt;
                $by_task[$tid][$pkey]['budget'] += $amt;
            }
        }

        $sql_faf  = "SELECT DISTINCT f.rowid AS faf_id, f.type AS faf_type, f.fk_statut, f.datef, DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
        $sql_faf .= "fd.rowid AS fafdet_id, fd.fk_product, fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except, ";
        $sql_faf .= "prod.ref AS prod_ref, prod.label AS prod_label, COALESCE(fde.linktask, 0) AS raw_linktask ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql_faf .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."an_cdefaf cf ON cf.faf = f.rowid ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = fd.fk_product ";
        $sql_faf .= "WHERE COALESCE(f.fk_projet, cde.fk_projet, 0) = ".$project_id." AND f.entity = ".$ent;
        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $pid = (int) $obj->projet;
                $ym  = (string) $obj->mois;
                $acc = (string) $obj->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null) { continue; }

                $net = (float) $obj->total_ht;
                $this->ensureRollingProject($projets, $pid, $obj->projet_ref, $obj->projet_titre, $months);
                $active_ym[$pid][$ym] = true;
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['data']['alerts'][$ym]['has_alert_faf'] = true;
                }

                if (!$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
                    if ($this->parent->isInterimAccount($acc)) {
                        $pkey   = 'Z_INTERIM';
                        $plabel = 'Intérimaires';
                    } else {
                        $fk_prod = (int) ($obj->prod_id ?? 0);
                        $pkey    = ($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE';
                        $plabel  = ($fk_prod > 0) ? (trim(($obj->prod_ref ?? '').' - '.($obj->prod_label ?? ''), ' -') ?: 'Produit #'.$fk_prod) : $langs->trans('PurchasesWithoutProduct');
                    }

                    $faf_products[$pkey] = $plabel;
                    if (!isset($synthese['faf_products'][$pkey])) {
                        $synthese['faf_products'][$pkey] = array('label' => $plabel, 'months' => array_fill_keys($months, 0.0));
                    }
                    if (!isset($projets[$pid]['data']['faf_products'][$pkey])) {
                        $projets[$pid]['data']['faf_products'][$pkey] = array('label' => $plabel, 'months' => array_fill_keys($months, 0.0));
                    }
                    $synthese['faf_products'][$pkey]['months'][$ym]              += $net;
                    $projets[$pid]['data']['faf_products'][$pkey]['months'][$ym] += $net;
                }
            }
        }

        // Commandes fournisseurs non encore facturées (llx_commande_fournisseur - factures liées)
        $billed_by_cde_prod = array();
        $sql_billed  = "SELECT cf.cde AS cde_id, fd.fk_product, COALESCE(fde.linktask, 0) AS raw_linktask, ";
        $sql_billed .= "fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except ";
        $sql_billed .= "FROM ".MAIN_DB_PREFIX."an_cdefaf cf ";
        $sql_billed .= "INNER JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
        $sql_billed .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn f ON f.rowid = cf.faf ";
        $sql_billed .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql_billed .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql_billed .= "WHERE cde.fk_projet = ".$project_id." AND cde.entity = ".$ent." AND f.fk_statut > 0 AND f.type != 3";
        $res_b = $this->db->query($sql_billed);
        if ($res_b) {
            while ($obj = $this->db->fetch_object($res_b)) {
                if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
                if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
                if ($this->parent->isCotraitanceAccount($acc)) { continue; }
                $is_cie = ($this->parent->getFacSpecialType($acc) === 'cie');
                if (!$is_cie && !str_starts_with($acc, '6')) { continue; }

                $fk_prod = (int) ($obj->fk_product ?? 0);
                $pkey    = $is_cie ? 'Z_CIE' : (($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE');
                $bkey    = ((int) $obj->cde_id).'_'.$pkey;
                $billed_by_cde_prod[$bkey] = ($billed_by_cde_prod[$bkey] ?? 0.0) + (float) $obj->total_ht;
            }
        }

        $sql_cde  = "SELECT cf.rowid AS cde_id, cf.fk_statut, cfd.rowid AS cfdet_id, cfd.fk_product, ";
        $sql_cde .= "cfd.fk_code_ventilation, cfd.product_type, cfd.total_ht, cfd.fk_remise_except, ";
        $sql_cde .= "prod.ref AS prod_ref, prod.label AS prod_label, COALESCE(cfde.linktask, 0) AS raw_linktask ";
        $sql_cde .= "FROM ".MAIN_DB_PREFIX."commande_fournisseur cf ";
        $sql_cde .= "INNER JOIN ".MAIN_DB_PREFIX."commande_fournisseurdet cfd ON cfd.fk_commande = cf.rowid ";
        $sql_cde .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseurdet_extrafields cfde ON cfde.fk_object = cfd.rowid ";
        $sql_cde .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = cfd.fk_product ";
        $sql_cde .= "WHERE cf.fk_projet = ".$project_id." AND cf.entity = ".$ent." AND cf.fk_statut IN (1, 2, 3, 4)";
        $res_cde = $this->db->query($sql_cde);
        if ($res_cde) {
            while ($obj = $this->db->fetch_object($res_cde)) {
                if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
                if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
                if ($this->parent->isCotraitanceAccount($acc)) { continue; }
                $is_cie = ($this->parent->getFacSpecialType($acc) === 'cie');
                if (!$is_cie && !str_starts_with($acc, '6')) { continue; }

                $fk_prod = (int) ($obj->fk_product ?? 0);
                $pkey    = $is_cie ? 'Z_CIE' : (($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE');
                $plabel  = $is_cie ? 'CIE' : (($fk_prod > 0) ? trim(($obj->prod_ref ?? '').' - '.($obj->prod_label ?? ''), ' -') : $langs->trans('PurchasesWithoutProduct'));
                $tid     = (int) $obj->raw_linktask;
                if ($tid === 0) { $tid = ($nb_tasks === 1 && $unique_task_id !== null) ? $unique_task_id : -1; }
                if (!isset($tasks_list[$tid])) { $tid = -1; }

                $amt    = (float) $obj->total_ht;
                $bkey   = ((int) $obj->cde_id).'_'.$pkey;
                $billed = $billed_by_cde_prod[$bkey] ?? 0.0;
                if ($billed > 0.0) {
                    $used = min($amt, $billed);
                    $amt -= $used;
                    $billed_by_cde_prod[$bkey] -= $used;
                }
                if (abs($amt) < 0.001) { continue; }

                $catalog[0][$pkey]    = $plabel;
                $catalog[$tid][$pkey] = $plabel;
                if (!isset($complet[$pkey])) { $complet[$pkey] = $initRow(); }
                if (!isset($by_task[$tid][$pkey])) { $by_task[$tid][$pkey] = $initRow(); }

                $complet[$pkey]['cde_fourn']       += $amt;
                $by_task[$tid][$pkey]['cde_fourn'] += $amt;
            }
        }

        $deb_by_task_prod = array();
        foreach ($this->parent->debours->fetchAll('', '', 0, 0, array('fk_projet' => $project_id)) as $deb) {
            $tid  = isset($tasks_list[(int) $deb->fk_task]) ? (int) $deb->fk_task : -1;
            $pkey = (string) $deb->prod_key;
            $amt  = (float) $deb->amount_ht;

            if (!isset($catalog[0][$pkey])) {
                $plabel = ($pkey === 'Z_CIE')
                    ? 'CIE'
                    : (str_starts_with($pkey, 'P_') && is_numeric(substr($pkey, 2))
                        ? $this->parent->debours->resolveProductLabel((int) substr($pkey, 2))
                        : $langs->trans('PurchasesWithoutProduct'));
                $catalog[0][$pkey] = $plabel;
            }
            $catalog[$tid][$pkey] = $catalog[0][$pkey];

            if (!isset($complet[$pkey])) {
                $complet[$pkey] = $initRow();
            }
            if (!isset($by_task[$tid][$pkey])) {
                $by_task[$tid][$pkey] = $initRow();
            }

            $deb_by_task_prod[$tid][$pkey] = ($deb_by_task_prod[$tid][$pkey] ?? 0.0) + $amt;
        }

        foreach ($by_task as $tid => &$prods) {
            foreach ($prods as $pkey => &$row) {
                $faf_val    = (float) $row['cumul_total'];
                $budget_val = (float) $row['budget'];
                $raf_val    = isset($deb_by_task_prod[$tid][$pkey])
                    ? round($deb_by_task_prod[$tid][$pkey] - $faf_val, 2)
                    : (($faf_val < $budget_val) ? round($budget_val - $faf_val, 2) : 0.0);

                $row['raf']             = $raf_val;
                $complet[$pkey]['raf'] += $raf_val;
            }
            unset($row);
        }
        unset($prods);

        asort($catalog[0]);
        foreach ($catalog as $tid_k => &$cat_items) {
            if ($tid_k !== 0) {
                asort($cat_items);
            }
        }
        unset($cat_items);

        $quotes_data   = $this->loadProjectQuotesByTask($project_id, $nb_tasks, $unique_task_id);
        $status_info   = $this->parent->calcul->classifyProjectProgress($proj);
        $market_values = $this->parent->calcul->computeProjectMarketValues($proj);

        return array(
            'months'           => $months,
            'catalog'          => $catalog,
            'complet'          => $complet,
            'heures_complet'   => $heures_all,
            'tasks_list'       => $tasks_list,
            'by_task'          => $by_task,
            'heures_by_task'   => $heures_tsk,
            'devis_unassigned' => $quotes_data['devis_unassigned'],
            'devis_by_task'    => $quotes_data['devis_by_task'],
            'status_info'      => $status_info,
            'market_values'    => $market_values,
        );
    }

    public function saveProjectToBeDone(int $project_id, array $raf_data): int
    {
        global $user, $conf;
        if (empty($project_id)) {
            return 0;
        }
        $ent = (int) $conf->entity;

        $task_static    = new Task($this->db);
        $raw_tasks      = $task_static->getTasksArray(null, null, $project_id);
        $nb_tasks       = is_array($raw_tasks) ? count($raw_tasks) : 0;
        $unique_task_id = ($nb_tasks === 1) ? (int) $raw_tasks[0]->id : null;

        $faf_cumul = array();
        $sql  = "SELECT DISTINCT f.rowid AS faf_id, f.type AS faf_type, fd.rowid AS fafdet_id, fd.fk_product, ";
        $sql .= "fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except, COALESCE(fde.linktask, 0) AS raw_linktask ";
        $sql .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."an_cdefaf cf ON cf.faf = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql .= "WHERE COALESCE(f.fk_projet, cde.fk_projet, 0) = ".$project_id." AND f.entity = ".$ent." AND f.fk_statut > 0 AND f.type != 3";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
                if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
                if ($this->parent->isCotraitanceAccount($acc)) { continue; }
                $is_cie = ($this->parent->getFacSpecialType($acc) === 'cie');
                if (!$is_cie && !str_starts_with($acc, '6')) { continue; }

                $fk_prod = (int) ($obj->fk_product ?? 0);
                $pkey    = $is_cie ? 'Z_CIE' : (($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE');
                $tid     = (int) $obj->raw_linktask;
                if ($tid === 0) {
                    $tid = ($nb_tasks === 1 && $unique_task_id !== null) ? $unique_task_id : -1;
                }
                $faf_cumul[$tid][$pkey] = ($faf_cumul[$tid][$pkey] ?? 0.0) + (float) $obj->total_ht;
            }
        }

        $deb_budget = $this->parent->debours->getProjectBudgetFromPropalDetDet($project_id, $nb_tasks, $unique_task_id);
        $budget_map = $deb_budget['by_task'];
        $existing   = array();
        foreach ($this->parent->debours->fetchAll('', '', 0, 0, array('fk_projet' => $project_id)) as $deb) {
            $existing[((int) $deb->fk_task).'|'.((string) $deb->prod_key)] = $deb;
        }

        $saved = 0;
        foreach ($raf_data as $tid_raw => $prods) {
            $tid = (int) $tid_raw;
            if (!is_array($prods)) { continue; }
            foreach ($prods as $pkey => $raf_val_raw) {
                $pkey        = (string) $pkey;
                $raf_saisi   = ($raf_val_raw === '' || $raf_val_raw === null) ? 0.0 : (float) price2num($raf_val_raw);
                $somme_faf   = (float) ($faf_cumul[$tid][$pkey] ?? 0.0);
                $budget_mini = (float) ($budget_map[$tid][$pkey] ?? 0.0);
                $default_raf = ($somme_faf < $budget_mini) ? round($budget_mini - $somme_faf, 2) : 0.0;
                $total_deb   = round($somme_faf + $raf_saisi, 6);
                $lookup_key  = $tid.'|'.$pkey;

                if (isset($existing[$lookup_key])) {
                    $deb = $existing[$lookup_key];
                    if (abs((float) $deb->amount_ht - $total_deb) >= 0.0001) {
                        $deb->amount_ht = $total_deb;
                        if ($deb->update($user) > 0) { $saved++; }
                    }
                } elseif (abs($raf_saisi - $default_raf) >= 0.005) {
                    $deb            = new AnalyseChantierDebours($this->db);
                    $deb->entity    = $ent;
                    $deb->fk_projet = $project_id;
                    $deb->fk_task   = $tid;
                    $deb->prod_key  = $pkey;
                    $deb->amount_ht = $total_deb;
                    if ($deb->create($user) > 0) { $saved++; }
                }
            }
        }

        return $saved;
    }

    public function saveUsersInterimExtrafield(array $user_flags): int
    {
        $updated = 0;
        $ext_tbl = MAIN_DB_PREFIX.'user_extrafields';
        foreach ($user_flags as $uid_raw => $flag_raw) {
            $uid  = (int) $uid_raw;
            $flag = ((int) $flag_raw === 1) ? 1 : 0;
            if ($uid <= 0) { continue; }
            $res = $this->db->query("SELECT rowid, COALESCE(interimaire, 0) AS cur FROM ".$ext_tbl." WHERE fk_object = ".$uid);
            if ($res && $this->db->num_rows($res) > 0) {
                if ((int) $this->db->fetch_object($res)->cur !== $flag && $this->db->query("UPDATE ".$ext_tbl." SET interimaire = ".$flag." WHERE fk_object = ".$uid)) {
                    $updated++;
                }
            } elseif ($flag === 1 && $this->db->query("INSERT INTO ".$ext_tbl." (fk_object, interimaire) VALUES (".$uid.", 1)")) {
                $updated++;
            }
        }
        return $updated;
    }

    private function detectUserDuplicates(array &$users): void
    {
        $norm = static function (string $fn, string $ln): string {
            $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($fn.' '.$ln)) ?: trim($fn.' '.$ln);
            $parts = array_values(array_filter(explode(' ', trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower($s))))));
            sort($parts);
            return implode(' ', $parts);
        };
        foreach ($users as &$u) { $u['norm'] = $norm($u['firstname'], $u['lastname']); $u['duplicates'] = array(); $u['dup_interim'] = false; }
        unset($u);
        $ids = array_keys($users);
        for ($i = 0, $n = count($ids); $i < $n; $i++) {
            $u1 = &$users[$ids[$i]];
            if (strlen($u1['norm']) < 4) { continue; }
            for ($j = $i + 1; $j < $n; $j++) {
                $u2 = &$users[$ids[$j]];
                if (strlen($u2['norm']) >= 4 && ($u1['norm'] === $u2['norm'] || (abs(strlen($u1['norm']) - strlen($u2['norm'])) <= 2 && levenshtein($u1['norm'], $u2['norm']) <= 2))) {
                    $u1['duplicates'][] = $u2['fullname'].' (#'.$u2['id'].')';
                    $u2['duplicates'][] = $u1['fullname'].' (#'.$u1['id'].')';
                    if ($u2['is_interim']) { $u1['dup_interim'] = true; }
                    if ($u1['is_interim']) { $u2['dup_interim'] = true; }
                }
            }
        }
    }

    /**
     * Rapport de contrôle des intérimaires :
     * 1. Liste des utilisateurs reconnus intérimaires (job = 'INTERIMAIRE' ou extrafield interimaire = 1) et leurs heures exclues
     * 2. Comparatif par projet et mois entre les heures intérimaires exclues et les factures d'intérim (compte 621%)
     * @return array<string, mixed>
     */
    public function getInterimVerificationReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array
    {
        global $conf;
        $months     = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, true);
        $months_set = array_flip($months);
        $in_months  = "'".implode("','", array_map(fn(string $m): string => $this->db->escape($m), $months))."'";
        $ent        = (int) $conf->entity;
        $cout_h     = $this->parent->getCoutHoraireMoyen();

        // Remplacer la section 1 de getInterimVerificationReport() par :
        $audit_users = array();
        $sql_u  = "SELECT u.rowid, u.login, u.lastname, u.firstname, u.job, u.statut, COALESCE(ue.interimaire, 0) AS ef_interim, ";
        $sql_u .= "COALESCE((SELECT SUM(element_duration)/3600 FROM ".MAIN_DB_PREFIX."element_time WHERE elementtype='task' AND fk_user=u.rowid), 0) AS h_tot ";
        $sql_u .= "FROM ".MAIN_DB_PREFIX."user u LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid ";
        $sql_u .= "WHERE u.entity IN (0, ".$ent.") ORDER BY u.lastname ASC, u.firstname ASC";
        if (($res_u = $this->db->query($sql_u))) {
            while ($ou = $this->db->fetch_object($res_u)) {
                $is_job = (strtoupper(trim((string) $ou->job)) === 'INTERIMAIRE');
                $is_ef  = ((int) $ou->ef_interim === 1);
                if (!$is_job && !$is_ef && (float) $ou->h_tot <= 0.0) { continue; }
                $audit_users[(int) $ou->rowid] = array(
                    'id' => (int) $ou->rowid, 'login' => (string) $ou->login, 'firstname' => (string) $ou->firstname, 'lastname' => (string) $ou->lastname,
                    'fullname' => dolGetFirstLastname($ou->firstname, $ou->lastname), 'job' => (string) $ou->job, 'ef_interim' => (int) $ou->ef_interim,
                    'is_interim' => ($is_job || $is_ef), 'statut' => (int) $ou->statut, 'hours' => 0.0, 'hours_total' => (float) $ou->h_tot,
                );
            }
        }
        $this->detectUserDuplicates($audit_users);
        uasort($audit_users, static fn($a, $b) => (($b['is_interim'] || $b['dup_interim']) <=> ($a['is_interim'] || $a['dup_interim'])) ?: strcmp($a['fullname'], $b['fullname']));


        $by_project = array();
        $ensureProj = static function (int $pid, string $ref, string $title) use (&$by_project, $months): void {
            if (!isset($by_project[$pid])) {
                $by_project[$pid] = array(
                    'id'          => $pid,
                    'ref'         => $ref ?: 'SANS-PROJ',
                    'titre'       => $title ?: 'Sans projet rattaché',
                    'hours'       => array_fill_keys($months, 0.0),
                    'hours_valor' => array_fill_keys($months, 0.0),
                    'faf_ht'      => array_fill_keys($months, 0.0),
                    'faf_items'   => array(),
                );
            }
        };

        // 2. Heures pointées par ces intérimaires sur les tâches des projets
        $sql_t  = "SELECT et.fk_user, et.element_date, et.element_duration, p.rowid AS pid, p.ref AS pref, p.title AS ptitle ";
        $sql_t .= "FROM ".MAIN_DB_PREFIX."element_time et ";
        $sql_t .= "INNER JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = et.fk_element ";
        $sql_t .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
        $sql_t .= "INNER JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = et.fk_user ";
        $sql_t .= "LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid ";
        $sql_t .= "WHERE et.elementtype = 'task' AND p.entity = ".$ent." ";
        $sql_t .= "AND (UPPER(TRIM(COALESCE(u.job, ''))) = 'INTERIMAIRE' OR COALESCE(ue.interimaire, 0) = 1) ";
        if ($project_id > 0) {
            $sql_t .= "AND p.rowid = ".$project_id." ";
        }
        $res_t = $this->db->query($sql_t);
        if ($res_t) {
            while ($ot = $this->db->fetch_object($res_t)) {
                $ym = dol_print_date($this->db->jdate($ot->element_date), '%Y-%m');
                if (!isset($months_set[$ym])) { continue; }
                $uid = (int) $ot->fk_user;
                $pid = (int) $ot->pid;
                $h   = ((float) $ot->element_duration) / 3600.0;

                if (isset($interim_users[$uid])) {
                    $interim_users[$uid]['hours'] += $h;
                }
                $ensureProj($pid, (string) $ot->pref, (string) $ot->ptitle);
                $by_project[$pid]['hours'][$ym]       += $h;
                $by_project[$pid]['hours_valor'][$ym] += $h * $cout_h;
            }
        }

        // 3. Factures fournisseurs en compte intérimaire (621%)
        $sql_f  = "SELECT projet, projet_ref, projet_titre, faf, faf_ref, mois, account_number, total_ht ";
        $sql_f .= "FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task ";
        $sql_f .= "WHERE mois IN (".$in_months.") AND entity = ".$ent;
        if ($project_id > 0) {
            $sql_f .= " AND projet = ".$project_id;
        }
        $res_f = $this->db->query($sql_f);
        if ($res_f) {
            while ($of = $this->db->fetch_object($res_f)) {
                $acc = (string) $of->account_number;
                if (!$this->parent->isInterimAccount($acc)) { continue; }
                $pid = (int) $of->projet;
                $ym  = (string) $of->mois;
                $amt = (float) $of->total_ht;

                $ensureProj($pid, (string) $of->projet_ref, (string) $of->projet_titre);
                $by_project[$pid]['faf_ht'][$ym] += $amt;
                $fid = (int) $of->faf;
                if (!isset($by_project[$pid]['faf_items'][$ym][$fid])) {
                    $by_project[$pid]['faf_items'][$ym][$fid] = array('id' => $fid, 'ref' => (string) $of->faf_ref, 'ht' => 0.0);
                }
                $by_project[$pid]['faf_items'][$ym][$fid]['ht'] += $amt;
            }
        }

        uasort($by_project, static fn(array $a, array $b): int => strcmp($a['ref'], $b['ref']));

        return array(
            'months'        => $months,
            'audit_users'   => $audit_users,
            'by_project'    => $by_project,
            'cout_horaire'  => $cout_h,
            'heures_jour'   => $this->parent->getHeuresParJour(),
            'account_pat'   => getDolGlobalString('ANALYSECHANTIER_COMPTES_INTERIM', '621%'),
        );
    }

}
