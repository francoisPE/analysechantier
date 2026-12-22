<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "propal", "analysechantier@analysechantier"));

function formatHeuresJours($heures, $h_par_jour = 7) {
    $jours = floor($heures / $h_par_jour);
    $reste_h = round($heures - ($jours * $h_par_jour), 2);
    return '('.$heures.' h / '.$jours.'j '.$reste_h.'h)';
}

/**
 * Utilise la fonction native get_previous() de FactureLigne (Dolibarr)
 * pour obtenir le montant net HT exact d'une ligne de situation ou d'acompte.
 */
function getNetLineTotalHT($db, $facdet_id, $fac_type, $raw_total_ht) {
    static $cache_net = array();
    $facdet_id = (int) $facdet_id;

    if (isset($cache_net[$facdet_id])) {
        return $cache_net[$facdet_id];
    }

    if ((int) $fac_type !== Facture::TYPE_SITUATION) {
        $cache_net[$facdet_id] = (float) $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    $line = new FactureLigne($db);
    if ($line->fetch($facdet_id) > 0) {
        $prev_ht = 0;
        if (!empty($line->fk_prev_id) && $line->fk_prev_id > 0) {
            $prev_line = new FactureLigne($db);
            if ($prev_line->fetch((int) $line->fk_prev_id) > 0) {
                $prev_ht = (float) $prev_line->total_ht;
            }
        }
        $net_ht = round((float) $line->total_ht - $prev_ht, 2);
        $cache_net[$facdet_id] = $net_ht;
        return $net_ht;
    }

    $cache_net[$facdet_id] = (float) $raw_total_ht;
    return $cache_net[$facdet_id];
}

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$year = GETPOST('year', 'int') ? GETPOST('year', 'int') : date('Y');

$project = new Project($db);
$is_project_tab = false;

if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) > 0) {
        $is_project_tab = true;
        $id = $project->id;
    }
}

$form = new Form($db);
$data = array();
$treso_mois = array();

$sql_filter_proj_fac = $is_project_tab ? " AND v.projet = ".((int) $id) : "";
$sql_filter_proj_faf = $is_project_tab ? " AND COALESCE(faf.fk_projet, cde.fk_projet, 0) = ".((int) $id) : "";

// =========================================================================
// 1. RECETTES ET ACOMPTES CLIENTS (via llx_x_facdet_task + get_previous())
// =========================================================================
$order_by_fac = $is_project_tab ? "v.mois DESC, task_ref ASC" : "v.mois DESC, projet_ref ASC";

$sql_fac = "SELECT v.facdet, v.fac_type, v.statut_lien, v.total_ht, v.mois, ";
$sql_fac .= "v.projet AS projet_id, ";
$sql_fac .= "COALESCE(v.projet_ref, 'SANS-PROJ') AS projet_ref, ";
$sql_fac .= "COALESCE(v.projet_titre, 'Sans projet rattaché') AS projet_titre ";
if ($is_project_tab) {
    $sql_fac .= ", COALESCE(task.rowid, 0) AS task_id, ";
    $sql_fac .= "COALESCE(task.ref, 'HORS-TACHE') AS task_ref, ";
    $sql_fac .= "COALESCE(task.label, 'Acompte / Hors tâche') AS task_label ";
}
$sql_fac .= "FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
if ($is_project_tab) {
    $sql_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task task ON task.rowid = v.task ";
}
$sql_fac .= "WHERE YEAR(v.datef) = ".((int) $year)." ";
$sql_fac .= "AND v.entity = ".((int) $conf->entity)." ";
$sql_fac .= "AND v.statut_lien IN ('AUTO_DEV', 'MANUEL', 'ACOMPTE', 'PROJET_SEUL', 'AUTO_MONO_TACHE') ";
$sql_fac .= $sql_filter_proj_fac." ";
$sql_fac .= "ORDER BY ".$order_by_fac;

