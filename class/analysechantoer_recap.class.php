<?php

class AnalyseChantierRecap
{
    /** @var AnalyseChantier */
    private $parent;
    private $db;

    public function __construct($parent)
    {
        $this->parent = $parent;
        $this->db     = $parent->db;
    }

    /**
     * Enregistre les montants "Reste à faire" (llx_facture_fourn_tobedone) par tâche et produit/CIE
     */
    public function saveProjectToBeDone($project_id, $raf_data)
    {
        global $conf;
        if (!is_array($raf_data)) return 0;

        $project_id = (int) $project_id;
        $entity = (int) $conf->entity;
        $saved = 0;

        $this->db->begin();
        foreach ($raf_data as $task_id => $products) {
            $task_id = (int) $task_id;
            if (!is_array($products)) continue;

            foreach ($products as $prod_key => $raw_val) {
                $prod_key_esc = $this->db->escape(trim((string) $prod_key));
                $amount = (float) price2num($raw_val);

                $sql = "INSERT INTO ".MAIN_DB_PREFIX."facture_fourn_tobedone (entity, fk_projet, fk_task, prod_key, amount_ht) ";
                $sql .= "VALUES (".$entity.", ".$project_id.", ".$task_id.", '".$prod_key_esc."', ".$amount.") ";
                $sql .= "ON DUPLICATE KEY UPDATE amount_ht = ".$amount;

                if ($this->db->query($sql)) {
                    $saved++;
                }
            }
        }
        $this->db->commit();
        return $saved;
    }

    // =========================================================================
    // 1. SOUS-FONCTIONS POUR LE RAPPORT GLISSANT (tabs/index.php)
    // =========================================================================

    private function initRollingBlock($months)
    {
        $zero_months = array_fill_keys($months, 0.0);
        return array(
            'fac'          => $zero_months,
            'penalite'     => $zero_months,
            'revision'     => $zero_months,
            'rg'           => $zero_months,
            'cie'          => $zero_months,
            'faf_products' => array(),
            'alerts'       => array()
        );
    }

    private function addRollingFafProduct(&$block, &$all_faf_products, $months, $prod_key, $prod_label, $ym, $amount)
    {
        if (!isset($all_faf_products[$prod_key])) {
            $all_faf_products[$prod_key] = $prod_label;
        }
        if (!isset($block['faf_products'][$prod_key])) {
            $block['faf_products'][$prod_key] = array(
                'label'  => $prod_label,
                'months' => array_fill_keys($months, 0.0)
            );
        }
        $block['faf_products'][$prod_key]['months'][$ym] += $amount;
    }

    private function loadRollingFacData(&$synthese, &$projets, $months, $start_ym, $end_ym, $project_id)
    {
        global $conf;
        $months_set = array_flip($months);

        $sql = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql .= "WHERE v.mois >= '".$this->db->escape($start_ym)."' AND v.mois <= '".$this->db->escape($end_ym)."' ";
        $sql .= "AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql .= "AND v.projet = ".((int) $project_id)." ";

        $res = $this->db->query($sql);
        if (!$res) return;

        while ($obj = $this->db->fetch_object($res)) {
            $ym = $obj->mois;
            if (!isset($months_set[$ym])) continue;

            $pid = (int) $obj->projet;
            $net = $this->parent->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
            $acc = (string) $obj->account_number;

            if (!isset($projets[$pid])) {
                $projets[$pid] = array(
                    'id'    => $pid,
                    'ref'   => $obj->projet_ref ?: 'SANS-PROJ',
                    'titre' => $obj->projet_titre ?: 'Sans projet rattaché',
                    'data'  => $this->initRollingBlock($months)
                );
            }

            $special = $this->parent->getFacSpecialType($acc);
            if ($special !== null) {
                $synthese[$special][$ym] += $net;
                $projets[$pid]['data'][$special][$ym] += $net;
                continue;
            }

            if (strpos($acc, '7') === 0 && $obj->statut_lien !== 'ORPHELIN') {
                $synthese['fac'][$ym] += $net;
                $projets[$pid]['data']['fac'][$ym] += $net;
            }
        }
    }

