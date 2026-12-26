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
            'market_devis_ht' => 0.0, 'market_os_ht' => 0.0, 'market_fac_ht' => 0.0,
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

    private function getLineFullMarketHT(object $line): float
    {
        return ((float) $line->qty) * ((float) $line->subprice) * (1.0 - (((float) ($line->remise_percent ?? 0.0)) / 100.0));
    }

    /** @return array<int, array{id: int, ref: string, ym: string, wec_fae: float}> */
    public function computeProjectSituationDeltas(Project $proj): array
    {
        $fac_ids = $proj->getElementList('facture', 'facture');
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
     * Calcule les 3 sources de valeur du marché d'un projet (Devis signés, OS/Commandes, FAC nettes hors spéciaux)
     * @return array{devis_ht: float, os_ht: float, fac_ht: float}
     */
    public function computeProjectMarketValues(Project $proj): array
    {
        require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';

        $devis_ht = 0.0;
        $os_ht    = 0.0;
        $fac_ht   = 0.0;

        // 1. Somme des devis signés (et facturés le cas échéant)
        $propal_ids = $proj->getElementList('propal', 'propal');
        if (is_array($propal_ids)) {
            foreach ($propal_ids as $pid_prop) {
                $prop = new Propal($this->db);
                if ($prop->fetch((int) $pid_prop) > 0 && in_array((int) $prop->statut, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) {
                    $devis_ht += (float) $prop->total_ht;
                }
            }
        }

        // 2. Somme des OS = Commandes clients validées
        $cde_ids = $proj->getElementList('commande', 'commande');
        if (is_array($cde_ids)) {
            foreach ($cde_ids as $cid) {
                $cde = new Commande($this->db);
                if ($cde->fetch((int) $cid) > 0 && (int) $cde->statut >= Commande::STATUS_VALIDATED) {
                    $os_ht += (float) $cde->total_ht;
                }
            }
        }

        // 3. Somme cumulée des FAC nettes (hors pénalité, CIE, RG, révision et cotraitance)
        $fac_ids = $proj->getElementList('facture', 'facture');
        if (is_array($fac_ids)) {
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch((int) $fid) <= 0 || (int) $fac->statut <= Facture::STATUS_DRAFT || (int) $fac->type === Facture::TYPE_DEPOSIT) {
                    continue;
                }
                $fac->fetch_lines();
                foreach ($fac->lines as $l) {
                    if (!in_array((int) $l->product_type, array(0, 1), true)) { continue; }
                    if (!empty($l->fk_remise_except) && (int) $l->fk_remise_except > 0) { continue; }
                    $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                    if ($this->parent->getFacSpecialType($acc) === null && str_starts_with($acc, '7')) {
                        $fac_ht += $this->parent->getNetLineTotalHT((int) $l->id, (int) $fac->type, (float) $l->total_ht);
                    }
                }
            }
        }

        // Déduction de la cotraitance (FAF) sur le cumul FAC net du marché
        $faf_ids = $proj->getElementList('invoice_supplier', 'facture_fourn');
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
                    if ($this->parent->isCotraitanceAccount($acc)) {
                        $fac_ht -= (float) $l->total_ht;
                    }
                }
            }
        }

        return array(
            'devis_ht' => round($devis_ht, 2),
            'os_ht'    => round($os_ht, 2),
            'fac_ht'   => round($fac_ht, 2),
        );
    }

    public function attachProjectsMarketValues(array &$projets, int $project_id): void
    {
        foreach ($this->parent->getEntityProjects($project_id) as $pid => $proj) {
            if (!isset($projets[$pid])) { continue; }
            $mv = $this->computeProjectMarketValues($proj);
            $projets[$pid]['market_devis_ht'] = $mv['devis_ht'];
            $projets[$pid]['market_os_ht']    = $mv['os_ht'];
            $projets[$pid]['market_fac_ht']   = $mv['fac_ht'];
        }
    }

}
