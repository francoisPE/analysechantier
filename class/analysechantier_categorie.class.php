<?php

class AnalyseChantierCategorie
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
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

    /**
     * Détail par tâche des ventes rattachées (FAC / Tâche)
     * @return array<int, array{total: float, items: array<int, array{ref: string, amount: float, label: string, url: string}>}>
     */
    public function calcDispFacByTask(int $projet_id, string $mois): array
    {
        global $conf;
        $by_task = array();
        $ent     = (int) $conf->entity;
        $mEsc    = $this->db->escape($mois);

        $sql  = "SELECT fac, fac_ref, facdet, fac_type, account_number, is_same_tier, statut_lien, task, total_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE projet = ".$projet_id." AND mois = '".$mEsc."' AND entity = ".$ent;
        $res  = $this->db->query($sql);
        if (!$res) {
            return $by_task;
        }

        $grouped_by_task = array();
        while ($obj = $this->db->fetch_object($res)) {
            if ($projet_id > 0 && (int) $obj->is_same_tier !== 1) { continue; }
            if ((string) $obj->statut_lien === 'ORPHELIN') { continue; }
            $acc = (string) $obj->account_number;
            if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }

            $tid = (int) $obj->task;
            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $fid = (int) $obj->fac;
            if (!isset($grouped_by_task[$tid][$fid])) {
                $grouped_by_task[$tid][$fid] = array('ref' => (string) $obj->fac_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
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
        global $conf;
        $grouped = array();
        $ent     = (int) $conf->entity;
        $mEsc    = $this->db->escape($mois);

        $sql  = "SELECT fac, fac_ref, facdet, fac_type, account_number, is_same_tier, statut_lien, total_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE projet = ".$projet_id." AND mois = '".$mEsc."' AND entity = ".$ent;
        $res  = $this->db->query($sql);
        if (!$res) {
            return array('total' => 0.0, 'items' => array());
        }

        while ($obj = $this->db->fetch_object($res)) {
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
                $grouped[$fid] = array('ref' => (string) $obj->fac_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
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
        global $conf;
        $grouped = array();
        $sql  = "SELECT faf, faf_ref, account_number, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task ";
        $sql .= "WHERE projet = ".$projet_id." AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity);
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if (!$this->parent->isCotraitanceAccount((string) $obj->account_number)) { continue; }
                $fid = (int) $obj->faf;
                if (!isset($grouped[$fid])) {
                    $grouped[$fid] = array('ref' => (string) $obj->faf_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
                }
                $grouped[$fid]['amount'] += (float) $obj->total_ht;
            }
        }
        return $this->finalizeGrouped($grouped, true);
    }

    public function calcCie(int $projet_id, string $mois): array
    {
        global $conf;
        $res_fac = $this->queryFacdetColumn($projet_id, $mois, 'cie');
        $grouped = array();
        $sql  = "SELECT faf, faf_ref, account_number, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task ";
        $sql .= "WHERE projet = ".$projet_id." AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity);
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if ($this->parent->getFacSpecialType((string) $obj->account_number) !== 'cie') { continue; }
                $fid = (int) $obj->faf;
                if (!isset($grouped[$fid])) {
                    $grouped[$fid] = array('ref' => (string) $obj->faf_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
                }
                $grouped[$fid]['amount'] += (float) $obj->total_ht;
            }
        }
        $res_faf = $this->finalizeGrouped($grouped, false);
        return array('total' => round($res_fac['total'] + $res_faf['total'], 2), 'items' => array_merge($res_fac['items'], $res_faf['items']));
    }

    public function calcWecFae(int $projet_id, string $mois): array
    {
        global $conf;
        $grouped = array();
        $sql  = "SELECT fac, fac_ref, account_number, is_same_tier, wec_fae FROM ".MAIN_DB_PREFIX."an_facdet_task ";
        $sql .= "WHERE projet = ".$projet_id." AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity)." AND ABS(wec_fae) >= 0.005";
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if ($projet_id > 0 && (int) $obj->is_same_tier !== 1) { continue; }
                $acc = (string) $obj->account_number;
                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                $fid = (int) $obj->fac;
                if (!isset($grouped[$fid])) {
                    $grouped[$fid] = array('ref' => (string) $obj->fac_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid);
                }
                $grouped[$fid]['amount'] += (float) $obj->wec_fae;
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }

    public function calcProrata(int $projet_id, string $mois): array
    {
        $proj = new Project($this->db);
        if ($projet_id <= 0 || $proj->fetch($projet_id) <= 0) {
            return array('total' => 0.0, 'items' => array());
        }
        $total = 0.0;
        $items = array();
        foreach ($this->parent->calcul->computeProjectSituationDeltas($proj) as $row) {
            if ($row['ym'] === $mois && abs((float) $row['prorata']) >= 0.005) {
                $val     = round((float) $row['prorata'], 2);
                $total  += $val;
                $items[] = array('label' => $row['ref'].' ('.price($val).' €)', 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$row['id']);
            }
        }
        return array('total' => round($total, 2), 'items' => $items);
    }
    /**
     * Détail par tâche des achats FAF rattachés (FAF / Tâche)
     * @return array<int, array{total: float, items: array<int, array{ref: string, amount: float, label: string, url: string}>}>
     */
    public function calcDispFafByTask(int $projet_id, string $mois, ?string $prod_key = null): array
    {
        global $conf;
        $by_task = array();
        $sql  = "SELECT faf, faf_ref, prod_id, account_number, statut_lien, task, total_ht ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet = ".$projet_id." AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity);
        $res  = $this->db->query($sql);
        if (!$res) {
            return $by_task;
        }

        $grouped_by_task = array();
        while ($obj = $this->db->fetch_object($res)) {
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
                $grouped_by_task[$tid][$fid] = array('ref' => (string) $obj->faf_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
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
        global $conf;
        $grouped = array();
        $sql  = "SELECT faf, faf_ref, account_number, statut_lien, total_ht FROM ".MAIN_DB_PREFIX."an_fafdet_task ";
        $sql .= "WHERE projet = ".$projet_id." AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity);
        $res  = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if ((string) $obj->statut_lien !== 'ORPHELIN') { continue; }
                $acc = (string) $obj->account_number;
                if ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie' || !str_starts_with($acc, '6')) { continue; }
                $fid = (int) $obj->faf;
                if (!isset($grouped[$fid])) {
                    $grouped[$fid] = array('ref' => (string) $obj->faf_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid);
                }
                $grouped[$fid]['amount'] += (float) $obj->total_ht;
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }

    /** Colonne 8 : Depuis FAC (100 % natif Project::get_element_list + Facture::fetch) */
    public function calcTabFac(int $projet_id, string $mois): array
    {
        $grouped    = array();
        $proj       = new Project($this->db);
        $proj_socid = ($projet_id > 0 && $proj->fetch($projet_id) > 0) ? (int) $proj->socid : 0;
        $fac_ids    = ($projet_id > 0) ? $proj->get_element_list('facture', 'facture') : array();

        if (is_array($fac_ids)) {
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch((int) $fid) <= 0 || (int) $fac->statut <= 0 || (int) $fac->type === Facture::TYPE_DEPOSIT) { continue; }
                if ($proj_socid > 0 && (int) $fac->socid !== $proj_socid) { continue; }
                if (dol_print_date($fac->date, '%Y-%m') !== $mois) { continue; }

                $fac->fetch_lines();
                foreach (($fac->lines ?? array()) as $line) {
                    if (!in_array((int) $line->product_type, array(0, 1), true) || !empty($line->fk_remise_except)) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($line, 'sell');
                    if ($this->parent->getFacSpecialType($acc) === 'rg' || !str_starts_with($acc, '7')) { continue; }
                    $net = $this->parent->getNetLineTotalHT((int) $line->id, (int) $fac->type, (float) $line->total_ht);
                    $key = 'FAC_'.$fac->id;
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = array('ref' => (string) $fac->ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                    }
                    $grouped[$key]['amount'] += $net;
                }
            }
        }

        // Déduction cotraitance FAF et ajout CIE achats
        $cot     = $this->calcCotraitanceFaf($projet_id, $mois);
        $res_fac = $this->finalizeGrouped($grouped, false);
        return array('total' => round($res_fac['total'] + $cot['total'], 2), 'items' => array_merge($res_fac['items'], $cot['items']));
    }

    /** Colonne 16 : Depuis FAF (100 % natif Project::get_element_list + FactureFournisseur::fetch) */
    public function calcTabFaf(int $projet_id, string $mois): array
    {
        $grouped = array();
        $proj    = new Project($this->db);
        $faf_ids = ($projet_id > 0 && $proj->fetch($projet_id) > 0) ? $proj->get_element_list('facture_fourn', 'invoice_supplier') : array();

        if (is_array($faf_ids)) {
            foreach ($faf_ids as $ffid) {
                $faf = new FactureFournisseur($this->db);
                if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->statut <= 0 || (int) $faf->type === FactureFournisseur::TYPE_DEPOSIT) { continue; }
                if (dol_print_date($faf->datef, '%Y-%m') !== $mois) { continue; }

                $grouped['FAF_'.$faf->id] = array(
                    'ref'    => (string) $faf->ref,
                    'amount' => (float) $faf->total_ht,
                    'url'    => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id,
                );
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }

    /** Colonnes 9 & 17 : Compta FAC / Compta FAF (regroupées par pièce comptable) */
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
                    $signed = $this->parent->isCotraitanceAccount($acc) ? -$val : $val;
                } elseif ($mode === 'cpt_faf' && $obj->doc_type === 'supplier_invoice' && !$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
                    $signed = ((float) $obj->debit) - ((float) $obj->credit);
                }
                if ($signed !== null) {
                    $pnum = (int) $obj->piece_num;
                    $key  = 'CPT_'.$pnum.'_'.$obj->doc_ref;
                    if (!isset($grouped[$key])) {
                        $grouped[$key] = array('ref' => '#'.$pnum.' - '.$obj->doc_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/list.php?search_piece_num='.$pnum);
                    }
                    $grouped[$key]['amount'] += $signed;
                }
            }
        }
        return $this->finalizeGrouped($grouped, false);
    }
}
