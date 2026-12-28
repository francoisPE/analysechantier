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
        $ptype          = (int) $pl->product_type;
        $scode          = (int) ($pl->special_code ?? 0);
        $qty_val        = (float) $pl->qty;
        $subtotal_scode = getDolGlobalInt('SUBTOTAL_SPECIAL_CODE', 104777);

        // Conserve les produits/services (0, 1) et uniquement les lignes de Titre (product_type = 9 avec qty > 0)
        // Écarte les sous-totaux (qty < 0) et les sauts de page (qty == 0 ou special_code == 1790)
        $is_valid_title = ($ptype === 9 && $qty_val > 0 && $scode !== 1790 && ($scode === 0 || $scode === $subtotal_scode));
        if (!in_array($ptype, array(0, 1), true) && !$is_valid_title) {
            return null;
        }

        $acc_num = '';
        if ($ptype !== 9) {
            $acc_num = $this->parent->resolveLineAccountNumber($pl, 'sell');
            if ($this->parent->getFacSpecialType($acc_num) !== null) {
                return null;
            }
        }

        $prod_ref   = '';
        $prod_label = '';
        if ($ptype !== 9 && (int) $pl->fk_product > 0) {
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

        $obj                    = new stdClass();
        $obj->propal_id         = (int) $propal->id;
        $obj->propal_ref        = (string) $propal->ref;
        $obj->propal_ref_client = (string) ($propal->ref_client ?? '');
        $obj->datep             = $propal->date;
        $obj->fk_statut         = (int) $propal->statut;
        $obj->propal_statut     = (int) $propal->statut;
        $obj->propal_total_ht   = (float) $propal->total_ht;
        $obj->propaldet_id      = (int) $pl->id;
        $obj->rang              = (int) $pl->rang;
        $obj->product_type      = $ptype;
        $obj->special_code      = $scode;
        $obj->line_label        = (string) ($pl->label ?? '');
        $obj->description       = (string) ($pl->desc ?? '');
        $obj->qty               = (float) $pl->qty;
        $obj->subprice          = (float) $pl->subprice;
        $obj->total_ht          = (float) $pl->total_ht;
        $obj->prod_ref          = $prod_ref;
        $obj->prod_label        = $prod_label;
        $obj->account_number    = $acc_num;
        $obj->raw_linktask      = (int) ($pl->array_options['options_linktask'] ?? 0);

        return $obj;
    }

    /** @return stdClass[] */
    public function getPropalLinesByProject(int $project_id): array
    {
        $lines = array();
        $project = new Project($this->db);
        if ($project->fetch($project_id) <= 0) {
            return $lines;
        }
        $project_socid = (int) $project->socid;
        if ($project_socid <= 0) {
            return $lines;
        }

        $propals = $project->get_element_list('propal', 'propal');
        if (!is_array($propals)) {
            return $lines;
        }

        static $prod_cache = array();
        foreach ($propals as $propal_id) {
            $propal = new Propal($this->db);
            if ($propal->fetch((int) $propal_id) > 0) {
                // Écarte les devis adressés à un autre tiers que celui du projet
                if ((int) $propal->socid !== $project_socid) {
                    continue;
                }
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
    /**
     * Charge la matrice des documents du projet séparée entre le tiers du projet et les tiers différents (regroupés par tiers)
     * @return array{
     *     propals_main: Propal[],
     *     factures_main: Facture[],
     *     other_tiers: array<int, array{name: string, propals: Propal[], factures: Facture[]}>,
     *     commandes: Commande[],
     *     links_propal_cde: array<string, bool>,
     *     links_fac_cde: array<string, bool>
     * }
     */
    public function getProjectDocumentsMatrix(int $project_id): array
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

        $propals_main     = array();
        $factures_main    = array();
        $other_tiers      = array();
        $commandes        = array();
        $links_propal_cde = array();
        $links_fac_cde    = array();

        $proj = new Project($this->db);
        if ($proj->fetch($project_id) <= 0) {
            return compact('propals_main', 'factures_main', 'other_tiers', 'commandes', 'links_propal_cde', 'links_fac_cde');
        }
        $project_socid = (int) $proj->socid;
        $soc_cache     = array();

        $ensureOtherTier = function (int $socid) use (&$other_tiers, &$soc_cache): void {
            if (!isset($other_tiers[$socid])) {
                if ($socid > 0 && !isset($soc_cache[$socid])) {
                    $soc = new Societe($this->db);
                    $soc_cache[$socid] = ($soc->fetch($socid) > 0) ? (string) $soc->name : 'Tiers #'.$socid;
                }
                $other_tiers[$socid] = array(
                    'name'     => ($socid > 0) ? $soc_cache[$socid] : 'Sans tiers',
                    'propals'  => array(),
                    'factures' => array(),
                );
            }
        };

        // 1. Devis du projet
        $prop_ids = $proj->get_element_list('propal', 'propal');
        if (is_array($prop_ids)) {
            $all_props = array();
            foreach ($prop_ids as $pid) {
                $p = new Propal($this->db);
                if ($p->fetch((int) $pid) > 0) { $all_props[(int) $p->id] = $p; }
            }
            uasort($all_props, static fn(Propal $a, Propal $b): int => strcmp((string) $a->ref, (string) $b->ref));

            foreach ($all_props as $pid => $p) {
                $p_socid = (int) $p->socid;
                if ($project_socid > 0 && $p_socid === $project_socid) {
                    $propals_main[$pid] = $p;
                } else {
                    $ensureOtherTier($p_socid);
                    $other_tiers[$p_socid]['propals'][$pid] = $p;
                }
            }
        }

        // 2. OS (Commandes clients) du projet
        $cde_ids = $proj->get_element_list('commande', 'commande');
        if (is_array($cde_ids)) {
            foreach ($cde_ids as $cid) {
                $c = new Commande($this->db);
                if ($c->fetch((int) $cid) > 0) {
                    $commandes[(int) $c->id] = $c;
                    $c->fetchObjectLinked();
                    foreach (($c->linkedObjects['propal'] ?? array()) as $linked_p) {
                        $links_propal_cde[((int) $linked_p->id).'_'.((int) $c->id)] = true;
                    }
                    foreach (($c->linkedObjects['facture'] ?? array()) as $linked_f) {
                        $links_fac_cde[((int) $linked_f->id).'_'.((int) $c->id)] = true;
                    }
                }
            }
        }
        uasort($commandes, static fn(Commande $a, Commande $b): int => strcmp((string) $a->ref, (string) $b->ref));

        // 3. Factures clients du projet
        $fac_ids = $proj->get_element_list('facture', 'facture');
        if (is_array($fac_ids)) {
            $all_facs = array();
            foreach ($fac_ids as $fid) {
                $f = new Facture($this->db);
                if ($f->fetch((int) $fid) > 0) { $all_facs[(int) $f->id] = $f; }
            }
            uasort($all_facs, static fn(Facture $a, Facture $b): int => ($a->date <=> $b->date) ?: strcmp((string) $a->ref, (string) $b->ref));

            foreach ($all_facs as $fid => $f) {
                $f_socid = (int) $f->socid;
                if ($project_socid > 0 && $f_socid === $project_socid) {
                    $factures_main[$fid] = $f;
                } else {
                    $ensureOtherTier($f_socid);
                    $other_tiers[$f_socid]['factures'][$fid] = $f;
                }
            }
        }

        uasort($other_tiers, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return compact('propals_main', 'factures_main', 'other_tiers', 'commandes', 'links_propal_cde', 'links_fac_cde');
    }

    /**
     * Ajoute ou supprime un lien natif Dolibarr entre un Devis/Facture et une Commande (OS)
     */
    public function toggleDocumentLink(string $doc_type, int $doc_id, int $cde_id, bool $should_link): bool
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

        $cde = new Commande($this->db);
        if ($cde->fetch($cde_id) <= 0) { return false; }

        if ($doc_type === 'propal') {
            $doc = new Propal($this->db);
            if ($doc->fetch($doc_id) <= 0) { return false; }
            if ($should_link) {
                return ($doc->add_object_linked('commande', $cde_id) > 0);
            }
            $doc->deleteObjectLinked(0, '', $cde_id, 'commande');
            $cde->deleteObjectLinked($doc_id, 'propal', 0, '');
            return true;
        }

        if ($doc_type === 'facture') {
            $doc = new Facture($this->db);
            if ($doc->fetch($doc_id) <= 0) { return false; }
            if ($should_link) {
                return ($cde->add_object_linked('facture', $doc_id) > 0);
            }
            $cde->deleteObjectLinked(0, '', $doc_id, 'facture');
            $doc->deleteObjectLinked($cde_id, 'commande', 0, '');
            return true;
        }

        return false;
    }
    /**
     * Crée une tâche projet à la volée (nom, description, date début, date fin) via la classe native Task
     */
    public function createQuickProjectTask(int $project_id, string $label, string $description = '', ?int $date_start = null, ?int $date_end = null): int
    {
        global $user, $conf;
        require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
        require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';

        $label = trim($label);
        if ($project_id <= 0 || $label === '') {
            return -1;
        }

        $task = new Task($this->db);
        $defaultref = '';
        $obj = empty($conf->global->PROJECT_TASK_ADDON) ? 'mod_task_simple' : $conf->global->PROJECT_TASK_ADDON;
        if (!empty($obj) && is_readable(DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$obj.'.php')) {
            require_once DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$obj.'.php';
            $modTask = new $obj();
            $defaultref = $modTask->getNextValue(null, $task);
        }
        if (empty($defaultref) || $defaultref === '-1') {
            $defaultref = 'TK'.dol_print_date(dol_now(), '%y%m%d%H%M%S');
        }

        $task->fk_project     = $project_id;
        $task->ref            = $defaultref;
        $task->label          = $label;
        $task->description    = trim($description);
        $task->date_start     = $date_start;
        $task->date_end       = $date_end;
        $task->fk_task_parent = 0;

        $res = $task->create($user);
        return ($res > 0) ? (int) $task->id : -1;
    }
}

