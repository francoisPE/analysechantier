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
     * Retourne le seuil de tolérance d'écart configuré dans setup.php (défaut : 0.01 €)
     */
    public function getSeuilEcart()
    {
        return (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '')
            ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART')
            : 0.01;
    }

    /**
     * Calcule le montant net HT d'une ligne de situation via Dolibarr natif get_prev_progress().
     */
    public function getNetLineTotalHT($source_doc, $facdet_id, $fac_type, $raw_total_ht)
    {
        if ($source_doc !== 'FAC' || (int) $fac_type !== Facture::TYPE_SITUATION) {
            return (float) $raw_total_ht;
        }

        static $cache_net = array();
        $facdet_id = (int) $facdet_id;
        if (isset($cache_net[$facdet_id])) {
            return $cache_net[$facdet_id];
        }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) > 0) {
            if (method_exists($line, 'get_prev_progress') && $line->situation_percent > 0) {
                $prev_percent = (float) $line->get_prev_progress($line->fk_facture);
                $net_ht = ((float) $line->total_ht) * (($line->situation_percent - $prev_percent) / $line->situation_percent);
                $cache_net[$facdet_id] = round($net_ht, 2);
                return $cache_net[$facdet_id];
            }
        }

        $cache_net[$facdet_id] = (float) $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    /**
     * Source de vérité unique consolidant :
     * - Les lignes détaillées (ventes + cotraitance + achats classe 6) par projet/mois/tâche
     * - Les données de contrôle natif & comptable (llx_x_controle_mensuel)
     * - Les écarts (< getSeuilEcart()) et alertes (en ignorant les mois non encore transférés en compta)
     */
    public function getConsolidatedData($year, $project_id = 0)
    {
        global $conf;

        $year = (int) $year;
        $project_id = (int) $project_id;
        $projets = array();
        $has_compta = false;

        $initMonth = function() {
            return array(
                'disp_fac' => 0, 'orph_fac' => 0, 'tab_fac' => 0, 'cpt_fac' => 0,
                'prorata'  => 0,
                'disp_faf' => 0, 'orph_faf' => 0, 'tab_faf' => 0, 'cpt_faf' => 0,
                'tasks'    => array()
            );
        };

        $initProjet = function($ref, $titre) {
            return array(
                'ref' => $ref ?: 'SANS-PROJ',
                'titre' => $titre ?: 'Sans projet rattaché',
                'months' => array(),
                'tot_disp_fac' => 0, 'tot_orph_fac' => 0, 'tot_tab_fac' => 0, 'tot_cpt_fac' => 0,
                'tot_disp_fac_cpt_only' => 0,
                'tot_prorata'  => 0,
                'tot_disp_faf' => 0, 'tot_orph_faf' => 0, 'tot_tab_faf' => 0, 'tot_cpt_faf' => 0,
                'tot_disp_faf_cpt_only' => 0
            );
        };

        // 1. Lecture vue llx_x_controle_mensuel (Tables natives + Compta pré-agrégées)
        $sql_ctrl = "SELECT * FROM ".MAIN_DB_PREFIX."x_controle_mensuel ";
        $sql_ctrl .= "WHERE annee = ".$year." AND entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql_ctrl .= "AND projet_id = ".$project_id." ";
        }

        $res_ctrl = $this->db->query($sql_ctrl);
        if ($res_ctrl) {
            while ($obj = $this->db->fetch_object($res_ctrl)) {
                $pid = (int) $obj->projet_id;
                $ym  = $obj->mois;

                if (!isset($projets[$pid])) {
                    $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                }
                if (!isset($projets[$pid]['months'][$ym])) {
                    $projets[$pid]['months'][$ym] = $initMonth();
                }

                $projets[$pid]['months'][$ym]['tab_fac'] = (float) $obj->tab_fac;
                $projets[$pid]['months'][$ym]['prorata'] = (float) $obj->prorata;
                $projets[$pid]['months'][$ym]['tab_faf'] = (float) $obj->tab_faf;
                $projets[$pid]['months'][$ym]['cpt_fac'] = (float) $obj->cpt_fac;
                $projets[$pid]['months'][$ym]['cpt_faf'] = (float) $obj->cpt_faf;

                $projets[$pid]['tot_tab_fac'] += (float) $obj->tab_fac;
                $projets[$pid]['tot_prorata'] += (float) $obj->prorata;
                $projets[$pid]['tot_tab_faf'] += (float) $obj->tab_faf;
                $projets[$pid]['tot_cpt_fac'] += (float) $obj->cpt_fac;
                $projets[$pid]['tot_cpt_faf'] += (float) $obj->cpt_faf;

                if ((float) $obj->cpt_fac != 0 || (float) $obj->cpt_faf != 0) {
                    $has_compta = true;
                }
            }
        }

        // 2. Lecture vue llx_x_facdet_task (Ventes nettes + cotraitance)
        $sql_fac = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql_fac .= "FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
        $sql_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql_fac .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql_fac .= "AND v.projet = ".$project_id." ";
        }

        $res_fac = $this->db->query($sql_fac);
        if ($res_fac) {
            while ($obj = $this->db->fetch_object($res_fac)) {
                $pid = (int) $obj->projet;
                $ym  = $obj->mois;
                $net = $this->getNetLineTotalHT($obj->source_doc, $obj->facdet, $obj->fac_type, $obj->total_ht);

                if (!isset($projets[$pid])) {
                    $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                }
                if (!isset($projets[$pid]['months'][$ym])) {
                    $projets[$pid]['months'][$ym] = $initMonth();
                }

                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['months'][$ym]['orph_fac'] += $net;
                    $projets[$pid]['tot_orph_fac'] += $net;
                } else {
                    $projets[$pid]['months'][$ym]['disp_fac'] += $net;
                    $projets[$pid]['tot_disp_fac'] += $net;

                    $tid = (int) $obj->res_task_id;
                    if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
                        $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                            'ref' => $obj->task_ref, 'label' => $obj->task_label,
                            'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
                        );
                    }
                    $projets[$pid]['months'][$ym]['tasks'][$tid]['fac_ht'] += $net;
                }
            }
        }

        // 3. Lecture vue llx_x_fafdet_task (Achats classe 6 uniquement)
        $sql_faf = "SELECT v.*, COALESCE(t.rowid, 0) AS res_task_id, COALESCE(t.ref, 'HORS-TACHE') AS task_ref, COALESCE(t.label, 'Hors tâche') AS task_label ";
        $sql_faf .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
        $sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = v.task ";
        $sql_faf .= "WHERE YEAR(v.datef) = ".$year." AND v.entity = ".((int) $conf->entity)." ";
        if ($project_id > 0) {
            $sql_faf .= "AND v.projet = ".$project_id." ";
        }

        $res_faf = $this->db->query($sql_faf);
        if ($res_faf) {
            while ($obj = $this->db->fetch_object($res_faf)) {
                $pid = (int) $obj->projet;
                $ym  = $obj->mois;
                $net = (float) $obj->total_ht;

                if (!isset($projets[$pid])) {
                    $projets[$pid] = $initProjet($obj->projet_ref, $obj->projet_titre);
                }
                if (!isset($projets[$pid]['months'][$ym])) {
                    $projets[$pid]['months'][$ym] = $initMonth();
                }

                if ($obj->statut_lien === 'ORPHELIN') {
                    $projets[$pid]['months'][$ym]['orph_faf'] += $net;
                    $projets[$pid]['tot_orph_faf'] += $net;
                } else {
                    $projets[$pid]['months'][$ym]['disp_faf'] += $net;
                    $projets[$pid]['tot_disp_faf'] += $net;

                    $tid = (int) $obj->res_task_id;
                    if (!isset($projets[$pid]['months'][$ym]['tasks'][$tid])) {
                        $projets[$pid]['months'][$ym]['tasks'][$tid] = array(
                            'ref' => $obj->task_ref, 'label' => $obj->task_label,
                            'fac_ht' => 0, 'faf_ht' => 0, 'heures' => 0, 'cout_mo' => 0
                        );
                    }
                    $projets[$pid]['months'][$ym]['tasks'][$tid]['faf_ht'] += $net;
                }
            }
        }

        // 4. Calcul des indicateurs d'écart (< seuil configuré)
        $seuil = $this->getSeuilEcart();

        foreach ($projets as $pid => &$p) {
            ksort($p['months']);
            foreach ($p['months'] as $ym => &$m) {
                $has_cpt_fac_mois = ($has_compta && abs($m['cpt_fac']) >= $seuil);
                $has_cpt_faf_mois = ($has_compta && abs($m['cpt_faf']) >= $seuil);

                if ($has_cpt_fac_mois) {
                    $p['tot_disp_fac_cpt_only'] += $m['disp_fac'];
                }
                if ($has_cpt_faf_mois) {
                    $p['tot_disp_faf_cpt_only'] += $m['disp_faf'];
                }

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
        uasort($projets, function($a, $b) {
            return strcmp($a['ref'], $b['ref']);
        });
    return array('projets' => $projets, 'has_compta' => $has_compta);
    }
}