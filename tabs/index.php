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
    $url = dol_buildpath('/analysechantier/tabs/controle.php?year='.$year, 1);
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

$initProjectEntry = function($ref_p, $titre_p) {
    return array(
        'ref' => $ref_p, 'titre' => $titre_p,
        'total_fac_ht' => 0, 'total_acompte_fac_ht' => 0,
        'total_faf_ht' => 0, 'total_acompte_faf_ht' => 0,
        'total_penalite' => 0, 'total_rg' => 0, 'total_cie' => 0, 'total_revision' => 0,
        'total_prorata' => 0, 'total_heures' => 0, 'total_mo_ht' => 0,
        'has_alert_fac' => false, 'has_alert_faf' => false,
        'ecart_fac_tab' => 0, 'ecart_fac_cpt' => 0, 'orph_fac' => 0,
        'ecart_faf_tab' => 0, 'ecart_faf_cpt' => 0, 'orph_faf' => 0,
        'tasks' => array()
    );
};

$initTresoMonth = function() {
    return array(
        'fac_ht' => 0, 'acompte_fac_ht' => 0,
        'faf_ht' => 0, 'acompte_faf_ht' => 0,
        'alert_fac' => false, 'alert_faf' => false
    );
};

// 1. Chargement depuis la Source de Vérité Unique
$target_pid = $is_project_tab ? $id : 0;
$consolidated = $analyse->getConsolidatedData($year, $target_pid);
$projets_ctrl = $consolidated['projets'];
$has_compta   = $consolidated['has_compta'];

$data = array();
$treso_mois = array();

foreach ($projets_ctrl as $pid => $p) {
    foreach ($p['months'] as $ym => $m) {
        if (!isset($treso_mois[$ym])) $treso_mois[$ym] = $initTresoMonth();
        $treso_mois[$ym]['fac_ht'] += $m['disp_fac'];
        $treso_mois[$ym]['faf_ht'] += $m['disp_faf'];
        if ($m['has_alert_fac']) $treso_mois[$ym]['alert_fac'] = true;
        if ($m['has_alert_faf']) $treso_mois[$ym]['alert_faf'] = true;

        $entry = $initProjectEntry($p['ref'], $p['titre']);
        $entry['total_fac_ht']   = $m['disp_fac'];
        $entry['total_faf_ht']   = $m['disp_faf'];
        $entry['total_penalite'] = $m['penalite'];
        $entry['total_rg']       = $m['rg'];
        $entry['total_cie']      = $m['cie'];
        $entry['total_revision'] = $m['revision'];
        $entry['total_prorata']  = $m['prorata'];
        $entry['has_alert_fac']  = $m['has_alert_fac'];
        $entry['has_alert_faf']  = $m['has_alert_faf'];
        $entry['ecart_fac_tab']  = $m['ecart_fac_tab'];
        $entry['ecart_fac_cpt']  = $m['ecart_fac_cpt'];
        $entry['orph_fac']       = $m['orph_fac'];
        $entry['ecart_faf_tab']  = $m['ecart_faf_tab'];
        $entry['ecart_faf_cpt']  = $m['ecart_faf_cpt'];
        $entry['orph_faf']       = $m['orph_faf'];

        foreach ($m['tasks'] as $tid => $t_info) {
            $entry['tasks'][$tid] = array(
                'ref' => $t_info['ref'], 'label' => $t_info['label'],
                'ca_fac_ht' => $t_info['fac_ht'], 'achat_faf_ht' => $t_info['faf_ht'],
                'heures' => 0, 'cout_mo_ht' => 0
            );
        }
        $data[$ym][$pid] = $entry;
    }
}

// 2. Acomptes Clients & Fournisseurs via AnalyseChantier
$deposits = $analyse->getDepositsByMonthAndProject($year, $target_pid);
foreach ($deposits['clients'] as $obj) {
    $ym = $obj->mois; $pid = (int) $obj->projet_id; $val = (float) $obj->tot_ht;
    if (!isset($treso_mois[$ym])) $treso_mois[$ym] = $initTresoMonth();
    $treso_mois[$ym]['acompte_fac_ht'] += $val;
    if (!isset($data[$ym][$pid])) $data[$ym][$pid] = $initProjectEntry($obj->projet_ref, $obj->projet_titre);
    $data[$ym][$pid]['total_acompte_fac_ht'] += $val;
}
foreach ($deposits['fournisseurs'] as $obj) {
    $ym = $obj->mois; $pid = (int) $obj->projet_id; $val = (float) $obj->tot_ht;
    if (!isset($treso_mois[$ym])) $treso_mois[$ym] = $initTresoMonth();
    $treso_mois[$ym]['acompte_faf_ht'] += $val;
    if (!isset($data[$ym][$pid])) $data[$ym][$pid] = $initProjectEntry($obj->projet_ref, $obj->projet_titre);
    $data[$ym][$pid]['total_acompte_faf_ht'] += $val;
}

