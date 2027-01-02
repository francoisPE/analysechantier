<?php

class AnalyseChantierCategorie
{
    private DoliDB $db;

    /** @var array<int, ?Project> */
    private array $projectCache = array();

    /** @var array<int, array{facs: Facture[], lines_by_id: array<int, FactureLigne>}> */
    private array $projectFacturesCache = array();

    /** @var array<int, FactureFournisseur[]> */
    private array $projectFafCache = array();

    /** @var array<int, array<string, stdClass[]>> */
    private array $facViewCache = array();

    /** @var array<int, array<string, stdClass[]>> */
    private array $fafViewCache = array();

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    private function getCachedProject(int $projet_id): ?Project
    {
        if ($projet_id <= 0) {
            return null;
        }
        if (!array_key_exists($projet_id, $this->projectCache)) {
            $proj = new Project($this->db);
            $this->projectCache[$projet_id] = ($proj->fetch($projet_id) > 0) ? $proj : null;
        }
        return $this->projectCache[$projet_id];
    }

    /** @return array{facs: Facture[], other_facs: Facture[], draft_facs: Facture[], lines_by_id: array<int, FactureLigne>} */
    private function getCachedProjectFactures(int $projet_id): array
    {
        if (isset($this->projectFacturesCache[$projet_id])) {
            return $this->projectFacturesCache[$projet_id];
        }

        $result = array('facs' => array(), 'other_facs' => array(), 'draft_facs' => array(), 'lines_by_id' => array());
        $proj   = $this->getCachedProject($projet_id);
        if ($proj === null) {
            $this->projectFacturesCache[$projet_id] = $result;
            return $result;
        }

        $proj_socid = (int) $proj->socid;
        $fac_ids    = $proj->get_element_list('facture', 'facture');
        if (is_array($fac_ids)) {
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch((int) $fid) <= 0 || (int) $fac->type === Facture::TYPE_DEPOSIT) { continue; }
                if ((int) $fac->statut === 0) {
                    if ($proj_socid <= 0 || (int) $fac->socid === $proj_socid) {
                        $fac->fetch_lines();
                        $result['draft_facs'][] = $fac;
                    }
                    continue;
                }
                if ((int) $fac->statut <= 0) { continue; }

                $fac->fetch_lines();
                if ($proj_socid > 0 && (int) $fac->socid !== $proj_socid) {
                    $result['other_facs'][] = $fac;
                } else {
                    $result['facs'][] = $fac;
                }
                foreach (($fac->lines ?? array()) as $line) {
                    $result['lines_by_id'][(int) $line->id] = $line;
                }
            }
        }

        $this->projectFacturesCache[$projet_id] = $result;
        return $result;
    }

    /** @return array{fafs: FactureFournisseur[], draft_fafs: FactureFournisseur[]} */
    private function getCachedProjectFafs(int $projet_id): array
    {
        if (isset($this->projectFafCache[$projet_id])) {
            return $this->projectFafCache[$projet_id];
        }

        $res  = array('fafs' => array(), 'draft_fafs' => array());
        $proj = $this->getCachedProject($projet_id);
        if ($proj === null) {
            $this->projectFafCache[$projet_id] = $res;
            return $res;
        }

        $faf_ids = $proj->get_element_list('facture_fourn', 'invoice_supplier');
        if (is_array($faf_ids)) {
            foreach ($faf_ids as $ffid) {
                $faf = new FactureFournisseur($this->db);
                if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->type === FactureFournisseur::TYPE_DEPOSIT) { continue; }
                if ((int) $faf->statut === 0) {
                    $res['draft_fafs'][] = $faf;
                } elseif ((int) $faf->statut > 0) {
                    $res['fafs'][] = $faf;
                }
            }
        }

        $this->projectFafCache[$projet_id] = $res;
        return $res;
    }

    private function getCachedFacViewRows(int $projet_id, string $mois): array
    {
        global $conf;
        if (!isset($this->facViewCache[$projet_id])) {
            $this->facViewCache[$projet_id] = array();
            $sql  = "SELECT projet, projet_ref, fac, fac_ref, facdet, fac_type, mois, account_number, is_same_tier, statut_lien, task, wec_fae, total_ht ";
            $sql .= "FROM ".MAIN_DB_PREFIX."an_cache_facdet_task WHERE entity = ".((int) $conf->entity);
            if ($projet_id > 0) {
                $sql .= " AND projet = ".$projet_id;
            } elseif ($projet_id < 0) {
                $sql .= " AND projet = 0";
            }
            $res = $this->db->query($sql);
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $this->facViewCache[$projet_id][(string) $obj->mois][] = $obj;
                }
            }
        }
        return $this->facViewCache[$projet_id][$mois] ?? array();
    }

    private function getCachedFafViewRows(int $projet_id, string $mois): array
    {
        global $conf;
        if (!isset($this->fafViewCache[$projet_id])) {
            $this->fafViewCache[$projet_id] = array();
            $sql  = "SELECT projet, projet_ref, faf, faf_ref, fafdet, mois, prod_id, prod_ref, prod_label, account_number, statut_lien, task, total_ht ";
            $sql .= "FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE entity = ".((int) $conf->entity);
            if ($projet_id > 0) {
                $sql .= " AND projet = ".$projet_id;
            } elseif ($projet_id < 0) {
                $sql .= " AND projet = 0";
            }
            $res = $this->db->query($sql);
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $this->fafViewCache[$projet_id][(string) $obj->mois][] = $obj;
                }
            }
        }
        return $this->fafViewCache[$projet_id][$mois] ?? array();
    }

    private function formatDocRef(object $obj, string $doc_ref): string
    {
        $pref = trim((string) ($obj->projet_ref ?? ''));
        return ($pref !== '') ? '['.$pref.'] '.$doc_ref : '[SANS-PROJ] '.$doc_ref;
    }

    /** @return array{total: float, items: array<int, array{label: string, url: string}>} */
    private function finalizeGrouped(array $grouped, bool $negate = false): array
    {
        $total = 0.0;
        $items = array();
        foreach ($grouped as $g) {
            $amt = round($negate ? -((float) $g['amount']) : ((float) $g['amount']), 2);
            if (abs($amt) >= 0.005) {
                $total  += $amt;
                $items[] = array('label' => $g['ref'].' ('.price($amt).' €)', 'url' => $g['url']);
            }
        }
        return array('total' => round($total, 2), 'items' => $items);
    }

    /** @return array{total: float, items: array<int, array{label: string, url: string}>} */
    private function aggregateTaskMap(array $by_task): array
    {
        $total   = 0.0;
        $grouped = array();
        foreach ($by_task as $tdata) {
            $total += (float) $tdata['total'];
            foreach ($tdata['items'] as $it) {
                $k = $it['url'].'|'.$it['ref'];
                if (!isset($grouped[$k])) {
                    $grouped[$k] = array('ref' => $it['ref'], 'amount' => 0.0, 'url' => $it['url']);
                }
                $grouped[$k]['amount'] += (float) $it['amount'];
            }
        }
        $res          = $this->finalizeGrouped($grouped, false);
        $res['total'] = round($total, 2);
        return $res;
    }

    /** Détail par tâche des ventes rattachées (FAC / Tâche) */
    public function calcDispFacByTask(int $projet_id, string $mois): array
    {
        $by_task         = array();
        $grouped_by_task = array();
        foreach ($this->getCachedFacViewRows($projet_id, $mois) as $obj) {
            if ($projet_id > 0 && (int) $obj->is_same_tier !== 1) { continue; }
            if ((string) $obj->statut_lien === 'ORPHELIN') { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }

            $tid = (int) $obj->task;
            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $fid = (int) $obj->fac;
            if (!isset($grouped_by_task[$tid][$fid])) {
                $grouped_by_task[$tid][$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->fac_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
            }
            $grouped_by_task[$tid][$fid]['amount'] += $net;
        }

        foreach ($grouped_by_task as $tid => $facs) {
            $tot   = 0.0;
            $items = array();
            foreach ($facs as $g) {
                $amt = round((float) $g['amount'], 2);
                if (abs($amt) >= 0.005) {
                    $tot    += $amt;
                    $items[] = array('ref' => $g['ref'], 'amount' => $amt, 'label' => $g['ref'].' ('.price($amt).' €)', 'url' => $g['url']);
                }
            }
            $by_task[$tid] = array('total' => round($tot, 2), 'items' => $items);
        }
        return $by_task;
    }

    public function calcDispFac(int $projet_id, string $mois): array
    {
        return $this->aggregateTaskMap($this->calcDispFacByTask($projet_id, $mois));
    }

    private function queryFacdetColumn(int $projet_id, string $mois, string $mode): array
    {
        $grouped = array();
        foreach ($this->getCachedFacViewRows($projet_id, $mois) as $obj) {
            if ($projet_id > 0 && (int) $obj->is_same_tier !== 1) { continue; }
            $acc   = (string) $obj->account_number;
            $spec  = $this->parent->getFacSpecialType($acc);
            $match = ($mode === 'orph_fac')
                ? ($spec === null && str_starts_with($acc, '7') && (string) $obj->statut_lien === 'ORPHELIN')
                : ($spec === $mode);
            if (!$match) { continue; }

            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $fid = (int) $obj->fac;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->fac_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += $net;
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcCotraitanceFac(int $projet_id, string $mois): array { return $this->queryFacdetColumn($projet_id, $mois, 'cotraitance_fac'); }
    public function calcPenalite(int $projet_id, string $mois): array       { return $this->queryFacdetColumn($projet_id, $mois, 'penalite'); }
    public function calcRevision(int $projet_id, string $mois): array       { return $this->queryFacdetColumn($projet_id, $mois, 'revision'); }
    public function calcOrphFac(int $projet_id, string $mois): array        { return $this->queryFacdetColumn($projet_id, $mois, 'orph_fac'); }
    public function calcRg(int $projet_id, string $mois): array             { return $this->queryFacdetColumn($projet_id, $mois, 'rg'); }
    public function calcCotraitanceFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            if (!$this->parent->isCotraitanceAccount((string) $obj->account_number)) { continue; }
            $fid = (int) $obj->faf;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += (float) $obj->total_ht;
        }
        return $this->finalizeGrouped($grouped, true);
    }

    public function calcWecFae(int $projet_id, string $mois): array
    {
        $grouped = array();
        foreach ($this->getCachedFacViewRows($projet_id, $mois) as $obj) {
            if ($projet_id > 0 && (int) $obj->is_same_tier !== 1) { continue; }
            $wec = (float) ($obj->wec_fae ?? 0.0);
            if (abs($wec) < 0.005) { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
            $fid = (int) $obj->fac;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->fac_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += $wec;
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcProrata(int $projet_id, string $mois): array
    {
        $grouped = array();
        $cached  = $this->getCachedProjectFactures($projet_id);
        foreach ($cached['facs'] as $fac) {
            if ((int) $fac->type !== Facture::TYPE_SITUATION) { continue; }
            if (dol_print_date($fac->date, '%Y-%m') !== $mois) { continue; }
            $prorata_val = -round((float) ($fac->prorata_discount ?? 0.0), 2);
            if (abs($prorata_val) >= 0.005) {
                $grouped['FAC_'.$fac->id] = array('ref' => (string) $fac->ref, 'amount' => $prorata_val, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcDispFafByTask(int $projet_id, string $mois, ?string $prod_key = null): array
    {
        $by_task         = array();
        $grouped_by_task = array();
        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            if ((string) $obj->statut_lien === 'ORPHELIN') { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie' || !str_starts_with($acc, '6')) { continue; }
            if ($prod_key !== null) {
                $pkey = ((int) $obj->prod_id > 0) ? 'P_'.$obj->prod_id : 'P_LIBRE';
                if ($pkey !== $prod_key) { continue; }
            }
            $tid = (int) $obj->task;
            $fid = (int) $obj->faf;
            if (!isset($grouped_by_task[$tid][$fid])) {
                $grouped_by_task[$tid][$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped_by_task[$tid][$fid]['amount'] += (float) $obj->total_ht;
        }

        foreach ($grouped_by_task as $tid => $fafs) {
            $tot   = 0.0;
            $items = array();
            foreach ($fafs as $g) {
                $amt = round((float) $g['amount'], 2);
                if (abs($amt) >= 0.005) {
                    $tot    += $amt;
                    $items[] = array('ref' => $g['ref'], 'amount' => $amt, 'label' => $g['ref'].' ('.price($amt).' €)', 'url' => $g['url']);
                }
            }
            $by_task[$tid] = array('total' => round($tot, 2), 'items' => $items);
        }
        return $by_task;
    }

    public function calcDispFaf(int $projet_id, string $mois, ?string $prod_key = null): array
    {
        return $this->aggregateTaskMap($this->calcDispFafByTask($projet_id, $mois, $prod_key));
    }

    public function calcOrphFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            if ((string) $obj->statut_lien !== 'ORPHELIN') { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie' || !str_starts_with($acc, '6')) { continue; }
            $fid = (int) $obj->faf;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += (float) $obj->total_ht;
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcTabFac(int $projet_id, string $mois): array
    {
        $grouped = array();
        $cached  = $this->getCachedProjectFactures($projet_id);

        foreach ($cached['facs'] as $fac) {
            if (dol_print_date($fac->date, '%Y-%m') !== $mois) { continue; }
            foreach (($fac->lines ?? array()) as $line) {
                if (!in_array((int) $line->product_type, array(0, 1), true) || !empty($line->fk_remise_except)) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($line, 'sell');
                if ($this->parent->getFacSpecialType($acc) === 'rg' || !str_starts_with($acc, '7')) { continue; }

                $raw = (float) $line->total_ht;
                $net = ((int) $fac->type === Facture::TYPE_CREDIT_NOTE && $raw > 0.0) ? -$raw : $raw;

                $key = 'FAC_'.$fac->id;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = array('ref' => (string) $fac->ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                }
                $grouped[$key]['amount'] += $net;
            }
        }

        $cot     = $this->calcCotraitanceFaf($projet_id, $mois);
        $cie_faf = $this->calcCieFaf($projet_id, $mois);
        $res_fac = $this->finalizeGrouped($grouped, false);
        return array(
            'total' => round($res_fac['total'] + $cot['total'] + $cie_faf['total'], 2),
            'items' => array_merge($res_fac['items'], $cot['items'], $cie_faf['items']),
        );
    }

    public function calcTabFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        $cached  = $this->getCachedProjectFafs($projet_id);
        foreach ($cached['fafs'] as $faf) {
            if (dol_print_date($faf->datef, '%Y-%m') !== $mois) { continue; }
            $grouped['FAF_'.$faf->id] = array('ref' => (string) $faf->ref, 'amount' => (float) $faf->total_ht, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id);
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcComptaColumn(int $projet_id, string $mois, string $mode): array
    {
        global $conf;
        $grouped = array();
        $sql  = "SELECT b.piece_num, b.doc_type, b.fk_doc, b.doc_ref, b.numero_compte, b.debit, b.credit ";
        $sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping b ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture f ON (b.doc_type = 'customer_invoice' AND f.rowid = b.fk_doc) ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON (b.doc_type = 'supplier_invoice' AND ff.rowid = b.fk_doc) ";
        $sql .= "WHERE COALESCE(f.fk_projet, ff.fk_projet, 0) = ".$projet_id." AND DATE_FORMAT(b.doc_date, '%Y-%m') = '".$this->db->escape($mois)."' ";
        $sql .= "AND b.entity = ".((int) $conf->entity)." AND b.doc_type IN ('customer_invoice', 'supplier_invoice')";
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $acc    = (string) $obj->numero_compte;
                $signed = null;
                if ($mode === 'cpt_fac' && $obj->doc_type === 'customer_invoice' && $this->parent->getFacSpecialType($acc) !== 'rg' && str_starts_with($acc, '7')) {
                    $signed = ((float) $obj->credit) - ((float) $obj->debit);
                } elseif ($mode === 'cpt_fac' && $obj->doc_type === 'supplier_invoice' && ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie')) {
                    $val    = ((float) $obj->debit) - ((float) $obj->credit);
                    $signed = -$val;
                } elseif ($mode === 'cpt_faf' && $obj->doc_type === 'supplier_invoice' && !$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
                    $signed = ((float) $obj->debit) - ((float) $obj->credit);
                }
                if ($signed !== null) {
                    $pnum = (int) $obj->piece_num;
                    $key  = 'CPT_'.$pnum.'_'.$obj->doc_ref;
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = array(
                            'ref'    => '#'.$pnum.' - '.$obj->doc_ref,
                            'amount' => 0.0,
                            'url'    => DOL_URL_ROOT.'/accountancy/bookkeeping/list.php?search_piece_num='.$pnum,
                        );
                    }
                    $grouped[$key]['amount'] += $signed;
                }
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }
    /** Colonne détail : Lignes de factures rattachées au projet provenant d'un autre tiers (is_same_tier = 0) */
    public function calcAutreTiers(int $projet_id, string $mois): array
    {
        if ($projet_id < 0) {
            return array('total' => 0.0, 'items' => array());
        }
        $grouped = array();
        foreach ($this->getCachedFacViewRows($projet_id, $mois) as $obj) {
            if ((int) $obj->projet <= 0 || (int) $obj->is_same_tier !== 0) { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->getFacSpecialType($acc) === 'rg' || !str_starts_with($acc, '7')) { continue; }
            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $fid = (int) $obj->fac;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->fac_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += $net;
        }
        return $this->finalizeGrouped($grouped, false);
    }

    /** Colonne contrôle : Depuis FAC autre tiers (100 % natif Facture via cache projet) */
    public function calcTabFacAutreTiers(int $projet_id, string $mois): array
    {
        if ($projet_id <= 0) {
            return array('total' => 0.0, 'items' => array());
        }
        $grouped = array();
        $cached  = $this->getCachedProjectFactures($projet_id);

        foreach ($cached['other_facs'] as $fac) {
            if (dol_print_date($fac->date, '%Y-%m') !== $mois) { continue; }
            foreach (($fac->lines ?? array()) as $line) {
                if (!in_array((int) $line->product_type, array(0, 1), true) || !empty($line->fk_remise_except)) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($line, 'sell');
                if ($this->parent->getFacSpecialType($acc) === 'rg' || !str_starts_with($acc, '7')) { continue; }

                $raw = (float) $line->total_ht;
                $net = ((int) $fac->type === Facture::TYPE_CREDIT_NOTE && $raw > 0.0) ? -$raw : $raw;

                $key = 'FAC_'.$fac->id;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = array('ref' => (string) $fac->ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                }
                $grouped[$key]['amount'] += $net;
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }
    /**
     * Détermine si un document appartient au même tiers que le projet.
     */
    public function isSameTier(int $doc_socid, int $project_socid): bool
    {
        return ($project_socid > 0 && $doc_socid > 0 && $doc_socid === $project_socid);
    }

    /**
     * Détermine la propriété "marche" d'un OS via les classes natives Dolibarr (Commande, Product, Facture) :
     * - 'osevolution' : contient au moins un produit dont accountancy_code_sell correspond à Pénalité, CIE, Révision ou RG
     * - 'osmarche'    : rattaché à la première facture de situation du cycle
     * - 'osavenant'   : autre OS de travaux
     */
    public function getOsMarcheType(int $commande_id): string
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
        require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

        $cde = new Commande($this->db);
        if ($commande_id <= 0 || $cde->fetch($commande_id) <= 0) {
            return 'osavenant';
        }

        $conf_keys = array(
            'ANALYSECHANTIER_COMPTES_PENALITE' => '70473%',
            'ANALYSECHANTIER_COMPTES_CIE'      => '70471%',
            'ANALYSECHANTIER_COMPTES_REVISION' => '70472%',
            'ANALYSECHANTIER_COMPTES_RG'       => '4117%',
        );
        $patterns = array();
        foreach ($conf_keys as $k => $default_val) {
            foreach (explode(',', getDolGlobalString($k, $default_val)) as $part) {
                $p = trim($part);
                if ($p !== '') {
                    $patterns[] = $p;
                }
            }
        }

        $def_prod = getDolGlobalString('ACCOUNTING_PRODUCT_SOLD_ACCOUNT');
        $def_serv = getDolGlobalString('ACCOUNTING_SERVICE_SOLD_ACCOUNT');

        // 1. Parcours natif des lignes de la commande et lecture de Product::accountancy_code_sell
        foreach (($cde->lines ?? array()) as $line) {
            if (!in_array((int) $line->product_type, array(0, 1), true)) {
                continue;
            }
            $acc = '';
            if ((int) $line->fk_product > 0) {
                $prod = new Product($this->db);
                if ($prod->fetch((int) $line->fk_product) > 0) {
                    $acc = trim((string) $prod->accountancy_code_sell);
                }
            }
            if ($acc === '') {
                $acc = ((int) $line->product_type === 1) ? $def_serv : $def_prod;
            }
            if ($acc !== '') {
                foreach ($patterns as $pat) {
                    $regex = '/^'.str_replace('%', '.*', preg_quote($pat, '/')).'$/i';
                    if (preg_match($regex, $acc)) {
                        return 'osevolution';
                    }
                }
            }
        }

        // 2. Vérification native des factures liées à la commande via fetchObjectLinked()
        $cde->fetchObjectLinked();
        foreach (($cde->linkedObjects['facture'] ?? array()) as $fac) {
            if ((int) $fac->type !== Facture::TYPE_SITUATION) {
                continue;
            }
            // Première facture du cycle si fk_prev_id est vide et situation_counter <= 1
            if (empty($fac->fk_prev_id) && (int) $fac->situation_counter <= 1) {
                return 'osmarche';
            }
        }

        return 'osavenant';
    }
    /**
     * Calcule la propriété "lot" de chaque OS d'un projet via les objets liés natifs Dolibarr :
     * - Chaque cycle de situation (situation_cycle_ref) est nommé uniquement par l'osmarche
     *   rattaché à la première facture de situation de ce cycle (ref_client ou 'sansnom1', 'sansnom2'...).
     * - Les osavenant et osevolution héritent uniquement du nom du lot de leur cycle (jamais de leur propre ref_client).
     *
     * @param Commande[] $commandes Liste des commandes du projet
     */
    public function resolveProjectOsLots(array $commandes): void
    {
        require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

        $cycles_lot_name = array();
        $os_cycles       = array();
        $os_marche_cycle = array();
        $unnamed_counter = 1;

        // 1. Collecter les cycles de situation liés à chaque OS, et repérer pour chaque osmarche
        //    le cycle dont il est rattaché à la PREMIÈRE facture de situation
        foreach ($commandes as $cde) {
            $cid         = (int) $cde->id;
            $marche_type = (string) ($cde->array_options['options_marche'] ?? '');
            $os_cycles[$cid] = array();
            $cde->fetchObjectLinked();

            foreach (($cde->linkedObjects['facture'] ?? array()) as $fac) {
                if ((int) $fac->type !== Facture::TYPE_SITUATION) {
                    continue;
                }
                $cycle = trim((string) ($fac->situation_cycle_ref ?? ''));
                if ($cycle === '') {
                    $cycle = 'CYCLE_FAC_'.$fac->id;
                }
                $os_cycles[$cid][$cycle] = $cycle;

                // Si cet OS est un osmarche et que cette facture est la 1ère situation du cycle
                if ($marche_type === 'osmarche' && empty($fac->fk_prev_id) && (int) $fac->situation_counter <= 1) {
                    if (!isset($os_marche_cycle[$cid])) {
                        $os_marche_cycle[$cid] = $cycle;
                    }
                    if (!isset($cycles_lot_name[$cycle])) {
                        $rc = trim((string) ($cde->ref_client ?? ''));
                        $cycles_lot_name[$cycle] = ($rc !== '') ? $rc : 'sansnom'.($unnamed_counter++);
                    }
                }
            }
        }

        // 2. Attribuer le lot à chaque OS :
        // - osmarche : uniquement le lot de sa 1ère facture de situation
        // - osavenant / osevolution : uniquement le lot nommé par l'osmarche du cycle (jamais sa propre ref_client)
        foreach ($commandes as $cde) {
            $cid         = (int) $cde->id;
            $marche_type = (string) ($cde->array_options['options_marche'] ?? '');

            if ($marche_type === 'osmarche') {
                $own_cycle = $os_marche_cycle[$cid] ?? '';
                $cde->array_options['options_lot'] = ($own_cycle !== '' && isset($cycles_lot_name[$own_cycle])) ? $cycles_lot_name[$own_cycle] : '';
                continue;
            }

            $names = array();
            foreach ($os_cycles[$cid] as $cycle) {
                if (isset($cycles_lot_name[$cycle])) {
                    $names[$cycles_lot_name[$cycle]] = $cycles_lot_name[$cycle];
                }
            }
            $cde->array_options['options_lot'] = !empty($names) ? implode(', ', $names) : '';
        }
    }
    /**
     * Vérifie si un compte comptable appartient aux comptes exclus du marché travaux
     * (Pénalité, CIE, Révision, Retenue de garantie).
     */
    public function isExcludedFromMarketAccount(string $account_number): bool
    {
        $acc = trim($account_number);
        if ($acc === '') {
            return false;
        }
        $conf_keys = array(
            'ANALYSECHANTIER_COMPTES_PENALITE' => '70473%',
            'ANALYSECHANTIER_COMPTES_CIE'      => '70471%',
            'ANALYSECHANTIER_COMPTES_REVISION' => '70472%',
            'ANALYSECHANTIER_COMPTES_RG'       => '4117%',
        );
        foreach ($conf_keys as $k => $default_val) {
            if ($this->parent->matchAccountPattern($acc, getDolGlobalString($k, $default_val))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Calcule le montant HT travaux d'un document natif Dolibarr (Commande, Propal ou Facture)
     * en excluant les lignes Pénalité, CIE, Révision et RG.
     * Pour une facture de situation (type = 5), calcule le cumul à 100 % : qty * subprice * (1 - remise%).
     */
    public function calcDocumentNetMarketHT(object $doc, bool $force_situation_full = false): float
    {
        if (empty($doc->lines) && method_exists($doc, 'fetch_lines')) {
            $doc->fetch_lines();
        }
        $total = 0.0;
        $is_sit = ($force_situation_full || ($doc instanceof Facture && (int) $doc->type === Facture::TYPE_SITUATION));

        foreach (($doc->lines ?? array()) as $line) {
            if (!in_array((int) $line->product_type, array(0, 1), true)) {
                continue;
            }
            if (!empty($line->fk_remise_except) && (int) $line->fk_remise_except > 0) {
                continue;
            }
            $acc = $this->parent->resolveLineAccountNumber($line, 'sell');
            if ($this->isExcludedFromMarketAccount($acc)) {
                continue;
            }

            if ($is_sit) {
                $total += ((float) $line->qty) * ((float) $line->subprice) * (1.0 - (((float) ($line->remise_percent ?? 0.0)) / 100.0));
            } else {
                $raw = (float) $line->total_ht;
                if ($doc instanceof Facture && (int) $doc->type === Facture::TYPE_CREDIT_NOTE && $raw > 0.0) {
                    $raw = -$raw;
                }
                $total += $raw;
            }
        }
        return round($total, 2);
    }

    public function calcTabFacBrouillon(int $projet_id, string $mois): array
    {
        $grouped = array();
        $cached  = $this->getCachedProjectFactures($projet_id);

        foreach ($cached['draft_facs'] as $fac) {
            if (dol_print_date($fac->date, '%Y-%m') !== $mois) { continue; }
            foreach (($fac->lines ?? array()) as $line) {
                if (!in_array((int) $line->product_type, array(0, 1), true) || !empty($line->fk_remise_except)) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($line, 'sell');
                if ($this->parent->getFacSpecialType($acc) === 'rg' || !str_starts_with($acc, '7')) { continue; }

                $raw = (float) $line->total_ht;
                $net = $this->parent->getNetLineTotalHT((int) $line->id, (int) $fac->type, (float) $line->total_ht);

                $key = 'FAC_BR_'.$fac->id;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = array('ref' => (string) $fac->ref.' (brouillon)', 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                }
                $grouped[$key]['amount'] += $net;
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcTabFafBrouillon(int $projet_id, string $mois): array
    {
        $grouped = array();
        $cached  = $this->getCachedProjectFafs($projet_id);
        foreach ($cached['draft_fafs'] as $faf) {
            if (dol_print_date($faf->datef, '%Y-%m') !== $mois) { continue; }
            $grouped['FAF_BR_'.$faf->id] = array('ref' => (string) $faf->ref.' (brouillon)', 'amount' => (float) $faf->total_ht, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id);
        }
        return $this->finalizeGrouped($grouped, false);
    }
    /** Part CIE saisie sur factures fournisseurs (70471% côté achat, signée négativement en déduction de CA) */
    public function calcCieFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            if ($this->parent->getFacSpecialType((string) $obj->account_number) !== 'cie') { continue; }
            $fid = (int) $obj->faf;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += (float) $obj->total_ht;
        }
        return $this->finalizeGrouped($grouped, true);
    }

    public function calcCie(int $projet_id, string $mois): array
    {
        $res_fac = $this->queryFacdetColumn($projet_id, $mois, 'cie');
        $res_faf = $this->calcCieFaf($projet_id, $mois);
        return array(
            'total' => round($res_fac['total'] + $res_faf['total'], 2),
            'items' => array_merge($res_fac['items'], $res_faf['items']),
        );
    }
    /** Colonne détail : Achats fournisseurs intérimaires (compte 621%) */
    public function calcInterimFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            $acc = (string) $obj->account_number;
            if (!$this->parent->isInterimAccount($acc)) { continue; }
            $fid = (int) $obj->faf;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += (float) $obj->total_ht;
        }
        return $this->finalizeGrouped($grouped, false);
    }
    /** Colonne détail : Achats fournisseurs par catégorie ('chantier' | 'stock' | 'fg') */
    /** Colonne détail : Achats fournisseurs par catégorie ('chantier' | 'st' | 'stock' | 'fg') */
    public function calcFafByCategory(int $projet_id, string $mois, string $cat): array
    {
        $grouped  = array();
        $fg_prods = array();
        $st_prods = array();
        $res_pe   = $this->db->query("SELECT fk_object, COALESCE(fraisgeneraux, 0) AS is_fg, COALESCE(soustraitance, 0) AS is_st FROM ".MAIN_DB_PREFIX."product_extrafields", 1);
        if ($res_pe) {
            while ($ope = $this->db->fetch_object($res_pe)) {
                if ((int) $ope->is_fg === 1) { $fg_prods[(int) $ope->fk_object] = true; }
                if ((int) $ope->is_st === 1) { $st_prods[(int) $ope->fk_object] = true; }
            }
        }

        foreach ($this->getCachedFafViewRows($projet_id, $mois) as $obj) {
            $acc = (string) $obj->account_number;
            if ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie' || !str_starts_with($acc, '6')) { continue; }
            if ($this->parent->isInterimAccount($acc)) { continue; }

            $pid_prod = (int) ($obj->prod_id ?? 0);
            $is_stock = $this->parent->isStockFgProjectRef((string) ($obj->projet_ref ?? ''));
            $row_cat  = $is_stock ? 'stock' : (isset($fg_prods[$pid_prod]) ? 'fg' : (isset($st_prods[$pid_prod]) ? 'st' : 'chantier'));
            if ($row_cat !== $cat) { continue; }

            $fid = (int) $obj->faf;
            if (!isset($grouped[$fid])) {
                $grouped[$fid] = array('ref' => $this->formatDocRef($obj, (string) $obj->faf_ref), 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
            }
            $grouped[$fid]['amount'] += (float) $obj->total_ht;
        }
        return $this->finalizeGrouped($grouped, false);
    }

    /**
     * Détail des temps passés par salarié (avec références chantiers) pour les infobulles de index.php
     * @param string $bucket 'internal_chantier' | 'internal_fg' | 'interim_chantier' | 'interim_fg'
     */
    public function calcTimeSpentDetails(int $projet_id, string $mois, string $bucket): array
    {
        global $conf;
        if (!preg_match('/^\d{4}-\d{2}$/', $mois) || $projet_id < 0) {
            return array('total' => 0.0, 'items' => array());
        }

        $ent      = (int) $conf->entity;
        $hj       = $this->parent->getHeuresParJour();
        $want_int = str_starts_with($bucket, 'interim_');
        $want_fg  = str_ends_with($bucket, '_fg');

        $sql  = "SELECT u.rowid AS uid, u.firstname, u.lastname, p.ref AS pref, SUM(et.element_duration) AS total_sec ";
        $sql .= "FROM ".MAIN_DB_PREFIX."element_time et ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = et.fk_element ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = et.fk_user ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid ";
        $sql .= "WHERE et.elementtype = 'task' AND p.entity = ".$ent." ";
        $sql .= "AND DATE_FORMAT(et.element_date, '%Y-%m') = '".$this->db->escape($mois)."' ";
        if ($projet_id > 0) {
            $sql .= "AND p.rowid = ".$projet_id." ";
        }
        $cond_int = "(UPPER(TRIM(COALESCE(u.job, ''))) = 'INTERIMAIRE' OR COALESCE(ue.interimaire, 0) = 1)";
        $sql .= $want_int ? ("AND ".$cond_int." ") : ("AND NOT ".$cond_int." ");
        $sql .= "GROUP BY u.rowid, u.firstname, u.lastname, p.ref";

        $by_user = array();
        $tot_h   = 0.0;
        $res     = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if ($this->parent->isStockFgProjectRef((string) $obj->pref) !== $want_fg) { continue; }
                $uid  = (int) $obj->uid;
                $h    = ((float) $obj->total_sec) / 3600.0;
                $pref = trim((string) ($obj->pref ?? '')) ?: 'SANS-PROJ';
                if (!isset($by_user[$uid])) {
                    $by_user[$uid] = array(
                        'name'  => dolGetFirstLastname($obj->firstname, $obj->lastname) ?: 'Utilisateur #'.$uid,
                        'hours' => 0.0,
                        'refs'  => array(),
                    );
                }
                $by_user[$uid]['hours']       += $h;
                $by_user[$uid]['refs'][$pref]  = $pref;
                $tot_h                        += $h;
            }
        }

        uasort($by_user, static fn(array $a, array $b): int => $b['hours'] <=> $a['hours']);
        $items = array();
        foreach ($by_user as $uid => $u) {
            if ($u['hours'] < 0.01) { continue; }
            $refs_str = !empty($u['refs']) ? ' ['.implode(', ', $u['refs']).']' : '';
            $items[]  = array(
                'label' => $u['name'].$refs_str.' : '.round($u['hours']).' h ('.price($u['hours'] / $hj, 0, '', 1, 2, 2).' j)',
                'url'   => DOL_URL_ROOT.'/user/card.php?id='.$uid,
            );
        }
        return array('total' => round($tot_h, 2), 'items' => $items);
    }

}