$resql_fac = $db->query($sql_fac);
if ($resql_fac) {
    while ($obj = $db->fetch_object($resql_fac)) {
        $m = $obj->mois;
        $p = (int) $obj->projet_id;

        $net_ht = getNetLineTotalHT($db, $obj->facdet, $obj->fac_type, $obj->total_ht);

        $is_acompte = ((int) $obj->fac_type === Facture::TYPE_DEPOSIT || $obj->statut_lien === 'ACOMPTE');
        $ca_fac_ht      = $is_acompte ? 0 : $net_ht;
        $acompte_fac_ht = $is_acompte ? $net_ht : 0;

        if (!isset($treso_mois[$m])) {
            $treso_mois[$m] = array('fac_ht' => 0, 'acompte_fac_ht' => 0, 'faf_ht' => 0, 'acompte_faf_ht' => 0);
        }
        $treso_mois[$m]['fac_ht'] += $ca_fac_ht;
        $treso_mois[$m]['acompte_fac_ht'] += $acompte_fac_ht;

        if (!isset($data[$m][$p])) {
            $data[$m][$p] = array(
                'ref' => $obj->projet_ref,
                'titre' => $obj->projet_titre,
                'total_fac_ht' => 0,
                'total_acompte_fac_ht' => 0,
                'total_faf_ht' => 0,
                'total_acompte_faf_ht' => 0,
                'total_heures' => 0,
                'total_mo_ht' => 0,
                'tasks' => array()
            );
        }

        if ($is_project_tab) {
            $t = (int) $obj->task_id;
            if (!isset($data[$m][$p]['tasks'][$t])) {
                $data[$m][$p]['tasks'][$t] = array(
                    'ref' => $obj->task_ref,
                    'label' => $obj->task_label,
                    'ca_fac_ht' => 0,
                    'acompte_fac_ht' => 0,
                    'achat_faf_ht' => 0,
                    'acompte_faf_ht' => 0,
                    'heures' => 0,
                    'cout_mo_ht' => 0
                );
            }
            $data[$m][$p]['tasks'][$t]['ca_fac_ht'] += $ca_fac_ht;
            $data[$m][$p]['tasks'][$t]['acompte_fac_ht'] += $acompte_fac_ht;
        }

        $data[$m][$p]['total_fac_ht'] += $ca_fac_ht;
        $data[$m][$p]['total_acompte_fac_ht'] += $acompte_fac_ht;
    }
}

// =========================================================================
// 2. ACHATS ET ACOMPTES FOURNISSEURS
// =========================================================================
$sql_faf = "SELECT DATE_FORMAT(faf.datef, '%Y-%m') AS mois, ";
$sql_faf .= "COALESCE(faf.fk_projet, cde.fk_projet, 0) AS projet_id, ";
$sql_faf .= "COALESCE(proj.ref, 'SANS-PROJ') AS projet_ref, ";
$sql_faf .= "COALESCE(proj.title, 'Sans projet rattaché') AS projet_titre, ";
$sql_faf .= "ROUND(SUM(CASE WHEN faf.type != 3 THEN fafdet.total_ht ELSE 0 END), 2) AS achat_faf_ht, ";
$sql_faf .= "ROUND(SUM(CASE WHEN faf.type = 3 THEN fafdet.total_ht ELSE 0 END), 2) AS acompte_faf_ht ";
$sql_faf .= "FROM ".MAIN_DB_PREFIX."facture_fourn faf ";
$sql_faf .= "INNER JOIN ".MAIN_DB_PREFIX."facture_fourn_det fafdet ON fafdet.fk_facture_fourn = faf.rowid ";
$sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."x_cdefaf cdefaf ON cdefaf.faf = faf.rowid ";
$sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cdefaf.cde ";
$sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."projet proj ON proj.rowid = COALESCE(faf.fk_projet, cde.fk_projet) ";
$sql_faf .= "WHERE faf.fk_statut IN (1, 2) ";
$sql_faf .= "AND fafdet.product_type IN (0, 1) ";
$sql_faf .= "AND YEAR(faf.datef) = ".((int) $year)." ";
$sql_faf .= "AND faf.entity = ".((int) $conf->entity)." ";
$sql_faf .= $sql_filter_proj_faf." ";
$sql_faf .= "GROUP BY mois, projet_id ";
$sql_faf .= "ORDER BY mois DESC, projet_ref ASC";

