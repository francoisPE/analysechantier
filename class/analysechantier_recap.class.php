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
            'fac'          => $zero,
            'penalite'     => $zero,
            'revision'     => $zero,
            'rg'           => $zero,
            'cie'          => $zero,
            'wec_fae'      => $zero,
            'heures'       => $zero,
            'cout_mo'      => $zero,
            'faf_products' => array(),
            'alerts'       => array(),
        );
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

    private function loadRollingLaborData(array &$synthese, array &$projets, array $months, int $project_id): void
    {
        $months_set   = array_flip($months);
        $cout_horaire = $this->parent->getCoutHoraireMoyen();
        $task_static  = new Task($this->db);

        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            $raw_tasks = $task_static->getTasksArray(null, null, $pid);
            if (!is_array($raw_tasks)) {
                continue;
            }

            foreach ($raw_tasks as $t) {
                $tObj = new Task($this->db);
                if ($tObj->fetch((int) $t->id) <= 0) {
                    continue;
                }
                $times = $tObj->fetchTimeSpent();
                if (!is_array($times)) {
                    continue;
                }

                foreach ($times as $ts) {
                    $t_date = is_object($ts) ? $ts->task_date : $ts['task_date'];
                    $t_dur  = is_object($ts) ? $ts->task_duration : $ts['task_duration'];
                    $ym_t   = dol_print_date($t_date, '%Y-%m');
                    if (!isset($months_set[$ym_t])) {
                        continue;
                    }

                    $this->ensureRollingProject($projets, $pid, $proj->ref, $proj->title, $months);
                    $h    = ((float) $t_dur) / 3600.0;
                    $cost = $h * $cout_horaire;

                    $synthese['heures'][$ym_t]               += $h;
                    $synthese['cout_mo'][$ym_t]              += $cost;
                    $projets[$pid]['data']['heures'][$ym_t]  += $h;
                    $projets[$pid]['data']['cout_mo'][$ym_t] += $cost;
                }
            }
        }
    }

    /** @return array<string, mixed> */
    public function getRollingMonthsReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array
    {
        global $conf;

        $months = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, true);
        if (empty($months)) {
            $months = array(dol_print_date(dol_now(), '%Y-%m'));
        }
        $in_months    = "'".implode("','", array_map(fn(string $m): string => $this->db->escape($m), $months))."'";
        $synthese     = $this->initRollingBlock($months);
        $projets      = array();
        $faf_products = array();
        // 1. FAC & Spéciaux
        $sql_fac = "SELECT projet, projet_ref, projet_titre, mois, facdet, fac_type, account_number, statut_lien, total_ht FROM ".MAIN_DB_PREFIX."an_facdet_task ";
        $sql_fac .= "WHERE mois IN (".$in_months.") AND entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql_fac .= " AND projet = ".$project_id;
        }
        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $pid  = (int) $obj->projet;
                $ym   = (string) $obj->mois;
                $acc  = (string) $obj->account_number;
                $net  = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
                $spec = $this->parent->getFacSpecialType($acc);

                $this->ensureRollingProject($projets, $pid, $obj->projet_ref, $obj->projet_titre, $months);
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['data']['alerts'][$ym]['has_alert_fac'] = true;
                }

                if ($spec !== null) {
                    $synthese[$spec][$ym]               += $net;
                    $projets[$pid]['data'][$spec][$ym]  += $net;
                } elseif (str_starts_with($acc, '7')) {
                    $synthese['fac'][$ym]               += $net;
                    $projets[$pid]['data']['fac'][$ym]  += $net;
                }
            }
        }

        // 2. FAF, Cotraitance & CIE achats
        global $langs;
        $langs->load('analysechantier@analysechantier');

        $sql_faf = "SELECT projet, projet_ref, projet_titre, mois, prod_id, prod_ref, prod_label, account_number, statut_lien, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task ";
        $sql_faf .= "WHERE mois IN (".$in_months.") AND entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql_faf .= " AND projet = ".$project_id;
        }
        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $pid = (int) $obj->projet;
                $ym  = (string) $obj->mois;
                $acc = (string) $obj->account_number;
                $net = (float) $obj->total_ht;

                $this->ensureRollingProject($projets, $pid, $obj->projet_ref, $obj->projet_titre, $months);
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['data']['alerts'][$ym]['has_alert_faf'] = true;
                }

                if ($this->parent->isCotraitanceAccount($acc)) {
                    $synthese['fac'][$ym]              -= $net;
                    $projets[$pid]['data']['fac'][$ym] -= $net;
                } elseif ($this->parent->getFacSpecialType($acc) === 'cie') {
                    $synthese['cie'][$ym]              += $net;
                    $projets[$pid]['data']['cie'][$ym] += $net;
                } elseif (str_starts_with($acc, '6')) {
                    $fk_prod = (int) ($obj->prod_id ?? 0);
                    if ($fk_prod > 0) {
                        $pkey   = 'P_'.$fk_prod;
                        $plabel = trim(($obj->prod_ref ?? '').' - '.($obj->prod_label ?? ''), ' -');
                        if ($plabel === '') {
                            $plabel = 'Produit #'.$fk_prod;
                        }
                    } else {
                        $pkey   = 'P_LIBRE';
                        $plabel = $langs->trans('PurchasesWithoutProduct');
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

        // 3. Wec / FAE & Temps / Main-d'œuvre
        $this->parent->calcul->loadRollingWecFaeData($synthese, $projets, $months, $project_id);
        $this->loadRollingLaborData($synthese, $projets, $months, $project_id);

        asort($faf_products);
        $this->parent->calcul->attachProjectsStatus($projets, $project_id);
        $this->parent->calcul->attachProjectsMarketValues($projets, $project_id);
        uasort($projets, static fn(array $a, array $b): int => strcmp((string) $a['ref'], (string) $b['ref']));

        return array('months' => $months, 'synthese' => $synthese, 'projets' => $projets, 'faf_products' => $faf_products);
    }
    /**
     * Charge les lignes de devis d'un projet (hors titres/sous-totaux) avec le tiers associé,
     * séparées entre devis non affectés et devis affectés par tâche.
     *
     * @return array{devis_unassigned: stdClass[], devis_by_task: array<int, stdClass[]>}
     */
    private function loadProjectQuotesByTask(int $project_id, int $nb_project_tasks = 0, ?int $unique_task_id = null): array
    {
        global $conf;

        $devis_unassigned = array();
        $devis_by_task    = array();

        if ($project_id <= 0) {
            return array('devis_unassigned' => $devis_unassigned, 'devis_by_task' => $devis_by_task);
        }

        $sql = "SELECT p.rowid AS propal_id, p.ref AS propal_ref, p.ref_client AS propal_ref_client, ";
        $sql .= "p.fk_statut AS propal_statut, p.fk_soc AS propal_socid, soc.nom AS propal_socname, ";
        $sql .= "pd.rowid AS propaldet_id, pd.rang, pd.product_type, pd.special_code, ";
        $sql .= "pd.description, pd.qty, pd.subprice, pd.total_ht, ";
        $sql .= "prod.ref AS prod_ref, prod.label AS prod_label, ";
        $sql .= "COALESCE(pde.linktask, 0) AS raw_linktask ";
        $sql .= "FROM ".MAIN_DB_PREFIX."propal p ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet proj ON proj.rowid = p.fk_projet ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."societe soc ON soc.rowid = p.fk_soc ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
        $sql .= "WHERE p.fk_projet = ".$project_id." ";
        $sql .= "AND p.entity = ".((int) $conf->entity)." ";
        $sql .= "AND pd.product_type IN (0, 1) ";
        $sql .= "AND COALESCE(pd.special_code, 0) <> 1790 ";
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

        $months     = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, false);
        $months_set = array_flip($months);
        $first_ym   = end($months) ?: $end_ym;

        $proj = new Project($this->db);
        $proj->fetch($project_id);

        $tasks_list  = array();
        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) {
                $tasks_list[(int) $t->id] = trim($t->ref.' - '.$t->label);
            }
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

        // 1. Heures passées par tâche
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) {
                $tid  = (int) $t->id;
                $tObj = new Task($this->db);
                if ($tObj->fetch($tid) <= 0) { continue; }
                $times = $tObj->fetchTimeSpent();
                if (!is_array($times)) { continue; }
                foreach ($times as $ts) {
                    $t_date = is_object($ts) ? $ts->task_date : $ts['task_date'];
                    $t_dur  = is_object($ts) ? $ts->task_duration : $ts['task_duration'];
                    $h      = ((float) $t_dur) / 3600.0;
                    $ym_t   = dol_print_date($t_date, '%Y-%m');

                    $heures_all['cumul_total']        += $h;
                    $heures_tsk[$tid]['cumul_total']  += $h;
                    if (isset($months_set[$ym_t])) {
                        $heures_all['months'][$ym_t]       += $h;
                        $heures_tsk[$tid]['months'][$ym_t] += $h;
                    } elseif ($ym_t < $first_ym) {
                        $heures_all['avant_debut']         += $h;
                        $heures_tsk[$tid]['avant_debut']   += $h;
                    }
                }
            }
        }

        // 2. Budget débours devis (llx_propaldetdet) -> valeur plancher par défaut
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
        // 3. Achats FAF & CIE (validés, brouillons, acomptes)
        $sql_faf = "SELECT f.rowid AS faf_id, f.type AS faf_type, f.fk_statut, f.datef, DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
        $sql_faf .= "fd.rowid AS fafdet_id, fd.fk_product, fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except, ";
        $sql_faf .= "prod.ref AS prod_ref, prod.label AS prod_label, COALESCE(fde.linktask, 0) AS raw_linktask ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql_faf .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = fd.fk_product ";
        $sql_faf .= "WHERE f.fk_projet = ".$project_id." AND f.entity = ".((int) $conf->entity);
        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
                if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
                if ($this->parent->isCotraitanceAccount($acc)) { continue; }

                $is_cie = ($this->parent->getFacSpecialType($acc) === 'cie');
                if (!$is_cie && !str_starts_with($acc, '6')) { continue; }

                $fk_prod = (int) ($obj->fk_product ?? 0);
                $pkey    = $is_cie ? 'Z_CIE' : (($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE');
                $plabel  = $is_cie ? 'CIE' : (($fk_prod > 0) ? trim(($obj->prod_ref ?? '').' - '.($obj->prod_label ?? ''), ' -') : $langs->trans('PurchasesWithoutProduct'));

                $tid = (int) $obj->raw_linktask;
                if ($tid === 0) { $tid = ($nb_tasks === 1 && $unique_task_id !== null) ? $unique_task_id : -1; }
                if (!isset($tasks_list[$tid])) { $tid = -1; }

                $catalog[0][$pkey]    = $plabel;
                $catalog[$tid][$pkey] = $plabel;
                if (!isset($complet[$pkey])) { $complet[$pkey] = $initRow(); }
                if (!isset($by_task[$tid][$pkey])) { $by_task[$tid][$pkey] = $initRow(); }

                $amt = (float) $obj->total_ht;
                if ((int) $obj->fk_statut === 0) {
                    $complet[$pkey]['brouillon']       += $amt;
                    $by_task[$tid][$pkey]['brouillon'] += $amt;
                } elseif ((int) $obj->faf_type === 3) {
                    $complet[$pkey]['acompte']       += $amt;
                    $by_task[$tid][$pkey]['acompte'] += $amt;
                } else {
                    $ym_f = (string) $obj->mois;
                    $complet[$pkey]['cumul_total']       += $amt;
                    $by_task[$tid][$pkey]['cumul_total'] += $amt;
                    if (isset($months_set[$ym_f])) {
                        $complet[$pkey]['months'][$ym_f]       += $amt;
                        $by_task[$tid][$pkey]['months'][$ym_f] += $amt;
                    } elseif ($ym_f < $first_ym) {
                        $complet[$pkey]['avant_debut']       += $amt;
                        $by_task[$tid][$pkey]['avant_debut'] += $amt;
                    }
                }
            }
        }

        // 4. Plafonds surchargés (llx_an_debours) et calcul du Reste à faire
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

            if (!isset($complet[$pkey])) { $complet[$pkey] = $initRow(); }
            if (!isset($by_task[$tid][$pkey])) { $by_task[$tid][$pkey] = $initRow(); }

            if (!isset($deb_by_task_prod[$tid][$pkey])) {
                $deb_by_task_prod[$tid][$pkey] = 0.0;
            }
            $deb_by_task_prod[$tid][$pkey] += $amt;
        }

        foreach ($by_task as $tid => &$prods) {
            foreach ($prods as $pkey => &$row) {
                $faf_val    = (float) $row['cumul_total'];
                $budget_val = (float) $row['budget'];

                if (isset($deb_by_task_prod[$tid][$pkey])) {
                    $raf_val = round($deb_by_task_prod[$tid][$pkey] - $faf_val, 2);
                } else {
                    $raf_val = ($faf_val < $budget_val) ? round($budget_val - $faf_val, 2) : 0.0;
                }

                $row['raf'] = $raf_val;
                $complet[$pkey]['raf'] += $raf_val;
            }
            unset($row);
        }
        unset($prods);

        asort($catalog[0]);
        foreach ($catalog as $tid_k => &$cat_items) {
            if ($tid_k !== 0) { asort($cat_items); }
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
    /**
     * Enregistre en base (llx_an_debours) le plafond cible (Somme FAF + Reste à faire saisi)
     * lorsque celui-ci diffère du débours devis par défaut (y compris si FAF + RAF < Débours).
     */
    public function saveProjectToBeDone(int $project_id, array $raf_data): int
    {
        global $user, $conf;
        if ($project_id <= 0) { return 0; }

        $task_static    = new Task($this->db);
        $raw_tasks      = $task_static->getTasksArray(null, null, $project_id);
        $nb_tasks       = is_array($raw_tasks) ? count($raw_tasks) : 0;
        $unique_task_id = ($nb_tasks === 1) ? (int) $raw_tasks[0]->id : null;

        // 1. Cumul des FAF validés par tâche et produit
        $faf_cumul = array();
        $sql  = "SELECT f.rowid AS faf_id, f.type AS faf_type, fd.rowid AS fafdet_id, fd.fk_product, ";
        $sql .= "fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except, COALESCE(fde.linktask, 0) AS raw_linktask ";
        $sql .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql .= "WHERE f.fk_projet = ".$project_id." AND f.entity = ".((int) $conf->entity)." AND f.fk_statut > 0 AND f.type != 3";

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
                if (!isset($faf_cumul[$tid][$pkey])) { $faf_cumul[$tid][$pkey] = 0.0; }
                $faf_cumul[$tid][$pkey] += (float) $obj->total_ht;
            }
        }

        // 2. Budget débours devis par tâche et produit (valeur mini par défaut)
        $deb_budget = $this->parent->debours->getProjectBudgetFromPropalDetDet($project_id, $nb_tasks, $unique_task_id);
        $budget_map = $deb_budget['by_task'];

        // 3. Lignes existantes dans llx_an_debours
        $existing = array();
        foreach ($this->parent->debours->fetchAll('', '', 0, 0, array('fk_projet' => $project_id)) as $deb) {
            $existing[((int) $deb->fk_task).'|'.((string) $deb->prod_key)] = $deb;
        }

        // 4. Sauvegarde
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
                    $deb->entity    = (int) $conf->entity;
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

}