// 3. Temps passés & Main-d'oeuvre via AnalyseChantier
$thm = (getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('MAIN_TASK_COUTHORAIREMOYEN') : 30;
$heures_par_jour = (getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') > 0) ? getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') : 7;

$time_rows = $analyse->getTimeSpentByMonthAndTask($year, $target_pid);
foreach ($time_rows as $obj) {
    $ym = $obj->mois; $pid = (int) $obj->projet_id; $tid = (int) $obj->task_id;
    $heures = round(((float) $obj->total_sec) / 3600, 2);
    $cout_mo = round($heures * $thm, 2);

    if (!isset($data[$ym][$pid])) $data[$ym][$pid] = $initProjectEntry($obj->projet_ref, $obj->projet_titre);
    $data[$ym][$pid]['total_heures'] += $heures;
    $data[$ym][$pid]['total_mo_ht'] += $cout_mo;

    if ($is_project_tab) {
        if (!isset($data[$ym][$pid]['tasks'][$tid])) {
            $data[$ym][$pid]['tasks'][$tid] = array(
                'ref' => $obj->task_ref, 'label' => $obj->task_label,
                'ca_fac_ht' => 0, 'achat_faf_ht' => 0, 'heures' => 0, 'cout_mo_ht' => 0
            );
        }
        $data[$ym][$pid]['tasks'][$tid]['heures'] += $heures;
        $data[$ym][$pid]['tasks'][$tid]['cout_mo_ht'] += $cout_mo;
    }
}

krsort($treso_mois);
krsort($data);

// 4. Comptage lignes de devis à ventiler via AnalyseChantier
$dev_unassigned_by_proj = $analyse->getUnassignedPropalCounts($target_pid);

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
    $head = array();
    $head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
    $head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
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
print '<th>Mois</th><th class="right">Factures Clients (fac)</th><th class="right">Acomptes Clients</th>';
print '<th class="right">Factures Fourn. (faf)</th><th class="right">Acomptes Fourn.</th>';
print '<th class="right">Solde Hors Acomptes</th><th class="right">Solde Acomptes</th><th class="right">Trésorerie Nette HT</th>';
print '</tr>';

if (empty($treso_mois)) {
    print '<tr><td colspan="8" class="opacitymedium">Aucune donnée de trésorerie pour '.$year.'.</td></tr>';
} else {
$tot_an_fac = 0; $tot_an_ac_fac = 0; $tot_an_faf = 0; $tot_an_ac_faf = 0;
$any_alert_fac = false; $any_alert_faf = false;
$url_ctrl = dol_buildpath('/analysechantier/tabs/controle.php?year='.$year, 1);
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
$b_fac_m = $tr['alert_fac'] ? ' !' : '';
$b_faf_m = $tr['alert_faf'] ? ' !' : '';
print '';
print ''.$mois.'';
print ''.price($tr['fac_ht']).' €'.$b_fac_m.'';
print ''.price($tr['acompte_fac_ht']).' €';
print ''.price($tr['faf_ht']).' €'.$b_faf_m.'';
print ''.price($tr['acompte_faf_ht']).' €';
print ''.price($solde_hors_ac).' €';
print ''.price($solde_ac).' €';
print ''.price($treso_nette).' €';
print '';
}
$tot_solde_hors = $tot_an_fac - $tot_an_faf;
$tot_solde_ac   = $tot_an_ac_fac - $tot_an_ac_faf;
$tot_treso_net  = $tot_solde_hors + $tot_solde_ac;
$b_tot_fac = $any_alert_fac ? ' !' : '';
$b_tot_faf = $any_alert_faf ? ' !' : '';
print '';
print 'Total '.$year.'';
print ''.price($tot_an_fac).' €'.$b_tot_fac.'';
print ''.price($tot_an_ac_fac).' €';
print ''.price($tot_an_faf).' €'.$b_tot_faf.'';
print ''.price($tot_an_ac_faf).' €';
print ''.price($tot_solde_hors).' €';
print ''.price($tot_solde_ac).' €';
print ''.price($tot_treso_net).' €';
print '';
}
print '';
// TABLEAU 2 : DETAIL MENSUEL PAR PROJET OU PAR TACHE
print load_fiche_titre($is_project_tab ? '2. Détail Mensuel par Tâche' : '2. Détail Mensuel par Projet', '', '');
print '';
print '';
print '';
print ''.($is_project_tab ? 'Mois / Tâche' : 'Mois / Projet').'';
print 'Facturé Client HT (fac)Acomptes Clients HT';
print 'PénalitésRGCIERévision';
print 'Achat Fourn. HT (faf)Acomptes Fourn. HTProrata HT';
print 'Main-d œuvre (THM : '.price($thm).' €)Marge Brute HT';
print '';
if (empty($data)) {
print 'Aucune donnée trouvée pour '.$year.'.';
} else {
foreach ($data as $mois => $projets) {
print 'Période : '.$mois.'';
foreach ($projets as $projet_id => $p_info) {
$tot_h   = $p_info['total_heures'];
$tot_mo  = $p_info['total_mo_ht'];
$tot_pro = $p_info['total_prorata'];
$marge   = ($p_info['total_fac_ht'] + $p_info['total_penalite'] + $p_info['total_cie'] + $p_info['total_revision']) - $p_info['total_faf_ht'] - $tot_pro - $tot_mo;
$mo_txt_proj = ($tot_h > 0) ? ''.formatHeuresJours($tot_h, $heures_par_jour).' '.price($tot_mo).' €' : '0,00 €';
$badge_p_fac = buildAlertBadge($p_info['has_alert_fac'], $p_info['ecart_fac_tab'], $p_info['ecart_fac_cpt'], $p_info['orph_fac'], $has_compta, $seuil, $year);
$badge_p_faf = buildAlertBadge($p_info['has_alert_faf'], $p_info['ecart_faf_tab'], $p_info['ecart_faf_cpt'], $p_info['orph_faf'], $has_compta, $seuil, $year);
if ($is_project_tab) {
print '';
print 'Total Chantier ('.$mois.')';
print ''.price($p_info['total_fac_ht']).' €'.$badge_p_fac.'';
print ''.price($p_info['total_acompte_fac_ht']).' €';
print ''.price($p_info['total_penalite']).' €';
print ''.price($p_info['total_rg']).' €';
print ''.price($p_info['total_cie']).' €';
print ''.price($p_info['total_revision']).' €';
print ''.price($p_info['total_faf_ht']).' €'.$badge_p_faf.'';
print ''.price($p_info['total_acompte_faf_ht']).' €';
print ''.price($tot_pro).' €';
print ''.$mo_txt_proj.'';
print ''.price($marge).' €';
print '';
foreach ($p_info['tasks'] as $task_id => $t_info) {
$t_marge = $t_info['ca_fac_ht'] - $t_info['achat_faf_ht'] - $t_info['cout_mo_ht'];
$mo_txt_task = ($t_info['heures'] > 0) ? ''.formatHeuresJours($t_info['heures'], $heures_par_jour).' '.price($t_info['cout_mo_ht']).' €' : '-';
print '';
print '↳ Tâche '.$t_info['ref'].' : '.$t_info['label'].'';
print ''.price($t_info['ca_fac_ht']).' €';
print '-----';
print ''.price($t_info['achat_faf_ht']).' €';
print '--';
print ''.$mo_txt_task.'';
print ''.price($t_marge).' €';
print '';
}
} else {
$proj_link = ($projet_id > 0)
? ''.$p_info['ref'].' - '.$p_info['titre'].''
: $p_info['ref'].' - '.$p_info['titre'];
if ($projet_id > 0 && !empty($dev_unassigned_by_proj[$projet_id])) {
$nb_lig_dev = $dev_unassigned_by_proj[$projet_id];
$url_dev_taches = dol_buildpath('/analysechantier/tabs/devis_taches.php?id='.$projet_id, 1);
$proj_link .= ' '.$nb_lig_dev.' lig. devis à ventiler';
}
print '';
print ''.$proj_link.'';
print ''.price($p_info['total_fac_ht']).' €'.$badge_p_fac.'';
print ''.price($p_info['total_acompte_fac_ht']).' €';
print ''.price($p_info['total_penalite']).' €';
print ''.price($p_info['total_rg']).' €';
print ''.price($p_info['total_cie']).' €';
print ''.price($p_info['total_revision']).' €';
print ''.price($p_info['total_faf_ht']).' €'.$badge_p_faf.'';
print ''.price($p_info['total_acompte_faf_ht']).' €';
print ''.price($tot_pro).' €';
print ''.$mo_txt_proj.'';
print ''.price($marge).' €';
print '';
}
}
}
}
print '';
print dol_get_fiche_end();
llxFooter();
$db->close();