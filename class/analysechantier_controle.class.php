<?php

class AnalyseChantierControle
{
    /** @var AnalyseChantier */
    private $parent;
    private $db;

    public function __construct($parent)
    {
        $this->parent = $parent;
        $this->db     = $parent->db;
    }

    private function initMonth()
    {
        return array(
            'disp_fac' => 0, 'orph_fac' => 0, 'tab_fac' => 0, 'cpt_fac' => 0,
            'penalite' => 0, 'rg' => 0, 'cie' => 0, 'revision' => 0,
            'prorata'  => 0,
            'disp_faf' => 0, 'orph_faf' => 0, 'tab_faf' => 0, 'cpt_faf' => 0,
            'tasks'    => array()
        );
    }

    private function initProjet($ref, $titre)
    {
        return array(
            'ref' => $ref ?: 'SANS-PROJ',
            'titre' => $titre ?: 'Sans projet rattaché',
            'months' => array(),
            'tot_disp_fac' => 0, 'tot_orph_fac' => 0, 'tot_tab_fac' => 0, 'tot_cpt_fac' => 0,
            'tot_disp_fac_cpt_only' => 0,
            'tot_penalite' => 0, 'tot_rg' => 0, 'tot_cie' => 0, 'tot_revision' => 0,
            'tot_prorata'  => 0,
            'tot_disp_faf' => 0, 'tot_orph_faf' => 0, 'tot_tab_faf' => 0, 'tot_cpt_faf' => 0,
            'tot_disp_faf_cpt_only' => 0
        );
    }

    private function ensureProjetMonth(&$projets, $pid, $ym, $ref, $titre)
    {
        if (!isset($projets[$pid])) {
            $projets[$pid] = $this->initProjet($ref, $titre);
        }
        if (!isset($projets[$pid]['months'][$ym])) {
            $projets[$pid]['months'][$ym] = $this->initMonth();
        }
    }

