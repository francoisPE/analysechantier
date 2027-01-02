<?php

class AnalyseChantierDispatch
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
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
        if (empty($project_id) || $label === '') {
            return -1;
        }

        $task       = new Task($this->db);
        $defaultref = '';
        $obj        = empty($conf->global->PROJECT_TASK_ADDON) ? 'mod_task_simple' : $conf->global->PROJECT_TASK_ADDON;
        if (!empty($obj) && is_readable(DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$obj.'.php')) {
            require_once DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$obj.'.php';
            $modTask    = new $obj();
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

    private function buildPropalLineItem(Propal $propal, PropaleLigne $pl, array &$prod_cache): ?stdClass
    {
        $ptype          = (int) $pl->product_type;
        $scode          = (int) ($pl->special_code ?? 0);
        $qty_val        = (float) $pl->qty;
        $subtotal_scode = getDolGlobalInt('SUBTOTAL_SPECIAL_CODE', 104777);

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
        $obj->qty               = $qty_val;
        $obj->subprice          = (float) $pl->subprice;
        $obj->total_ht          = (float) $pl->total_ht;
        $obj->prod_ref          = $prod_ref;
        $obj->prod_label        = $prod_label;
        $obj->account_number    = $acc_num;
        $obj->raw_linktask      = (int) ($pl->array_options['options_linktask'] ?? 0);

        return $obj;
    }
    /**
     * Liste toutes les lignes de devis du tiers du projet (titres + sous-totaux ATM Subtotal + lignes de texte inclus, avec niveau d'indentation borné)
     * @return array<int, array<string, mixed>>
     */
    public function getPropalLinesByProject(int $project_id): array
    {
        global $conf;
        $grouped = array();
        if (empty($project_id)) {
            return $grouped;
        }

        $proj = new Project($this->db);
        if ($proj->fetch($project_id) <= 0) {
            return $grouped;
        }
        $proj_socid = (int) $proj->socid;
        $ent        = (int) $conf->entity;

        $sql  = "SELECT p.rowid AS propal_id, p.ref AS propal_ref, p.ref_client AS propal_ref_client, p.total_ht AS propal_total_ht, ";
        $sql .= "pd.rowid AS propaldet_id, pd.fk_product, pd.rang, pd.product_type, pd.special_code, ";
        $sql .= "pd.label AS line_label, pd.description, pd.qty, pd.subprice, pd.total_ht, ";
        $sql .= "prod.ref AS prod_ref, prod.label AS prod_label, ";
        $sql .= "COALESCE(pde.linktask, 0) AS current_linktask, ";
        $sql .= "COALESCE(pde.linksoustraitance, 0) AS current_linksoustraitance ";
        $sql .= "FROM ".MAIN_DB_PREFIX."propal p ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
        $sql .= "WHERE p.fk_projet = ".$project_id." AND p.entity = ".$ent." ";
        if ($proj_socid > 0) {
            $sql .= "AND p.fk_soc = ".$proj_socid." ";
        }
        $sql .= "AND (pd.product_type IN (0, 1) OR pd.product_type = 9 OR pd.special_code = 104777) ";
        $sql .= "ORDER BY p.ref ASC, pd.rang ASC, pd.rowid ASC";

        $res = $this->db->query($sql);
        if (!$res) {
            return $grouped;
        }

        $current_level = 0;
        $last_pid      = 0;

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->propal_id;
            if ($pid !== $last_pid) {
                $current_level = 0;
                $last_pid      = $pid;
            }

            if (!isset($grouped[$pid])) {
                $propal_obj = new Propal($this->db);
                $statut_txt = ($propal_obj->fetch($pid) > 0) ? $propal_obj->getLibStatut(2) : '';

                $grouped[$pid] = array(
                    'id'          => $pid,
                    'ref'         => (string) $obj->propal_ref,
                    'ref_client'  => (string) ($obj->propal_ref_client ?? ''),
                    'statut_html' => $statut_txt,
                    'total_ht'    => (float) $obj->propal_total_ht,
                    'lines'       => array(),
                );
            }

            $ptype       = (int) $obj->product_type;
            $scode       = (int) $obj->special_code;
            $fk_prod     = (int) ($obj->fk_product ?? 0);
            $qty_val     = (float) $obj->qty;
            $pu_val      = (float) $obj->subprice;
            $tot_val     = (float) $obj->total_ht;
            $raw_label   = trim((string) ($obj->line_label ?? ''));
            $raw_desc    = trim((string) ($obj->description ?? ''));
            $title_text  = ($raw_label !== '') ? $raw_label : $raw_desc;
            $desc_clean  = trim(strip_tags($title_text));
            $is_atm      = ($ptype === 9 || $scode === 104777);

            $is_subtotal = $is_atm && ($qty_val <= 0.0 || stripos($desc_clean, 'total') === 0);
            $is_title    = $is_atm && !$is_subtotal && ($qty_val >= 1.0 && $qty_val <= 9.0);
            $is_text     = !$is_title && !$is_subtotal && $fk_prod === 0 && abs($tot_val) < 0.0001 && (abs($qty_val) < 0.0001 || abs($pu_val) < 0.0001 || $is_atm);

            if ($is_title) {
                $lvl           = min(5, max(1, (int) round($qty_val)));
                $line_level    = $lvl - 1;
                $current_level = $lvl;
            } elseif ($is_subtotal) {
                $lvl           = min(5, max(1, (int) round(abs($qty_val))));
                $line_level    = max(0, $lvl - 1);
                $current_level = max(0, $line_level);
            } else {
                $line_level = min(5, max(0, $current_level));
            }

            $grouped[$pid]['lines'][] = array(
                'propaldet_id'     => (int) $obj->propaldet_id,
                'fk_product'       => $fk_prod,
                'rang'             => (int) $obj->rang,
                'product_type'     => $ptype,
                'is_title'         => $is_title,
                'is_subtotal'      => $is_subtotal,
                'is_text'          => $is_text,
                'level'            => $line_level,
                'title_text'       => $title_text,
                'prod_ref'         => (string) ($obj->prod_ref ?? ''),
                'prod_label'       => (string) ($obj->prod_label ?? ''),
                'description'      => $raw_desc !== '' ? $raw_desc : $raw_label,
                'qty'              => $qty_val,
                'subprice'         => $pu_val,
                'total_ht'         => $tot_val,
                'current_linktask'          => (int) $obj->current_linktask,
                'current_linksoustraitance' => (int) $obj->current_linksoustraitance,
            );
        }

        return $grouped;
    }

    /** @return stdClass[] */
    public function getFafLinesByProject(int $project_id): array
    {
        global $conf;
        $lines = array();
        if (empty($project_id)) {
            return $lines;
        }

        $ent  = (int) $conf->entity;
        $sql  = "SELECT DISTINCT f.rowid AS faf_id, f.ref AS faf_ref, f.ref_supplier AS faf_ref_supplier, f.datef, f.fk_statut, ";
        $sql .= "s.nom AS soc_name, fd.rowid AS fafdet_id, fd.description, fd.qty, fd.pu_ht AS subprice, fd.total_ht, ";
        $sql .= "fd.fk_product, fd.fk_code_ventilation, fd.product_type, fd.fk_remise_except, ";
        $sql .= "pr.ref AS prod_ref, pr.label AS prod_label, COALESCE(pe.fraisgeneraux, 0) AS is_frais_generaux, ";
        $sql .= "COALESCE(fde.linktask, 0) AS raw_linktask ";
        $sql .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."an_cdefaf cf ON cf.faf = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product pr ON pr.rowid = fd.fk_product ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = fd.fk_product ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields fde ON fde.fk_object = fd.rowid ";
        $sql .= "WHERE COALESCE(f.fk_projet, cde.fk_projet, 0) = ".$project_id." AND f.entity = ".$ent." AND f.type != 3 ";
        $sql .= "ORDER BY f.datef DESC, f.ref DESC, fd.rang ASC, fd.rowid ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
                if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
                if ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie') { continue; }
                if (!str_starts_with($acc, '6')) { continue; }
                $obj->account_number = $acc;
                $lines[] = $obj;
            }
        }
        return $lines;
    }

    /** @return array{fac: stdClass[], faf: stdClass[]} */
    public function getOrphanLines(int $project_id = 0): array
    {
        global $conf;
        $ent = (int) $conf->entity;
        $faf = array();
        $fac           = array();
        $to_assign_map = array();

        $sql_fac  = "SELECT c.fac, c.fac_ref, c.fac_type, c.datef, c.mois, c.facdet, c.description, c.qty, c.total_ht, c.account_number, ";
        $sql_fac .= "c.dev, p.ref AS dev_ref, c.devdet, c.projet, c.projet_ref, c.projet_titre ";
        $sql_fac .= "FROM ".MAIN_DB_PREFIX."an_cache_facdet_task c ";
        $sql_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."propal p ON p.rowid = c.dev ";
        $sql_fac .= "WHERE c.statut_lien = 'ORPHELIN' AND c.entity = ".$ent." AND (c.projet = 0 OR c.is_same_tier = 1) AND COALESCE(c.fk_prev_id, 0) = 0 ";
        if ($project_id > 0) { $sql_fac .= " AND c.projet = ".$project_id; }
        $sql_fac .= " ORDER BY c.datef DESC, c.fac_ref DESC, c.facdet ASC";

        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $acc = (string) $obj->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
                $obj->net_ht = $net;

                if ((int) ($obj->devdet ?? 0) > 0 && (int) $obj->projet > 0) {
                    $pid = (int) $obj->projet;
                    if (!isset($to_assign_map[$pid])) {
                        $to_assign_map[$pid] = array(
                            'projet_id'    => $pid,
                            'projet_ref'   => (string) $obj->projet_ref,
                            'projet_titre' => (string) $obj->projet_titre,
                            'devis'        => array(),
                            'nb_lignes'    => 0,
                            'total_ht'     => 0.0,
                            'tasks'        => array(),
                        );
                        $res_t = $this->db->query("SELECT ref, label FROM ".MAIN_DB_PREFIX."projet_task WHERE fk_projet = ".$pid." ORDER BY rang ASC, rowid ASC");
                        if ($res_t) {
                            while ($ot = $this->db->fetch_object($res_t)) {
                                $to_assign_map[$pid]['tasks'][] = trim($ot->ref.' - '.$ot->label, ' -');
                            }
                        }
                    }
                    $did = (int) ($obj->dev ?? 0);
                    if ($did > 0 && !empty($obj->dev_ref)) {
                        $to_assign_map[$pid]['devis'][$did] = (string) $obj->dev_ref;
                    }
                    $to_assign_map[$pid]['nb_lignes']++;
                    $to_assign_map[$pid]['total_ht'] += $net;
                } else {
                    $fac[] = $obj;
                }
            }
        }

        $sql_faf  = "SELECT faf, faf_ref, faf_ref_supplier, fourn_nom, datef, mois, fafdet, description, qty, total_ht, account_number, projet, projet_ref, projet_titre ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE statut_lien = 'ORPHELIN' AND entity = ".$ent;
        if ($project_id > 0) { $sql_faf .= " AND projet = ".$project_id; }
        $sql_faf .= " ORDER BY datef DESC, faf_ref DESC, fafdet ASC";
        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $acc = (string) $obj->account_number;
                if (!$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
                    $faf[] = $obj;
                }
            }
        }

        return array(
            'fac'           => $fac,
            'fac_to_assign' => array_values($to_assign_map),
            'faf'           => $faf,
        );
    }

    public function saveExtrafieldLinks(string $table_base, array $links, bool $allow_project_level = true): int
    {
        if (!in_array($table_base, array('propaldet', 'facturedet', 'facture_fourn_det'), true)) {
            return 0;
        }
        $table_ext = MAIN_DB_PREFIX.$table_base.'_extrafields';
        $saved     = 0;

        foreach ($links as $fk_object_raw => $task_id_raw) {
            $fk_object = (int) $fk_object_raw;
            $task_id   = (int) $task_id_raw;
            if (empty($fk_object)) { continue; }
            if (!$allow_project_level && $task_id === -1) { $task_id = 0; }

            $sql_chk = "SELECT rowid, linktask FROM ".$table_ext." WHERE fk_object = ".$fk_object;
            $res_chk = $this->db->query($sql_chk);
            if ($res_chk && $this->db->num_rows($res_chk) > 0) {
                $cur = $this->db->fetch_object($res_chk);
                if ((int) $cur->linktask !== $task_id) {
                    $val_sql = ($task_id === 0) ? "NULL" : (string) $task_id;
                    if ($this->db->query("UPDATE ".$table_ext." SET linktask = ".$val_sql." WHERE fk_object = ".$fk_object)) {
                        $saved++;
                    }
                }
            } elseif ($task_id !== 0) {
                if ($this->db->query("INSERT INTO ".$table_ext." (fk_object, linktask) VALUES (".$fk_object.", ".$task_id.")")) {
                    $saved++;
                }
            }
        }
        return $saved;
    }

    /** @return array<string, mixed> */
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
        $links_fac_propal = array();

        $proj = new Project($this->db);
        if ($proj->fetch($project_id) <= 0) {
            return compact('propals_main', 'factures_main', 'other_tiers', 'commandes', 'links_propal_cde', 'links_fac_cde', 'links_fac_propal');
        }
        $project_socid = (int) $proj->socid;
        $soc_cache     = array();

        $ensureOtherTier = function (int $socid) use (&$other_tiers, &$soc_cache): void {
            if (!isset($other_tiers[$socid])) {
                if ($socid > 0 && !isset($soc_cache[$socid])) {
                    $soc = new Societe($this->db);
                    $soc_cache[$socid] = ($soc->fetch($socid) > 0) ? (string) $soc->name : 'Tiers #'.$socid;
                }
                $other_tiers[$socid] = array('name' => ($socid > 0) ? $soc_cache[$socid] : 'Sans tiers', 'propals' => array(), 'factures' => array());
            }
        };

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
                if ($this->parent->categorie->isSameTier($p_socid, $project_socid)) {
                    $propals_main[$pid] = $p;
                } else {
                    $ensureOtherTier($p_socid);
                    $other_tiers[$p_socid]['propals'][$pid] = $p;
                }
            }
        }

        $cde_ids = $proj->get_element_list('commande', 'commande');
        if (is_array($cde_ids)) {
            foreach ($cde_ids as $cid) {
                $c = new Commande($this->db);
                if ($c->fetch((int) $cid) > 0) {
                    $c->array_options['options_marche'] = $this->parent->categorie->getOsMarcheType((int) $c->id);
                    $commandes[(int) $c->id] = $c;
                    $c->fetchObjectLinked();
                    foreach (($c->linkedObjects['propal'] ?? array()) as $lp) { $links_propal_cde[((int) $lp->id).'_'.((int) $c->id)] = true; }
                    foreach (($c->linkedObjects['facture'] ?? array()) as $lf) { $links_fac_cde[((int) $lf->id).'_'.((int) $c->id)] = true; }
                }
            }
        }
        uasort($commandes, static fn(Commande $a, Commande $b): int => ($a->date_commande <=> $b->date_commande) ?: strcmp((string) $a->ref, (string) $b->ref));
        $this->parent->categorie->resolveProjectOsLots($commandes);

        // Déterminer la date de référence de chaque lot pour ordonner Marché 1, Marché 2, etc.
        $lot_first_date = array();
        foreach ($commandes as $c) {
            $lot = trim((string) ($c->array_options['options_lot'] ?? ''));
            if ($lot === '') {
                continue;
            }
            $ts = (int) ($c->date_commande ?? 0);
            $is_m = ((string) ($c->array_options['options_marche'] ?? '') === 'osmarche');
            if (!isset($lot_first_date[$lot]) || ($is_m && !$lot_first_date[$lot]['has_marche']) || ($is_m === $lot_first_date[$lot]['has_marche'] && $ts < $lot_first_date[$lot]['ts'])) {
                $lot_first_date[$lot] = array('ts' => $ts, 'has_marche' => $is_m);
            }
        }

        $type_rank = array('osmarche' => 1, 'osavenant' => 2, 'osevolution' => 3);

        uasort($commandes, static function (Commande $a, Commande $b) use ($lot_first_date, $type_rank): int {
            $lot_a = trim((string) ($a->array_options['options_lot'] ?? ''));
            $lot_b = trim((string) ($b->array_options['options_lot'] ?? ''));

            // 1. Les OS sans marché identifié passent tout à la fin
            if ($lot_a === '' && $lot_b !== '') return 1;
            if ($lot_a !== '' && $lot_b === '') return -1;

            // 2. Entre deux lots différents : ordre chronologique du marché
            if ($lot_a !== $lot_b) {
                $ts_a = $lot_first_date[$lot_a]['ts'] ?? 0;
                $ts_b = $lot_first_date[$lot_b]['ts'] ?? 0;
                if ($ts_a !== $ts_b) return $ts_a <=> $ts_b;
                return strcmp($lot_a, $lot_b);
            }

            // 3. Au sein d'un même lot : osmarche -> osavenant -> osevolution
            $rank_a = $type_rank[(string) ($a->array_options['options_marche'] ?? '')] ?? 9;
            $rank_b = $type_rank[(string) ($b->array_options['options_marche'] ?? '')] ?? 9;
            if ($rank_a !== $rank_b) return $rank_a <=> $rank_b;

            // 4. À type identique (ou sans marché) : ordre chronologique
            return ((int) ($a->date_commande ?? 0) <=> (int) ($b->date_commande ?? 0)) ?: strcmp((string) $a->ref, (string) $b->ref);
        });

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
                $f->fetchObjectLinked();
                foreach (($f->linkedObjects['propal'] ?? array()) as $lp_direct) {
                    $links_fac_propal[$fid.'_'.((int) $lp_direct->id)] = true;
                }
                if ($this->parent->categorie->isSameTier($f_socid, $project_socid)) {
                    $factures_main[$fid] = $f;
                } else {
                    $ensureOtherTier($f_socid);
                    $other_tiers[$f_socid]['factures'][$fid] = $f;
                }
            }
        }

        uasort($other_tiers, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        return compact('propals_main', 'factures_main', 'other_tiers', 'commandes', 'links_propal_cde', 'links_fac_cde', 'links_fac_propal');
    }

    public function toggleDocumentLink(string $doc_type, int $doc_id, int $cde_id, bool $should_link): bool
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        $cde = new Commande($this->db);
        if ($cde->fetch($cde_id) <= 0) { return false; }

        if ($doc_type === 'propal') {
            $doc = new Propal($this->db);
            if ($doc->fetch($doc_id) <= 0) { return false; }
            if ($should_link) { return ($doc->add_object_linked('commande', $cde_id) > 0); }
            $doc->deleteObjectLinked(0, '', $cde_id, 'commande');
            $cde->deleteObjectLinked($doc_id, 'propal', 0, '');
            return true;
        }
        if ($doc_type === 'facture') {
            $doc = new Facture($this->db);
            if ($doc->fetch($doc_id) <= 0) { return false; }
            if ($should_link) { return ($cde->add_object_linked('facture', $doc_id) > 0); }
            $cde->deleteObjectLinked(0, '', $doc_id, 'facture');
            $doc->deleteObjectLinked($cde_id, 'commande', 0, '');
            return true;
        }
        return false;
    }
    /** @return array<int, string> */
    public function getSoustraitanceProductsOptions(string $empty_label = '-- Aucun --'): array
    {
        $options = array(0 => $empty_label);
        $sql  = "SELECT p.rowid, p.ref, p.label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."product p ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = p.rowid ";
        $sql .= "WHERE pe.soustraitance = 1 AND p.entity IN (".getEntity('product').") ";
        $sql .= "ORDER BY p.ref ASC, p.label ASC";
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $options[(int) $obj->rowid] = trim($obj->ref.' - '.$obj->label, ' -');
            }
        }
        return $options;
    }

    public function saveExtrafieldColumn(string $table_base, string $field_name, array $values, bool $allow_negative = true): int
    {
        $allowed_tables = array('propaldet', 'facturedet', 'facture_fourn_det');
        $allowed_fields = array('linktask', 'linksoustraitance');
        if (!in_array($table_base, $allowed_tables, true) || !in_array($field_name, $allowed_fields, true)) {
            return 0;
        }

        $ext_table = MAIN_DB_PREFIX.$table_base.'_extrafields';
        $updated   = 0;

        foreach ($values as $line_id => $raw_val) {
            $lid = (int) $line_id;
            $val = (int) $raw_val;
            if ($lid <= 0) {
                continue;
            }
            if (!$allow_negative && $val < 0) {
                $val = 0;
            }

            $res_chk = $this->db->query("SELECT rowid FROM ".$ext_table." WHERE fk_object = ".$lid);
            if ($res_chk && $this->db->num_rows($res_chk) > 0) {
                $sql = "UPDATE ".$ext_table." SET ".$field_name." = ".($val !== 0 ? $val : "NULL")." WHERE fk_object = ".$lid;
            } else {
                if ($val === 0) {
                    continue;
                }
                $sql = "INSERT INTO ".$ext_table." (fk_object, ".$field_name.") VALUES (".$lid.", ".$val.")";
            }
            if ($this->db->query($sql)) {
                $updated++;
            }
        }
        return $updated;
    }
}



