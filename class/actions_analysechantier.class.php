<?php

class ActionsAnalyseChantier
{
    public $db;
    public $error = '';
    public $errors = array();
    public $results = array();
    public $resprints;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function completeTabsHead($parameters, &$object, &$action, $hookmanager)
    {
        global $conf;

        if (!empty($parameters['mode']) && $parameters['mode'] === 'add' && isset($parameters['object']) && is_object($parameters['object']) && $parameters['object']->element === 'project') {
            $project_id = (int) $parameters['object']->id;

            if ($project_id > 0 && isset($parameters['head']) && is_array($parameters['head'])) {
                $ent = (int) $conf->entity;

                // 1. Compteur lignes de devis (du tiers du projet) non affectées à une tâche
                $nb_dev  = 0;
                $sql_dev = "SELECT COUNT(pd.rowid) AS nb ";
                $sql_dev .= "FROM ".MAIN_DB_PREFIX."propal p ";
                $sql_dev .= "INNER JOIN ".MAIN_DB_PREFIX."projet proj ON proj.rowid = p.fk_projet ";
                $sql_dev .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
                $sql_dev .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
                $sql_dev .= "WHERE p.fk_projet = ".$project_id." ";
                $sql_dev .= "AND p.entity = ".$ent." ";
                $sql_dev .= "AND proj.fk_soc > 0 AND p.fk_soc = proj.fk_soc ";
                $sql_dev .= "AND pd.product_type IN (0, 1) ";
                $sql_dev .= "AND (pde.linktask IS NULL OR pde.linktask = 0)";

                $res_dev = $this->db->query($sql_dev, 1);
                if ($res_dev) {
                    $nb_dev = (int) $this->db->fetch_object($res_dev)->nb;
                }

                // 2. Compteur lignes d'achats fournisseurs orphelines sur ce projet (via vue unique)
                $nb_faf  = 0;
                $sql_faf = "SELECT COUNT(fafdet) AS nb ";
                $sql_faf .= "FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task ";
                $sql_faf .= "WHERE projet = ".$project_id." ";
                $sql_faf .= "AND statut_lien = 'ORPHELIN' ";
                $sql_faf .= "AND entity = ".$ent;

                $res_faf = $this->db->query($sql_faf, 1);
                if ($res_faf) {
                    $nb_faf = (int) $this->db->fetch_object($res_faf)->nb;
                }

                // Injection des badges dans la barre d'onglets du projet
                foreach ($parameters['head'] as $k => $tab_item) {
                    if (!isset($tab_item[2])) {
                        continue;
                    }
                    if ($tab_item[2] === 'devis_tache_st' && $nb_dev > 0) {
                        $parameters['head'][$k][1] .= ' <span class="badge marginleftonlyshort">'.$nb_dev.'</span>';
                    }
                    if ($tab_item[2] === 'faf_taches' && $nb_faf > 0) {
                        $parameters['head'][$k][1] .= ' <span class="badge marginleftonlyshort">'.$nb_faf.'</span>';
                    }
                }
            }
        }

        return 0;
    }
}
