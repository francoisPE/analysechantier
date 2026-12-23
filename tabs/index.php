<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "propal", "analysechantier@analysechantier"));

function formatHeuresJours($heures, $h_par_jour = 7) {
    $jours = floor($heures / $h_par_jour);
    $reste_h = round($heures - ($jours * $h_par_jour), 2);
    return '('.$heures.' h / '.$jours.'j '.$reste_h.'h)';
}

function buildAlertBadge($has_alert, $ecart_tab, $ecart_cpt, $orph, $has_compta, $seuil, $year) {
    if (!$has_alert) return '';
    $reasons = array();
    if (abs($orph) >= $seuil) $reasons[] = 'Orphelins non ventilés : '.price($orph).' €';
    if (abs($ecart_tab) >= $seuil) $reasons[] = 'Écart Facture : '.price($ecart_tab).' €';
    if ($has_compta && abs($ecart_cpt) >= $seuil) $reasons[] = 'Écart Compta : '.price($ecart_cpt).' €';
    $title = dol_escape_htmltag(implode(' | ', $reasons));
    $url = dol_buildpath('/analysechantier/tabs/controle.php?year='.$year.'&only_alerts=1', 1);
    return ' <a href="'.$url.'" title="'.$title.'"><span class="badge badge-status8 marginleftonlyshort">!</span></a>';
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
$analyse = new AnalyseChantier($db);
$seuil = $analyse->getSeuilEcart();

// 1. Chargement depuis la Source de Vérité Unique
$consolidated = $analyse->getConsolidatedData($year, $is_project_tab ? $id : 0);
$projets_ctrl = $consolidated['projets'];
$has_compta   = $consolidated['has_compta'];

$data = array();
$treso_mois = array();

foreach ($projets_ctrl as $pid => $p) {
    foreach ($p['months'] as $ym => $m) {
        if (!isset($treso_mois[$ym])) {
            $treso_mois[$ym] = array(
                'fac_ht' => 0, 'acompte_fac_ht' => 0, 'faf_ht' => 0, 'acompte_faf_ht' => 0,
                'alert_fac' => false, 'alert_faf' => false
            );
        }
        $treso_mois[$ym]['fac_ht'] += $m['disp_fac'];
        $treso_mois[$ym]['faf_ht'] += $m['disp_faf'];
        if ($m['has_alert_fac']) $treso_mois[$ym]['alert_fac'] = true;
        if ($m['has_alert_faf']) $treso_mois[$ym]['alert_faf'] = true;

        $data[$ym][$pid] = array(
            'ref'                  => $p['ref'],
            'titre'                => $p['titre'],
            'total_fac_ht'         => $m['disp_fac'],
            'total_acompte_fac_ht' => 0,
            'total_faf_ht'         => $m['disp_faf'],
            'total_acompte_faf_ht' => 0,
            'total_prorata'        => $m['prorata'],
            'total_heures'         => 0,
            'total_mo_ht'          => 0,
            'has_alert_fac'        => $m['has_alert_fac'],
            'has_alert_faf'        => $m['has_alert_faf'],
            'ecart_fac_tab'        => $m['ecart_fac_tab'],
            'ecart_fac_cpt'        => $m['ecart_fac_cpt'],
            'orph_fac'             => $m['orph_fac'],
            'ecart_faf_tab'        => $m['ecart_faf_tab'],
            'ecart_faf_cpt'        => $m['ecart_faf_cpt'],
            'orph_faf'             => $m['orph_faf'],
            'tasks'                => array()
        );

        foreach ($m['tasks'] as $tid => $t_info) {
            $data[$ym][$pid]['tasks'][$tid] = array(
                'ref'            => $t_info['ref'],
                'label'          => $t_info['label'],
                'ca_fac_ht'      => $t_info['fac_ht'],
                'acompte_fac_ht' => 0,
                'achat_faf_ht'   => $t_info['faf_ht'],
                'acompte_faf_ht' => 0,
                'heures'         => 0,
                'cout_mo_ht'     => 0
            );
        }
    }
}

// 2. Acomptes Clients et Fournisseurs (type = 3) pour la trésorerie
$sql_ac_c = "SELECT DATE_FORMAT(f.datef, '%Y-%m') AS mois, COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, ";
$sql_ac_c .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ROUND(SUM(f.total_ht), 2) AS tot_ht ";
$sql_ac_c .= "FROM ".MAIN_DB_PREFIX."facture f ";
$sql_ac_c .= "LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
$sql_ac_c .= "LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
$sql_ac_c .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(f.fk_projet, dev.fk_projet) ";
$sql_ac_c .= "WHERE f.fk_statut > 0 AND f.type = 3 AND YEAR(f.datef) = ".((int) $year)." AND f.entity = ".((int) $conf->entity)." ";
if ($is_project_tab) $sql_ac_c .= "AND COALESCE(f.fk_projet, dev.fk_projet, 0) = ".((int) $id)." ";
$sql_ac_c .= "GROUP BY projet_id, mois";

$res_acc = $db->query($sql_ac_c);
if ($res_acc) {
    while ($obj = $db->fetch_object($res_acc)) {
        $ym = $obj->mois; $pid = (int) $obj->projet_id; $val = (float) $obj->tot_ht;
        if (!isset($treso_mois[$ym])) {
            $treso_mois[$ym] = array('fac_ht' => 0, 'acompte_fac_ht' => 0, 'faf_ht' => 0, 'acompte_faf_ht' => 0, 'alert_fac' => false, 'alert_faf' => false);
        }
        $treso_mois[$ym]['acompte_fac_ht'] += $val;
        if (!isset($data[$ym][$pid])) {
            $data[$ym][$pid] = array(
                'ref' => $obj->projet_ref, 'titre' => $obj->projet_titre,
                'total_fac_ht' => 0, 'total_acompte_fac_ht' => 0, 'total_faf_ht' => 0, 'total_acompte_faf_ht' => 0,
                'total_prorata' => 0, 'total_heures' => 0, 'total_mo_ht' => 0,
                'has_alert_fac' => false, 'has_alert_faf' => false,
                'ecart_fac_tab' => 0, 'ecart_fac_cpt' => 0, 'orph_fac' => 0,
                'ecart_faf_tab' => 0, 'ecart_faf_cpt' => 0, 'orph_faf' => 0, 'tasks' => array()
            );
        }
        $data[$ym][$pid]['total_acompte_fac_ht'] += $val;
    }
}

$sql_ac_f = "SELECT DATE_FORMAT(ff.datef, '%Y-%m') AS mois, COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, ";
$sql_ac_f .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ROUND(SUM(ff.total_ht), 2) AS tot_ht ";
$sql_ac_f .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff ";
$sql_ac_f .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql_ac_f .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql_ac_f .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(ff.fk_projet, cde.fk_projet) ";
$sql_ac_f .= "WHERE ff.fk_statut > 0 AND ff.type = 3 AND YEAR(ff.datef) = ".((int) $year)." AND ff.entity = ".((int) $conf->entity)." ";
if ($is_project_tab) $sql_ac_f .= "AND COALESCE(ff.fk_projet, cde.fk_projet, 0) = ".((int) $id)." ";
$sql_ac_f .= "GROUP BY projet_id, mois";

$res_acf = $db->query($sql_ac_f);
if ($res_acf) {
    while ($obj = $db->fetch_object($res_acf)) {
        $ym = $obj->mois; $pid = (int) $obj->projet_id; $val = (float) $obj->tot_ht;
        if (!isset($treso_mois[$ym])) {
            $treso_mois[$ym] = array('fac_ht' => 0, 'acompte_fac_ht' => 0, 'faf_ht' => 0, 'acompte_faf_ht' => 0, 'alert_fac' => false, 'alert_faf' => false);
        }
        $treso_mois[$ym]['acompte_faf_ht'] += $val;
        if (!isset($data[$ym][$pid])) {
            $data[$ym][$pid] = array(
                'ref' => $obj->projet_ref, 'titre' => $obj->projet_titre,
                'total_fac_ht' => 0, 'total_acompte_fac_ht' => 0, 'total_faf_ht' => 0, 'total_acompte_faf_ht' => 0,
                'total_prorata' => 0, 'total_heures' => 0, 'total_mo_ht' => 0,
                'has_alert_fac' => false, 'has_alert_faf' => false,
                'ecart_fac_tab' => 0, 'ecart_fac_cpt' => 0, 'orph_fac' => 0,
                'ecart_faf_tab' => 0, 'ecart_faf_cpt' => 0, 'orph_faf' => 0, 'tasks' => array()
            );
        }
        $data[$ym][$pid]['total_acompte_faf_ht'] += $val;
    }
}

// 3. Temps passés (heures) et coût Main-d'oeuvre
$thm = (getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('MAIN_TASK_COUTHORAIREMOYEN') : 30;
$heures_par_jour = (getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') > 0) ? getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') : 7;

$sql_time = "SELECT DATE_FORMAT(tt.task_date, '%Y-%m') AS mois, p.rowid AS projet_id, p.ref AS projet_ref, p.title AS projet_titre, ";
$sql_time .= "t.rowid AS task_id, t.ref AS task_ref, t.label AS task_label, SUM(tt.task_duration) AS total_sec ";
$sql_time .= "FROM ".MAIN_DB_PREFIX."projet_task_time tt ";
$sql_time .= "INNER JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = tt.fk_task ";
$sql_time .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
$sql_time .= "WHERE YEAR(tt.task_date) = ".((int) $year)." AND p.entity = ".((int) $conf->entity)." ";
if ($is_project_tab) $sql_time .= "AND p.rowid = ".((int) $id)." ";
$sql_time .= "GROUP BY mois, projet_id, task_id";

$res_time = $db->query($sql_time);
if ($res_time) {
    while ($obj = $db->fetch_object($res_time)) {
        $ym = $obj->mois;
        $pid = (int) $obj->projet_id;
        $tid = (int) $obj->task_id;
        $heures = round(((float) $obj->total_sec) / 3600, 2);
        $cout_mo = round($heures * $thm, 2);

        if (!isset($data[$ym][$pid])) {
            $data[$ym][$pid] = array(
                'ref'                  => $obj->projet_ref,
                'titre'                => $obj->projet_titre,
                'total_fac_ht'         => 0,
                'total_acompte_fac_ht' => 0,
                'total_faf_ht'         => 0,
                'total_acompte_faf_ht' => 0,
                'total_prorata'        => 0,
                'total_heures'         => 0,
                'total_mo_ht'          => 0,
                'has_alert_fac'        => false,
                'has_alert_faf'        => false,
                'ecart_fac_tab'        => 0,
                'ecart_fac_cpt'        => 0,
                'orph_fac'             => 0,
                'ecart_faf_tab'        => 0,
                'ecart_faf_cpt'        => 0,
                'orph_faf'             => 0,
                'tasks'                => array()
            );
        }
        $data[$ym][$pid]['total_heures'] += $heures;
        $data[$ym][$pid]['total_mo_ht'] += $cout_mo;

        if ($is_project_tab) {
            if (!isset($data[$ym][$pid]['tasks'][$tid])) {
                $data[$ym][$pid]['tasks'][$tid] = array(
                    'ref'            => $obj->task_ref,
                    'label'          => $obj->task_label,
                    'ca_fac_ht'      => 0,
                    'acompte_fac_ht' => 0,
                    'achat_faf_ht'   => 0,
                    'acompte_faf_ht' => 0,
                    'heures'         => 0,
                    'cout_mo_ht'     => 0
                );
            }
            $data[$ym][$pid]['tasks'][$tid]['heures'] += $heures;
            $data[$ym][$pid]['tasks'][$tid]['cout_mo_ht'] += $cout_mo;
        }
    }
}

krsort($treso_mois);
krsort($data);

// 4. Comptage lignes de devis à ventiler
$dev_unassigned_by_proj = array();
$sql_du = "SELECT p.fk_projet AS projet_id, COUNT(pd.rowid) AS nb_lines ";
$sql_du .= "FROM ".MAIN_DB_PREFIX."propal p ";
$sql_du .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
$sql_du .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
$sql_du .= "WHERE p.fk_projet > 0 AND p.entity = ".((int) $conf->entity)." ";
$sql_du .= "AND pd.product_type IN (0, 1) AND (pde.linktask IS NULL OR pde.linktask = 0) ";
$sql_du .= "GROUP BY p.fk_projet";
$res_du = $db->query($sql_du);
if ($res_du) {
    while ($obj_du = $db->fetch_object($res_du)) {
        $dev_unassigned_by_proj[(int) $obj_du->projet_id] = (int) $obj_du->nb_lines;
    }
}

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
    $sql_cnt = "SELECT COUNT(DISTINCT fac) as nb FROM ".MAIN_DB_PREFIX."x_facdet_task WHERE statut_lien = 'ORPHELIN' AND (dev IS NULL OR dev = 0) AND (fk_prev_id IS NULL OR fk_prev_id = 0) AND entity = ".((int) $conf->entity);
    $res_cnt = $db->query($sql_cnt);
    $nb_orph = ($res_cnt) ? $db->fetch_object($res_cnt)->nb : 0;

    $head = array();
    $head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
    $head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)'.($nb_orph > 0 ? ' <span class="badge marginleftonlyshort">'.$nb_orph.'</span>' : ''), 'orphelins');
    $head[2] = array(dol_buildpath('/analysechantier/tabs/controle.php', 1), 'Contrôle Compta', 'controle');
    print dol_get_fiche_head($head, 'report', 'Analyse Chantier', -1, 'bill');
}