$resql_faf = $db->query($sql_faf);
if ($resql_faf) {
    while ($obj = $db->fetch_object($resql_faf)) {
        $m = $obj->mois;
        $p = (int) $obj->projet_id;

        if (!isset($treso_mois[$m])) {
            $treso_mois[$m] = array('fac_ht' => 0, 'acompte_fac_ht' => 0, 'faf_ht' => 0, 'acompte_faf_ht' => 0);
        }
        $treso_mois[$m]['faf_ht'] += (float) $obj->achat_faf_ht;
        $treso_mois[$m]['acompte_faf_ht'] += (float) $obj->acompte_faf_ht;

        if (!isset($data[$m][$p])) {
            $data[$m][$p] = array(
                'ref' => $obj->projet_ref,
                'titre' => $obj->projet_titre,
                'total_fac_ht' => 0,
                'total_acompte_fac_ht' => 0,
                'total_faf_ht' => 0,
                'total_acompte_faf_ht' => 0,
                'total_heures' => 0,
                'total_mo_ht' => 0,
                'tasks' => array()
            );
        }
        $data[$m][$p]['total_faf_ht'] += (float) $obj->achat_faf_ht;
        $data[$m][$p]['total_acompte_faf_ht'] += (float) $obj->acompte_faf_ht;
    }
}

// 2 bis. ACHATS FOURNISSEURS PAR TACHE (onglet Projet via llx_x_fafdet_task)
if ($is_project_tab) {
    $sql_faf_task = "SELECT v.mois, ";
    $sql_faf_task .= "COALESCE(task.rowid, 0) AS task_id, ";
    $sql_faf_task .= "COALESCE(task.ref, 'HORS-TACHE') AS task_ref, ";
    $sql_faf_task .= "COALESCE(task.label, 'Acompte / Hors tâche') AS task_label, ";
    $sql_faf_task .= "ROUND(SUM(CASE WHEN v.faf_type != 3 THEN v.total_ht ELSE 0 END), 2) AS achat_faf_ht, ";
    $sql_faf_task .= "ROUND(SUM(CASE WHEN v.faf_type = 3 THEN v.total_ht ELSE 0 END), 2) AS acompte_faf_ht ";
    $sql_faf_task .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
    $sql_faf_task .= "LEFT JOIN ".MAIN_DB_PREFIX."projet_task task ON task.rowid = v.task ";
    $sql_faf_task .= "WHERE v.projet = ".((int) $id)." ";
    $sql_faf_task .= "AND YEAR(v.datef) = ".((int) $year)." ";
    $sql_faf_task .= "AND v.entity = ".((int) $conf->entity)." ";
    $sql_faf_task .= "GROUP BY v.mois, task_id";

    $res_ft = $db->query($sql_faf_task);
    if ($res_ft) {
        while ($obj = $db->fetch_object($res_ft)) {
            $m = $obj->mois;
            $t = (int) $obj->task_id;

            if (!isset($data[$m][$id])) {
                $data[$m][$id] = array(
                    'ref' => $project->ref, 'titre' => $project->title,
                    'total_fac_ht' => 0, 'total_acompte_fac_ht' => 0,
                    'total_faf_ht' => 0, 'total_acompte_faf_ht' => 0,
                    'total_heures' => 0, 'total_mo_ht' => 0,
                    'tasks' => array()
                );
            }
            if (!isset($data[$m][$id]['tasks'][$t])) {
                $data[$m][$id]['tasks'][$t] = array(
                    'ref' => $obj->task_ref, 'label' => $obj->task_label,
                    'ca_fac_ht' => 0, 'acompte_fac_ht' => 0,
                    'achat_faf_ht' => 0, 'acompte_faf_ht' => 0,
                    'heures' => 0, 'cout_mo_ht' => 0
                );
            }
            $data[$m][$id]['tasks'][$t]['achat_faf_ht'] += (float) $obj->achat_faf_ht;
            $data[$m][$id]['tasks'][$t]['acompte_faf_ht'] += (float) $obj->acompte_faf_ht;
        }
    }
}

