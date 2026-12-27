<?php

class AnalyseChantierCalcul
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent) { $this->db = $parent->db; }

    /** @return array<string, mixed> */
    public function initMonth(): array
    {
        return array(
            'disp_fac' => 0.0, 'orph_fac' => 0.0, 'tab_fac' => 0.0, 'cpt_fac' => 0.0,
            'penalite' => 0.0, 'rg' => 0.0, 'cie' => 0.0, 'revision' => 0.0, 'prorata' => 0.0,
            'wec_fae'  => 0.0,
            'disp_faf' => 0.0, 'orph_faf' => 0.0, 'tab_faf' => 0.0, 'cpt_faf' => 0.0, 'tasks' => array()
        );
    }

    /** @return array<string, mixed> */
    public function initProjet(?string $ref, ?string $titre): array
    {
        return array(
            'ref' => $ref ?: 'SANS-PROJ', 'titre' => $titre ?: 'Sans projet rattaché', 'months' => array(),
            'progress_pct' => 0.0, 'status_label' => 'Non démarré', 'status_badge' => 'badge-status0',
            'market_devis_ht' => 0.0, 'market_os_ht' => 0.0, 'market_fac_ht' => 0.0, 'market_cotraitance_ht' => 0.0, 'market_lots' => array(),
            'tot_disp_fac' => 0.0, 'tot_orph_fac' => 0.0, 'tot_tab_fac' => 0.0, 'tot_cpt_fac' => 0.0, 'tot_disp_fac_cpt_only' => 0.0,
            'tot_penalite' => 0.0, 'tot_rg' => 0.0, 'tot_cie' => 0.0, 'tot_revision' => 0.0, 'tot_prorata' => 0.0,
            'tot_wec_fae'  => 0.0,
            'tot_disp_faf' => 0.0, 'tot_orph_faf' => 0.0, 'tot_tab_faf' => 0.0, 'tot_cpt_faf' => 0.0, 'tot_disp_faf_cpt_only' => 0.0
        );
    }

    public function ensureProjetMonth(array &$projets, int $pid, string $ym, ?string $ref, ?string $titre): void
    {
        if (!isset($projets[$pid])) { $projets[$pid] = $this->initProjet($ref, $titre); }
        if (!isset($projets[$pid]['months'][$ym])) { $projets[$pid]['months'][$ym] = $this->initMonth(); }
    }

    private function addTaskAmount(array &$projets, int $pid, string $ym, int $tid, string $tref, string $tlabel, string $field, float $amount): void
    {
        if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
            $projets[$pid]['months'][$ym]['tasks'][$tid] = array('ref' => $tref, 'label' => $tlabel, 'fac_ht' => 0.0, 'faf_ht' => 0.0, 'heures' => 0.0, 'cout_mo' => 0.0);
        }
        $projets[$pid]['months'][$ym]['tasks'][$tid][$field] += $amount;
    }

    public function loadFacValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_facdet_task v LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity);
        if ($project_id > 0) { $sql .= " AND v.projet = ".$project_id; }

        $res = $this->db->query($sql);
        if (!$res) { return; }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = (string) $obj->mois;
            $net = $this->parent->getNetLineTotalHT((int) $obj->facdet, (int) $obj->fac_type, (float) $obj->total_ht);
            $acc = (string) $obj->account_number;
            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            $special = $this->parent->getFacSpecialType($acc);
            if ($special !== null) {
                $projets[$pid]['months'][$ym][$special] += $net;
                $projets[$pid]['tot_'.$special] += $net;
                continue;
            }
            if (!str_starts_with($acc, '7')) { continue; }

            if ($obj->statut_lien === 'ORPHELIN') {
                $projets[$pid]['months'][$ym]['orph_fac'] += $net;
                $projets[$pid]['tot_orph_fac'] += $net;
            } else {
                $projets[$pid]['months'][$ym]['disp_fac'] += $net;
                $projets[$pid]['tot_disp_fac'] += $net;
                $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, (string) $obj->task_ref, (string) $obj->task_label, 'fac_ht', $net);
            }
        }
    }

    public function loadFafValues(array &$projets, int $year, int $project_id): void
    {
        global $conf;
        $sql = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."an_fafdet_task v LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity);
        if ($project_id > 0) { $sql .= " AND v.projet = ".$project_id; }

        $res = $this->db->query($sql);
        if (!$res) { return; }

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = (string) $obj->mois;
            $net = (float) $obj->total_ht;
            $acc = (string) $obj->account_number;
            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($this->parent->isCotraitanceAccount($acc)) {
                $ded = -$net;
                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['months'][$ym]['orph_fac'] += $ded;
                    $projets[$pid]['tot_orph_fac'] += $ded;
                } else {
                    $projets[$pid]['months'][$ym]['disp_fac'] += $ded;
                    $projets[$pid]['tot_disp_fac'] += $ded;
                    $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, (string) $obj->task_ref, (string) $obj->task_label, 'fac_ht', $ded);
                }
                continue;
            }
            if (!str_starts_with($acc, '6')) { continue; }

            if ($obj->statut_lien === 'ORPHELIN') {
                $projets[$pid]['months'][$ym]['orph_faf'] += $net;
                $projets[$pid]['tot_orph_faf'] += $net;
            } else {
                $projets[$pid]['months'][$ym]['disp_faf'] += $net;
                $projets[$pid]['tot_disp_faf'] += $net;
                $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, (string) $obj->task_ref, (string) $obj->task_label, 'faf_ht', $net);
            }
        }
    }
    private function getLineFullMarketHT(object $line, int $fac_type = 0): float
    {
        $val = ((float) $line->qty) * ((float) $line->subprice) * (1.0 - (((float) ($line->remise_percent ?? 0.0)) / 100.0));
        if ($fac_type === Facture::TYPE_CREDIT_NOTE && $val > 0.0) {
            return -$val;
        }
        return $val;
    }

    /** @return array<int, array{id: int, ref: string, ym: string, wec_fae: float}> */
    public function computeProjectSituationDeltas(Project $proj): array
    {
        $fac_ids = $proj->get_Element_List('facture', 'facture');
        if (!is_array($fac_ids)) { return array(); }

        $results = array();
        foreach ($fac_ids as $fid) {
            $fac = new Facture($this->db);
            if ($fac->fetch((int) $fid) <= 0 || (int) $fac->statut <= Facture::STATUS_DRAFT || (int) $fac->type !== Facture::TYPE_SITUATION) {
                continue;
            }
            $fac->fetch_lines();
            $ym  = dol_print_date($fac->date, '%Y-%m');
            $net = 0.0;

            foreach ($fac->lines as $l) {
                if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }

                $full_ht  = $this->getLineFullMarketHT($l);
                $prev_pct = 0.0;
                if (!empty($l->fk_prev_id) && (int) $l->fk_prev_id > 0 && method_exists($l, 'get_prev_progress')) {
                    $prev_pct = (float) $l->get_prev_progress($fac->id);
                }

                $cur_pct = (float) $l->situation_percent;
                if ($cur_pct >= 95.0 && $cur_pct < 100.0) {
                    $net += max(0.0, $full_ht - (float) $l->total_ht);
                }
                if ($prev_pct >= 95.0 && $prev_pct < 100.0) {
                    $net -= max(0.0, $full_ht * (1.0 - ($prev_pct / 100.0)));
                }
            }

            $net = round($net, 2);
            if (abs($net) >= 0.005) {
                $results[(int) $fac->id] = array('id' => (int) $fac->id, 'ref' => (string) $fac->ref, 'ym' => $ym, 'wec_fae' => $net);
            }
        }
        return $results;
    }

    public function loadWecFaeValues(array &$projets, int $year, int $project_id): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            foreach ($this->computeProjectSituationDeltas($proj) as $row) {
                if ((int) substr($row['ym'], 0, 4) !== $year) { continue; }
                $ym = $row['ym'];
                $this->ensureProjetMonth($projets, $pid, $ym, $proj->ref, $proj->title);
                $projets[$pid]['months'][$ym]['wec_fae'] += $row['wec_fae'];
                $projets[$pid]['tot_wec_fae']            += $row['wec_fae'];
            }
        }
    }

    /**
     * Calcule le taux d'avancement global d'un projet et sa classification métier
     * @return array{pct: float, label: string, badge: string}
     */
    public function computeProjectProgressAndStatus(Project $proj): array
    {
        $fac_ids = $proj->get_Element_List('facture', 'facture');
        if (!is_array($fac_ids)) {
            return array('pct' => 0.0, 'label' => 'Non démarré', 'badge' => 'badge-status0');
        }

        $latest_sit = null;
        foreach ($fac_ids as $fid) {
            $fac = new Facture($this->db);
            if ($fac->fetch((int) $fid) > 0 && (int) $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type === Facture::TYPE_SITUATION) {
                if ($latest_sit === null || $fac->date > $latest_sit->date || ($fac->date === $latest_sit->date && (int) $fac->id > (int) $latest_sit->id)) {
                    $latest_sit = $fac;
                }
            }
        }

        if ($latest_sit === null) {
            return array('pct' => 0.0, 'label' => 'Non démarré', 'badge' => 'badge-status0');
        }

        $latest_sit->fetch_lines();
        $total_market_ht = 0.0;
        $total_billed_ht = 0.0;

        foreach ($latest_sit->lines as $l) {
            if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
            $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
            if ($this->parent->getFacSpecialType($acc) !== null || !str_starts_with($acc, '7')) { continue; }

            $total_market_ht += $this->getLineFullMarketHT($l);
            $total_billed_ht += (float) $l->total_ht;
        }

        $pct = ($total_market_ht > 0.0) ? round(($total_billed_ht / $total_market_ht) * 100.0, 2) : 0.0;
        $pct = max(0.0, min(100.0, $pct));

        if ($pct <= 0.0) {
            return array('pct' => 0.0, 'label' => 'Non démarré', 'badge' => 'badge-status0');
        }
        if ($pct < 95.0) {
            return array('pct' => $pct, 'label' => 'En cours', 'badge' => 'badge-status4');
        }
        if ($pct < 100.0) {
            return array('pct' => $pct, 'label' => 'FAE', 'badge' => 'badge-status1');
        }
        return array('pct' => 100.0, 'label' => 'Terminé', 'badge' => 'badge-status6');
    }

    public function attachProjectsStatus(array &$projets, int $project_id): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            if (!isset($projets[$pid])) { continue; }
            $st = $this->computeProjectProgressAndStatus($proj);
            $projets[$pid]['progress_pct'] = $st['pct'];
            $projets[$pid]['status_label'] = $st['label'];
            $projets[$pid]['status_badge'] = $st['badge'];
        }
    }
    /**
     * Lit les lots du marché depuis la vue an_marche_lots (Situations, Factures standard, OS seuls, Devis seuls)
     * avec le montant HT détaillé de chaque Devis, OS et Facture (qty * subprice)
     * @return array{
     *     totals: array{devis_ht: float, os_ht: float, fac_ht: float, cotraitance_ht: float},
     *     lots: array<string, array<string, mixed>>
     * }
     */
    public function computeProjectMarketValues(Project $proj): array
    {
        global $conf;
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

        $project_id     = (int) $proj->id;
        $lots           = array();
        $tot_devis      = 0.0;
        $tot_os         = 0.0;
        $tot_fac        = 0.0;
        $cotraitance_ht = 0.0;

        $sql = "SELECT * FROM ".MAIN_DB_PREFIX."an_marche_lots WHERE projet_id = ".$project_id." AND entity = ".((int) $conf->entity)." ORDER BY cycle_ref ASC";
        $res = $this->db->query($sql);

        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $cycle_ref   = (string) $obj->cycle_ref;
                $devis_items = array();
                $os_items    = array();
                $fac_items   = array();
                $devis_ht    = 0.0;
                $os_ht       = 0.0;
                $fac_ht      = 0.0;

                // 1. Détail et somme de chaque Devis signé rattaché au lot
                if (!empty($obj->devis_ids)) {
                    foreach (array_unique(array_map('intval', explode(',', (string) $obj->devis_ids))) as $prid) {
                        if ($prid <= 0) { continue; }
                        $prop = new Propal($this->db);
                        if ($prop->fetch($prid) > 0) {
                            $amt = round((float) $prop->total_ht, 2);
                            $devis_ht += $amt;
                            $devis_items[] = array(
                                'id'     => (int) $prop->id,
                                'ref'    => (string) $prop->ref,
                                'amount' => $amt,
                                'url'    => DOL_URL_ROOT.'/comm/propal/card.php?id='.$prop->id,
                            );
                        }
                    }
                }

                // 2. Détail et somme de chaque OS (Commande client) rattaché au lot
                if (!empty($obj->os_ids)) {
                    foreach (array_unique(array_map('intval', explode(',', (string) $obj->os_ids))) as $cid) {
                        if ($cid <= 0) { continue; }
                        $cde = new Commande($this->db);
                        if ($cde->fetch($cid) > 0) {
                            $amt = round((float) $cde->total_ht, 2);
                            $os_ht += $amt;
                            $os_items[] = array(
                                'id'     => (int) $cde->id,
                                'ref'    => (string) $cde->ref,
                                'amount' => $amt,
                                'url'    => DOL_URL_ROOT.'/commande/card.php?id='.$cde->id,
                            );
                        }
                    }
                }

                // 3. Détail et cumul des Factures du lot via qty * subprice (dernière situation du cycle ou facture standard/avoir)
                if (!empty($obj->fac_ids)) {
                    foreach (array_unique(array_map('intval', explode(',', (string) $obj->fac_ids))) as $fid) {
                        if ($fid <= 0) { continue; }
                        $fac = new Facture($this->db);
                        if ($fac->fetch($fid) > 0) {
                            $fac->fetch_lines();
                            $f_sum = 0.0;
                            foreach ($fac->lines as $l) {
                                if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                                if (!empty($l->fk_remise_except) && (int) $l->fk_remise_except > 0) { continue; }
                                $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                                if ($this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) {
                                    $f_sum += $this->getLineFullMarketHT($l, (int) $fac->type);
                                }
                            }
                            $f_sum   = round($f_sum, 2);
                            $fac_ht += $f_sum;
                            $fac_items[] = array(
                                'id'     => (int) $fac->id,
                                'ref'    => (string) $fac->ref,
                                'amount' => $f_sum,
                                'url'    => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id,
                            );
                        }
                    }
                }

                $devis_ht = round($devis_ht, 2);
                $os_ht    = round($os_ht, 2);
                $fac_ht   = round($fac_ht, 2);

                $lots[$cycle_ref] = array(
                    'cycle_ref'   => $cycle_ref,
                    'lot_type'    => (string) $obj->lot_type,
                    'devis_items' => $devis_items,
                    'os_items'    => $os_items,
                    'fac_items'   => $fac_items,
                    'devis_ht'    => $devis_ht,
                    'os_ht'       => $os_ht,
                    'fac_ht'      => $fac_ht,
                );

                $tot_devis += $devis_ht;
                $tot_os    += $os_ht;
                $tot_fac   += $fac_ht;
            }
        }

        // Déduction globale de la cotraitance (FAF) du projet
        $faf_ids = $proj->get_Element_List('invoice_supplier', 'facture_fourn');
        if (is_array($faf_ids)) {
            foreach ($faf_ids as $ffid) {
                $faf = new FactureFournisseur($this->db);
                if ($faf->fetch((int) $ffid) <= 0 || (int) $faf->statut <= FactureFournisseur::STATUS_DRAFT || (int) $faf->type === FactureFournisseur::TYPE_DEPOSIT) {
                    continue;
                }
                $faf->fetch_lines();
                foreach ($faf->lines as $l) {
                    if ((int) $l->product_type === 9) { continue; }
                    if (!empty($l->fk_remise_except) && (int) $l->fk_remise_except > 0) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($l, 'buy');
                    if ($this->parent->isCotraitanceAccount($acc)) { $cotraitance_ht += (float) $l->total_ht; }
                }
            }
        }

        return array(
            'totals' => array(
                'devis_ht'       => round($tot_devis, 2),
                'os_ht'          => round($tot_os, 2),
                'fac_ht'         => round($tot_fac - $cotraitance_ht, 2),
                'cotraitance_ht' => round($cotraitance_ht, 2),
            ),
            'lots' => $lots,
        );
    }

    public function attachProjectsMarketValues(array &$projets, int $project_id): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            if (!isset($projets[$pid])) { continue; }
            $mv = $this->computeProjectMarketValues($proj);
            $projets[$pid]['market_devis_ht']       = $mv['totals']['devis_ht'];
            $projets[$pid]['market_os_ht']          = $mv['totals']['os_ht'];
            $projets[$pid]['market_fac_ht']         = $mv['totals']['fac_ht'];
            $projets[$pid]['market_cotraitance_ht'] = $mv['totals']['cotraitance_ht'];
            $projets[$pid]['market_lots']           = $mv['lots'];
        }
    }
}