$action_url = $_SERVER["PHP_SELF"].($is_project_tab ? '?id='.$id : '');
print '<form method="POST" action="'.$action_url.'">';
print '<div class="fichecenter">';
print 'Année : <input type="number" name="year" value="'.$year.'" min="2000" max="2100" class="flat width75"> ';
print '<input type="submit" class="button" value="Filtrer">';
print '</div><br>';
print '</form>';

// TABLEAU 1 : DECOMPTE DE TRESORERIE MENSUEL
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
    $any_alert_fac = false; $any_alert_faf = false;
    $url_ctrl = dol_buildpath('/analysechantier/tabs/controle.php?year='.$year.'&only_alerts=1', 1);

    foreach ($treso_mois as $mois => $tr) {
        $solde_hors_ac = $tr['fac_ht'] - $tr['faf_ht'];
        $solde_ac      = $tr['acompte_fac_ht'] - $tr['acompte_faf_ht'];
        $treso_nette   = $solde_hors_ac + $solde_ac;

        $tot_an_fac    += $tr['fac_ht'];
        $tot_an_ac_fac += $tr['acompte_fac_ht'];
        $tot_an_faf    += $tr['faf_ht'];
        $tot_an_ac_faf += $tr['acompte_faf_ht'];

        if ($tr['alert_fac']) $any_alert_fac = true;
        if ($tr['alert_faf']) $any_alert_faf = true;

        $b_fac_m = $tr['alert_fac'] ? ' <a href="'.$url_ctrl.'" title="Écart détecté sur ce mois — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>' : '';
        $b_faf_m = $tr['alert_faf'] ? ' <a href="'.$url_ctrl.'" title="Écart détecté sur ce mois — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>' : '';

        print '<tr class="oddeven">';
        print '<td><strong>'.$mois.'</strong></td>';
        print '<td class="right">'.price($tr['fac_ht']).' €'.$b_fac_m.'</td>';
        print '<td class="right" style="color:#0055aa;">'.price($tr['acompte_fac_ht']).' €</td>';
        print '<td class="right">'.price($tr['faf_ht']).' €'.$b_faf_m.'</td>';
        print '<td class="right" style="color:#b35900;">'.price($tr['acompte_faf_ht']).' €</td>';
        print '<td class="right" style="color:'.($solde_hors_ac >= 0 ? 'green' : 'red').';">'.price($solde_hors_ac).' €</td>';
        print '<td class="right" style="color:'.($solde_ac >= 0 ? 'green' : 'red').';">'.price($solde_ac).' €</td>';
        print '<td class="right" style="font-weight:bold; color:'.($treso_nette >= 0 ? 'green' : 'red').';">'.price($treso_nette).' €</td>';
        print '</tr>';
    }
    $tot_solde_hors = $tot_an_fac - $tot_an_faf;
    $tot_solde_ac   = $tot_an_ac_fac - $tot_an_ac_faf;
    $tot_treso_net  = $tot_solde_hors + $tot_solde_ac;

    $b_tot_fac = $any_alert_fac ? ' <a href="'.$url_ctrl.'" title="Écart détecté sur l\'année — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>' : '';
    $b_tot_faf = $any_alert_faf ? ' <a href="'.$url_ctrl.'" title="Écart détecté sur l\'année — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>' : '';

    print '<tr class="liste_total">';
    print '<td><strong>Total '.$year.'</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_fac).' €</strong>'.$b_tot_fac.'</td>';
    print '<td class="right"><strong>'.price($tot_an_ac_fac).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_an_faf).' €</strong>'.$b_tot_faf.'</td>';
    print '<td class="right"><strong>'.price($tot_an_ac_faf).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_solde_hors).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_solde_ac).' €</strong></td>';
    print '<td class="right"><strong>'.price($tot_treso_net).' €</strong></td>';
    print '</tr>';
}
print '</table></div>';

