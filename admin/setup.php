<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

if (!$user->admin) {
    accessforbidden();
}

$langs->loadLangs(array("admin", "accountancy", "analysechantier@analysechantier"));

$action = GETPOST('action', 'aZ09');

$account_consts = array(
    'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF' => '704002%',
    'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC' => '704001%',
    'ANALYSECHANTIER_COMPTES_PENALITE'        => '70473%',
    'ANALYSECHANTIER_COMPTES_CIE'             => '70471%',
    'ANALYSECHANTIER_COMPTES_REVISION'        => '70472%',
    'ANALYSECHANTIER_COMPTES_RG'              => '4117%',
    'ANALYSECHANTIER_COMPTES_INTERIM'         => '621%',
);

$general_consts = array(
    'ANALYSECHANTIER_SEUIL_ECART'      => '0.10',
    'ANALYSECHANTIER_COUTHORAIREMOYEN' => '30',
    'ANALYSECHANTIER_HEURE_JOUR'       => '7.8',
);

$project_consts = array(
    'ANALYSECHANTIER_REF_STOCK_FG' => '0 %',
);

if ($action === 'update') {
    $error = 0;
    foreach (array_merge($account_consts, $general_consts, $project_consts) as $key => $default_val) {
        $val = trim((string) GETPOST($key, 'alphanohtml'));
        if ($val === '') { $val = $default_val; }
        if (dolibarr_set_const($db, $key, $val, 'chaine', 0, '', $conf->entity) <= 0) {
            $error++;
        }
    }
    if (!$error) {
        setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
    } else {
        setEventMessages($langs->trans("Error"), null, 'errors');
    }
}

if ($action === 'rebuild_cache_triggers') {
    require_once dol_buildpath('/analysechantier/core/modules/modAnalyseChantier.class.php', 0);
    $mod = new modAnalyseChantier($db);
    $cache_errors = $mod->installCacheAndTriggers();
    if (empty($cache_errors)) {
        setEventMessages("Cache SQL, index et triggers MariaDB régénérés avec succès.", null, 'mesgs');
    } else {
        setEventMessages(null, $cache_errors, 'errors');
    }
}
llxHeader('', $langs->trans("AnalyseChantierSetup"));

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("AnalyseChantierSetup"), $linkback, 'title_setup');

$head = array();
$head[0][0] = dol_buildpath('/analysechantier/admin/setup.php', 1);
$head[0][1] = $langs->trans("Settings");
$head[0][2] = 'settings';

print dol_get_fiche_head($head, 'settings', $langs->trans("Module500100Name"), -1, 'bill');

print '<div class="opacitymedium">'.$langs->trans("AnalyseChantierSetupPage").'</div><br>';

$csrf_token = newToken();

// =========================================================================
// FORMULAIRE 1 : PARAMÈTRES COMPTABLES ET MAIN-D'ŒUVRE
// =========================================================================
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.$csrf_token.'">';
print '<input type="hidden" name="action" value="update">';

print '<div class="info" style="margin-bottom:8px;">'.$langs->trans("AccountWildcardHelp").'</div>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("AccountancyParameters").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '<td>'.$langs->trans("Description").'</td>';
print '</tr>';

foreach ($account_consts as $key => $default_val) {
    $cur_val = (getDolGlobalString($key) !== '') ? getDolGlobalString($key) : $default_val;
    print '<tr class="oddeven">';
    print '<td class="titlefield"><strong>'.$langs->trans($key).'</strong></td>';
    print '<td><input type="text" name="'.$key.'" value="'.dol_escape_htmltag($cur_val).'" class="flat minwidth200"></td>';
    print '<td class="opacitymedium">'.$langs->trans($key.'Tooltip').'</td>';
    print '</tr>';
}
print '</table>';

print '<br><table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètres Projets Stock / Dépôt</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '<td>'.$langs->trans("Description").'</td>';
print '</tr>';

foreach ($project_consts as $key => $default_val) {
    $cur_val = (getDolGlobalString($key) !== '') ? getDolGlobalString($key) : $default_val;
    print '<tr class="oddeven">';
    print '<td class="titlefield"><strong>Référence projets Stock / Dépôt</strong></td>';
    print '<td><input type="text" name="'.$key.'" value="'.dol_escape_htmltag($cur_val).'" class="flat minwidth200"></td>';
    print '<td class="opacitymedium">Tout projet dont la référence contient cette chaîne (défaut : <code>0 COUFFIGNAL</code>) classe ses dépenses en Stock et ses heures en Frais généraux.</td>';
    print '</tr>';
}
print '</table>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("ThresholdsAndLaborParameters").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '<td>'.$langs->trans("Description").'</td>';
print '</tr>';

foreach ($general_consts as $key => $default_val) {
    $cur_val = (getDolGlobalString($key) !== '') ? getDolGlobalString($key) : $default_val;
    print '<tr class="oddeven">';
    print '<td class="titlefield"><strong>'.$langs->trans($key).'</strong></td>';
    print '<td><input type="number" step="any" name="'.$key.'" value="'.dol_escape_htmltag($cur_val).'" class="flat width100 right"></td>';
    print '<td class="opacitymedium">'.$langs->trans($key.'Tooltip').'</td>';
    print '</tr>';
}
print '</table>';

