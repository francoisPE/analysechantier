<?php

class AnalyseChantierControle
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent) { $this->db = $parent->db; }

    /** Charge les références de contrôle (Depuis FAC/FAF, Compta FAC/FAF, Prorata) */
    private function loadVerificationSources(array &$projets, bool &$has_compta, int $year, int $project_id): void
    {
        global $conf;
        $calc = $this->parent->calcul;
        $sql  = "SELECT * FROM ".MAIN_DB_PREFIX."an_controle_mensuel WHERE annee = ".$year." AND entity = ".((int) $conf->entity);
        if ($project_id > 0) { $sql .= " AND projet_id = ".$project_id; }

        $res = $this->db->query($sql);
        if (!$res) { return; }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet_id;
            $ym  = (string) $obj->mois;
            $src = (string) $obj->source_type;
            $acc = (string) $obj->account_number;
            $val = (float) $obj->montant_ht;
            $calc->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($src === 'NATIF_PRORATA') {
                $pro = (float) $obj->prorata;
                $projets[$pid]['months'][$ym]['prorata'] += $pro;
                $projets[$pid]['tot_prorata'] += $pro;
            } elseif ($src === 'NATIF_FAC' && $this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) {
                $projets[$pid]['months'][$ym]['tab_fac'] += $val;
                $projets[$pid]['tot_tab_fac'] += $val;
            } elseif ($src === 'NATIF_FAF') {
                if ($this->parent->isCotraitanceAccount($acc)) {
                    $projets[$pid]['months'][$ym]['tab_fac'] -= $val;
                    $projets[$pid]['tot_tab_fac'] -= $val;
                } elseif (str_starts_with($acc, '6')) {
                    $projets[$pid]['months'][$ym]['tab_faf'] += $val;
                    $projets[$pid]['tot_tab_faf'] += $val;
                }
            } elseif ($src === 'COMPTA_FAC' && $this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) {
                $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                $projets[$pid]['tot_cpt_fac'] += $val;
                if ($val != 0.0) { $has_compta = true; }
            } elseif ($src === 'COMPTA_FAF') {
                if ($this->parent->isCotraitanceAccount($acc)) {
                    $projets[$pid]['months'][$ym]['cpt_fac'] -= $val;
                    $projets[$pid]['tot_cpt_fac'] -= $val;
                    if ($val != 0.0) { $has_compta = true; }
                } elseif (str_starts_with($acc, '6')) {
                    $projets[$pid]['months'][$ym]['cpt_faf'] += $val;
                    $projets[$pid]['tot_cpt_faf'] += $val;
                    if ($val != 0.0) { $has_compta = true; }
                }
            }
        }
    }

    /** Vérifie les écarts et lève les alertes selon ANALYSECHANTIER_SEUIL_ECART */
    private function verifyAlerts(array &$projets, bool $has_compta): void
    {
        $seuil = $this->parent->getSeuilEcart();
        foreach ($projets as $pid => &$p) {
            ksort($p['months']);
            foreach ($p['months'] as $ym => &$m) {
                foreach (array('disp_fac', 'orph_fac', 'tab_fac', 'cpt_fac', 'disp_faf', 'orph_faf', 'tab_faf', 'cpt_faf', 'wec_fae') as $k) {
                    $m[$k] = round($m[$k], 2);
                }
                $has_cpt_fac = ($has_compta && abs($m['cpt_fac']) >= $seuil);
                $has_cpt_faf = ($has_compta && abs($m['cpt_faf']) >= $seuil);
                if ($has_cpt_fac) { $p['tot_disp_fac_cpt_only'] += $m['disp_fac']; }
                if ($has_cpt_faf) { $p['tot_disp_faf_cpt_only'] += $m['disp_faf']; }

                $m['ecart_fac_tab'] = round(($m['disp_fac'] + $m['orph_fac']) - $m['tab_fac'], 2);
                $m['ecart_fac_cpt'] = $has_cpt_fac ? round($m['disp_fac'] - $m['cpt_fac'], 2) : 0.0;
                $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
                $m['ecart_faf_cpt'] = $has_cpt_faf ? round($m['disp_faf'] - $m['cpt_faf'], 2) : 0.0;

                $m['has_alert_fac'] = (abs($m['ecart_fac_tab']) >= $seuil || abs($m['orph_fac']) >= $seuil || ($has_cpt_fac && abs($m['ecart_fac_cpt']) >= $seuil));
                $m['has_alert_faf'] = (abs($m['ecart_faf_tab']) >= $seuil || abs($m['orph_faf']) >= $seuil || ($has_cpt_faf && abs($m['ecart_faf_cpt']) >= $seuil));
            }
            unset($m);
        }
        unset($p);
    }

    /** Point d'entrée consolidé : 1. Calcul des valeurs -> 2. Vérification comptable */
    public function getConsolidatedData(int $year, int $project_id = 0): array
    {
        $projets    = array();
        $has_compta = false;

        // 1. Calcul des valeurs de colonnes, avancement et en-tête marché
        $this->parent->calcul->loadFacValues($projets, $year, $project_id);
        $this->parent->calcul->loadFafValues($projets, $year, $project_id);
        $this->parent->calcul->loadWecFaeValues($projets, $year, $project_id);
        $this->parent->calcul->attachProjectsStatus($projets, $project_id);
        $this->parent->calcul->attachProjectsMarketValues($projets, $project_id);

        // 2. Vérification de cohérence et calcul des alertes
        $this->loadVerificationSources($projets, $has_compta, $year, $project_id);
        $this->verifyAlerts($projets, $has_compta);

        uasort($projets, static fn(array $a, array $b): int => strcmp((string) $a['ref'], (string) $b['ref']));
        return array('projets' => $projets, 'has_compta' => $has_compta);
    }


    /** @return int[] */
    private function getProjectOrOrphanDocIds(int $projet_id, string $mois, string $doc_family): array
    {
        global $conf;
        $ids = array();
        if ($projet_id > 0) {
            $proj = new Project($this->db);
            if ($proj->fetch($projet_id) > 0) {
                $raw = ($doc_family === 'fac') ? $proj->getElementList('facture', 'facture') : $proj->getElementList('invoice_supplier', 'facture_fourn');
                if (is_array($raw)) { $ids = array_map('intval', $raw); }
            }
        } else {
            $view = ($doc_family === 'fac') ? 'an_facdet_task' : 'an_fafdet_task';
            $col  = ($doc_family === 'fac') ? 'fac' : 'faf';
            $res  = $this->db->query("SELECT DISTINCT ".$col." AS doc_id FROM ".MAIN_DB_PREFIX.$view." WHERE projet = 0 AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity));
            if ($res) { while ($obj = $this->db->fetch_object($res)) { $ids[] = (int) $obj->doc_id; } }
        }
        return array_unique($ids);
    }

    /** @return array<int, array{label: string, url: string}> */
    private function getViewLineDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array
    {
        global $conf;
        $items    = array();
        $mois_esc = $this->db->escape($mois);
        $entity   = (int) $conf->entity;

        if (in_array($type, array('disp_fac', 'orph_fac', 'penalite', 'rg', 'cie', 'revision'), true)) {
            $res    = $this->db->query("SELECT * FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE projet = ".$projet_id." AND mois = '".$mois_esc."' AND entity = ".$entity." ORDER BY fac_ref ASC, rang ASC");
            $by_doc = array();
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $acc  = (string) $obj->account_number;
                    $net  = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
                    $spec = $this->parent->getFacSpecialType($acc);
                    $keep = match ($type) {
                        'penalite', 'rg', 'cie', 'revision' => ($spec === $type),
                        'orph_fac' => ($spec === null && str_starts_with($acc, '7') && $obj->statut_lien === 'ORPHELIN'),
                        'disp_fac' => ($spec === null && str_starts_with($acc, '7') && $obj->statut_lien !== 'ORPHELIN'),
                        default    => false,
                    };
                    if ($keep && $task_id !== null) { $keep = (((int) $obj->task > 0 ? (int) $obj->task : -1) === $task_id); }
                    if ($keep) {
                        $fid = (int) $obj->fac;
                        if (!isset($by_doc[$fid])) {
                            $url = ($type === 'orph_fac') ? dol_buildpath('/analysechantier/tabs/orphelins.php', 1) : DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid;
                            $by_doc[$fid] = array('ref' => (string) $obj->fac_ref, 'url' => $url, 'amount' => 0.0);
                        }
                        $by_doc[$fid]['amount'] += $net;
                    }
                }
            }
            foreach ($by_doc as $d) { $items[] = array('label' => $d['ref'].' : '.price(round($d['amount'], 2)).' €', 'url' => $d['url']); }
        }

        if (in_array($type, array('disp_faf', 'orph_faf', 'disp_fac', 'orph_fac', 'cie'), true) || str_starts_with($type, 'disp_faf_prod_')) {
            $res    = $this->db->query("SELECT * FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet = ".$projet_id." AND mois = '".$mois_esc."' AND entity = ".$entity." ORDER BY faf_ref ASC, rang ASC");
            $by_doc = array();
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $acc    = (string) $obj->account_number;
                    $net    = (float) $obj->total_ht;
                    $is_cot = $this->parent->isCotraitanceAccount($acc);
                    $keep   = false;
                    $delta  = $net;
                    $suffix = '';

                    if ($is_cot && in_array($type, array('disp_fac', 'orph_fac'), true)) {
                        $keep   = ($type === 'orph_fac') ? ($obj->statut_lien === 'ORPHELIN') : ($obj->statut_lien !== 'ORPHELIN');
                        $delta  = -$net;
                        $suffix = ' (Cotraitance)';
                    } elseif ($type === 'cie' && $this->parent->getFacSpecialType($acc) === 'cie') {
                        $keep   = true;
                        $suffix = ' (CIE Fourn.)';
                    } elseif (!$is_cot && str_starts_with($acc, '6') && (in_array($type, array('disp_faf', 'orph_faf'), true) || str_starts_with($type, 'disp_faf_prod_'))) {
                        $keep = ($type === 'orph_faf') ? ($obj->statut_lien === 'ORPHELIN') : ($obj->statut_lien !== 'ORPHELIN');
                        if ($keep && str_starts_with($type, 'disp_faf_prod_')) {
                            $keep = (substr($type, strlen('disp_faf_prod_')) === (((int) $obj->prod_id > 0) ? 'P_'.$obj->prod_id : 'Z_LIBRE'));
                        }
                    }
                    if ($keep && $task_id !== null) { $keep = (((int) $obj->task > 0 ? (int) $obj->task : -1) === $task_id); }
                    if ($keep) {
                        $ffid = (int) $obj->faf;
                        if (!isset($by_doc[$ffid])) {
                            $url = ($type === 'orph_faf' && $projet_id > 0) ? dol_buildpath('/analysechantier/tabs/faf_taches.php?id='.$projet_id, 1) : DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$ffid;
                            $by_doc[$ffid] = array('ref' => $obj->faf_ref.$suffix, 'url' => $url, 'amount' => 0.0);
                        }
                        $by_doc[$ffid]['amount'] += $delta;
                    }
                }
            }
            foreach ($by_doc as $d) { $items[] = array('label' => $d['ref'].' : '.price(round($d['amount'], 2)).' €', 'url' => $d['url']); }
        }

        if ($type === 'prorata') {
            foreach ($this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac') as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type !== Facture::TYPE_DEPOSIT && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $pro = (float) ($fac->prorata_discount ?? 0.0);
                    if ($pro != 0.0) { $items[] = array('label' => $fac->ref.' : '.price(round($pro, 2)).' €', 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id); }
                }
            }
        }
        return $items;
    }
    /** @return array<int, array{label: string, url: string}> */
    private function getNativeInvoiceDetails(int $projet_id, string $mois, string $mode): array
    {
        $items = array();
        if ($mode === 'fac') {
            foreach ($this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac') as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type !== Facture::TYPE_DEPOSIT && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $fac->fetch_lines();
                    $sum = 0.0;
                    foreach ($fac->lines as $l) {
                        if (!in_array((int) $l->product_type, array(0, 1), true) || $this->isDepositDeductionLine($l, 'sell')) { continue; }
                        $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                        if ($this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) { $sum += (float) $l->total_ht; }
                    }
                    if ($sum != 0.0) { $items[] = array('label' => $fac->ref.' : '.price(round($sum, 2)).' €', 'url' => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id); }
                }
            }
        }
        foreach ($this->getProjectOrOrphanDocIds($projet_id, $mois, 'faf') as $ffid) {
            $faf = new FactureFournisseur($this->db);
            if ($faf->fetch($ffid) > 0 && $faf->statut > FactureFournisseur::STATUS_DRAFT && (int) $faf->type !== FactureFournisseur::TYPE_DEPOSIT && dol_print_date($faf->date, '%Y-%m') === $mois) {
                $faf->fetch_lines();
                $sum = 0.0;
                foreach ($faf->lines as $l) {
                    if ((int) $l->product_type === 9 || $this->isDepositDeductionLine($l, 'buy')) { continue; }
                    $acc    = $this->parent->resolveLineAccountNumber($l, 'buy');
                    $is_cot = $this->parent->isCotraitanceAccount($acc);
                    if ($mode === 'fac' && $is_cot) { $sum -= (float) $l->total_ht; }
                    elseif ($mode === 'faf' && !$is_cot && str_starts_with($acc, '6')) { $sum += (float) $l->total_ht; }
                }
                if ($sum != 0.0) {
                    $items[] = array('label' => $faf->ref.(($mode === 'fac') ? ' (Cotraitance)' : '').' : '.price(round($sum, 2)).' €', 'url' => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id);
                }
            }
        }
        return $items;
    }

    /** @return array<int, array{label: string, url: string}> */
    private function getBookkeepingDetails(int $projet_id, string $mois, string $mode): array
    {
        $items = array();
        if (!class_exists('BookKeeping')) { return $items; }
        $by_piece = array();
        if ($mode === 'fac') {
            foreach ($this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac') as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $bk = new BookKeeping($this->db);
                    $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'customer_invoice', 't.fk_doc' => (int) $fac->id));
                    foreach ($bk->lines as $bkl) {
                        $acc = (string) $bkl->numero_compte;
                        if ($this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) {
                            $pnum = $bkl->piece_num;
                            if (!isset($by_piece[$pnum])) { $by_piece[$pnum] = array('ref' => $bkl->doc_ref, 'amount' => 0.0); }
                            $by_piece[$pnum]['amount'] += ((float) $bkl->credit - (float) $bkl->debit);
                        }
                    }
                }
            }
        }
        foreach ($this->getProjectOrOrphanDocIds($projet_id, $mois, 'faf') as $ffid) {
            $faf = new FactureFournisseur($this->db);
            if ($faf->fetch($ffid) > 0 && dol_print_date($faf->date, '%Y-%m') === $mois) {
                $bk = new BookKeeping($this->db);
                $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'supplier_invoice', 't.fk_doc' => (int) $faf->id));
                foreach ($bk->lines as $bkl) {
                    $acc    = (string) $bkl->numero_compte;
                    $is_cot = $this->parent->isCotraitanceAccount($acc);
                    $match  = ($mode === 'fac') ? $is_cot : (!$is_cot && str_starts_with($acc, '6'));
                    if ($match) {
                        $pnum = $bkl->piece_num;
                        if (!isset($by_piece[$pnum])) { $by_piece[$pnum] = array('ref' => $bkl->doc_ref, 'amount' => 0.0); }
                        $val = ((float) $bkl->debit - (float) $bkl->credit);
                        $by_piece[$pnum]['amount'] += ($mode === 'fac') ? -$val : $val;
                    }
                }
            }
        }
        foreach ($by_piece as $pnum => $info) {
            $items[] = array('label' => 'Écriture #'.$pnum.' ('.$info['ref'].') : '.price(round($info['amount'], 2)).' €', 'url' => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$pnum);
        }
        return $items;
    }

    /** @return array<int, array{label: string, url: string}> */
    private function getSituationUnbilledDetails(int $projet_id, string $mois): array
    {
        $items = array();
        $proj  = new Project($this->db);
        if ($proj->fetch($projet_id) <= 0) { return $items; }

        foreach ($this->parent->calcul->computeProjectSituationDeltas($proj) as $row) {
            if ($row['ym'] === $mois && abs($row['wec_fae']) >= 0.005) {
                $items[] = array(
                    'label' => $row['ref'].' : '.price($row['wec_fae']).' €',
                    'url'   => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$row['id']
                );
            }
        }
        return $items;
    }

    /** @return array<int, array{label: string, url: string}> */
    public function getControleDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array
    {
        return match ($type) {
            'tab_fac' => $this->getNativeInvoiceDetails($projet_id, $mois, 'fac'),
            'tab_faf' => $this->getNativeInvoiceDetails($projet_id, $mois, 'faf'),
            'cpt_fac' => $this->getBookkeepingDetails($projet_id, $mois, 'fac'),
            'cpt_faf' => $this->getBookkeepingDetails($projet_id, $mois, 'faf'),
            'wec_fae' => $this->getSituationUnbilledDetails($projet_id, $mois),
            default   => $this->getViewLineDetails($type, $projet_id, $mois, $task_id),
        };
    }
}

