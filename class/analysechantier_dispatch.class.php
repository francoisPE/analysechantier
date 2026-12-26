<?php

class AnalyseChantierDispatch
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent) { $this->db = $parent->db; }

    /** @return array<int, string> */
    public function getProjectTasksOptions(int $project_id, string $empty_label = '-- À ventiler --'): array
    {
        $options = array(0 => $empty_label, -1 => 'Affecter au Projet uniquement (Hors tâche)');
        if ($project_id <= 0) { return $options; }
        $task_static = new Task($this->db);
        $tasks = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($tasks)) {
            foreach ($tasks as $t) { $options[(int) $t->id] = $t->ref.' - '.$t->label; }
        }
        return $options;
    }

    private function createLineObject(string $line_type): PropaleLigne|FactureLigne|SupplierInvoiceLine|null
    {
        return match ($line_type) {
            'propaldet', 'propaldet_extrafields'                 => new PropaleLigne($this->db),
            'facturedet', 'facturedet_extrafields'               => new FactureLigne($this->db),
            'facture_fourn_det', 'facture_fourn_det_extrafields' => new SupplierInvoiceLine($this->db),
            default                                              => null,
        };
    }

    public function saveExtrafieldLinks(string $line_type, array $links, bool $ignore_zero = false): int
    {
        $updated = 0;
        $this->db->begin();
        foreach ($links as $line_id => $task_id) {
            $line_id = (int) $line_id;
            $task_id = (int) $task_id;
            if ($ignore_zero && $task_id === 0) { continue; }
            $lineObj = $this->createLineObject($line_type);
            if ($lineObj !== null && $lineObj->fetch($line_id) > 0) {
                $lineObj->fetch_optionals();
                $current_val = (int) ($lineObj->array_options['options_linktask'] ?? 0);
                if ($current_val !== $task_id) {
                    $lineObj->array_options['options_linktask'] = ($task_id === 0) ? null : $task_id;
                    if ($lineObj->insertExtraFields() > 0) { $updated++; }
                }
            }
        }
        $this->db->commit();
        return $updated;
    }

    private function buildPropalLineItem(Propal $propal, PropaleLigne $pl, array &$prod_cache): ?stdClass
    {
        if (!in_array((int) $pl->product_type, array(0, 1), true)) { return null; }
        $acc_num = $this->parent->resolveLineAccountNumber($pl, 'sell');
        if ($this->parent->getFacSpecialType($acc_num) !== null) { return null; }

        $prod_ref = '';
        $prod_label = '';
        if ((int) $pl->fk_product > 0) {
            $pid = (int) $pl->fk_product;
            if (!isset($prod_cache[$pid])) {
                $prod = new Product($this->db);
                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
            }
            if ($prod_cache[$pid] !== null) {
                $prod_ref   = (string) $prod_cache[$pid]->ref;
                $prod_label = (string) $prod_cache[$pid]->label;
            }
        }
        $pl->fetch_optionals();
        $obj                 = new stdClass();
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
        $obj->raw_linktask   = (int) ($pl->array_options['options_linktask'] ?? 0);
        return $obj;
    }

    /** @return stdClass[] */
    public function getPropalLinesByProject(int $project_id): array
    {
        $lines = array();
        $project = new Project($this->db);
        if ($project->fetch($project_id) <= 0) { return $lines; }
        $propals = $project->getElementList('propal', 'propal');
        if (!is_array($propals)) { return $lines; }
        static $prod_cache = array();
        foreach ($propals as $propal_id) {
            $propal = new Propal($this->db);
            if ($propal->fetch((int) $propal_id) > 0) {
                $propal->fetch_lines();
                if (is_array($propal->lines)) {
                    foreach ($propal->lines as $pl) {
                        $item = $this->buildPropalLineItem($propal, $pl, $prod_cache);
                        if ($item !== null) { $lines[] = $item; }
                    }
                }
            }
        }
        usort($lines, static fn(stdClass $a, stdClass $b): int => ($a->datep <=> $b->datep) * -1 ?: strcmp((string) $b->propal_ref, (string) $a->propal_ref) ?: ($a->rang <=> $b->rang));
        return $lines;
    }

    /** @return array<int, int> */
    public function getUnassignedPropalCounts(int $project_id = 0): array
    {
        $counts = array();
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            foreach ($this->getPropalLinesByProject($pid) as $l) {
                if ((int) $l->raw_linktask === 0) { $counts[$pid] = ($counts[$pid] ?? 0) + 1; }
            }
        }
        return $counts;
    }

    /** @return stdClass[] */
    public function getOrphanLines(): array
    {
        global $conf;
        $orphans = array();
        $res = $this->db->query("SELECT * FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE statut_lien = 'ORPHELIN' AND entity = ".((int) $conf->entity)." ORDER BY datef DESC, fac_ref DESC, rang ASC");
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $acc = (string) $obj->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                $obj->net_ht = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
                $orphans[] = $obj;
            }
        }
        return $orphans;
    }

    /** @return stdClass[] */
    public function getFafLinesByProject(int $project_id): array
    {
        global $conf;
        $lines = array();
        $res = $this->db->query("SELECT v.* FROM ".MAIN_DB_PREFIX."an_fafdet_task v WHERE v.projet = ".$project_id." AND v.entity = ".((int) $conf->entity)." ORDER BY v.datef DESC, v.faf_ref DESC, v.rang ASC, v.fafdet ASC");
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $acc = (string) $obj->account_number;
                if ($this->parent->isCotraitanceAccount($acc) || !str_starts_with($acc, '6')) { continue; }
                $lineObj = new SupplierInvoiceLine($this->db);
                $raw_link = 0;
                if ($lineObj->fetch((int) $obj->fafdet) > 0) {
                    $lineObj->fetch_optionals();
                    $raw_link = (int) ($lineObj->array_options['options_linktask'] ?? 0);
                }
                $obj->raw_linktask = $raw_link;
                $lines[] = $obj;
            }
        }
        return $lines;
    }
}