print '<div class="center"><br><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
print '</form>';

// =========================================================================
// FORMULAIRE 2 : MAINTENANCE BASE DE DONNÉES (POST + JETON UNIQUE)
// =========================================================================
print '<br><form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.$csrf_token.'">';
print '<input type="hidden" name="action" value="rebuild_cache_triggers">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Maintenance base de données (Cache SQL & Triggers)</td>';
print '<td class="right">Action</td>';
print '</tr>';
print '<tr class="oddeven">';
print '<td class="opacitymedium">Reconstruit les tables matérialisées <code>llx_an_cache_*</code>, leurs index et réinstalle les 24 triggers MariaDB.</td>';
print '<td class="right"><input type="submit" class="butAction" value="Régénérer cache & triggers"></td>';
print '</tr>';
print '</table>';
print '</form>';

// =========================================================================
// DIAGNOSTIC TRIGGERS & TABLES DE CACHE
// =========================================================================
$nb_triggers = 0;
$res_trg = $db->query("SELECT COUNT(*) AS nb FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'trg_an_%'", 1);
if ($res_trg && ($obj_t = $db->fetch_object($res_trg))) {
    $nb_triggers = (int) $obj_t->nb;
}

$getTableCount = static function (DoliDB $db, string $table): int {
    $r = $db->query("SELECT COUNT(*) AS nb FROM ".MAIN_DB_PREFIX.$table, 1);
    return ($r && ($o = $db->fetch_object($r))) ? (int) $o->nb : -1;
};

$cnt_fac_view  = $getTableCount($db, 'an_facdet_task');
$cnt_fac_cache = $getTableCount($db, 'an_cache_facdet_task');
$cnt_faf_view  = $getTableCount($db, 'an_fafdet_task');
$cnt_faf_cache = $getTableCount($db, 'an_cache_fafdet_task');

$dirty_nb   = 0;
$dirty_last = '-';
$res_d = $db->query("SELECT COUNT(*) AS nb, MAX(updated_at) AS last_upd FROM ".MAIN_DB_PREFIX."an_cache_dirty", 1);
if ($res_d && ($od = $db->fetch_object($res_d))) {
    $dirty_nb   = (int) $od->nb;
    $dirty_last = !empty($od->last_upd) ? dol_print_date($db->jdate($od->last_upd), 'dayhour') : 'Aucun déclenchement enregistré';
}

$expected_triggers = 27;
$badge_trg = ($nb_triggers >= $expected_triggers)
    ? '<span class="badge badge-status4">'.$nb_triggers.' / '.$expected_triggers.' actifs</span>'
    : '<span class="badge badge-status8">'.$nb_triggers.' / '.$expected_triggers.' (Incomplet)</span>';

$badge_fac = ($cnt_fac_cache >= 0 && $cnt_fac_cache === $cnt_fac_view)
    ? '<span class="badge badge-status4">Synchronisé ('.$cnt_fac_cache.' lignes)</span>'
    : '<span class="badge badge-status8">Désynchronisé (Cache : '.$cnt_fac_cache.' / Vue : '.$cnt_fac_view.')</span>';

$badge_faf = ($cnt_faf_cache >= 0 && $cnt_faf_cache === $cnt_faf_view)
    ? '<span class="badge badge-status4">Synchronisé ('.$cnt_faf_cache.' lignes)</span>'
    : '<span class="badge badge-status8">Désynchronisé (Cache : '.$cnt_faf_cache.' / Vue : '.$cnt_faf_view.')</span>';

print '<br><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Indicateur de santé Cache & Triggers</td><td>État actuel</td><td class="opacitymedium">Détail technique</td></tr>';
print '<tr class="oddeven"><td><strong>Triggers MariaDB</strong></td><td>'.$badge_trg.'</td><td class="opacitymedium">Surveille facture, facturedet, facture_fourn, propaldet, projet_task et element_element</td></tr>';
print '<tr class="oddeven"><td><strong>Cache Ventes (FAC)</strong></td><td>'.$badge_fac.'</td><td class="opacitymedium"><code>llx_an_cache_facdet_task</code> vs vue <code>llx_an_facdet_task</code></td></tr>';
print '<tr class="oddeven"><td><strong>Cache Achats (FAF)</strong></td><td>'.$badge_faf.'</td><td class="opacitymedium"><code>llx_an_cache_fafdet_task</code> vs vue <code>llx_an_fafdet_task</code></td></tr>';
print '<tr class="oddeven"><td><strong>File d\'attente triggers (<code>an_cache_dirty</code>)</strong></td><td><strong>'.$dirty_nb.'</strong> projet(s) en attente</td><td class="opacitymedium">Dernier passage trigger : '.$dirty_last.' (vidé automatiquement à l\'ouverture d\'une page du module)</td></tr>';
print '</table>';

print dol_get_fiche_end();
llxFooter();
$db->close();
