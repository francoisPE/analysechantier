<?php

class AnalyseChantierControle
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    private function loadTabFacValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql  = "SELECT f.rowid AS fac_id, f.type AS fac_type, DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
        $sql .= "COALESCE(f.fk_projet, 0) AS projet, p.ref AS projet_ref, p.title AS projet_titre, p.fk_soc AS proj_socid, f.fk_soc AS fac_socid, ";
        $sql .= "fd.rowid AS facdet_id, fd.fk_product, fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except ";
        $sql .= "FROM ".MAIN_DB_PREFIX."facture f ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facturedet fd ON fd.fk_facture = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = f.fk_projet ";
        $sql .= "WHERE YEAR(f.datef) = ".$year." AND f.fk_statut > 0 AND f.type != 3 AND f.entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql .= " AND COALESCE(f.fk_projet, 0) = ".$project_id;
        }

        $res = $this->db->query($sql);
        if (!$res) {
            return;
        }

        while ($obj = $this->db->fetch_object($res)) {
            if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
            if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }

            $pid = (int) $obj->projet;
            if ($pid > 0 && (int) $obj->proj_socid > 0 && (int) $obj->fac_socid !== (int) $obj->proj_socid) {
                continue;
            }

            $ym   = (string) $obj->mois;
            $acc  = $this->parent->resolveLineAccountNumber($obj, 'sell');
            $spec = $this->parent->getFacSpecialType($acc);
            $net  = $this->parent->getNetLineTotalHT((int) $obj->facdet_id, (int) $obj->fac_type, (float) $obj->total_ht);

            $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($spec === 'rg' || !str_starts_with($acc, '7')) {
                continue;
            }

            $projets[$pid]['months'][$ym]['tab_fac'] += $net;
            $projets[$pid]['tot_tab_fac']            += $net;
        }
    }

    private function loadTabFafValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql  = "SELECT f.rowid AS faf_id, f.type AS faf_type, DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
        $sql .= "COALESCE(f.fk_projet, 0) AS projet, p.ref AS projet_ref, p.title AS projet_titre, ";
        $sql .= "fd.rowid AS fafdet_id, fd.fk_product, fd.fk_code_ventilation, fd.product_type, fd.total_ht, fd.fk_remise_except ";
        $sql .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = f.fk_projet ";
        $sql .= "WHERE YEAR(f.datef) = ".$year." AND f.fk_statut > 0 AND f.type != 3 AND f.entity = ".((int) $conf->entity);
        if ($project_id > 0) {
            $sql .= " AND COALESCE(f.fk_projet, 0) = ".$project_id;
        }

        $res = $this->db->query($sql);
        if (!$res) {
            return;
        }

        while ($obj = $this->db->fetch_object($res)) {
            if (!in_array((int) $obj->product_type, array(0, 1), true)) { continue; }
            if (!empty($obj->fk_remise_except) && (int) $obj->fk_remise_except > 0) { continue; }

            $pid = (int) $obj->projet;
            $ym  = (string) $obj->mois;
            $acc = $this->parent->resolveLineAccountNumber($obj, 'buy');
            $net = (float) $obj->total_ht;

            $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($this->parent->isCotraitanceAccount($acc)) {
                $projets[$pid]['months'][$ym]['tab_fac'] -= $net;
                $projets[$pid]['tot_tab_fac']            -= $net;
                continue;
            }
            if ($this->parent->getFacSpecialType($acc) === 'cie') {
                $projets[$pid]['months'][$ym]['tab_fac'] += $net;
                $projets[$pid]['tot_tab_fac']            += $net;
                continue;
            }
            if (!str_starts_with($acc, '6')) {
                continue;
            }

            $projets[$pid]['months'][$ym]['tab_faf'] += $net;
            $projets[$pid]['tot_tab_faf']            += $net;
        }
    }
    private function loadBookkeepingValues(array &$projets, int $year, int $project_id): bool
    {
        global $conf;
        $sql  = "SELECT b.doc_type, b.numero_compte, b.debit, b.credit, DATE_FORMAT(b.doc_date, '%Y-%m') AS mois, ";
        $sql .= "COALESCE(f.fk_projet, ff.fk_projet, 0) AS projet, COALESCE(p1.ref, p2.ref) AS projet_ref, COALESCE(p1.title, p2.title) AS projet_titre, ";
        $sql .= "COALESCE(p1.fk_soc, 0) AS proj_socid, COALESCE(f.fk_soc, 0) AS fac_socid ";
        $sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping b ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture f ON (b.doc_type = 'customer_invoice' AND f.rowid = b.fk_doc) ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON (b.doc_type = 'supplier_invoice' AND ff.rowid = b.fk_doc) ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p1 ON p1.rowid = f.fk_projet ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p2 ON p2.rowid = ff.fk_projet ";
        $sql .= "WHERE YEAR(b.doc_date) = ".$year." AND b.entity = ".((int) $conf->entity)." AND b.doc_type IN ('customer_invoice', 'supplier_invoice')";
        if ($project_id > 0) {
            $sql .= " AND COALESCE(f.fk_projet, ff.fk_projet, 0) = ".$project_id;
        }

        $res = $this->db->query($sql);
        if (!$res || $this->db->num_rows($res) === 0) {
            return false;
        }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = (string) $obj->mois;
            $acc = (string) $obj->numero_compte;

            if ($obj->doc_type === 'customer_invoice') {
                if ($pid > 0 && (int) $obj->proj_socid > 0 && (int) $obj->fac_socid !== (int) $obj->proj_socid) {
                    continue;
                }
                if ($this->parent->getFacSpecialType($acc) !== 'rg' && str_starts_with($acc, '7')) {
                    $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);
                    $val = ((float) $obj->credit) - ((float) $obj->debit);
                    $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                    $projets[$pid]['tot_cpt_fac']            += $val;
                }
            } elseif ($obj->doc_type === 'supplier_invoice') {
                $this->parent->calcul->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);
                $val = ((float) $obj->debit) - ((float) $obj->credit);
                if ($this->parent->isCotraitanceAccount($acc)) {
                    $projets[$pid]['months'][$ym]['cpt_fac'] -= $val;
                    $projets[$pid]['tot_cpt_fac']            -= $val;
                } elseif ($this->parent->getFacSpecialType($acc) === 'cie') {
                    $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                    $projets[$pid]['tot_cpt_fac']            += $val;
                } elseif (str_starts_with($acc, '6')) {
                    $projets[$pid]['months'][$ym]['cpt_faf'] += $val;
                    $projets[$pid]['tot_cpt_faf']            += $val;
                }
            }
        }
        return true;
    }

    /** @return array{projets: array<int, mixed>, has_compta: bool} */
    /** @return array{projets: array<int, mixed>, has_compta: bool} */
    public function getConsolidatedData(int $year, int $project_id = 0): array
    {
        $projets = array();
        $this->parent->calcul->loadFacValues($projets, $year, $project_id);
        $this->parent->calcul->loadFafValues($projets, $year, $project_id);
        $this->parent->calcul->loadWecFaeValues($projets, $year, $project_id);
        $this->loadTabFacValues($projets, $year, $project_id);
        $this->loadTabFafValues($projets, $year, $project_id);
        $has_compta = $this->loadBookkeepingValues($projets, $year, $project_id);

        $seuil = $this->parent->getSeuilEcart();
        foreach ($projets as $pid => &$p) {
            ksort($p['months']);
            foreach ($p['months'] as $ym => &$m) {
                $m['cpt_fac'] = round((float) $m['cpt_fac'], 2);
                $m['cpt_faf'] = round((float) $m['cpt_faf'], 2);

                $somme_bloc_fac     = $m['disp_fac'] + $m['cotraitance'] + $m['cotraitance_fac'] + $m['penalite'] + $m['cie'] + $m['revision'] + $m['orph_fac'];
                $m['ecart_fac_tab'] = round($somme_bloc_fac - $m['tab_fac'], 2);
                $m['ecart_fac_cpt'] = $has_compta ? round($m['tab_fac'] - $m['cpt_fac'], 2) : 0.0;
                $m['has_alert_fac'] = (abs($m['orph_fac']) >= $seuil || abs($m['ecart_fac_tab']) >= $seuil || abs($m['ecart_fac_cpt']) >= $seuil);

                $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
                $m['ecart_faf_cpt'] = $has_compta ? round($m['tab_faf'] - $m['cpt_faf'], 2) : 0.0;
                $m['has_alert_faf'] = (abs($m['orph_faf']) >= $seuil || abs($m['ecart_faf_tab']) >= $seuil || abs($m['ecart_faf_cpt']) >= $seuil);
            }
            unset($m);

            $p['tot_cpt_fac'] = round((float) $p['tot_cpt_fac'], 2);
            $p['tot_cpt_faf'] = round((float) $p['tot_cpt_faf'], 2);
        }
        unset($p);

        $this->parent->calcul->attachProjectsStatus($projets, $project_id);
        $this->parent->calcul->attachProjectsMarketValues($projets, $project_id);

        uasort($projets, static fn(array $a, array $b): int => strcmp((string) $a['ref'], (string) $b['ref']));
        return array('projets' => $projets, 'has_compta' => $has_compta);
    }
    /** @return array<int, array{label: string, url: string}> */
    public function getControleDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array
    {
        global $conf;
        $items = array();
        if (empty($projet_id)) {
            return $items;
        }

        $proj = new Project($this->db);
        if ($proj->fetch($projet_id) <= 0) {
            return $items;
        }
        $proj_socid = (int) $proj->socid;

        if ($type === 'wec_fae') {
            $ent   = (int) $conf->entity;
            $mEsc  = $this->db->escape($mois);
            $sql_w = "SELECT fac, fac_ref, account_number, is_same_tier, SUM(wec_fae) AS sum_wec ";
            $sql_w .= "FROM ".MAIN_DB_PREFIX."an_facdet_task ";
            $sql_w .= "WHERE projet = ".$projet_id." AND mois = '".$mEsc."' AND entity = ".$ent." ";
            $sql_w .= "GROUP BY fac, fac_ref, account_number, is_same_tier";
            $res_w = $this->db->query($sql_w);
            if ($res_w) {
                while ($rw = $this->db->fetch_object($res_w)) {
                    if ($projet_id > 0 && (int) $rw->is_same_tier !== 1) { continue; }
                    $acc = (string) $rw->account_number;
                    if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }
                    $val = round((float) $rw->sum_wec, 2);
                    if (abs($val) >= 0.005) {
                        $items[] = array('label' => $rw->fac_ref.' ('.price($val).' €)', 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$rw->fac);
                    }
                }
            }
            return $items;
        }

        if ($type === 'prorata') {
            foreach ($this->parent->calcul->computeProjectSituationDeltas($proj) as $row) {
                if ($row['ym'] === $mois && abs((float) $row['prorata']) >= 0.005) {
                    $items[] = array(
                        'label' => $row['ref'].' ('.price((float) $row['prorata']).' €)',
                        'url'   => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$row['id'],
                    );
                }
            }
            return $items;
        }

        $grouped      = array();
        $fac_task_map = array();
        $ent          = (int) $conf->entity;
        $mEsc         = $this->db->escape($mois);

        if (in_array($type, array('disp_fac', 'orph_fac'), true) || $task_id !== null) {
            $res_v = $this->db->query("SELECT facdet, task, statut_lien FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE projet = ".$projet_id." AND mois = '".$mEsc."' AND entity = ".$ent);
            if ($res_v) {
                while ($rv = $this->db->fetch_object($res_v)) {
                    $fac_task_map[(int) $rv->facdet] = array('task' => (int) $rv->task, 'statut' => (string) $rv->statut_lien);
                }
            }
        }

        // 1. Factures clients du mois uniquement (regroupées par facture : Ref + Somme HT)
        if (in_array($type, array('disp_fac', 'orph_fac', 'cotraitance_fac', 'penalite', 'rg', 'cie', 'revision', 'tab_fac'), true)) {
            $sql_f  = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture ";
            $sql_f .= "WHERE fk_projet = ".$projet_id." AND DATE_FORMAT(datef, '%Y-%m') = '".$mEsc."' ";
            $sql_f .= "AND fk_statut > 0 AND type != ".((int) Facture::TYPE_DEPOSIT)." AND entity = ".$ent;
            if ($proj_socid > 0) {
                $sql_f .= " AND fk_soc = ".$proj_socid;
            }
            $res_f = $this->db->query($sql_f);
            if ($res_f) {
                while ($rf = $this->db->fetch_object($res_f)) {
                    $fac = new Facture($this->db);
                    if ($fac->fetch((int) $rf->rowid) <= 0) { continue; }

                    $fac->fetch_lines();
                    foreach (($fac->lines ?? array()) as $line) {
                        if (!in_array((int) $line->product_type, array(0, 1), true) || !empty($line->fk_remise_except)) { continue; }
                        $lid   = (int) $line->id;
                        $tinfo = $fac_task_map[$lid] ?? array('task' => 0, 'statut' => 'ORPHELIN');
                        if ($task_id !== null && (($task_id > 0 && $tinfo['task'] !== $task_id) || ($task_id === 0 && $tinfo['task'] !== 0))) { continue; }

                        $acc   = $this->parent->resolveLineAccountNumber($line, 'sell');
                        $spec  = $this->parent->getFacSpecialType($acc);
                        $match = ($type === 'tab_fac' && $spec !== 'rg' && str_starts_with($acc, '7'))
                              || ($type === 'disp_fac' && $spec === null && str_starts_with($acc, '7') && $tinfo['statut'] !== 'ORPHELIN')
                              || ($type === 'orph_fac' && $spec === null && str_starts_with($acc, '7') && $tinfo['statut'] === 'ORPHELIN')
                              || ($spec === $type);

                        if ($match) {
                            $net = $this->parent->getNetLineTotalHT($lid, (int) $fac->type, (float) $line->total_ht);
                            $key = 'FAC_'.$fac->id;
                            if (!isset($grouped[$key])) {
                                $grouped[$key] = array('ref' => (string) $fac->ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id);
                            }
                            $grouped[$key]['amount'] += $net;
                        }
                    }
                }
            }
        }
        // 2. Factures fournisseurs du mois uniquement (niveau facture pour tab_faf, agrégé sinon)
        if (in_array($type, array('disp_faf', 'orph_faf', 'cotraitance', 'cie', 'tab_faf', 'tab_fac'), true) || str_starts_with($type, 'disp_faf_prod_')) {
            $target_prod = str_starts_with($type, 'disp_faf_prod_') ? substr($type, 14) : null;

            if ($type === 'tab_faf' && $task_id === null) {
                $sql_ff  = "SELECT f.rowid, f.ref, f.total_ht FROM ".MAIN_DB_PREFIX."facture_fourn f ";
                $sql_ff .= "WHERE f.fk_projet = ".$projet_id." AND DATE_FORMAT(f.datef, '%Y-%m') = '".$mEsc."' ";
                $sql_ff .= "AND f.fk_statut > 0 AND f.type != ".((int) FactureFournisseur::TYPE_DEPOSIT)." AND f.entity = ".$ent;
                $res_ff = $this->db->query($sql_ff);
                if ($res_ff) {
                    while ($rff = $this->db->fetch_object($res_ff)) {
                        $grouped['FAF_'.$rff->rowid] = array(
                            'ref'    => (string) $rff->ref,
                            'amount' => (float) $rff->total_ht,
                            'url'    => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$rff->rowid,
                        );
                    }
                }
            } else {
                $sql_ff  = "SELECT f.rowid AS faf, f.ref AS faf_ref, fd.fk_product AS prod_id, fd.fk_code_ventilation, fd.total_ht, v.account_number, v.statut_lien ";
                $sql_ff .= "FROM ".MAIN_DB_PREFIX."facture_fourn f ";
                $sql_ff .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fd ON fd.fk_facture_fourn = f.rowid ";
                $sql_ff .= "LEFT JOIN ".MAIN_DB_PREFIX."an_fafdet_task v ON v.fafdet = fd.rowid ";
                $sql_ff .= "WHERE f.fk_projet = ".$projet_id." AND DATE_FORMAT(f.datef, '%Y-%m') = '".$mEsc."' ";
                $sql_ff .= "AND f.fk_statut > 0 AND f.type != ".((int) FactureFournisseur::TYPE_DEPOSIT)." AND f.entity = ".$ent." ";
                $sql_ff .= "AND fd.product_type IN (0, 1) AND COALESCE(fd.fk_remise_except, 0) = 0";
                if ($task_id !== null) {
                    $sql_ff .= ($task_id > 0) ? " AND v.task = ".$task_id : " AND COALESCE(v.task, 0) = 0";
                }
                $res_ff = $this->db->query($sql_ff);
                if ($res_ff) {
                    while ($obj = $this->db->fetch_object($res_ff)) {
                        $acc   = !empty($obj->account_number) ? (string) $obj->account_number : $this->parent->resolveLineAccountNumber($obj, 'buy');
                        $pkey  = ((int) $obj->prod_id > 0) ? 'P_'.$obj->prod_id : 'P_LIBRE';
                        $is_ct = $this->parent->isCotraitanceAccount($acc);
                        $is_ci = ($this->parent->getFacSpecialType($acc) === 'cie');
                        $st    = (string) ($obj->statut_lien ?? 'ORPHELIN');
                        $match = ($type === 'cotraitance' && $is_ct)
                              || ($type === 'tab_fac' && ($is_ct || $is_ci))
                              || ($type === 'cie' && $is_ci)
                              || ($type === 'orph_faf' && !$is_ct && !$is_ci && str_starts_with($acc, '6') && $st === 'ORPHELIN')
                              || ($type === 'disp_faf' && !$is_ct && !$is_ci && str_starts_with($acc, '6') && $st !== 'ORPHELIN')
                              || ($target_prod !== null && !$is_ct && !$is_ci && str_starts_with($acc, '6') && $st !== 'ORPHELIN' && $pkey === $target_prod);

                        if ($match) {
                            $val = ($is_ct && in_array($type, array('cotraitance', 'tab_fac'), true)) ? -((float) $obj->total_ht) : (float) $obj->total_ht;
                            $key = 'FAF_'.$obj->faf;
                            if (!isset($grouped[$key])) {
                                $grouped[$key] = array('ref' => (string) $obj->faf_ref, 'amount' => 0.0, 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$obj->faf);
                            }
                            $grouped[$key]['amount'] += $val;
                        }
                    }
                }
            }
        }

        // 3. Écritures comptables regroupées par pièce (piece_num + doc_ref + somme + lien Grand Livre)
        if ($type === 'cpt_fac' || $type === 'cpt_faf') {
            $sql  = "SELECT b.piece_num, b.doc_type, b.fk_doc, b.doc_ref, b.numero_compte, b.debit, b.credit ";
            $sql .= "FROM ".MAIN_DB_PREFIX."accounting_bookkeeping b ";
            $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture f ON (b.doc_type = 'customer_invoice' AND f.rowid = b.fk_doc) ";
            $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON (b.doc_type = 'supplier_invoice' AND ff.rowid = b.fk_doc) ";
            $sql .= "WHERE COALESCE(f.fk_projet, ff.fk_projet, 0) = ".$projet_id." AND DATE_FORMAT(b.doc_date, '%Y-%m') = '".$mEsc."' ";
            $sql .= "AND b.entity = ".$ent." AND b.doc_type IN ('customer_invoice', 'supplier_invoice')";

            $res = $this->db->query($sql);
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $acc    = (string) $obj->numero_compte;
                    $signed = null;
                    if ($type === 'cpt_fac' && $obj->doc_type === 'customer_invoice' && $this->parent->getFacSpecialType($acc) !== 'rg' && str_starts_with($acc, '7')) {
                        $signed = ((float) $obj->credit) - ((float) $obj->debit);
                    } elseif ($type === 'cpt_fac' && $obj->doc_type === 'supplier_invoice' && ($this->parent->isCotraitanceAccount($acc) || $this->parent->getFacSpecialType($acc) === 'cie')) {
                        $val    = ((float) $obj->debit) - ((float) $obj->credit);
                        $signed = $this->parent->isCotraitanceAccount($acc) ? -$val : $val;
                    } elseif ($type === 'cpt_faf' && $obj->doc_type === 'supplier_invoice' && !$this->parent->isCotraitanceAccount($acc) && $this->parent->getFacSpecialType($acc) !== 'cie' && str_starts_with($acc, '6')) {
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
        }

        foreach ($grouped as $g) {
            if (abs((float) $g['amount']) >= 0.005) {
                $items[] = array('label' => $g['ref'].' ('.price(round((float) $g['amount'], 2)).' €)', 'url' => $g['url']);
            }
        }

        return $items;
    }
}


