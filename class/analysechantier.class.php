<?php
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

class AnalyseChantier
{
    public $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Source de vérité unique pour le montant net HT d'une ligne de vente.
     * Gère les factures standard, les acomptes, le prorata_discount et les situations avec avoirs via get_prev_progress().
     */
    public function getNetLineTotalHT($facdet_id, $fac_type, $raw_total_ht)
    {
        static $cache_net = array();
        $facdet_id = (int) $facdet_id;

        if (isset($cache_net[$facdet_id])) {
            return $cache_net[$facdet_id];
        }

        if ((int) $fac_type !== Facture::TYPE_SITUATION) {
            $cache_net[$facdet_id] = (float) $raw_total_ht;
            return $cache_net[$facdet_id];
        }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) > 0) {
            if (method_exists($line, 'get_prev_progress') && $line->situation_percent > 0) {
                $prev_percent = (float) $line->get_prev_progress($line->fk_facture);
                $net_ht = ((float) $line->total_ht) * (($line->situation_percent - $prev_percent) / $line->situation_percent);

                $fac = new Facture($this->db);
                if ($fac->fetch($line->fk_facture) > 0 && !empty($fac->prorata_discount) && $fac->total_ht != 0) {
                    $ratio_prorata = ((float) $fac->total_ht - (float) $fac->prorata_discount) / (float) $fac->total_ht;
                    $net_ht = $net_ht * $ratio_prorata;
                }

                $cache_net[$facdet_id] = round($net_ht, 2);
                return $cache_net[$facdet_id];
            }
        }

        $cache_net[$facdet_id] = (float) $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    /**
     * Retourne toutes les lignes de vente de classe 7 qualifiées pour une année (et un projet optionnel)
     * avec leur montant net HT déjà calculé.
     */
    public function getVentesLines($year, $project_id = 0, $only_dispatched = false)
    {
        global $conf;

        $sql = "SELECT v.*, ";
        $sql .= "COALESCE(task.rowid, 0) AS resolved_task_id, ";
        $sql .= "COALESCE(task.ref, 'HORS-TACHE') AS task_ref, ";
        $sql .= "COALESCE(task.label, 'Acompte / Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."facturedet fd ON fd.rowid = v.facdet ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."accounting_account aa ON aa.rowid = fd.fk_code_ventilation ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = fd.fk_product ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task task ON task.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".((int) $year)." ";
        $sql .= "AND v.entity = ".((int) $conf->entity)." ";
        $sql .= "AND COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_sell, ''), '700000') LIKE '7%' ";

        if ($project_id > 0) {
            $sql .= "AND v.projet = ".((int) $project_id)." ";
        }
        if ($only_dispatched) {
            $sql .= "AND v.statut_lien IN ('AUTO_DEV', 'MANUEL', 'ACOMPTE', 'PROJET_SEUL', 'AUTO_MONO_TACHE') ";
        }

        $sql .= "ORDER BY v.mois DESC, v.projet_ref ASC, task_ref ASC";

        $lines = array();
        $resql = $this->db->query($sql);
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $obj->net_total_ht = $this->getNetLineTotalHT($obj->facdet, $obj->fac_type, $obj->total_ht);
                $obj->is_acompte   = ((int) $obj->fac_type === Facture::TYPE_DEPOSIT || $obj->statut_lien === 'ACOMPTE');
                $lines[] = $obj;
            }
        }
        return $lines;
    }

    /**
     * Retourne toutes les lignes d'achats fournisseurs qualifiées depuis la vue unique llx_x_fafdet_task.
     */
    public function getAchatsLines($year, $project_id = 0, $only_dispatched = false)
    {
        global $conf;

        $sql = "SELECT v.*, ";
        $sql .= "COALESCE(task.rowid, 0) AS resolved_task_id, ";
        $sql .= "COALESCE(task.ref, 'HORS-TACHE') AS task_ref, ";
        $sql .= "COALESCE(task.label, 'Acompte / Hors tâche') AS task_label ";
        $sql .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task task ON task.rowid = v.task ";
        $sql .= "WHERE YEAR(v.datef) = ".((int) $year)." ";
        $sql .= "AND v.entity = ".((int) $conf->entity)." ";

        if ($project_id > 0) {
            $sql .= "AND v.projet = ".((int) $project_id)." ";
        }
        if ($only_dispatched) {
            $sql .= "AND v.statut_lien != 'ORPHELIN' ";
        }

        $sql .= "ORDER BY v.mois DESC, v.projet_ref ASC, task_ref ASC";

        $lines = array();
        $resql = $this->db->query($sql);
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $obj->net_total_ht = (float) $obj->total_ht;
                $obj->is_acompte   = ((int) $obj->faf_type === 3 || $obj->statut_lien === 'ACOMPTE');
                $lines[] = $obj;
            }
        }
        return $lines;
    }
}
