<?php

class AnalyseChantierRecap
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent) { $this->db = $parent->db; }

    public function saveProjectToBeDone(int $project_id, array $raf_data): int
    {
        global $user;
        $saved = 0;

        $debStatic = new AnalyseChantierDebours($this->db);
        $existingRecords = $debStatic->fetchAll('', '', 0, 0, array('fk_projet' => $project_id));
        $existingMap = array();
        foreach ($existingRecords as $rec) {
            $existingMap[(int) $rec->fk_task][(string) $rec->prod_key] = $rec;
        }

        $this->db->begin();
        foreach ($raf_data as $task_id => $products) {
            $task_id = (int) $task_id;
            if (!is_array($products)) { continue; }

            foreach ($products as $prod_key => $raw_val) {
                $pkey   = trim((string) $prod_key);
                $amount = (float) price2num($raw_val);

                if (isset($existingMap[$task_id][$pkey])) {
                    $obj = $existingMap[$task_id][$pkey];
                    if (abs((float) $obj->amount_ht - $amount) > 0.0001) {
                        $obj->amount_ht = $amount;
                        if ($obj->update($user) > 0) { $saved++; }
                    }
                } elseif (abs($amount) > 0.0001) {
                    $obj            = new AnalyseChantierDebours($this->db);
                    $obj->fk_projet = $project_id;
                    $obj->fk_task   = $task_id;
                    $obj->prod_key  = $pkey;
                    $obj->amount_ht = $amount;
                    if ($obj->create($user) > 0) { $saved++; }
                }
            }
        }
        $this->db->commit();
        return $saved;
    }

    /** @return array<string, mixed> */
    private function initRollingBlock(array $months): array
    {
        $zero = array_fill_keys($months, 0.0);
        return array(
            'fac' => $zero, 'penalite' => $zero, 'revision' => $zero, 'rg' => $zero, 'cie' => $zero,
            'wec_fae' => $zero, 'faf_products' => array(), 'alerts' => array()
        );
    }

    private function addRollingFafProduct(array &$block, array &$all_faf_products, array $months, string $prod_key, string $prod_label, string $ym, float $amount): void
    {
        if (!isset($all_faf_products[$prod_key])) { $all_faf_products[$prod_key] = $prod_label; }
        if (!isset($block['faf_products'][$prod_key])) {
            $block['faf_products'][$prod_key] = array('label' => $prod_label, 'months' => array_fill_keys($months, 0.0));
        }
        $block['faf_products'][$prod_key]['months'][$ym] += $amount;
    }

    private function loadRollingFacData(array &$synthese, array &$projets, array $months, string $start_ym, string $end_ym, int $project_id): void
    {
        global $conf;
        $months_set = array_flip($months);
        $sql = "SELECT * FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE mois >= '".$this->db->escape($start_ym)."' AND mois <= '".$this->db->escape($end_ym)."' AND entity = ".((int) $conf->entity);
        if ($project_id > 0) { $sql .= " AND projet = ".$project_id; }

        $res = $this->db->query($sql);
        if (!$res) { return; }

        while ($obj = $this->db->fetch_object($res)) {
            $ym = (string) $obj->mois;
            if (!isset($months_set[$ym])) { continue; }
            $pid = (int) $obj->projet;
            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $acc = (string) $obj->account_number;

            if (!isset($projets[$pid])) {
                $projets[$pid] = array('id' => $pid, 'ref' => $obj->projet_ref ?: 'SANS-PROJ', 'titre' => $obj->projet_titre ?: 'Sans projet rattaché', 'data' => $this->initRollingBlock($months));
            }
            $special = $this->parent->getFacSpecialType($acc);
            if ($special !== null) {
                $synthese[$special][$ym] += $net;
                $projets[$pid]['data'][$special][$ym] += $net;
                continue;
            }
            if (str_starts_with($acc, '7') && $obj->statut_lien !== 'ORPHELIN') {
                $synthese['fac'][$ym] += $net;
                $projets[$pid]['data']['fac'][$ym] += $net;
            }
        }
    }

    private function loadRollingFafData(array &$synthese, array &$projets, array &$all_faf_products, array $months, string $start_ym, string $end_ym, int $project_id): void
    {
        global $conf;
        $months_set = array_flip($months);
        $sql = "SELECT * FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE mois >= '".$this->db->escape($start_ym)."' AND mois <= '".$this->db->escape($end_ym)."' AND entity = ".((int) $conf->entity);
        if ($project_id > 0) { $sql .= " AND projet = ".$project_id; }

        $res = $this->db->query($sql);
        if (!$res) { return; }

        while ($obj = $this->db->fetch_object($res)) {
            $ym = (string) $obj->mois;
            if (!isset($months_set[$ym])) { continue; }
            $pid = (int) $obj->projet;
            $net = (float) $obj->total_ht;
            $acc = (string) $obj->account_number;

            if (!isset($projets[$pid])) {
                $projets[$pid] = array('id' => $pid, 'ref' => $obj->projet_ref ?: 'SANS-PROJ', 'titre' => $obj->projet_titre ?: 'Sans projet rattaché', 'data' => $this->initRollingBlock($months));
            }
            if ($this->parent->isCotraitanceAccount($acc)) {
                if ($obj->statut_lien !== 'ORPHELIN') {
                    $synthese['fac'][$ym] -= $net;
                    $projets[$pid]['data']['fac'][$ym] -= $net;
                }
                continue;
            }
            if ($this->parent->getFacSpecialType($acc) === 'cie') {
                $synthese['cie'][$ym] += $net;
                $projets[$pid]['data']['cie'][$ym] += $net;
                continue;
            }
            if (!str_starts_with($acc, '6') || $obj->statut_lien === 'ORPHELIN') { continue; }

            $prod_key   = ((int) $obj->prod_id > 0) ? 'P_'.$obj->prod_id : 'Z_LIBRE';
            $prod_label = ((int) $obj->prod_id > 0) ? trim($obj->prod_ref.' - '.$obj->prod_label) : 'Achats sans produit associé';
            $this->addRollingFafProduct($synthese, $all_faf_products, $months, $prod_key, $prod_label, $ym, $net);
            $this->addRollingFafProduct($projets[$pid]['data'], $all_faf_products, $months, $prod_key, $prod_label, $ym, $net);
        }
    }
    private function loadRollingWecFaeData(array &$synthese, array &$projets, array $months, int $project_id): void
    {
        $months_set = array_flip($months);
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            foreach ($this->parent->calcul->computeProjectSituationDeltas($proj) as $row) {
                $ym = $row['ym'];
                if (!isset($months_set[$ym])) { continue; }
                if (!isset($projets[$pid])) {
                    $projets[$pid] = array('id' => $pid, 'ref' => $proj->ref ?: 'SANS-PROJ', 'titre' => $proj->title ?: 'Sans projet rattaché', 'data' => $this->initRollingBlock($months));
                }
                $synthese['wec_fae'][$ym] += $row['wec_fae'];
                $projets[$pid]['data']['wec_fae'][$ym] += $row['wec_fae'];
            }
        }
    }

    private function attachRollingAlerts(array &$synthese, array &$projets, array $months, int $project_id): bool
    {
        $months_set   = array_flip($months);
        $years_needed = array_unique(array_map(static fn(string $ym): int => (int) substr($ym, 0, 4), $months));
        $alerts_map   = array();
        $has_compta   = false;

        foreach ($years_needed as $yr) {
            $cons = $this->parent->getConsolidatedData($yr, $project_id);
            if ($cons['has_compta']) { $has_compta = true; }
            foreach ($cons['projets'] as $pid_c => $p_c) {
                foreach ($p_c['months'] as $ym_c => $m_c) {
                    if (isset($months_set[$ym_c])) { $alerts_map[$pid_c][$ym_c] = $m_c; }
                }
            }
        }

        foreach ($projets as $pid => &$p) {
            if (isset($alerts_map[$pid])) {
                $p['data']['alerts'] = $alerts_map[$pid];
                foreach ($alerts_map[$pid] as $ym_a => $m_a) {
                    if (!isset($synthese['alerts'][$ym_a])) { $synthese['alerts'][$ym_a] = array('has_alert_fac' => false, 'has_alert_faf' => false); }
                    if (!empty($m_a['has_alert_fac'])) { $synthese['alerts'][$ym_a]['has_alert_fac'] = true; }
                    if (!empty($m_a['has_alert_faf'])) { $synthese['alerts'][$ym_a]['has_alert_faf'] = true; }
                }
            }
        }
        unset($p);
        return $has_compta;
    }

    /** @return array<string, mixed> */
    public function getRollingMonthsReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array
    {
        $months   = $this->parent->buildMonthsRange($end_ym, $nb_prev_months, 'asc');
        $start_ym = $months[0];
        $end_ym   = end($months);

        $synthese         = $this->initRollingBlock($months);
        $projets          = array();
        $all_faf_products = array();

        $this->loadRollingFacData($synthese, $projets, $months, $start_ym, $end_ym, $project_id);
        $this->loadRollingFafData($synthese, $projets, $all_faf_products, $months, $start_ym, $end_ym, $project_id);
        $this->loadRollingWecFaeData($synthese, $projets, $months, $project_id);
        $has_compta = $this->attachRollingAlerts($synthese, $projets, $months, $project_id);

        $this->parent->calcul->attachProjectsStatus($projets, $project_id);
        $this->parent->calcul->attachProjectsMarketValues($projets, $project_id);

        asort($all_faf_products);
        uasort($projets, static function (array $a, array $b) use ($end_ym): int {
            $ca_a = $a['data']['fac'][$end_ym] ?? 0.0;
            $ca_b = $b['data']['fac'][$end_ym] ?? 0.0;
            if (abs($ca_b - $ca_a) > 0.001) { return ($ca_b <=> $ca_a); }
            return strcmp((string) $a['ref'], (string) $b['ref']);
        });

        return array(
            'months'       => $months,
            'synthese'     => $synthese,
            'projets'      => $projets,
            'faf_products' => $all_faf_products,
            'has_compta'   => $has_compta
        );
    }

    /** @return array<int, array<string, float>> */
    private function loadSavedToBeDone(int $project_id): array
    {
        $raf_saved = array();
        $debStatic = new AnalyseChantierDebours($this->db);
        foreach ($debStatic->fetchAll('', '', 0, 0, array('fk_projet' => $project_id)) as $rec) {
            $raf_saved[(int) $rec->fk_task][(string) $rec->prod_key] = (float) $rec->amount_ht;
        }
        return $raf_saved;
    }

    /** @return array{complet: array<string, mixed>, by_task: array<int, mixed>} */
    private function loadTasksTimeSpent(array $tasks_list, array $months, string $oldest_displayed_ym): array
    {
        $months_set = array_flip($months);
        $initBucket = static fn(): array => array('cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0);

        $heures_complet = $initBucket();
        $heures_by_task = array();
        foreach ($tasks_list as $tid => $tlabel) { $heures_by_task[$tid] = $initBucket(); }

        foreach ($tasks_list as $tid => $tlabel) {
            if ($tid <= 0) { continue; }
            $tObj = new Task($this->db);
            if ($tObj->fetch($tid) > 0) {
                $times = $tObj->fetchTimeSpent();
                if (!is_array($times)) { continue; }
                foreach ($times as $ts) {
                    $t_date = is_object($ts) ? $ts->task_date : $ts['task_date'];
                    $t_dur  = is_object($ts) ? $ts->task_duration : $ts['task_duration'];
                    $h      = ((float) $t_dur) / 3600.0;
                    $ym_t   = dol_print_date($t_date, '%Y-%m');

                    $heures_complet['cumul_total'] += $h;
                    $heures_by_task[$tid]['cumul_total'] += $h;

                    if (isset($months_set[$ym_t])) {
                        $heures_complet['months'][$ym_t] += $h;
                        $heures_by_task[$tid]['months'][$ym_t] += $h;
                    } elseif ($ym_t < $oldest_displayed_ym) {
                        $heures_complet['avant_debut'] += $h;
                        $heures_by_task[$tid]['avant_debut'] += $h;
                    }
                }
            }
        }
        return array('complet' => $heures_complet, 'by_task' => $heures_by_task);
    }
    private function getUnusedSupplierDepositRatio(FactureFournisseur $faf): float
    {
        if ((float) $faf->total_ttc <= 0.0) { return 1.0; }
        require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
        $disc = new DiscountAbsolute($this->db);
        if ($disc->fetch(0, 0, (int) $faf->id) > 0) {
            return empty($disc->fk_invoice_supplier) ? max(0.0, min(1.0, ((float) $disc->amount_ttc) / ((float) $faf->total_ttc))) : 0.0;
        }
        return 1.0;
    }

    private function loadProjectRecapInvoices(Project $proj, array $tasks_list, callable $addValCallback): void
    {
        $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
        if (is_array($faf_ids)) {
            $prod_cache = array();
            foreach ($faf_ids as $ffid) {
                $faf = new FactureFournisseur($this->db);
                if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->statut === FactureFournisseur::STATUS_ABANDONED) { continue; }
                $faf->fetch_lines();
                $ym         = dol_print_date($faf->date, '%Y-%m');
                $is_draft   = ((int) $faf->statut === FactureFournisseur::STATUS_DRAFT);
                $is_deposit = ((int) $faf->type === FactureFournisseur::TYPE_DEPOSIT);
                $ratio      = ($is_deposit && !$is_draft) ? $this->getUnusedSupplierDepositRatio($faf) : 1.0;

                foreach ($faf->lines as $l) {
                    if ((int) $l->product_type === 9) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($l, 'buy');
                    if ($this->parent->isCotraitanceAccount($acc)) { continue; }

                    $l->fetch_optionals();
                    $tid = (int) ($l->array_options['options_linktask'] ?? 0);
                    if ($tid === 0) { $tid = (count($tasks_list) === 2) ? (int) array_key_first($tasks_list) : -1; }

                    $bucket = $is_draft ? 'brouillon' : ($is_deposit ? 'acompte' : 'valide');
                    $amount = $is_deposit ? round(((float) $l->total_ht) * $ratio, 2) : (float) $l->total_ht;

                    if ($this->parent->getFacSpecialType($acc) === 'cie') {
                        $addValCallback($tid, 'Z_CIE', 'CIE', $ym, $amount, $bucket);
                    } elseif (str_starts_with($acc, '6')) {
                        if ((int) $l->fk_product > 0) {
                            $pid_p = (int) $l->fk_product;
                            if (!isset($prod_cache[$pid_p])) {
                                $pr = new Product($this->db);
                                $prod_cache[$pid_p] = ($pr->fetch($pid_p) > 0) ? trim($pr->ref.' - '.$pr->label) : 'Produit #'.$pid_p;
                            }
                            $pkey   = 'P_'.$pid_p;
                            $plabel = $prod_cache[$pid_p];
                        } else {
                            $pkey   = 'P_LIBRE';
                            $plabel = 'Achats sans produit associé';
                        }
                        $addValCallback($tid, $pkey, $plabel, $ym, $amount, $bucket);
                    }
                }
            }
        }

        $fac_ids = $proj->getElementList('facture', 'facture');
        if (is_array($fac_ids)) {
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch((int) $fid) <= 0 || (int) $fac->statut <= Facture::STATUS_DRAFT || (int) $fac->type === Facture::TYPE_DEPOSIT) { continue; }
                $fac->fetch_lines();
                $ym = dol_print_date($fac->date, '%Y-%m');

                foreach ($fac->lines as $l) {
                    if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                    if ($this->parent->getFacSpecialType($acc) === 'cie') {
                        $l->fetch_optionals();
                        $tid = (int) ($l->array_options['options_linktask'] ?? 0);
                        if ($tid === 0) { $tid = (count($tasks_list) === 2) ? (int) array_key_first($tasks_list) : -1; }
                        $net = $this->parent->getNetLineTotalHT((int) $l->id, (int) $fac->type, (float) $l->total_ht);
                        $addValCallback($tid, 'Z_CIE', 'CIE', $ym, $net, 'valide');
                    }
                }
            }
        }
    }

    /** @return array<string, mixed> */
    public function getProjectRecapWithToBeDone(int $project_id, string $end_ym, int $nb_prev_months = 6): array
    {
        $months              = $this->parent->buildMonthsRange($end_ym, $nb_prev_months, 'desc');
        $oldest_displayed_ym = end($months);
        $months_set          = array_flip($months);

        $tasks_list  = array();
        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) { $tasks_list[(int) $t->id] = $t->ref.' - '.$t->label; }
        }
        $tasks_list[-1] = 'Hors tâche (Affecté au projet uniquement)';

        $raf_saved = $this->loadSavedToBeDone($project_id);
        $heures    = $this->loadTasksTimeSpent($tasks_list, $months, $oldest_displayed_ym);

        $debStatic      = new AnalyseChantierDebours($this->db);
        $real_task_ids  = array_filter(array_keys($tasks_list), static fn(int $k): bool => $k > 0);
        $nb_real_tasks  = count($real_task_ids);
        $unique_task_id = ($nb_real_tasks === 1) ? reset($real_task_ids) : null;
        $budget_extract = $debStatic->getProjectBudgetFromPropalDetDet($project_id, $nb_real_tasks, $unique_task_id);
        $budget_by_task = $budget_extract['by_task'];
        $budget_catalog = $budget_extract['catalog'];

        $initRow = static fn(string $label): array => array(
            'label' => $label, 'budget' => 0.0, 'raf' => 0.0, 'acompte' => 0.0, 'brouillon' => 0.0,
            'cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0
        );

        $catalog = array(0 => array());
        $complet = array();
        $by_task = array();
        foreach ($tasks_list as $tid => $tlabel) {
            $catalog[$tid] = array();
            $by_task[$tid] = array();
        }

        $ensureRow = static function (int $tid, string $pkey, string $plabel) use (&$catalog, &$complet, &$by_task, $initRow, $raf_saved, $budget_by_task): void {
            $catalog[0][$pkey]    = $plabel;
            $catalog[$tid][$pkey] = $plabel;

            if (!isset($complet[$pkey])) { $complet[$pkey] = $initRow($plabel); }
            if (!isset($by_task[$tid][$pkey])) {
                $by_task[$tid][$pkey] = $initRow($plabel);
                if (isset($raf_saved[$tid][$pkey])) { $by_task[$tid][$pkey]['raf'] = $raf_saved[$tid][$pkey]; }
                if (isset($budget_by_task[$tid][$pkey])) { $by_task[$tid][$pkey]['budget'] = $budget_by_task[$tid][$pkey]; }
            }
        };

        $addVal = static function (int $tid, string $pkey, string $plabel, string $ym, float $amount, string $bucket = 'valide') use ($ensureRow, &$complet, &$by_task, $months_set, $oldest_displayed_ym): void {
            $ensureRow($tid, $pkey, $plabel);
            if ($bucket === 'acompte') {
                $complet[$pkey]['acompte'] += $amount;
                $by_task[$tid][$pkey]['acompte'] += $amount;
            } elseif ($bucket === 'brouillon') {
                $complet[$pkey]['brouillon'] += $amount;
                $by_task[$tid][$pkey]['brouillon'] += $amount;
            } else {
                $complet[$pkey]['cumul_total'] += $amount;
                $by_task[$tid][$pkey]['cumul_total'] += $amount;
                if (isset($months_set[$ym])) {
                    $complet[$pkey]['months'][$ym] += $amount;
                    $by_task[$tid][$pkey]['months'][$ym] += $amount;
                } elseif ($ym < $oldest_displayed_ym) {
                    $complet[$pkey]['avant_debut'] += $amount;
                    $by_task[$tid][$pkey]['avant_debut'] += $amount;
                }
            }
        };

        $proj = new Project($this->db);
        if ($proj->fetch($project_id) > 0) { $this->loadProjectRecapInvoices($proj, $tasks_list, $addVal); }

        foreach ($budget_by_task as $tid => $prods) {
            if (!isset($tasks_list[$tid])) { continue; }
            foreach ($prods as $pkey => $b_amount) {
                $plabel = $budget_catalog[$pkey] ?? $pkey;
                $ensureRow((int) $tid, (string) $pkey, $plabel);
            }
        }

        foreach ($raf_saved as $tid => $prods) {
            if (!isset($tasks_list[$tid])) { continue; }
            foreach ($prods as $pkey => $val_r) {
                $plabel = ($pkey === 'Z_CIE') ? 'CIE' : ($catalog[0][$pkey] ?? $budget_catalog[$pkey] ?? $pkey);
                $ensureRow((int) $tid, (string) $pkey, $plabel);
            }
        }

        foreach ($complet as $pkey => &$crow) {
            $sum_raf    = 0.0;
            $sum_budget = 0.0;
            foreach ($by_task as $tid => $trows) {
                if (isset($trows[$pkey])) {
                    $sum_raf    += $trows[$pkey]['raf'];
                    $sum_budget += $trows[$pkey]['budget'];
                }
            }
            $crow['raf']    = $sum_raf;
            $crow['budget'] = $sum_budget;
        }
        unset($crow);

        foreach ($catalog as &$tcat) { ksort($tcat); }
        unset($tcat);

        $all_propal_lines = $this->parent->getPropalLinesByProject($project_id);
        $devis_unassigned = array();
        $devis_by_task    = array();
        foreach ($tasks_list as $tid => $tlabel) { $devis_by_task[$tid] = array(); }
        foreach ($all_propal_lines as $pl) {
            $lt = (int) $pl->raw_linktask;
            if ($lt === 0) {
            $devis_unassigned[] = $pl;
        } else {
            $devis_by_task[$lt][] = $pl;
        }
    }
    $status_info   = ($proj->id > 0) ? $this->parent->calcul->computeProjectProgressAndStatus($proj) : array('pct' => 0.0, 'label' => 'Non démarré', 'badge' => 'badge-status0');
    $market_values = ($proj->id > 0) ? $this->parent->calcul->computeProjectMarketValues($proj) : array('totals' => array('devis_ht' => 0.0, 'os_ht' => 0.0, 'fac_ht' => 0.0, 'cotraitance_ht' => 0.0), 'lots' => array());
    return array(
        'months'           => $months,
        'catalog'          => $catalog,
        'complet'          => $complet,
        'heures_complet'   => $heures['complet'],
        'tasks_list'       => $tasks_list,
        'by_task'          => $by_task,
        'heures_by_task'   => $heures['by_task'],
        'devis_unassigned' => $devis_unassigned,
        'devis_by_task'    => $devis_by_task,
        'status_info'      => $status_info,
        'market_values'    => $market_values
        );
    }
}