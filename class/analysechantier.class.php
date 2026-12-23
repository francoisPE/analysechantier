<?php
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

class AnalyseChantier
{
    public $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function getSeuilEcart()
    {
        return (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '')
            ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART')
            : 0.01;
    }

    public function getAccountPrefixes($const_name, $default = '')
    {
        $raw = (getDolGlobalString($const_name) !== '') ? getDolGlobalString($const_name) : $default;
        if (empty($raw)) return array();

        $prefixes = array();
        foreach (explode(',', $raw) as $p) {
            $p = trim($p);
            if ($p !== '') $prefixes[] = $p;
        }
        return $prefixes;
    }

    public function matchAccount($account_number, $prefixes)
    {
        if (empty($prefixes) || empty($account_number)) return false;
        foreach ($prefixes as $pref) {
            if (strpos((string) $account_number, (string) $pref) === 0) {
                return true;
            }
        }
        return false;
    }

    public function getFacSpecialType($account_number)
    {
        static $map = null;
        if ($map === null) {
            $map = array(
                'penalite' => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_PENALITE'),
                'rg'       => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_RG', '4117'),
                'cie'      => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_CIE'),
                'revision' => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_REVISION')
            );
        }
        foreach ($map as $type => $prefixes) {
            if ($this->matchAccount($account_number, $prefixes)) {
                return $type;
            }
        }
        return null;
    }

    public function isCotraitanceAccount($account_number)
    {
        static $prefixes = null;
        if ($prefixes === null) {
            $prefixes = $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_COTRAITANCE', '7');
        }
        return $this->matchAccount($account_number, $prefixes);
    }