    private function addTaskAmount(&$projets, $pid, $ym, $tid, $tref, $tlabel, $field, $amount)
    {
        if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
            $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                'ref' => $tref, 'label' => $tlabel,
                'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
            );
        }
        $projets[$pid]['months'][$ym]['tasks'][$tid][$field] += $amount;
    }

    /**
     * Sous-fonction A : Charge les agrégats natifs et comptables (llx_x_controle_mensuel)
     */
    private function loadControleMensuel(&$projets, &$has_compta, $year, $project_id)
    {
        global $conf;

        $sql = "SELECT * FROM ".MAIN_DB_PREFIX."x_controle_mensuel ";
        $sql .= "WHERE annee = ".((int) $year)." AND entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql .= "AND projet_id = ".((int) $project_id)." ";
        }

        $res = $this->db->query($sql);
        if (!$res) return;

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet_id;
            $ym  = $obj->mois;
            $src = $obj->source_type;
            $acc = (string) $obj->account_number;
            $val = (float) $obj->montant_ht;

            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            if ($src === 'NATIF_PRORATA') {
                $pro = (float) $obj->prorata;
                $projets[$pid]['months'][$ym]['prorata'] += $pro;
                $projets[$pid]['tot_prorata'] += $pro;
            } elseif ($src === 'NATIF_FAC') {
                if ($this->parent->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                    $projets[$pid]['months'][$ym]['tab_fac'] += $val;
                    $projets[$pid]['tot_tab_fac'] += $val;
                }
            } elseif ($src === 'NATIF_FAF') {
                if ($this->parent->isCotraitanceAccount($acc)) {
                    $projets[$pid]['months'][$ym]['tab_fac'] -= $val;
                    $projets[$pid]['tot_tab_fac'] -= $val;
                } elseif (strpos($acc, '6') === 0) {
                    $projets[$pid]['months'][$ym]['tab_faf'] += $val;
                    $projets[$pid]['tot_tab_faf'] += $val;
                }
            } elseif ($src === 'COMPTA_FAC') {
                if ($this->parent->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                    $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                    $projets[$pid]['tot_cpt_fac'] += $val;
                    if ($val != 0) $has_compta = true;
                }
            } elseif ($src === 'COMPTA_FAF') {
                if ($this->parent->isCotraitanceAccount($acc)) {
                    $projets[$pid]['months'][$ym]['cpt_fac'] -= $val;
                    $projets[$pid]['tot_cpt_fac'] -= $val;
                    if ($val != 0) $has_compta = true;
                } elseif (strpos($acc, '6') === 0) {
                    $projets[$pid]['months'][$ym]['cpt_faf'] += $val;
                    $projets[$pid]['tot_cpt_faf'] += $val;
                    if ($val != 0) $has_compta = true;
                }
            }
        }
    }

    /**
     * Sous-fonction B : Charge les lignes FAC dispatchées, orphelines et comptes spéciaux
     */
    private function loadFacDispatched(&$projets, $year, $project_id)
    {
        global $conf;

        $sql = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".((int) $year)." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql .= "AND v.projet = ".((int) $project_id)." ";
        }

        $res = $this->db->query($sql);
        if (!$res) return;

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = $obj->mois;
            $net = $this->parent->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
            $acc = (string) $obj->account_number;

            $this->ensureProjetMonth($projets, $pid, $ym, $obj->projet_ref, $obj->projet_titre);

            $special_type = $this->parent->getFacSpecialType($acc);
            if ($special_type !== null) {
                $projets[$pid]['months'][$ym][$special_type] += $net;
                $projets[$pid]['tot_'.$special_type] += $net;
                continue;
            }

            if (strpos($acc, '7') !== 0) continue;

            if ($obj->statut_lien === 'ORPHELIN') {
                $projets[$pid]['months'][$ym]['orph_fac'] += $net;
                $projets[$pid]['tot_orph_fac'] += $net;
            } else {
                $projets[$pid]['months'][$ym]['disp_fac'] += $net;
                $projets[$pid]['tot_disp_fac'] += $net;
                $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, $obj->task_ref, $obj->task_label, 'fac_ht', $net);
            }
        }
    }
    /**
     * Sous-fonction C : Charge les lignes FAF (déduction cotraitance de FAC + achats classe 6)
     */
    private function loadFafDispatched(&$projets, $year, $project_id)
    {
        global $conf;

        $sql = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".((int) $year)." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql .= "AND v.projet = ".((int) $project_id)." ";
        }

        $res = $this->db->query($sql);
        if (!$res) return;

        while ($obj = $this->db->fetch_object($res)) {
            $pid = (int) $obj->projet;
            $ym  = $obj->mois;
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
                    $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, $obj->task_ref, $obj->task_label, 'fac_ht', $ded);
                }
                continue;
            }

            if (strpos($acc, '6') !== 0) continue;

            if ($obj->statut_lien === 'ORPHELIN') {
                $projets[$pid]['months'][$ym]['orph_faf'] += $net;
                $projets[$pid]['tot_orph_faf'] += $net;
            } else {
                $projets[$pid]['months'][$ym]['disp_faf'] += $net;
                $projets[$pid]['tot_disp_faf'] += $net;
                $this->addTaskAmount($projets, $pid, $ym, (int) $obj->res_task_id, $obj->task_ref, $obj->task_label, 'faf_ht', $net);
            }
        }
    }

    /**
     * Sous-fonction D : Calcule les écarts et alertes selon le seuil configuré
     */
    private function computeAlerts(&$projets, $has_compta)
    {
        $seuil = $this->parent->getSeuilEcart();

        foreach ($projets as $pid => &$p) {
            ksort($p['months']);
            foreach ($p['months'] as $ym => &$m) {
                foreach (array('disp_fac', 'orph_fac', 'tab_fac', 'cpt_fac', 'disp_faf', 'orph_faf', 'tab_faf', 'cpt_faf') as $k) {
                    $m[$k] = round($m[$k], 2);
                }

                $has_cpt_fac_mois = ($has_compta && abs($m['cpt_fac']) >= $seuil);
                $has_cpt_faf_mois = ($has_compta && abs($m['cpt_faf']) >= $seuil);

                if ($has_cpt_fac_mois) $p['tot_disp_fac_cpt_only'] += $m['disp_fac'];
                if ($has_cpt_faf_mois) $p['tot_disp_faf_cpt_only'] += $m['disp_faf'];

                $m['ecart_fac_tab'] = round(($m['disp_fac'] + $m['orph_fac']) - $m['tab_fac'], 2);
                $m['ecart_fac_cpt'] = $has_cpt_fac_mois ? round($m['disp_fac'] - $m['cpt_fac'], 2) : 0;
                $m['ecart_faf_tab'] = round(($m['disp_faf'] + $m['orph_faf']) - $m['tab_faf'], 2);
                $m['ecart_faf_cpt'] = $has_cpt_faf_mois ? round($m['disp_faf'] - $m['cpt_faf'], 2) : 0;

                $m['has_alert_fac'] = (abs($m['ecart_fac_tab']) >= $seuil || abs($m['orph_fac']) >= $seuil || ($has_cpt_fac_mois && abs($m['ecart_fac_cpt']) >= $seuil));
                $m['has_alert_faf'] = (abs($m['ecart_faf_tab']) >= $seuil || abs($m['orph_faf']) >= $seuil || ($has_cpt_faf_mois && abs($m['ecart_faf_cpt']) >= $seuil));
            }
            unset($m);
        }
        unset($p);
    }

    /**
     * Point d'entrée principal de consolidation annuelle
     */
    public function getConsolidatedData($year, $project_id = 0)
    {
        $projets    = array();
        $has_compta = false;

        $this->loadControleMensuel($projets, $has_compta, (int) $year, (int) $project_id);
        $this->loadFacDispatched($projets, (int) $year, (int) $project_id);
        $this->loadFafDispatched($projets, (int) $year, (int) $project_id);
        $this->computeAlerts($projets, $has_compta);

        uasort($projets, function($a, $b) {
            return strcmp($a['ref'], $b['ref']);
        });

        return array('projets' => $projets, 'has_compta' => $has_compta);
    }

    /**
     * Vérifie si une ligne de facture client ou fournisseur est une déduction d'acompte (type 3)
     */
    private function isDepositDeductionLine($line, $side = 'sell')
    {
        if (empty($line->fk_remise_except) || (int) $line->fk_remise_except <= 0) {
            return false;
        }
        require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
        $disc = new DiscountAbsolute($this->db);
        if ($disc->fetch((int) $line->fk_remise_except) > 0) {
            if ($side === 'sell' && (int) $disc->fk_facture_source > 0) {
                $src = new Facture($this->db);
                if ($src->fetch((int) $disc->fk_facture_source) > 0 && (int) $src->type === Facture::TYPE_DEPOSIT) {
                    return true;
                }
            } elseif ($side === 'buy' && (int) $disc->fk_invoice_supplier_source > 0) {
                $src = new FactureFournisseur($this->db);
                if ($src->fetch((int) $disc->fk_invoice_supplier_source) > 0 && (int) $src->type === FactureFournisseur::TYPE_DEPOSIT) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Retourne les IDs des pièces (FAC ou FAF) rattachées à un projet (y compris projet_id = 0 pour SANS-PROJ)
     */
    private function getProjectOrOrphanDocIds($projet_id, $mois, $doc_family)
    {
        global $conf;
        $ids = array();
        $projet_id = (int) $projet_id;

        if ($projet_id > 0) {
            $proj = new Project($this->db);
            if ($proj->fetch($projet_id) > 0) {
                $raw = ($doc_family === 'fac')
                    ? $proj->getElementList('facture', 'facture')
                    : $proj->getElementList('invoice_supplier', 'facture_fourn');
                if (is_array($raw)) {
                    $ids = array_map('intval', $raw);
                }
            }
        } else {
            $view = ($doc_family === 'fac') ? 'x_facdet_task' : 'x_fafdet_task';
            $col  = ($doc_family === 'fac') ? 'fac' : 'faf';
            $sql  = "SELECT DISTINCT ".$col." AS doc_id FROM ".MAIN_DB_PREFIX.$view." ";
            $sql .= "WHERE projet = 0 AND mois = '".$this->db->escape($mois)."' AND entity = ".((int) $conf->entity);
            $res  = $this->db->query($sql);
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $ids[] = (int) $obj->doc_id;
                }
            }
        }
        return array_unique($ids);
    }
    /**
     * Détail des lignes dispatchées / orphelines / comptes spéciaux depuis les vues analytiques
     */
    private function getViewLineDetails($type, $projet_id, $mois, $task_id = null)
    {
        global $conf;
        $items = array();
        $projet_id = (int) $projet_id;
        $mois_esc  = $this->db->escape($mois);
        $entity    = (int) $conf->entity;

        // A. Sources FAC (disp_fac, orph_fac, penalite, rg, cie, revision)
        if (in_array($type, array('disp_fac', 'orph_fac', 'penalite', 'rg', 'cie', 'revision'))) {
            $sql = "SELECT * FROM ".MAIN_DB_PREFIX."x_facdet_task ";
            $sql .= "WHERE projet = ".$projet_id." AND mois = '".$mois_esc."' AND entity = ".$entity." ";
            $sql .= "ORDER BY fac_ref ASC, rang ASC";

            $res = $this->db->query($sql);
            $by_doc = array();
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $acc  = (string) $obj->account_number;
                    $net  = $this->parent->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
                    $spec = $this->parent->getFacSpecialType($acc);

                    $keep = false;
                    if (in_array($type, array('penalite', 'rg', 'cie', 'revision'))) {
                        $keep = ($spec === $type);
                    } elseif ($type === 'orph_fac') {
                        $keep = ($spec === null && strpos($acc, '7') === 0 && $obj->statut_lien === 'ORPHELIN');
                    } elseif ($type === 'disp_fac') {
                        $keep = ($spec === null && strpos($acc, '7') === 0 && $obj->statut_lien !== 'ORPHELIN');
                    }

                    if ($keep && $task_id !== null) {
                        $line_tid = ((int) $obj->task > 0) ? (int) $obj->task : -1;
                        $keep = ($line_tid === (int) $task_id);
                    }

                    if ($keep) {
                        $fid = (int) $obj->fac;
                        if (!isset($by_doc[$fid])) {
                            $url = ($type === 'orph_fac')
                                ? dol_buildpath('/analysechantier/tabs/orphelins.php', 1)
                                : DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid;
                            $by_doc[$fid] = array('ref' => $obj->fac_ref, 'url' => $url, 'amount' => 0.0);
                        }
                        $by_doc[$fid]['amount'] += $net;
                    }
                }
            }
            foreach ($by_doc as $d) {
                $items[] = array(
                    'label' => $d['ref'].' : '.price(round($d['amount'], 2)).' €',
                    'url'   => $d['url']
                );
            }
        }

        // B. Sources FAF (disp_faf, disp_faf_prod_*, orph_faf, cie côté FAF, ou déduction cotraitance dans disp_fac/orph_fac)
        if (in_array($type, array('disp_faf', 'orph_faf', 'disp_fac', 'orph_fac', 'cie')) || strpos($type, 'disp_faf_prod_') === 0) {
            $sql = "SELECT * FROM ".MAIN_DB_PREFIX."x_fafdet_task ";
            $sql .= "WHERE projet = ".$projet_id." AND mois = '".$mois_esc."' AND entity = ".$entity." ";
            $sql .= "ORDER BY faf_ref ASC, rang ASC";

            $res = $this->db->query($sql);
            $by_doc = array();
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $acc    = (string) $obj->account_number;
                    $net    = (float) $obj->total_ht;
                    $is_cot = $this->parent->isCotraitanceAccount($acc);

                    $keep   = false;
                    $delta  = $net;
                    $suffix = '';

                    if ($is_cot && in_array($type, array('disp_fac', 'orph_fac'))) {
                        $keep = ($type === 'orph_fac') ? ($obj->statut_lien === 'ORPHELIN') : ($obj->statut_lien !== 'ORPHELIN');
                        $delta = -$net;
                        $suffix = ' (Cotraitance)';
                    } elseif ($type === 'cie' && $this->parent->getFacSpecialType($acc) === 'cie') {
                        $keep = true;
                        $suffix = ' (CIE Fourn.)';
                    } elseif (!$is_cot && strpos($acc, '6') === 0 && (in_array($type, array('disp_faf', 'orph_faf')) || strpos($type, 'disp_faf_prod_') === 0)) {
                        $keep = ($type === 'orph_faf') ? ($obj->statut_lien === 'ORPHELIN') : ($obj->statut_lien !== 'ORPHELIN');
                        if ($keep && strpos($type, 'disp_faf_prod_') === 0) {
                            $target_pkey = substr($type, strlen('disp_faf_prod_'));
                            $line_pkey   = ((int) $obj->prod_id > 0) ? 'P_'.$obj->prod_id : 'Z_LIBRE';
                            $keep        = ($target_pkey === $line_pkey);
                        }
                    }

                    if ($keep && $task_id !== null) {
                        $line_tid = ((int) $obj->task > 0) ? (int) $obj->task : -1;
                        $keep = ($line_tid === (int) $task_id);
                    }

                    if ($keep) {
                        $ffid = (int) $obj->faf;
                        if (!isset($by_doc[$ffid])) {
                            $url = ($type === 'orph_faf' && $projet_id > 0)
                                ? dol_buildpath('/analysechantier/tabs/faf_taches.php?id='.$projet_id, 1)
                                : DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$ffid;
                            $by_doc[$ffid] = array('ref' => $obj->faf_ref.$suffix, 'url' => $url, 'amount' => 0.0);
                        }
                        $by_doc[$ffid]['amount'] += $delta;
                    }
                }
            }
            foreach ($by_doc as $d) {
                $items[] = array(
                    'label' => $d['ref'].' : '.price(round($d['amount'], 2)).' €',
                    'url'   => $d['url']
                );
            }
        }

        // C. Prorata (Factures clients du mois)
        if ($type === 'prorata') {
            $fac_ids = $this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac');
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type !== Facture::TYPE_DEPOSIT && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $pro = isset($fac->prorata_discount) ? (float) $fac->prorata_discount : 0.0;
                    if ($pro != 0) {
                        $items[] = array(
                            'label' => $fac->ref.' : '.price(round($pro, 2)).' €',
                            'url'   => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id
                        );
                    }
                }
            }
        }

        return $items;
    }

    /**
     * Détail des pièces natives (llx_facture / llx_facture_fourn) avec montant HT exact hors acomptes déduits
     */
    private function getNativeInvoiceDetails($projet_id, $mois, $mode)
    {
        $items = array();

        if ($mode === 'fac') {
            $fac_ids = $this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac');
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && $fac->statut > Facture::STATUS_DRAFT && (int) $fac->type !== Facture::TYPE_DEPOSIT && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $fac->fetch_lines();
                    $sum = 0.0;
                    foreach ($fac->lines as $l) {
                        if (!in_array((int) $l->product_type, array(0, 1)) || $this->isDepositDeductionLine($l, 'sell')) continue;
                        $acc = $this->parent->resolveLineAccountNumber($l, 'sell');
                        if ($this->parent->getFacSpecialType($acc) === null && strpos($acc, '7') === 0) {
                            $sum += (float) $l->total_ht;
                        }
                    }
                    if ($sum != 0) {
                        $items[] = array(
                            'label' => $fac->ref.' : '.price(round($sum, 2)).' €',
                            'url'   => DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id
                        );
                    }
                }
            }
        }

        $faf_ids = $this->getProjectOrOrphanDocIds($projet_id, $mois, 'faf');
        foreach ($faf_ids as $ffid) {
            $faf = new FactureFournisseur($this->db);
            if ($faf->fetch($ffid) > 0 && $faf->statut > FactureFournisseur::STATUS_DRAFT && (int) $faf->type !== FactureFournisseur::TYPE_DEPOSIT && dol_print_date($faf->date, '%Y-%m') === $mois) {
                $faf->fetch_lines();
                $sum = 0.0;
                foreach ($faf->lines as $l) {
                    if ((int) $l->product_type === 9 || $this->isDepositDeductionLine($l, 'buy')) continue;
                    $acc    = $this->parent->resolveLineAccountNumber($l, 'buy');
                    $is_cot = $this->parent->isCotraitanceAccount($acc);
                    if ($mode === 'fac' && $is_cot) {
                        $sum -= (float) $l->total_ht;
                    } elseif ($mode === 'faf' && !$is_cot && strpos($acc, '6') === 0) {
                        $sum += (float) $l->total_ht;
                    }
                }
                if ($sum != 0) {
                    $suffix = ($mode === 'fac') ? ' (Cotraitance)' : '';
                    $items[] = array(
                        'label' => $faf->ref.$suffix.' : '.price(round($sum, 2)).' €',
                        'url'   => DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$faf->id
                    );
                }
            }
        }

        return $items;
    }

    /**
     * Détail des écritures comptables (BookKeeping) avec montant HT exact
     */
    private function getBookkeepingDetails($projet_id, $mois, $mode)
    {
        $items = array();
        if (!class_exists('BookKeeping')) return $items;
        $by_piece = array();

        if ($mode === 'fac') {
            $fac_ids = $this->getProjectOrOrphanDocIds($projet_id, $mois, 'fac');
            foreach ($fac_ids as $fid) {
                $fac = new Facture($this->db);
                if ($fac->fetch($fid) > 0 && dol_print_date($fac->date, '%Y-%m') === $mois) {
                    $bk = new BookKeeping($this->db);
                    $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'customer_invoice', 't.fk_doc' => (int) $fac->id));
                    foreach ($bk->lines as $bkl) {
                        if ($this->parent->getFacSpecialType($bkl->numero_compte) === null && strpos($bkl->numero_compte, '7') === 0) {
                            $pnum = $bkl->piece_num;
                            if (!isset($by_piece[$pnum])) {
                                $by_piece[$pnum] = array('ref' => $bkl->doc_ref, 'amount' => 0.0);
                            }
                            $by_piece[$pnum]['amount'] += ((float) $bkl->credit - (float) $bkl->debit);
                        }
                    }
                }
            }
        }

        $faf_ids = $this->getProjectOrOrphanDocIds($projet_id, $mois, 'faf');
        foreach ($faf_ids as $ffid) {
            $faf = new FactureFournisseur($this->db);
            if ($faf->fetch($ffid) > 0 && dol_print_date($faf->date, '%Y-%m') === $mois) {
                $bk = new BookKeeping($this->db);
                $bk->fetchAll('ASC', 'piece_num', 0, 0, array('t.doc_type' => 'supplier_invoice', 't.fk_doc' => (int) $faf->id));
                foreach ($bk->lines as $bkl) {
                    $is_cot = $this->parent->isCotraitanceAccount($bkl->numero_compte);
                    $match  = ($mode === 'fac') ? $is_cot : (!$is_cot && strpos($bkl->numero_compte, '6') === 0);
                    if ($match) {
                        $pnum = $bkl->piece_num;
                        if (!isset($by_piece[$pnum])) {
                            $by_piece[$pnum] = array('ref' => $bkl->doc_ref, 'amount' => 0.0);
                        }
                        $val = ((float) $bkl->debit - (float) $bkl->credit);
                        $by_piece[$pnum]['amount'] += ($mode === 'fac') ? -$val : $val;
                    }
                }
            }
        }

        foreach ($by_piece as $pnum => $info) {
            $items[] = array(
                'label' => 'Écriture #'.$pnum.' ('.$info['ref'].') : '.price(round($info['amount'], 2)).' €',
                'url'   => DOL_URL_ROOT.'/accountancy/bookkeeping/card.php?piece_num='.$pnum
            );
        }
        return $items;
    }

    /**
     * Point d'entrée unique des tooltips pour toutes les colonnes chiffrées
     */
    public function getControleDetails($type, $projet_id, $mois, $task_id = null)
    {
        $projet_id = (int) $projet_id;

        if ($type === 'tab_fac') return $this->getNativeInvoiceDetails($projet_id, $mois, 'fac');
        if ($type === 'tab_faf') return $this->getNativeInvoiceDetails($projet_id, $mois, 'faf');
        if ($type === 'cpt_fac') return $this->getBookkeepingDetails($projet_id, $mois, 'fac');
        if ($type === 'cpt_faf') return $this->getBookkeepingDetails($projet_id, $mois, 'faf');

        return $this->getViewLineDetails($type, $projet_id, $mois, $task_id);
    }
}