    private function loadRollingFafData(&$synthese, &$projets, &$all_faf_products, $months, $start_ym, $end_ym, $project_id)
    {
        global $conf;
        $months_set = array_flip($months);

        $sql = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql .= "WHERE v.mois >= '".$this->db->escape($start_ym)."' AND v.mois <= '".$this->db->escape($end_ym)."' ";
        $sql .= "AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql .= "AND v.projet = ".((int) $project_id)." ";

        $res = $this->db->query($sql);
        if (!$res) return;

        while ($obj = $this->db->fetch_object($res)) {
            $ym = $obj->mois;
            if (!isset($months_set[$ym])) continue;

            $pid = (int) $obj->projet;
            $net = (float) $obj->total_ht;
            $acc = (string) $obj->account_number;

            if (!isset($projets[$pid])) {
                $projets[$pid] = array(
                    'id'    => $pid,
                    'ref'   => $obj->projet_ref ?: 'SANS-PROJ',
                    'titre' => $obj->projet_titre ?: 'Sans projet rattaché',
                    'data'  => $this->initRollingBlock($months)
                );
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

            if (strpos($acc, '6') !== 0 || $obj->statut_lien === 'ORPHELIN') {
                continue;
            }

            if ((int) $obj->prod_id > 0) {
                $prod_key   = 'P_'.$obj->prod_id;
                $prod_label = trim($obj->prod_ref.' - '.$obj->prod_label);
            } else {
                $prod_key   = 'Z_LIBRE';
                $prod_label = 'Achats sans produit associé';
            }

            $this->addRollingFafProduct($synthese, $all_faf_products, $months, $prod_key, $prod_label, $ym, $net);
            $this->addRollingFafProduct($projets[$pid]['data'], $all_faf_products, $months, $prod_key, $prod_label, $ym, $net);
        }
    }

    private function attachRollingAlerts(&$synthese, &$projets, $months, $project_id)
    {
        $months_set   = array_flip($months);
        $years_needed = array_unique(array_map(function($ym) { return (int) substr($ym, 0, 4); }, $months));
        $alerts_map   = array();
        $has_compta   = false;

        foreach ($years_needed as $yr) {
            $cons = $this->parent->getConsolidatedData($yr, $project_id);
            if ($cons['has_compta']) $has_compta = true;
            foreach ($cons['projets'] as $pid_c => $p_c) {
                foreach ($p_c['months'] as $ym_c => $m_c) {
                    if (isset($months_set[$ym_c])) {
                        $alerts_map[$pid_c][$ym_c] = $m_c;
                    }
                }
            }
        }

        foreach ($projets as $pid => &$p) {
            if (isset($alerts_map[$pid])) {
                $p['data']['alerts'] = $alerts_map[$pid];
                foreach ($alerts_map[$pid] as $ym_a => $m_a) {
                    if (!isset($synthese['alerts'][$ym_a])) {
                        $synthese['alerts'][$ym_a] = array('has_alert_fac' => false, 'has_alert_faf' => false);
                    }
                    if (!empty($m_a['has_alert_fac'])) $synthese['alerts'][$ym_a]['has_alert_fac'] = true;
                    if (!empty($m_a['has_alert_faf'])) $synthese['alerts'][$ym_a]['has_alert_faf'] = true;
                }
            }
        }
        unset($p);

        return $has_compta;
    }

    public function getRollingMonthsReport($end_ym, $nb_prev_months = 6, $project_id = 0)
    {
        $months   = $this->parent->buildMonthsRange($end_ym, $nb_prev_months, 'asc');
        $start_ym = $months[0];
        $end_ym   = end($months);

        $synthese         = $this->initRollingBlock($months);
        $projets          = array();
        $all_faf_products = array();

        $this->loadRollingFacData($synthese, $projets, $months, $start_ym, $end_ym, (int) $project_id);
        $this->loadRollingFafData($synthese, $projets, $all_faf_products, $months, $start_ym, $end_ym, (int) $project_id);
        $has_compta = $this->attachRollingAlerts($synthese, $projets, $months, (int) $project_id);

        asort($all_faf_products);

        uasort($projets, function($a, $b) use ($end_ym) {
            $ca_a = isset($a['data']['fac'][$end_ym]) ? $a['data']['fac'][$end_ym] : 0;
            $ca_b = isset($b['data']['fac'][$end_ym]) ? $b['data']['fac'][$end_ym] : 0;
            if (abs($ca_b - $ca_a) > 0.001) {
                return ($ca_b <=> $ca_a);
            }
            return strcmp($a['ref'], $b['ref']);
        });

        return array(
            'months'       => $months,
            'synthese'     => $synthese,
            'projets'      => $projets,
            'faf_products' => $all_faf_products,
            'has_compta'   => $has_compta
        );
    }

    // =========================================================================
    // 2. SOUS-FONCTIONS POUR LE RÉCAPITULATIF PROJET + RAF (tabs/projet_recap.php)
    // =========================================================================

    private function loadSavedToBeDone($project_id)
    {
        global $conf;
        $raf_saved = array();
        $sql = "SELECT fk_task, prod_key, amount_ht FROM ".MAIN_DB_PREFIX."facture_fourn_tobedone ";
        $sql .= "WHERE entity = ".((int) $conf->entity)." AND fk_projet = ".((int) $project_id);

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $raf_saved[(int) $obj->fk_task][$obj->prod_key] = (float) $obj->amount_ht;
            }
        }
        return $raf_saved;
    }

    private function loadTasksTimeSpent($tasks_list, $months, $oldest_displayed_ym)
    {
        $months_set = array_flip($months);
        $initBucket = function() use ($months) {
            return array('cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0);
        };

        $heures_complet = $initBucket();
        $heures_by_task = array();
        foreach ($tasks_list as $tid => $tlabel) {
            $heures_by_task[$tid] = $initBucket();
        }

        foreach ($tasks_list as $tid => $tlabel) {
            if ($tid <= 0) continue;
            $tObj = new Task($this->db);
            if ($tObj->fetch($tid) > 0) {
                $times = $tObj->fetchTimeSpent();
                if (!is_array($times)) continue;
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

    private function getUnusedSupplierDepositRatio($faf)
    {
        if ((float) $faf->total_ttc <= 0) return 1.0;
        require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
        $disc = new DiscountAbsolute($this->db);
        $avail_ttc = $disc->getAvailableDiscounts($faf->thirdparty, '', 'fk_invoice_supplier_source = '.((int) $faf->id));
        return max(0.0, min(1.0, ((float) $avail_ttc) / ((float) $faf->total_ttc)));
    }

    private function loadProjectRecapInvoices($proj, $tasks_list, $addValCallback)
    {
        // 1. Factures fournisseurs (validées, acomptes non utilisés, brouillons)
        $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
        if (is_array($faf_ids)) {
            $prod_cache = array();
            foreach ($faf_ids as $ffid) {
                $faf = new FactureFournisseur($this->db);
                if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->statut === FactureFournisseur::STATUS_ABANDONED) {
                    continue;
                }
                $faf->fetch_lines();
                $ym         = dol_print_date($faf->date, '%Y-%m');
                $is_draft   = ((int) $faf->statut === FactureFournisseur::STATUS_DRAFT);
                $is_deposit = ((int) $faf->type === FactureFournisseur::TYPE_DEPOSIT);
                $ratio      = ($is_deposit && !$is_draft) ? $this->getUnusedSupplierDepositRatio($faf) : 1.0;

                foreach ($faf->lines as $l) {
                    if ((int) $l->product_type === 9) continue;
                    $acc = $this->parent->resolveLineAccountNumber($l, 'buy');
                    if ($this->parent->isCotraitanceAccount($acc)) continue;

                    $l->fetch_optionals();
                    $tid = isset($l->array_options['options_linktask']) ? (int) $l->array_options['options_linktask'] : 0;
                    if ($tid === 0) $tid = (count($tasks_list) === 2) ? array_key_first($tasks_list) : -1;

                    $bucket = $is_draft ? 'brouillon' : ($is_deposit ? 'acompte' : 'valide');
                    $amount = $is_deposit ? round(((float) $l->total_ht) * $ratio, 2) : (float) $l->total_ht;

                    if ($this->parent->getFacSpecialType($acc) === 'cie') {
                        $addValCallback($tid, 'Z_CIE', 'CIE', $ym, $amount, $bucket);
                    } elseif (strpos($acc, '6') === 0) {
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

        // 2. CIE validés provenant des factures clients
        $fac_ids = $proj->getElementList('facture', 'facture');
        if (is_array($fac_ids)) {
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch((int) $fid) <= 0 || (int) $fac->statut <= Facture::STATUS_DRAFT || (int) $fac->type === Facture::TYPE_DEPOSIT) {
                    continue;
                }
                $fac->fetch_lines();
                $ym = dol_print_date($fac->date, '%Y-%m');

                foreach ($fac->lines as $l) {
                    if (!in_array((int) $l->product_type, array(0, 1))) continue;
                    $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                    if ($this->parent->getFacSpecialType($acc) === 'cie') {
                        $l->fetch_optionals();
                        $tid = isset($l->array_options['options_linktask']) ? (int) $l->array_options['options_linktask'] : 0;
                        if ($tid === 0) $tid = (count($tasks_list) === 2) ? array_key_first($tasks_list) : -1;
                        $net = $this->parent->getNetLineTotalHT($l->id, $fac->type, $l->total_ht);
                        $addValCallback($tid, 'Z_CIE', 'CIE', $ym, $net, 'valide');
                    }
                }
            }
        }
    }

    public function getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months = 6)
    {
        $project_id          = (int) $project_id;
        $months              = $this->parent->buildMonthsRange($end_ym, $nb_prev_months, 'desc');
        $oldest_displayed_ym = end($months);
        $months_set          = array_flip($months);

        // 1. Tâches du projet
        $tasks_list  = array();
        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) {
                $tasks_list[(int) $t->id] = $t->ref.' - '.$t->label;
            }
        }
        $tasks_list[-1] = 'Hors tâche (Affecté au projet uniquement)';

        // 2. Reste à faire enregistré + Heures passées
        $raf_saved = $this->loadSavedToBeDone($project_id);
        $heures    = $this->loadTasksTimeSpent($tasks_list, $months, $oldest_displayed_ym);

        $initRow = function($label) use ($months) {
            return array(
                'label' => $label, 'raf' => 0.0, 'acompte' => 0.0, 'brouillon' => 0.0,
                'cumul_total' => 0.0, 'months' => array_fill_keys($months, 0.0), 'avant_debut' => 0.0
            );
        };

        $catalog = array();
        $complet = array();
        $by_task = array();
        foreach ($tasks_list as $tid => $tlabel) {
            $by_task[$tid] = array();
        }

        $ensureRow = function($tid, $pkey, $plabel) use (&$catalog, &$complet, &$by_task, $initRow, $raf_saved) {
            if (!isset($catalog[$pkey])) $catalog[$pkey] = $plabel;
            if (!isset($complet[$pkey])) $complet[$pkey] = $initRow($plabel);
            if (!isset($by_task[$tid])) $by_task[$tid] = array();
            if (!isset($by_task[$tid][$pkey])) {
                $by_task[$tid][$pkey] = $initRow($plabel);
                if (isset($raf_saved[$tid][$pkey])) {
                    $by_task[$tid][$pkey]['raf'] = $raf_saved[$tid][$pkey];
                }
            }
        };

        $addVal = function($tid, $pkey, $plabel, $ym, $amount, $bucket = 'valide') use ($ensureRow, &$complet, &$by_task, $months_set, $oldest_displayed_ym) {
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

        // 3. Factures fournisseurs & CIE clients
        $proj = new Project($this->db);
        if ($proj->fetch($project_id) > 0) {
            $this->loadProjectRecapInvoices($proj, $tasks_list, $addVal);
        }

        // 4. Alignement des lignes sur chaque tâche & somme des RAF dans Complet
        foreach ($tasks_list as $tid => $tlabel) {
            foreach ($catalog as $pkey => $plabel) {
                $ensureRow($tid, $pkey, $plabel);
            }
            if (isset($raf_saved[$tid])) {
                foreach ($raf_saved[$tid] as $pkey => $val_r) {
                    $plabel = ($pkey === 'Z_CIE') ? 'CIE' : (isset($catalog[$pkey]) ? $catalog[$pkey] : $pkey);
                    $ensureRow($tid, $pkey, $plabel);
                }
            }
        }

        foreach ($complet as $pkey => &$crow) {
            $sum_raf = 0.0;
            foreach ($by_task as $tid => $trows) {
                if (isset($trows[$pkey])) {
                    $sum_raf += $trows[$pkey]['raf'];
                }
            }
            $crow['raf'] = $sum_raf;
        }
        unset($crow);

        ksort($catalog);

        // 5. Lignes de devis du projet
        $all_propal_lines = $this->parent->getPropalLinesByProject($project_id);
        $devis_unassigned = array();
        $devis_by_task    = array();
        foreach ($tasks_list as $tid => $tlabel) {
            $devis_by_task[$tid] = array();
        }
        foreach ($all_propal_lines as $pl) {
            $lt = (int) $pl->raw_linktask;
            if ($lt === 0) {
                $devis_unassigned[] = $pl;
            } else {
                if (!isset($devis_by_task[$lt])) {
                    $devis_by_task[$lt] = array();
                }
                $devis_by_task[$lt][] = $pl;
            }
        }

        return array(
            'months'           => $months,
            'catalog'          => $catalog,
            'complet'          => $complet,
            'heures_complet'   => $heures['complet'],
            'tasks_list'       => $tasks_list,
            'by_task'          => $by_task,
            'heures_by_task'   => $heures['by_task'],
            'devis_unassigned' => $devis_unassigned,
            'devis_by_task'    => $devis_by_task
        );
    }
}