    /**
     * Calcul net d'une ligne de situation via l'API native FactureLigne::get_prev_progress()
     */
    public function getNetLineTotalHT($facdet_id, $fac_type, $raw_total_ht)
    {
        if ((int) $fac_type !== Facture::TYPE_SITUATION) {
            return (float) $raw_total_ht;
        }

        static $cache_net = array();
        $facdet_id = (int) $facdet_id;
        if (isset($cache_net[$facdet_id])) {
            return $cache_net[$facdet_id];
        }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) > 0) {
            if (method_exists($line, 'get_prev_progress') && $line->situation_percent > 0) {
                $prev_percent = (float) $line->get_prev_progress($line->fk_facture);
                $net_ht = ((float) $line->total_ht) * (($line->situation_percent - $prev_percent) / $line->situation_percent);
                $cache_net[$facdet_id] = round($net_ht, 2);
                return $cache_net[$facdet_id];
            }
        }

        $cache_net[$facdet_id] = (float) $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    /**
     * Options de tâches d'un projet via Task::getTasksArray() natif Dolibarr
     */
    public function getProjectTasksOptions($project_id, $empty_label = '-- À ventiler --')
    {
        $options = array(
            0  => $empty_label,
            -1 => 'Affecter au Projet uniquement (Hors tâche)'
        );
        if ((int) $project_id <= 0) return $options;

        $task_static = new Task($this->db);
        $tasks = $task_static->getTasksArray(null, null, (int) $project_id);
        if (is_array($tasks)) {
            foreach ($tasks as $t) {
                $options[(int) $t->id] = $t->ref.' - '.$t->label;
            }
        }
        return $options;
    }

    /**
     * Enregistrement des extrafields via les objets natifs Dolibarr (PropaleLigne, FactureLigne, SupplierInvoiceLine)
     * et leur méthode native insertExtraFields()
     */
    public function saveExtrafieldLinks($line_type, $links, $ignore_zero = false)
    {
        if (!is_array($links)) return 0;
        $updated = 0;

        $this->db->begin();
        foreach ($links as $line_id => $task_id) {
            $line_id = (int) $line_id;
            $task_id = (int) $task_id;
            if ($ignore_zero && $task_id === 0) continue;

            if ($line_type === 'propaldet' || $line_type === 'propaldet_extrafields') {
                $lineObj = new PropaleLigne($this->db);
            } elseif ($line_type === 'facturedet' || $line_type === 'facturedet_extrafields') {
                $lineObj = new FactureLigne($this->db);
            } elseif ($line_type === 'facture_fourn_det' || $line_type === 'facture_fourn_det_extrafields') {
                $lineObj = new SupplierInvoiceLine($this->db);
            } else {
                continue;
            }

            if ($lineObj->fetch($line_id) > 0) {
                $lineObj->fetch_optionals();
                $current_val = isset($lineObj->array_options['options_linktask']) ? (int) $lineObj->array_options['options_linktask'] : 0;

                if ($current_val !== $task_id) {
                    $lineObj->array_options['options_linktask'] = ($task_id === 0) ? null : $task_id;
                    if ($lineObj->insertExtraFields() > 0) {
                        $updated++;
                    }
                }
            }
        }
        $this->db->commit();
        return $updated;
    }

    /**
     * Lignes de devis d'un projet via Project::getElementList(), Propal::fetch() et Product::fetch()
     */
    public function getPropalLinesByProject($project_id)
    {
        $lines = array();
        $project = new Project($this->db);
        if ($project->fetch((int) $project_id) <= 0) {
            return $lines;
        }

        $propals = $project->getElementList('propal', 'propal');
        if (!is_array($propals)) {
            return $lines;
        }

        static $prod_cache = array();

        foreach ($propals as $propal_id) {
            $propal = new Propal($this->db);
            if ($propal->fetch((int) $propal_id) > 0) {
                $propal->fetch_lines();
                if (is_array($propal->lines)) {
                    foreach ($propal->lines as $pl) {
                        if (!in_array((int) $pl->product_type, array(0, 1))) continue;

                        $prod_ref = '';
                        $prod_label = '';
                        $acc_num = '700000';

                        if ((int) $pl->fk_product > 0) {
                            $pid = (int) $pl->fk_product;
                            if (!isset($prod_cache[$pid])) {
                                $prod = new Product($this->db);
                                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
                            }
                            if ($prod_cache[$pid]) {
                                $prod_ref   = $prod_cache[$pid]->ref;
                                $prod_label = $prod_cache[$pid]->label;
                                if (!empty($prod_cache[$pid]->accountancy_code_sell)) {
                                    $acc_num = $prod_cache[$pid]->accountancy_code_sell;
                                }
                            }
                        }

                        if ($this->getFacSpecialType($acc_num) !== null) continue;

                        $pl->fetch_optionals();
                        $raw_linktask = isset($pl->array_options['options_linktask']) ? (int) $pl->array_options['options_linktask'] : 0;

                        $obj = new stdClass();
                        $obj->propal_id      = $propal->id;
                        $obj->propal_ref     = $propal->ref;
                        $obj->datep          = $propal->date;
                        $obj->fk_statut      = $propal->statut;
                        $obj->propaldet_id   = $pl->id;
                        $obj->rang           = $pl->rang;
                        $obj->description    = $pl->desc;
                        $obj->qty            = $pl->qty;
                        $obj->subprice       = $pl->subprice;
                        $obj->total_ht       = $pl->total_ht;
                        $obj->prod_ref       = $prod_ref;
                        $obj->prod_label     = $prod_label;
                        $obj->account_number = $acc_num;
                        $obj->raw_linktask   = $raw_linktask;

                        $lines[] = $obj;
                    }
                }
            }
        }

        usort($lines, function($a, $b) {
            if ($a->datep != $b->datep) return ($b->datep <=> $a->datep);
            if ($a->propal_ref != $b->propal_ref) return strcmp($b->propal_ref, $a->propal_ref);
            return ($a->rang <=> $b->rang);
        });

        return $lines;
    }

    /**
     * Comptage des lignes de devis non ventilées par projet (pour les badges de tabs/index.php)
     */
    public function getUnassignedPropalCounts($project_id = 0)
    {
        global $conf;
        $counts = array();
        $sql = "SELECT p.fk_projet AS projet_id, pd.rowid AS pd_id, COALESCE(NULLIF(prod.accountancy_code_sell, ''), '700000') AS acc ";
        $sql .= "FROM ".MAIN_DB_PREFIX."propal p ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
$sql .= "WHERE p.fk_projet > 0 AND p.entity = ".((int) $conf->entity)." ";
$sql .= "AND pd.product_type IN (0, 1) AND (pde.linktask IS NULL OR pde.linktask = 0) ";
if ((int) $project_id > 0) $sql .= "AND p.fk_projet = ".((int) $project_id)." ";
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
if ($this->getFacSpecialType($obj->acc) !== null) continue;
$pid = (int) $obj->projet_id;
if (!isset($counts[$pid])) $counts[$pid] = 0;
$counts[$pid]++;
}
}
return $counts;
}
/**
* Acomptes Clients et Fournisseurs (Facture::TYPE_DEPOSIT) pour tabs/index.php
*/
public function getDepositsByMonthAndProject($year, $project_id = 0)
{
global $conf;
$res_data = array('clients' => array(), 'fournisseurs' => array());
$year = (int) $year;
$project_id = (int) $project_id;
// Acomptes clients
$sql_c = "SELECT DATE_FORMAT(f.datef, '%Y-%m') AS mois, COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, ";
$sql_c .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ROUND(SUM(f.total_ht), 2) AS tot_ht ";
$sql_c .= "FROM ".MAIN_DB_PREFIX."facture f ";
$sql_c .= "LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
$sql_c .= "LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
$sql_c .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(f.fk_projet, dev.fk_projet) ";
$sql_c .= "WHERE f.fk_statut > ".Facture::STATUS_DRAFT." AND f.type = ".Facture::TYPE_DEPOSIT." ";
$sql_c .= "AND YEAR(f.datef) = ".$year." AND f.entity = ".((int) $conf->entity)." ";
if ($project_id > 0) $sql_c .= "AND COALESCE(f.fk_projet, dev.fk_projet, 0) = ".$project_id." ";
$sql_c .= "GROUP BY projet_id, mois";
$rc = $this->db->query($sql_c);
if ($rc) {
while ($obj = $this->db->fetch_object($rc)) {
$res_data['clients'][] = $obj;
}
}
// Acomptes fournisseurs
$sql_f = "SELECT DATE_FORMAT(ff.datef, '%Y-%m') AS mois, COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, ";
$sql_f .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ROUND(SUM(ff.total_ht), 2) AS tot_ht ";
$sql_f .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff ";
$sql_f .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql_f .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql_f .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(ff.fk_projet, cde.fk_projet) ";
$sql_f .= "WHERE ff.fk_statut > ".FactureFournisseur::STATUS_DRAFT." AND ff.type = ".FactureFournisseur::TYPE_DEPOSIT." ";
$sql_f .= "AND YEAR(ff.datef) = ".$year." AND ff.entity = ".((int) $conf->entity)." ";
if ($project_id > 0) $sql_f .= "AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".$project_id." ";
$sql_f .= "GROUP BY projet_id, mois";
$rf = $this->db->query($sql_f);
if ($rf) {
while ($obj = $this->db->fetch_object($rf)) {
$res_data['fournisseurs'][] = $obj;
}
}
return $res_data;
}
/**
* Temps passés sur les tâches d'un projet/année pour tabs/index.php
*/
public function getTimeSpentByMonthAndTask($year, $project_id = 0)
{
global $conf;
$rows = array();
$sql = "SELECT DATE_FORMAT(tt.task_date, '%Y-%m') AS mois, p.rowid AS projet_id, p.ref AS projet_ref, p.title AS projet_titre, ";
$sql .= "t.rowid AS task_id, t.ref AS task_ref, t.label AS task_label, SUM(tt.task_duration) AS total_sec ";
$sql .= "FROM ".MAIN_DB_PREFIX."projet_task_time tt ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = tt.fk_task ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
$sql .= "WHERE YEAR(tt.task_date) = ".((int) $year)." AND p.entity = ".((int) $conf->entity)." ";
if ((int) $project_id > 0) $sql .= "AND p.rowid = ".((int) $project_id)." ";
$sql .= "GROUP BY mois, projet_id, task_id";
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
$rows[] = $obj;
}
}
return $rows;
}
    /**
     * Source de vérité unique consolidant Ventes, Comptes spéciaux, Cotraitance, Achats et Contrôle
     */
    public function getConsolidatedData($year, $project_id = 0)
    {
        global $conf;

        $year = (int) $year;
        $project_id = (int) $project_id;
        $projets = array();
        $has_compta = false;

        $initMonth = function() {
            return array(
                'disp_fac' => 0, 'orph_fac' => 0, 'tab_fac' => 0, 'cpt_fac' => 0,
                'penalite' => 0, 'rg' => 0, 'cie' => 0, 'revision' => 0,
                'prorata'  => 0,
                'disp_faf' => 0, 'orph_faf' => 0, 'tab_faf' => 0, 'cpt_faf' => 0,
                'tasks'    => array()
            );
        };

        $initProjet = function($ref, $titre) {
            return array(
                'ref' => $ref ?: 'SANS-PROJ',
                'titre' => $titre ?: 'Sans projet rattaché',
                'months' => array(),
                'tot_disp_fac' => 0, 'tot_orph_fac' => 0, 'tot_tab_fac' => 0, 'tot_cpt_fac' => 0,
                'tot_disp_fac_cpt_only' => 0,
                'tot_penalite' => 0, 'tot_rg' => 0, 'tot_cie' => 0, 'tot_revision' => 0,
                'tot_prorata'  => 0,
                'tot_disp_faf' => 0, 'tot_orph_faf' => 0, 'tot_tab_faf' => 0, 'tot_cpt_faf' => 0,
                'tot_disp_faf_cpt_only' => 0
            );
        };

        // A. Vue llx_x_controle_mensuel
        $sql_ctrl = "SELECT * FROM ".MAIN_DB_PREFIX."x_controle_mensuel ";
        $sql_ctrl .= "WHERE annee = ".$year." AND entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql_ctrl .= "AND projet_id = ".$project_id." ";

        $res_ctrl = $this->db->query($sql_ctrl);
        if ($res_ctrl) {
            while ($obj = $this->db->fetch_object($res_ctrl)) {
                $pid = (int) $obj->projet_id;
                $ym  = $obj->mois;
                $src = $obj->source_type;
                $acc = (string) $obj->account_number;
                $val = (float) $obj->montant_ht;

                if (!isset($projets[$pid])) $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                if (!isset($projets[$pid]['months'][$ym])) $projets[$pid]['months'][$ym] = $initMonth();

                if ($src === 'NATIF_PRORATA') {
                    $pro = (float) $obj->prorata;
                    $projets[$pid]['months'][$ym]['prorata'] += $pro;
                    $projets[$pid]['tot_prorata'] += $pro;
                } elseif ($src === 'NATIF_FAC') {
                    if ($this->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                        $projets[$pid]['months'][$ym]['tab_fac'] += $val;
                        $projets[$pid]['tot_tab_fac'] += $val;
                    }
                } elseif ($src === 'NATIF_FAF') {
                    if ($this->isCotraitanceAccount($acc)) {
                        $projets[$pid]['months'][$ym]['tab_fac'] -= $val;
                        $projets[$pid]['tot_tab_fac'] -= $val;
                    } elseif (strpos($acc, '6') === 0) {
                        $projets[$pid]['months'][$ym]['tab_faf'] += $val;
                        $projets[$pid]['tot_tab_faf'] += $val;
                    }
                } elseif ($src === 'COMPTA_FAC') {
                    if ($this->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                        $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                        $projets[$pid]['tot_cpt_fac'] += $val;
                        if ($val != 0) $has_compta = true;
                    }
                } elseif ($src === 'COMPTA_FAF') {
                    if ($this->isCotraitanceAccount($acc)) {
                        $projets[$pid]['months'][$ym]['cpt_fac'] -= $val;
                        $projets[$pid]['tot_cpt_fac'] -= $val;
                        if ($val != 0) $has_compta = true;
                    } elseif (strpos($acc, '6') === 0) {
                        $projets[$pid]['months'][$ym]['cpt_faf'] += $val;
                        $projets[$pid]['tot_cpt_faf'] += $val;
                        if ($val != 0) $has_compta = true;
                    }
                }
            }
        }

        // B. Vue llx_x_facdet_task
        $sql_fac = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql_fac .= "FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql_fac .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql_fac .= "AND v.projet = ".$project_id." ";

        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $pid = (int) $obj->projet;
                $ym  = $obj->mois;
                $net = $this->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
                $acc = (string) $obj->account_number;

                if (!isset($projets[$pid])) $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                if (!isset($projets[$pid]['months'][$ym])) $projets[$pid]['months'][$ym] = $initMonth();

                $special_type = $this->getFacSpecialType($acc);
                if ($special_type !== null) {
                    $projets[$pid]['months'][$ym][$special_type] += $net;
                    $projets[$pid]['tot_'.$special_type] += $net;
                    continue;
                }

                if (strpos($acc, '7') !== 0) continue;

                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['months'][$ym]['orph_fac'] += $net;
                    $projets[$pid]['tot_orph_fac'] += $net;
                } else {
                    $projets[$pid]['months'][$ym]['disp_fac'] += $net;
                    $projets[$pid]['tot_disp_fac'] += $net;

                    $tid = (int) $obj->res_task_id;
                    if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
                        $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                            'ref' => $obj->task_ref, 'label' => $obj->task_label,
                            'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
                        );
                    }
                    $projets[$pid]['months'][$ym]['tasks'][$tid]['fac_ht'] += $net;
                }
            }
        }

        // C. Vue llx_x_fafdet_task
        $sql_faf = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql_faf .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql_faf .= "AND v.projet = ".$project_id." ";

        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $pid = (int) $obj->projet;
                $ym  = $obj->mois;
                $net = (float) $obj->total_ht;
                $acc = (string) $obj->account_number;

                if (!isset($projets[$pid])) $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                if (!isset($projets[$pid]['months'][$ym])) $projets[$pid]['months'][$ym] = $initMonth();

                if ($this->isCotraitanceAccount($acc)) {
                    $ded = -$net;
                    if ($obj->statut_lien === 'ORPHELIN') {
                        $projets[$pid]['months'][$ym]['orph_fac'] += $ded;
                        $projets[$pid]['tot_orph_fac'] += $ded;
                    } else {
                        $projets[$pid]['months'][$ym]['disp_fac'] += $ded;
                        $projets[$pid]['tot_disp_fac'] += $ded;

                        $tid = (int) $obj->res_task_id;
                        if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
                            $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                                'ref' => $obj->task_ref, 'label' => $obj->task_label,
                                'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
                            );
                        }
                        $projets[$pid]['months'][$ym]['tasks'][$tid]['fac_ht'] += $ded;
                    }
                    continue;
                }

                if (strpos($acc, '6') !== 0) continue;

                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['months'][$ym]['orph_faf'] += $net;
                    $projets[$pid]['tot_orph_faf'] += $net;
                } else {
                    $projets[$pid]['months'][$ym]['disp_faf'] += $net;
                    $projets[$pid]['tot_disp_faf'] += $net;

                    $tid = (int) $obj->res_task_id;
                    if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
                        $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                            'ref' => $obj->task_ref, 'label' => $obj->task_label,
                            'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
                        );
                    }
                    $projets[$pid]['months'][$ym]['tasks'][$tid]['faf_ht'] += $net;
                }
            }
        }

        // D. Calcul des écarts
        $seuil = $this->getSeuilEcart();

        foreach ($projets as $pid => &$p) {
            ksort($p['months']);
            foreach ($p['months'] as $ym => &$m) {
$m['disp_fac'] = round($m['disp_fac'], 2);
$m['orph_fac'] = round($m['orph_fac'], 2);
$m['tab_fac']  = round($m['tab_fac'], 2);
$m['cpt_fac']  = round($m['cpt_fac'], 2);
$m['disp_faf'] = round($m['disp_faf'], 2);
$m['orph_faf'] = round($m['orph_faf'], 2);
$m['tab_faf']  = round($m['tab_faf'], 2);
$m['cpt_faf']  = round($m['cpt_faf'], 2);
$has_cpt_fac_mois = ($has_compta && abs($m['cpt_fac']) >= $seuil);
$has_cpt_faf_mois = ($has_compta && abs($m['cpt_faf']) >= $seuil);
if ($has_cpt_fac_mois) $p['tot_disp_fac_cpt_only'] += $m['disp_fac'];
if ($has_cpt_faf_mois) $p['tot_disp_faf_cpt_only'] += $m['disp_faf'];
$m['ecart_fac_tab'] = round(($m['disp_fac'] + $m['orph_fac']) - $m['tab_fac'], 2);
$m['ecart_fac_cpt'] = $has_cpt_fac_mois ? round($m['disp_fac'] - $m['cpt_fac'], 2) : 0;
$m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
$m['ecart_faf_cpt'] = $has_cpt_faf_mois ? round($m['disp_faf'] - $m['cpt_faf'], 2) : 0;
$m['has_alert_fac'] = (abs($m['ecart_fac_tab']) >= $seuil || abs($m['orph_fac']) >= $seuil || ($has_cpt_fac_mois && abs($m['ecart_fac_cpt']) >= $seuil));
$m['has_alert_faf'] = (abs($m['ecart_faf_tab']) >= $seuil || abs($m['orph_faf']) >= $seuil || ($has_cpt_faf_mois && abs($m['ecart_faf_cpt']) >= $seuil));
}
unset($m);
}
unset($p);
uasort($projets, function($a, $b) {
return strcmp($a['ref'], $b['ref']);
});
return array('projets' => $projets, 'has_compta' => $has_compta);
}
/**
* Lignes orphelines FAC pour tabs/orphelins.php (hors comptes spéciaux)
*/
public function getOrphanLines()
{
global $conf;
$orphans = array();
$sql = "SELECT * FROM ".MAIN_DB_PREFIX."x_facdet_task ";
$sql .= "WHERE statut_lien = 'ORPHELIN' AND entity = ".((int) $conf->entity)." ";
$sql .= "ORDER BY datef DESC, fac_ref DESC, rang ASC";
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
$acc = (string) $obj->account_number;
if ($this->getFacSpecialType($acc) !== null || strpos($acc, '7') !== 0) {
continue;
}
$obj->net_ht = $this->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
$orphans[] = $obj;
}
}
return $orphans;
}
/**
* Lignes FAF d'un projet via SupplierInvoiceLine natif Dolibarr (hors cotraitance)
**/
public function getFafLinesByProject($project_id)
{
global $conf;
$lines = array();
$sql = "SELECT v. FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
$sql .= "WHERE v.projet = ".((int) $project_id)." AND v.entity = ".((int) $conf->entity)." ";
$sql .= "ORDER BY v.datef DESC, v.faf_ref DESC, v.rang ASC, v.fafdet ASC";
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
$acc = (string) $obj->account_number;
if ($this->isCotraitanceAccount($acc) || strpos($acc, '6') !== 0) {
continue;
}
$lineObj = new SupplierInvoiceLine($this->db);
$raw_link = 0;
if ($lineObj->fetch((int) $obj->fafdet) > 0) {
$lineObj->fetch_optionals();
$raw_link = isset($lineObj->array_options['options_linktask']) ? (int) $lineObj->array_options['options_linktask'] : 0;
}
$obj->raw_linktask = $raw_link;
$lines[] = $obj;
}
}
return $lines;
}
/**
* Détail cliquable des pièces/écritures pour le tooltip de tabs/controle.php
*/
public function getControleDetails($type, $projet_id, $mois)
{
global $conf;
$items = array();
$entity = (int) $conf->entity;
$projet_id = (int) $projet_id;
$mois_esc = $this->db->escape($mois);
if ($type === 'tab_fac') {
$sql = "SELECT DISTINCT f.rowid, f.ref, COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_sell, ''), '700000') AS acc ";
$sql .= "FROM ".MAIN_DB_PREFIX."facture f ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."facturedet fd ON fd.fk_facture = f.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."accounting_account aa ON aa.rowid = fd.fk_code_ventilation ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = fd.fk_product ";
$sql .= "LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
$sql .= "WHERE f.fk_statut > ".Facture::STATUS_DRAFT." AND f.type != ".Facture::TYPE_DEPOSIT." AND fd.product_type IN (0, 1) ";
$sql .= "AND DATE_FORMAT(f.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(f.fk_projet, dev.fk_projet, 0) = ".$projet_id." AND f.entity = ".$entity." ";
$sql .= "ORDER BY f.ref ASC";
$seen = array();
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
if ($this->getFacSpecialType($obj->acc) === null && strpos($obj->acc, '7') === 0 && !isset($seen[$obj->rowid])) {
$seen[$obj->rowid] = true;
$items[] = array('label' => $obj->ref, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$obj->rowid);
}
}
}
$sql_cot = "SELECT DISTINCT ff.rowid, ff.ref, COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') AS acc ";
$sql_cot .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff ";
$sql_cot .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det ffd ON ffd.fk_facture_fourn = ff.rowid ";
$sql_cot .= "LEFT JOIN ".MAIN_DB_PREFIX."accounting_account aa ON aa.rowid = ffd.fk_code_ventilation ";
$sql_cot .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = ffd.fk_product ";
$sql_cot .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql_cot .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql_cot .= "WHERE ff.fk_statut > ".FactureFournisseur::STATUS_DRAFT." AND ff.type != ".FactureFournisseur::TYPE_DEPOSIT." AND ffd.product_type != 9 ";
$sql_cot .= "AND DATE_FORMAT(ff.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".$projet_id." AND ff.entity = ".$entity." ";
$sql_cot .= "ORDER BY ff.ref ASC";
$seen_c = array();
$res_c = $this->db->query($sql_cot);
if ($res_c) {
while ($obj = $this->db->fetch_object($res_c)) {
if ($this->isCotraitanceAccount($obj->acc) && !isset($seen_c[$obj->rowid])) {
$seen_c[$obj->rowid] = true;
$items[] = array('label' => $obj->ref.' (Cotraitance)', 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$obj->rowid);
}
}
}
} elseif ($type === 'cpt_fac') {
$sql = "SELECT DISTINCT bk.piece_num, bk.doc_ref, bk.numero_compte, 'FAC' AS src ";
$sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping bk ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture f ON f.rowid = bk.fk_doc ";
$sql .= "LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
$sql .= "WHERE bk.doc_type = 'customer_invoice' AND DATE_FORMAT(f.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(f.fk_projet, dev.fk_projet, 0) = ".$projet_id." AND bk.entity = ".$entity." ";
$sql .= "UNION ";
$sql .= "SELECT DISTINCT bk.piece_num, bk.doc_ref, bk.numero_compte, 'FAF' AS src ";
$sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping bk ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON ff.rowid = bk.fk_doc ";
$sql .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql .= "WHERE bk.doc_type = 'supplier_invoice' AND DATE_FORMAT(ff.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".$projet_id." AND bk.entity = ".$entity." ";
$sql .= "ORDER BY piece_num ASC";
$seen = array();
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
$ok = ($obj->src === 'FAC')
? ($this->getFacSpecialType($obj->numero_compte) === null && strpos($obj->numero_compte, '7') === 0)
: $this->isCotraitanceAccount($obj->numero_compte);
if ($ok && !isset($seen[$obj->piece_num])) {
$seen[$obj->piece_num] = true;
$items[] = array('label' => 'Écriture #'.$obj->piece_num.' ('.$obj->doc_ref.')', 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$obj->piece_num);
}
}
}
} elseif ($type === 'tab_faf') {
$sql = "SELECT DISTINCT ff.rowid, ff.ref, COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') AS acc ";
$sql .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det ffd ON ffd.fk_facture_fourn = ff.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."accounting_account aa ON aa.rowid = ffd.fk_code_ventilation ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = ffd.fk_product ";
$sql .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql .= "WHERE ff.fk_statut > ".FactureFournisseur::STATUS_DRAFT." AND ff.type != ".FactureFournisseur::TYPE_DEPOSIT." AND ffd.product_type != 9 ";
$sql .= "AND DATE_FORMAT(ff.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".$projet_id." AND ff.entity = ".$entity." ";
$sql .= "ORDER BY ff.ref ASC";
$seen = array();
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
if (!$this->isCotraitanceAccount($obj->acc) && strpos($obj->acc, '6') === 0 && !isset($seen[$obj->rowid])) {
$seen[$obj->rowid] = true;
$items[] = array('label' => $obj->ref, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$obj->rowid);
}
}
}
} elseif ($type === 'cpt_faf') {
$sql = "SELECT DISTINCT bk.piece_num, bk.doc_ref, bk.numero_compte ";
$sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping bk ";
$sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON ff.rowid = bk.fk_doc ";
$sql .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql .= "WHERE bk.doc_type = 'supplier_invoice' AND DATE_FORMAT(ff.datef, '%Y-%m') = '".$mois_esc."' AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".$projet_id." AND bk.entity = ".$entity." ";
$sql .= "ORDER BY bk.piece_num ASC";
$seen = array();
$res = $this->db->query($sql);
if ($res) {
while ($obj = $this->db->fetch_object($res)) {
if (!$this->isCotraitanceAccount($obj->numero_compte) && strpos($obj->numero_compte, '6') === 0 && !isset($seen[$obj->piece_num])) {
$seen[$obj->piece_num] = true;
$items[] = array('label' => 'Écriture #'.$obj->piece_num.' ('.$obj->doc_ref.')', 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$obj->piece_num);
}
}
}
}
return $items;
}
}