// TABLEAU 2 : DETAIL MENSUEL PAR PROJET OU PAR TACHE
print load_fiche_titre($is_project_tab ? '2. Détail Mensuel par Tâche' : '2. Détail Mensuel par Projet', '', '');
print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
print '<table class="tagtable liste" style="margin-bottom: 0;">';
print '<tr class="liste_titre">';
print '<th>'.($is_project_tab ? 'Mois / Tâche' : 'Mois / Projet').'</th>';
print '<th class="right">Facturé Client HT (fac)</th>';
print '<th class="right">Acomptes Clients HT</th>';
print '<th class="right">Achat Fournisseur HT (faf)</th>';
print '<th class="right">Acomptes Fourn. HT</th>';
print '<th class="right">Prorata HT</th>';
// TABLEAU 2 : DETAIL MENSUEL PAR PROJET OU PAR TACHE
print load_fiche_titre($is_project_tab ? '2. Détail Mensuel par Tâche' : '2. Détail Mensuel par Projet', '', '');
print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
print '<table class="tagtable liste" style="margin-bottom: 0;">';
print '<tr class="liste_titre">';
print '<th>'.($is_project_tab ? 'Mois / Tâche' : 'Mois / Projet').'</th>';
print '<th class="right">Facturé Client HT (fac)</th>';
print '<th class="right">Acomptes Clients HT</th>';
print '<th class="right">Achat Fournisseur HT (faf)</th>';
print '<th class="right">Acomptes Fourn. HT</th>';
print '<th class="right">Prorata HT</th>';
print '<th class="right">Main-d\'œuvre (THM : '.price($thm).' €)</th>';
print '<th class="right">Marge Brute HT</th>';
print '</tr>';

