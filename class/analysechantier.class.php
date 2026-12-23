<?php
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
if (file_exists(DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php')) {
    require_once DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php';
}

class AnalyseChantier
{
    public $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * 1. Retourne le seuil de tolérance d'écart configuré dans setup.php
     */
    public function getSeuilEcart()
    {
        return (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '')
            ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART')
            : 0.01;
    }

    /**
     * 2. Parse une liste de préfixes de comptes séparés par des virgules
     */
    public function getAccountPrefixes($const_name, $default = '')
    {
        $raw = (getDolGlobalString($const_name) !== '') ? getDolGlobalString($const_name) : $default;
        if (empty($raw)) return array();

        $prefixes = array();
        foreach (explode(',', $raw) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $prefixes[] = $p;
            }
        }
        return $prefixes;
    }

    /**
     * 3. Vérifie si un numéro de compte commence par l'un des préfixes donnés
     */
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

    /**
     * 4. Identifie le type spécial d'une ligne ('penalite', 'rg', 'cie', 'revision' ou null)
     */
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

    /**
     * 5. Vérifie si un compte fournisseur correspond à de la cotraitance
     */
    public function isCotraitanceAccount($account_number)
    {
        static $prefixes = null;
        if ($prefixes === null) {
            $prefixes = $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_COTRAITANCE', '7');
        }
        return $this->matchAccount($account_number, $prefixes);
    }

    /**
     * 6. Résout le numéro de compte comptable d'une ligne via AccountingAccount et Product
     */
    public function resolveLineAccountNumber($line, $side = 'sell')
    {
        static $acc_cache  = array();
        static $prod_cache = array();

        if (!empty($line->fk_code_ventilation) && (int) $line->fk_code_ventilation > 0) {
            $aid = (int) $line->fk_code_ventilation;
            if (!isset($acc_cache[$aid])) {
                $accObj = new AccountingAccount($this->db);
                $acc_cache[$aid] = ($accObj->fetch($aid) > 0) ? $accObj->account_number : '';
            }
            if (!empty($acc_cache[$aid])) {
                return $acc_cache[$aid];
            }
        }

        if (!empty($line->fk_product) && (int) $line->fk_product > 0) {
            $pid = (int) $line->fk_product;
            if (!isset($prod_cache[$pid])) {
                $prod = new Product($this->db);
                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
            }
            if ($prod_cache[$pid]) {
                $code = ($side === 'sell') ? $prod_cache[$pid]->accountancy_code_sell : $prod_cache[$pid]->accountancy_code_buy;
                if (!empty($code)) {
                    return $code;
                }
            }
        }

        return ($side === 'sell') ? '700000' : '600000';
    }

    /**
     * 7. Liste les projets autorisés de l'entité via Project::getProjectsAuthorizedForUser()
     */
    public function getEntityProjects($project_id = 0)
    {
        global $user;
        $list = array();
        if ((int) $project_id > 0) {
            $p = new Project($this->db);
            if ($p->fetch((int) $project_id) > 0) {
                $list[(int) $p->id] = $p;
            }
            return $list;
        }

        $p_static = new Project($this->db);
        $ids = $p_static->getProjectsAuthorizedForUser($user, 0, 1);
        if (is_array($ids)) {
            foreach ($ids as $pid) {
                $p = new Project($this->db);
                if ($p->fetch((int) $pid) > 0) {
                    $list[(int) $p->id] = $p;
                }
            }
        }
        return $list;
    }

    /**
     * 8. Calcule le montant net HT d'une ligne de situation via FactureLigne::get_prev_progress()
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
     * 9. Retourne les options de tâches d'un projet via Task::getTasksArray()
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
     * 10. Enregistre les extrafields linktask via les objets natifs Dolibarr (insertExtraFields)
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
     * 11. Retourne les lignes de devis d'un projet via Project::getElementList() et Propal::fetch_lines()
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
                        if (!in_array((int) $pl->product_type, array(0, 1))) {
                            continue;
                        }

                        $prod_ref = '';
                        $prod_label = '';
                        $acc_num = $this->resolveLineAccountNumber($pl, 'sell');

                        if ((int) $pl->fk_product > 0) {
                            $pid = (int) $pl->fk_product;
                            if (!isset($prod_cache[$pid])) {
                                $prod = new Product($this->db);
                                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
                            }
                            if ($prod_cache[$pid]) {
                                $prod_ref   = $prod_cache[$pid]->ref;
                                $prod_label = $prod_cache[$pid]->label;
                            }
                        }

                        if ($this->getFacSpecialType($acc_num) !== null) {
                            continue;
                        }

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
     * 12. Comptage des lignes de devis non ventilées par projet
     */
    public function getUnassignedPropalCounts($project_id = 0)
    {
        $counts = array();
        $projects = $this->getEntityProjects($project_id);

        foreach ($projects as $pid => $proj) {
            $lines = $this->getPropalLinesByProject($pid);
            foreach ($lines as $l) {
                if ((int) $l->raw_linktask === 0) {
                    if (!isset($counts[$pid])) $counts[$pid] = 0;
                    $counts[$pid]++;
                }
            }
        }
        return $counts;
    }

    /**
     * 13. Lignes orphelines FAC pour tabs/orphelins.php (hors comptes spéciaux)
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
     * 14. Lignes FAF d'un projet via SupplierInvoiceLine (hors cotraitance)
     */
    public function getFafLinesByProject($project_id)
    {
        global $conf;
        $lines = array();
        $sql = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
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
     * 15. Détail cliquable des pièces/écritures pour le tooltip de tabs/controle.php
     */

    /**
     * 15. Détail cliquable des pièces/écritures pour le tooltip de tabs/controle.php
     */
    public function getControleDetails($type, $projet_id, $mois)
    {
        $items = array();
        $projet_id = (int) $projet_id;
        if ($projet_id <= 0) return $items;

        $proj = new Project($this->db);
        if ($proj->fetch($projet_id) <= 0) return $items;

        if ($type === 'tab_fac') {
            $fac_ids = $proj->getElementList('facture', 'facture');
            if (is_array($fac_ids)) {
                foreach ($fac_ids as $fid) {
                    $fac = new Facture($this->db);
                    if ($fac->fetch((int) $fid) > 0 && $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type !== Facture::TYPE_DEPOSIT && dol_print_date($fac->date, '%Y-%m') === $mois) {
                        $fac->fetch_lines();
                        foreach ($fac->lines as $l) {
                            if (!in_array((int) $l->product_type, array(0, 1))) continue;
                            $acc = $this->resolveLineAccountNumber($l, 'sell');
                            if ($this->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                                $items[] = array('label' => $fac->ref, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                                break;
                            }
                        }
                    }
                }
            }

            $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
            if (is_array($faf_ids)) {
                foreach ($faf_ids as $ffid) {
                    $faf = new FactureFournisseur($this->db);
                    if ($faf->fetch((int) $ffid) > 0 && $faf->statut > FactureFournisseur::STATUS_DRAFT && (int) $faf->type !== FactureFournisseur::TYPE_DEPOSIT && dol_print_date($faf->date, '%Y-%m') === $mois) {
                        $faf->fetch_lines();
                        foreach ($faf->lines as $l) {
                            if ((int) $l->product_type === 9) continue;
                            $acc = $this->resolveLineAccountNumber($l, 'buy');
                            if ($this->isCotraitanceAccount($acc)) {
                                $items[] = array('label' => $faf->ref.' (Cotraitance)', 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id);
                                break;
                            }
                        }
                    }
                }
            }
        } elseif ($type === 'tab_faf') {
            $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
            if (is_array($faf_ids)) {
                foreach ($faf_ids as $ffid) {
                    $faf = new FactureFournisseur($this->db);
                    if ($faf->fetch((int) $ffid) > 0 && $faf->statut > FactureFournisseur::STATUS_DRAFT && (int) $faf->type !== FactureFournisseur::TYPE_DEPOSIT && dol_print_date($faf->date, '%Y-%m') === $mois) {
                        $faf->fetch_lines();
                        foreach ($faf->lines as $l) {
                            if ((int) $l->product_type === 9) continue;
                            $acc = $this->resolveLineAccountNumber($l, 'buy');
                            if (!$this->isCotraitanceAccount($acc) && strpos($acc, '6') === 0) {
                                $items[] = array('label' => $faf->ref, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id);
                                break;
                            }
                        }
                    }
                }
            }
        } elseif (($type === 'cpt_fac' || $type === 'cpt_faf') && class_exists('BookKeeping')) {
            $seen_pieces = array();

            if ($type === 'cpt_fac') {
                $fac_ids = $proj->getElementList('facture', 'facture');
                if (is_array($fac_ids)) {
                    foreach ($fac_ids as $fid) {
                        $fac = new Facture($this->db);
                        if ($fac->fetch((int) $fid) > 0 && dol_print_date($fac->date, '%Y-%m') === $mois) {
                            $bk = new BookKeeping($this->db);
                            $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'customer_invoice', 't.fk_doc' => (int) $fac->id));
                            foreach ($bk->lines as $bkl) {
                                if ($this->getFacSpecialType($bkl->numero_compte) === null && strpos($bkl->numero_compte, '7') === 0 && !isset($seen_pieces[$bkl->piece_num])) {
                                    $seen_pieces[$bkl->piece_num] = true;
                                    $items[] = array('label' => 'Écriture #'.$bkl->piece_num.' ('.$bkl->doc_ref.')', 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$bkl->piece_num);
                                }
                            }
                        }
                    }
                }
            }

            $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
            if (is_array($faf_ids)) {
                foreach ($faf_ids as $ffid) {
                    $faf = new FactureFournisseur($this->db);
                    if ($faf->fetch((int) $ffid) > 0 && dol_print_date($faf->date, '%Y-%m') === $mois) {
                        $bk = new BookKeeping($this->db);
                        $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'supplier_invoice', 't.fk_doc' => (int) $faf->id));
                        foreach ($bk->lines as $bkl) {
                            $match = ($type === 'cpt_fac')
                                ? $this->isCotraitanceAccount($bkl->numero_compte)
                                : (!$this->isCotraitanceAccount($bkl->numero_compte) && strpos($bkl->numero_compte, '6') === 0);
                            if ($match && !isset($seen_pieces[$bkl->piece_num])) {
                                $seen_pieces[$bkl->piece_num] = true;
                                $items[] = array('label' => 'Écriture #'.$bkl->piece_num.' ('.$bkl->doc_ref.')', 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$bkl->piece_num);
                            }
                        }
                    }
                }
            }
        }

        return $items;
    }

    /**
     * 16. Enregistre les montants "Reste à faire" (llx_facture_fourn_tobedone) par tâche et produit/CIE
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
    /**
     * 17. Source de vérité unique consolidant Ventes, Comptes spéciaux, Cotraitance, Achats et Contrôle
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
     * 18. Rapport glissant chronologique (mois n-X .. mois n) pour tabs/index.php
     */
    public function getRollingMonthsReport($end_ym, $nb_prev_months = 6, $project_id = 0)
    {
        global $conf;

        $nb_prev_months = max(0, min(24, (int) $nb_prev_months));
        $project_id = (int) $project_id;

        if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
            $end_ym = dol_print_date(dol_now(), '%Y-%m');
        }

        $months = array();
        list($y_end, $m_end) = explode('-', $end_ym);
        $base_ts = dol_mktime(12, 0, 0, (int) $m_end, 1, (int) $y_end);

        for ($i = $nb_prev_months; $i >= 0; $i--) {
            $ts = strtotime('-'.$i.' months', $base_ts);
            $months[] = date('Y-m', $ts);
        }

        $start_ym = $months[0];
        $months_set = array_flip($months);

        $years_needed = array_unique(array_map(function($ym) { return (int) substr($ym, 0, 4); }, $months));
        $alerts_map = array();
        $has_compta = false;
        foreach ($years_needed as $yr) {
            $cons = $this->getConsolidatedData($yr, $project_id);
            if ($cons['has_compta']) $has_compta = true;
            foreach ($cons['projets'] as $pid_c => $p_c) {
                foreach ($p_c['months'] as $ym_c => $m_c) {
                    if (isset($months_set[$ym_c])) {
                        $alerts_map[$pid_c][$ym_c] = $m_c;
                    }
                }
            }
        }

        $initBlock = function() use ($months) {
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
        };

        $synthese = $initBlock();
        $projets  = array();
        $all_faf_products = array();

        $ensureProjet = function($pid, $ref, $titre) use (&$projets, $initBlock) {
            if (!isset($projets[$pid])) {
                $projets[$pid] = array(
                    'id'    => $pid,
                    'ref'   => $ref ?: 'SANS-PROJ',
                    'titre' => $titre ?: 'Sans projet rattaché',
                    'data'  => $initBlock()
                );
            }
        };

        $addFafProduct = function(&$block, $prod_key, $prod_label, $ym, $amount) use ($months, &$all_faf_products) {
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
        };

        $sql_fac = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql_fac .= "WHERE v.mois >= '".$this->db->escape($start_ym)."' AND v.mois <= '".$this->db->escape($end_ym)."' ";
        $sql_fac .= "AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql_fac .= "AND v.projet = ".$project_id." ";

        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $ym = $obj->mois;
                if (!isset($months_set[$ym])) continue;

                $pid = (int) $obj->projet;
                $net = $this->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
                $acc = (string) $obj->account_number;

                $ensureProjet($pid, $obj->projet_ref, $obj->projet_titre);

                $special = $this->getFacSpecialType($acc);
                if ($special !== null) {
                    $synthese[$special][$ym] += $net;
                    $projets[$pid]['data'][$special][$ym] += $net;
                    continue;
                }

                if (strpos($acc, '7') !== 0) continue;

                if ($obj->statut_lien !== 'ORPHELIN') {
                    $synthese['fac'][$ym] += $net;
                    $projets[$pid]['data']['fac'][$ym] += $net;
                }
            }
        }

        $sql_faf = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql_faf .= "WHERE v.mois >= '".$this->db->escape($start_ym)."' AND v.mois <= '".$this->db->escape($end_ym)."' ";
        $sql_faf .= "AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) $sql_faf .= "AND v.projet = ".$project_id." ";

        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $ym = $obj->mois;
                if (!isset($months_set[$ym])) continue;

                $pid = (int) $obj->projet;
                $net = (float) $obj->total_ht;
                $acc = (string) $obj->account_number;

                $ensureProjet($pid, $obj->projet_ref, $obj->projet_titre);

                if ($this->isCotraitanceAccount($acc)) {
                    if ($obj->statut_lien !== 'ORPHELIN') {
                        $synthese['fac'][$ym] -= $net;
                        $projets[$pid]['data']['fac'][$ym] -= $net;
                    }
                    continue;
                }

                if ($this->getFacSpecialType($acc) === 'cie') {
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

                $addFafProduct($synthese, $prod_key, $prod_label, $ym, $net);
                $addFafProduct($projets[$pid]['data'], $prod_key, $prod_label, $ym, $net);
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

     * 19. Données complètes (Complet + Par tâche + Heures + Devis + Reste à faire) pour tabs/projet_recap.php
     */
    public function getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months = 6)
    {
        global $conf;

        $project_id = (int) $project_id;
        $entity = (int) $conf->entity;
        $nb_prev_months = max(0, min(24, (int) $nb_prev_months));

        if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
            $end_ym = dol_print_date(dol_now(), '%Y-%m');
        }

        // Liste ordonnée : [mois n, mois n-1, ..., mois n-X]
        $months = array();
        list($y_end, $m_end) = explode('-', $end_ym);
        $base_ts = dol_mktime(12, 0, 0, (int) $m_end, 1, (int) $y_end);
        for ($i = 0; $i <= $nb_prev_months; $i++) {
            $months[] = date('Y-m', strtotime('-'.$i.' months', $base_ts));
        }
        $oldest_displayed_ym = end($months);
        $months_set = array_flip($months);

        // 1. Chargement des tâches du projet via Task::getTasksArray()
        $tasks_list = array();
        $task_static = new Task($this->db);
        $raw_tasks = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) {
                $tasks_list[(int) $t->id] = $t->ref.' - '.$t->label;
            }
        }
        $tasks_list[-1] = 'Hors tâche (Affecté au projet uniquement)';

        // 2. Chargement des "Reste à faire" enregistrés dans llx_facture_fourn_tobedone
        $raf_saved = array();
        $sql_raf = "SELECT fk_task, prod_key, amount_ht FROM ".MAIN_DB_PREFIX."facture_fourn_tobedone ";
        $sql_raf .= "WHERE entity = ".$entity." AND fk_projet = ".$project_id;
        $res_raf = $this->db->query($sql_raf);
        if ($res_raf) {
            while ($obj = $this->db->fetch_object($res_raf)) {
                $raf_saved[(int) $obj->fk_task][$obj->prod_key] = (float) $obj->amount_ht;
            }
        }

        $initTimeBuckets = function() use ($months) {
            return array(
                'cumul_total' => 0.0,
                'months'      => array_fill_keys($months, 0.0),
                'avant_debut' => 0.0
            );
        };

        $initRow = function($label) use ($months) {
            return array(
                'label'       => $label,
                'raf'         => 0.0,
                'acompte'     => 0.0,
                'brouillon'   => 0.0,
                'cumul_total' => 0.0,
                'months'      => array_fill_keys($months, 0.0),
                'avant_debut' => 0.0
            );
        };

        $heures_complet = $initTimeBuckets();
        $heures_by_task = array();
        foreach ($tasks_list as $tid => $tlabel) {
            $heures_by_task[$tid] = $initTimeBuckets();
        }

        // 3. Chargement des heures passées via Task::fetchTimeSpent()
        foreach ($tasks_list as $tid => $tlabel) {
            if ($tid <= 0) continue;
            $tObj = new Task($this->db);
            if ($tObj->fetch($tid) > 0) {
                $times = $tObj->fetchTimeSpent();
                if (is_array($times)) {
                    foreach ($times as $ts) {
                        $t_date = is_object($ts) ? $ts->task_date : $ts['task_date'];
                        $t_dur  = is_object($ts) ? $ts->task_duration : $ts['task_duration'];
                        $h = ((float) $t_dur) / 3600.0;
                        $ym_t = dol_print_date($t_date, '%Y-%m');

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
        }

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

        // 4. Factures Fournisseurs du projet (Validées, Acomptes non utilisés, Brouillons)
        $proj = new Project($this->db);
        if ($proj->fetch($project_id) > 0) {
            $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
            if (is_array($faf_ids)) {
                $prod_cache = array();
                foreach ($faf_ids as $ffid) {
                    $faf = new FactureFournisseur($this->db);
                    if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->statut === FactureFournisseur::STATUS_ABANDONED) {
                        continue;
                    }
                    $faf->fetch_lines();
                    $ym = dol_print_date($faf->date, '%Y-%m');

                    $is_draft   = ((int) $faf->statut === FactureFournisseur::STATUS_DRAFT);
                    $is_deposit = ((int) $faf->type === FactureFournisseur::TYPE_DEPOSIT);

                    $ratio_unused = 1.0;
                    if ($is_deposit && !$is_draft && (float) $faf->total_ttc > 0) {
                        require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
                        $disc = new DiscountAbsolute($this->db);
                        $avail_ttc = $disc->getAvailableDiscounts($faf->thirdparty, '', 'fk_invoice_supplier_source = '.((int) $faf->id));
                        $ratio_unused = max(0.0, min(1.0, ((float) $avail_ttc) / ((float) $faf->total_ttc)));
                    }

                    foreach ($faf->lines as $l) {
                        if ((int) $l->product_type === 9) continue;
                        $acc = $this->resolveLineAccountNumber($l, 'buy');
                        if ($this->isCotraitanceAccount($acc)) continue;

                        $l->fetch_optionals();
                        $tid = isset($l->array_options['options_linktask']) ? (int) $l->array_options['options_linktask'] : 0;
                        if ($tid === 0) $tid = (count($tasks_list) === 2) ? array_key_first($tasks_list) : -1;

                        $bucket = 'valide';
                        $amount_line = (float) $l->total_ht;
                        if ($is_draft) {
                            $bucket = 'brouillon';
                        } elseif ($is_deposit) {
                            $bucket = 'acompte';
                            $amount_line = round($amount_line * $ratio_unused, 2);
                        }

                        if ($this->getFacSpecialType($acc) === 'cie') {
                            $addVal($tid, 'Z_CIE', 'CIE', $ym, $amount_line, $bucket);
                        } elseif (strpos($acc, '6') === 0) {
                            if ((int) $l->fk_product > 0) {
                                $pid_p = (int) $l->fk_product;
                                if (!isset($prod_cache[$pid_p])) {
                                    $pr = new Product($this->db);
                                    $prod_cache[$pid_p] = ($pr->fetch($pid_p) > 0) ? trim($pr->ref.' - '.$pr->label) : 'Produit #'.$pid_p;
                                }
                                $pkey = 'P_'.$pid_p;
                                $plabel = $prod_cache[$pid_p];
                            } else {
                                $pkey = 'P_LIBRE';
                                $plabel = 'Achats sans produit associé';
                            }
                            $addVal($tid, $pkey, $plabel, $ym, $amount_line, $bucket);
                        }
                    }
                }
            }

            // 5. CIE validés provenant des Factures Clients du projet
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
                        $acc = $this->resolveLineAccountNumber($l, 'sell');
                        if ($this->getFacSpecialType($acc) === 'cie') {
                            $l->fetch_optionals();
                            $tid = isset($l->array_options['options_linktask']) ? (int) $l->array_options['options_linktask'] : 0;
                            if ($tid === 0) $tid = (count($tasks_list) === 2) ? array_key_first($tasks_list) : -1;
                            $net = $this->getNetLineTotalHT($l->id, $fac->type, $l->total_ht);
                            $addVal($tid, 'Z_CIE', 'CIE', $ym, $net, 'valide');
                        }
                    }
                }
            }
        }

        // 6. Garantie d'affichage de toutes les rubriques sur chaque tâche & somme des RAF dans Complet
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

        // 7. Chargement des lignes de devis du projet (non affectées vs par tâche)
        $all_propal_lines = $this->getPropalLinesByProject($project_id);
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
                if (!isset($devis_by_task[$lt])) $devis_by_task[$lt] = array();
                $devis_by_task[$lt][] = $pl;
            }
        }

        return array(
            'months'           => $months,
            'catalog'          => $catalog,
            'complet'          => $complet,
            'heures_complet'   => $heures_complet,
            'tasks_list'       => $tasks_list,
            'by_task'          => $by_task,
            'heures_by_task'   => $heures_by_task,
            'devis_unassigned' => $devis_unassigned,
            'devis_by_task'    => $devis_by_task
        );
    }
}