// 2 ter. TEMPS PASSES (HEURES) ET COUT MAIN D'OEUVRE (MAIN_TASK_COUTHORAIREMOYEN)
$thm = (getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('MAIN_TASK_COUTHORAIREMOYEN') : 30;
$heures_par_jour = (getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') > 0) ? getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') : 7;

$sql_time = "SELECT DATE_FORMAT(tt.task_date, '%Y-%m') AS mois, ";
$sql_time .= "p.rowid AS projet_id, ";
$sql_time .= "p.ref AS projet_ref, ";
$sql_time .= "p.title AS projet_titre, ";
$sql_time .= "t.rowid AS task_id, ";
$sql_time .= "t.ref AS task_ref, ";
$sql_time .= "t.label AS task_label, ";
$sql_time .= "SUM(tt.task_duration) AS total_sec ";
$sql_time .= "FROM ".MAIN_DB_PREFIX."projet_task_time tt ";
$sql_time .= "INNER JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = tt.fk_task ";
$sql_time .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
$sql_time .= "WHERE YEAR(tt.task_date) = ".((int) $year)." ";
$sql_time .= "AND p.entity = ".((int) $conf->entity)." ";
if ($is_project_tab) {
    $sql_time .= "AND p.rowid = ".((int) $id)." ";
}
$sql_time .= "GROUP BY mois, projet_id, task_id";

$res_time = $db->query($sql_time);
if ($res_time) {
    while ($obj = $db->fetch_object($res_time)) {
        $m = $obj->mois;
        $p = (int) $obj->projet_id;
        $t = (int) $obj->task_id;

        $heures = round(((float) $obj->total_sec) / 3600, 2);
        $cout_mo = round($heures * $thm, 2);

        if (!isset($data[$m][$p])) {
            $data[$m][$p] = array(
                'ref' => $obj->projet_ref, 'titre' => $obj->projet_titre,
                'total_fac_ht' => 0, 'total_acompte_fac_ht' => 0,
                'total_faf_ht' => 0, 'total_acompte_faf_ht' => 0,
                'total_heures' => 0, 'total_mo_ht' => 0,
                'tasks' => array()
            );
        }
        $data[$m][$p]['total_heures'] += $heures;
        $data[$m][$p]['total_mo_ht'] += $cout_mo;

        if ($is_project_tab) {
            if (!isset($data[$m][$p]['tasks'][$t])) {
                $data[$m][$p]['tasks'][$t] = array(
                    'ref' => $obj->task_ref, 'label' => $obj->task_label,
                    'ca_fac_ht' => 0, 'acompte_fac_ht' => 0,
                    'achat_faf_ht' => 0, 'acompte_faf_ht' => 0,
                    'heures' => 0, 'cout_mo_ht' => 0
                );
            }
            $data[$m][$p]['tasks'][$t]['heures'] += $heures;
            $data[$m][$p]['tasks'][$t]['cout_mo_ht'] += $cout_mo;
        }
    }
}

krsort($treso_mois);
krsort($data);

// =========================================================================
// 3. COMPTAGE DES LIGNES DE DEVIS A VENTILER PAR PROJET
// =========================================================================
$dev_unassigned_by_proj = array();
$sql_dev_unassigned = "SELECT p.fk_projet AS projet_id, COUNT(pd.rowid) AS nb_lines ";
$sql_dev_unassigned .= "FROM ".MAIN_DB_PREFIX."propal p ";
$sql_dev_unassigned .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
$sql_dev_unassigned .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
$sql_dev_unassigned .= "WHERE p.fk_projet > 0 ";
$sql_dev_unassigned .= "AND p.entity = ".((int) $conf->entity)." ";
$sql_dev_unassigned .= "AND pd.product_type IN (0, 1) ";
$sql_dev_unassigned .= "AND (pde.linktask IS NULL OR pde.linktask = 0) ";
$sql_dev_unassigned .= "GROUP BY p.fk_projet";

$res_du = $db->query($sql_dev_unassigned);
if ($res_du) {
    while ($obj_du = $db->fetch_object($res_du)) {
        $dev_unassigned_by_proj[(int) $obj_du->projet_id] = (int) $obj_du->nb_lines;
    }
}

// =========================================================================
// AFFICHAGE DOLIBARR
// =========================================================================
llxHeader('', 'Analyse Chantier');

if ($is_project_tab) {
    $head = project_prepare_head($project);
    print dol_get_fiche_head($head, 'analysechantier', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

    $linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
    dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');
    print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

    if (!empty($dev_unassigned_by_proj[$id])) {
        $url_dt = dol_buildpath('/analysechantier/tabs/devis_taches.php?id='.$id, 1);
        print '<div class="warning">Il reste <strong>'.$dev_unassigned_by_proj[$id].' ligne(s) de devis</strong> non affectée(s) à une tâche sur ce projet. ';
        print '<a href="'.$url_dt.'"><strong>Cliquer ici pour ventiler dans Devis & Tâches &rarr;</strong></a></div>';
    }
} else {
    print load_fiche_titre('Analyse Chantier : Trésorerie & Suivi Mensuel', '', 'bill');

    $sql_cnt = "SELECT COUNT(DISTINCT fac) as nb FROM ".MAIN_DB_PREFIX."x_facdet_task ";
    $sql_cnt .= "WHERE statut_lien = 'ORPHELIN' ";
    $sql_cnt .= "AND (dev IS NULL OR dev = 0) ";
    $sql_cnt .= "AND (fk_prev_id IS NULL OR fk_prev_id = 0) ";
    $sql_cnt .= "AND entity = ".((int) $conf->entity);
    $res_cnt = $db->query($sql_cnt);
    $nb_orph = ($res_cnt) ? $db->fetch_object($res_cnt)->nb : 0;

    $head = array();
    $head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
    $head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)'.($nb_orph > 0 ? ' <span class="badge marginleftonlyshort">'.$nb_orph.'</span>' : ''), 'orphelins');
    print dol_get_fiche_head($head, 'report', 'Analyse Chantier', -1, 'bill');
}

// Formulaire filtre annee
$action_url = $_SERVER["PHP_SELF"].($is_project_tab ? '?id='.$id : '');
print '<form method="POST" action="'.$action_url.'">';
print '<div class="fichecenter">';
print 'Année : <input type="number" name="year" value="'.$year.'" min="2000" max="2100" class="flat width75"> ';
print '<input type="submit" class="button" value="Filtrer">';
print '</div><br>';
print '</form>';

// =========================================================================
// TABLEAU 1 : DECOMPTE DE TRESORERIE MENSUEL
// =========================================================================
print load_fiche_titre('1. Décompte de Trésorerie Mensuel HT ('.$year.')', '', '');
print '<div class="div-table-responsive" style="margin-bottom: 12px;">';
print '<table class="tagtable liste" style="margin-bottom: 0;">';
print '<tr class="liste_titre">';
print '<th>Mois</th>';
print '<th class="right">Factures Clients (fac)</th>';
print '<th class="right">Acomptes Clients</th>';
print '<th class="right">Factures Fourn. (faf)</th>';
print '<th class="right">Acomptes Fourn.</th>';
print '<th class="right">Solde Hors Acomptes</th>';
print '<th class="right">Solde Acomptes</th>';
print '<th class="right">Trésorerie Nette HT</th>';
print '</tr>';

if (empty($treso_mois)) {
    print '<tr><td colspan="8" class="opacitymedium">Aucune donnée de trésorerie pour '.$year.'.</td></tr>';
} else {
    $tot_an_fac = 0; $tot_an_ac_fac = 0; $tot_an_faf = 0; $tot_an_ac_faf = 0;

    foreach ($treso_mois as $mois => $tr) {
        $solde_hors_ac = $tr['fac_ht'] - $tr['faf_ht'];
        $solde_ac      = $tr['acompte_fac_ht'] - $tr['acompte_faf_ht'];
        $treso_nette   = $solde_hors_ac + $solde_ac;

        $tot_an_fac    += $tr['fac_ht'];
        $tot_an_ac_fac += $tr['acompte_fac_ht'];
        $tot_an_faf    += $tr['faf_ht'];
        $tot_an_ac_faf += $tr['acompte_faf_ht'];

        $c_hors = ($solde_hors_ac >= 0) ? 'green' : 'red';
        $c_ac   = ($solde_ac >= 0) ? 'green' : 'red';
        $c_net  = ($treso_nette >= 0) ? 'green' : 'red';

        print '<tr class="oddeven">';
        print '<td><strong>'.$mois.'</strong></td>';
        print '<td class="right">'.price($tr['fac_ht']).' €</td>';
        print '<td class="right" style="color:#0055aa;">'.price($tr['acompte_fac_ht']).' €</td>';
        print '<td class="right">'.price($tr['faf_ht']).' €</td>';
        print '<td class="right" style="color:#b35900;">'.price($tr['acompte_faf_ht']).' €</td>';
        print '<td class="right" style="color:'.$c_hors.';">'.price($solde_hors_ac).' €</td>';
        print '<td class="right" style="color:'.$c_ac.';">'.price($solde_ac).' €</td>';
        print '<td class="right" style="font-weight:bold; color:'.$c_net.';">'.price($treso_nette).' €</td>';
        print '</tr>';
    }

    $tot_solde_hors = $tot_an_fac - $tot_an_faf;
    $tot_solde_ac   = $tot_an_ac_fac - $tot_an_ac_faf;
    $tot_treso_net  = $tot_solde_hors + $tot_solde_ac;

    print '<tr class="liste_total">';
    print '<td><strong>Total '.$year.'</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_fac).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_ac_fac).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_faf).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_ac_faf).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_solde_hors).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_solde_ac).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_treso_net).' €</strong></td>';
    print '</tr>';
}
print '</table>';
print '</div>';

// =========================================================================
// TABLEAU 2 : DETAIL MENSUEL PAR PROJET (OU PAR TACHE DANS L'ONGLET PROJET)
// =========================================================================
print load_fiche_titre($is_project_tab ? '2. Détail Mensuel par Tâche' : '2. Détail Mensuel par Projet', '', '');
print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
print '<table class="tagtable liste" style="margin-bottom: 0;">';
print '<tr class="liste_titre">';
print '<th>'.($is_project_tab ? 'Mois / Tâche' : 'Mois / Projet').'</th>';
print '<th class="right">Facturé Client HT (fac)</th>';
print '<th class="right">Acomptes Clients HT</th>';
print '<th class="right">Achat Fournisseur HT (faf)</th>';
print '<th class="right">Acomptes Fourn. HT</th>';
print '<th class="right">Main-d\'œuvre (THM : '.price($thm).' €)</th>';
print '<th class="right">Marge Brute HT</th>';
print '</tr>';

if (empty($data)) {
    print '<tr><td colspan="7" class="opacitymedium">Aucune donnée trouvée pour '.$year.'.</td></tr>';
} else {
    foreach ($data as $mois => $projets) {
        print '<tr class="liste_titre">';
        print '<td colspan="7"><strong>Période : '.$mois.'</strong></td>';
        print '</tr>';

        foreach ($projets as $projet_id => $p_info) {
            $tot_h  = isset($p_info['total_heures']) ? $p_info['total_heures'] : 0;
            $tot_mo = isset($p_info['total_mo_ht']) ? $p_info['total_mo_ht'] : 0;
            $marge  = $p_info['total_fac_ht'] - $p_info['total_faf_ht'] - $tot_mo;
            $color_marge = ($marge >= 0) ? 'green' : 'red';
            $mo_txt_proj = ($tot_h > 0) ? '<span class="opacitymedium">'.formatHeuresJours($tot_h, $heures_par_jour).'</span> <strong>'.price($tot_mo).' €</strong>' : '0,00 €';

            if ($is_project_tab) {
                print '<tr class="oddeven" style="background-color: #f4f4f4; font-weight: bold;">';
                print '<td>Total Chantier ('.$mois.')</td>';
                print '<td class="right">'.price($p_info['total_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_acompte_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_faf_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_acompte_faf_ht']).' €</td>';
                print '<td class="right">'.$mo_txt_proj.'</td>';
                print '<td class="right" style="color:'.$color_marge.';">'.price($marge).' €</td>';
                print '</tr>';

                foreach ($p_info['tasks'] as $task_id => $t_info) {
                    $t_faf   = isset($t_info['achat_faf_ht']) ? $t_info['achat_faf_ht'] : 0;
                    $t_ac_f  = isset($t_info['acompte_faf_ht']) ? $t_info['acompte_faf_ht'] : 0;
                    $t_h     = isset($t_info['heures']) ? $t_info['heures'] : 0;
                    $t_mo    = isset($t_info['cout_mo_ht']) ? $t_info['cout_mo_ht'] : 0;
                    $t_marge = $t_info['ca_fac_ht'] - $t_faf - $t_mo;
                    $c_tm    = ($t_marge >= 0) ? 'green' : 'red';
                    $mo_txt_task = ($t_h > 0) ? '<span class="opacitymedium">'.formatHeuresJours($t_h, $heures_par_jour).'</span> <strong>'.price($t_mo).' €</strong>' : '-';

                    print '<tr class="oddeven">';
                    print '<td style="padding-left: 30px;">↳ Tâche '.$t_info['ref'].' : '.$t_info['label'].'</td>';
                    print '<td class="right">'.price($t_info['ca_fac_ht']).' €</td>';
                    print '<td class="right">'.price($t_info['acompte_fac_ht']).' €</td>';
                    print '<td class="right">'.price($t_faf).' €</td>';
                    print '<td class="right">'.price($t_ac_f).' €</td>';
                    print '<td class="right">'.$mo_txt_task.'</td>';
                    print '<td class="right" style="color:'.$c_tm.';">'.price($t_marge).' €</td>';
                    print '</tr>';
                }
            } else {
                $proj_link = ($projet_id > 0)
                    ? '<a href="'.dol_buildpath('/analysechantier/tabs/index.php?id='.$projet_id.'&year='.$year, 1).'"><strong>'.$p_info['ref'].'</strong> - '.$p_info['titre'].'</a>'
                    : $p_info['ref'].' - '.$p_info['titre'];

                if ($projet_id > 0 && !empty($dev_unassigned_by_proj[$projet_id])) {
                    $nb_lig_dev = $dev_unassigned_by_proj[$projet_id];
                    $url_dev_taches = dol_buildpath('/analysechantier/tabs/devis_taches.php?id='.$projet_id, 1);
                    $proj_link .= ' <a href="'.$url_dev_taches.'" title="Ventiler les lignes de devis sur les tâches"><span class="badge badge-status1 marginleftonlyshort">'.$nb_lig_dev.' lig. devis à ventiler</span></a>';
                }

                print '<tr class="oddeven">';
                print '<td>'.$proj_link.'</td>';
                print '<td class="right">'.price($p_info['total_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_acompte_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_faf_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_acompte_faf_ht']).' €</td>';
                print '<td class="right">'.$mo_txt_proj.'</td>';
                print '<td class="right" style="font-weight: bold; color:'.$color_marge.';">'.price($marge).' €</td>';
                print '</tr>';
            }
        }
    }
}

print '</table>';
print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