if (empty($data)) {
    print '<tr><td colspan="8" class="opacitymedium">Aucune donnée trouvée pour '.$year.'.</td></tr>';
} else {
    foreach ($data as $mois => $projets) {
        print '<tr class="liste_titre"><td colspan="8"><strong>Période : '.$mois.'</strong></td></tr>';
        foreach ($projets as $projet_id => $p_info) {
            $tot_h   = $p_info['total_heures'];
            $tot_mo  = $p_info['total_mo_ht'];
            $tot_pro = $p_info['total_prorata'];
            $marge   = $p_info['total_fac_ht'] - $p_info['total_faf_ht'] - $tot_pro - $tot_mo;
            $mo_txt_proj = ($tot_h > 0) ? '<span class="opacitymedium">'.formatHeuresJours($tot_h, $heures_par_jour).'</span> <strong>'.price($tot_mo).' €</strong>' : '0,00 €';

            $badge_p_fac = buildAlertBadge($p_info['has_alert_fac'], $p_info['ecart_fac_tab'], $p_info['ecart_fac_cpt'], $p_info['orph_fac'], $has_compta, $seuil, $year);
            $badge_p_faf = buildAlertBadge($p_info['has_alert_faf'], $p_info['ecart_faf_tab'], $p_info['ecart_faf_cpt'], $p_info['orph_faf'], $has_compta, $seuil, $year);

            if ($is_project_tab) {
                print '<tr class="oddeven" style="background-color: #f4f4f4; font-weight: bold;">';
                print '<td>Total Chantier ('.$mois.')</td>';
                print '<td class="right">'.price($p_info['total_fac_ht']).' €'.$badge_p_fac.'</td>';
                print '<td class="right">'.price($p_info['total_acompte_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_faf_ht']).' €'.$badge_p_faf.'</td>';
                print '<td class="right">'.price($p_info['total_acompte_faf_ht']).' €</td>';
                print '<td class="right" style="color:#b35900;">'.price($tot_pro).' €</td>';
                print '<td class="right">'.$mo_txt_proj.'</td>';
                print '<td class="right" style="color:'.($marge >= 0 ? 'green' : 'red').';">'.price($marge).' €</td>';
                print '</tr>';

                foreach ($p_info['tasks'] as $task_id => $t_info) {
                    $t_marge = $t_info['ca_fac_ht'] - $t_info['achat_faf_ht'] - $t_info['cout_mo_ht'];
                    $mo_txt_task = ($t_info['heures'] > 0) ? '<span class="opacitymedium">'.formatHeuresJours($t_info['heures'], $heures_par_jour).'</span> <strong>'.price($t_info['cout_mo_ht']).' €</strong>' : '-';

                    print '<tr class="oddeven">';
                    print '<td style="padding-left: 30px;">↳ Tâche '.$t_info['ref'].' : '.$t_info['label'].'</td>';
                    print '<td class="right">'.price($t_info['ca_fac_ht']).' €</td>';
                    print '<td class="right">'.price($t_info['acompte_fac_ht']).' €</td>';
                    print '<td class="right">'.price($t_info['achat_faf_ht']).' €</td>';
                    print '<td class="right">'.price($t_info['acompte_faf_ht']).' €</td>';
                    print '<td class="right">-</td>';
                    print '<td class="right">'.$mo_txt_task.'</td>';
                    print '<td class="right" style="color:'.($t_marge >= 0 ? 'green' : 'red').';">'.price($t_marge).' €</td>';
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
                print '<td class="right">'.price($p_info['total_fac_ht']).' €'.$badge_p_fac.'</td>';
                print '<td class="right">'.price($p_info['total_acompte_fac_ht']).' €</td>';
                print '<td class="right">'.price($p_info['total_faf_ht']).' €'.$badge_p_faf.'</td>';
                print '<td class="right">'.price($p_info['total_acompte_faf_ht']).' €</td>';
                print '<td class="right" style="color:#b35900;">'.price($tot_pro).' €</td>';
                print '<td class="right">'.$mo_txt_proj.'</td>';
                print '<td class="right" style="font-weight: bold; color:'.($marge >= 0 ? 'green' : 'red').';">'.price($marge).' €</td>';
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
