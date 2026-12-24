<?php

class AnalyseChantierDispatch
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
     * Retourne les options de tâches d'un projet pour les listes déroulantes
     */
    public function getProjectTasksOptions($project_id, $empty_label = '-- À ventiler --')
    {
        $options = array(
            0  => $empty_label,
            -1 => 'Affecter au Projet uniquement (Hors tâche)'
        );
        if ((int) $project_id <= 0) {
            return $options;
        }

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
     * Instancie l'objet ligne Dolibarr approprié selon le type d'extrafield
     */
    private function createLineObject($line_type)
    {
        if ($line_type === 'propaldet' || $line_type === 'propaldet_extrafields') {
            return new PropaleLigne($this->db);
        }
        if ($line_type === 'facturedet' || $line_type === 'facturedet_extrafields') {
            return new FactureLigne($this->db);
        }
        if ($line_type === 'facture_fourn_det' || $line_type === 'facture_fourn_det_extrafields') {
            return new SupplierInvoiceLine($this->db);
        }
        return null;
    }

    /**
     * Enregistre les liaisons linktask via les objets natifs Dolibarr (insertExtraFields)
     */
    public function saveExtrafieldLinks($line_type, $links, $ignore_zero = false)
    {
        if (!is_array($links)) {
            return 0;
        }
        $updated = 0;

        $this->db->begin();
        foreach ($links as $line_id => $task_id) {
            $line_id = (int) $line_id;
            $task_id = (int) $task_id;
            if ($ignore_zero && $task_id === 0) {
                continue;
            }

            $lineObj = $this->createLineObject($line_type);
            if ($lineObj && $lineObj->fetch($line_id) > 0) {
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
     * Construit un objet ligne de devis enrichi (produit + extrafield)
     */
    private function buildPropalLineItem($propal, $pl, &$prod_cache)
    {
        if (!in_array((int) $pl->product_type, array(0, 1))) {
            return null;
        }

        $acc_num = $this->parent->resolveLineAccountNumber($pl, 'sell');
        if ($this->parent->getFacSpecialType($acc_num) !== null) {
            return null;
        }

        $prod_ref   = '';
        $prod_label = '';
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

        return $obj;
    }

    /**
     * Retourne les lignes de devis d'un projet (hors comptes spéciaux)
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
                        $item = $this->buildPropalLineItem($propal, $pl, $prod_cache);
                        if ($item !== null) {
                            $lines[] = $item;
                        }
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
     * Comptage des lignes de devis non ventilées par projet
     */
    public function getUnassignedPropalCounts($project_id = 0)
    {
        $counts = array();
        $projects = $this->parent->getEntityProjects($project_id);

        foreach ($projects as $pid => $proj) {
            $lines = $this->getPropalLinesByProject($pid);
            foreach ($lines as $l) {
                if ((int) $l->raw_linktask === 0) {
                    if (!isset($counts[$pid])) {
                        $counts[$pid] = 0;
                    }
                    $counts[$pid]++;
                }
            }
        }
        return $counts;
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
                if ($this->parent->getFacSpecialType($acc) !== null || strpos($acc, '7') !== 0) {
                    continue;
                }
                $obj->net_ht = $this->parent->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
                $orphans[] = $obj;
            }
        }
        return $orphans;
    }

    /**
     * Lignes FAF d'un projet pour tabs/faf_taches.php (hors cotraitance)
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
                if ($this->parent->isCotraitanceAccount($acc) || strpos($acc, '6') !== 0) {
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
}
