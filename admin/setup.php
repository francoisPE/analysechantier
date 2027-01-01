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
);

$general_consts = array(
    'ANALYSECHANTIER_SEUIL_ECART'      => '0.10',
    'ANALYSECHANTIER_COUTHORAIREMOYEN' => '30',
    'ANALYSECHANTIER_HEURE_JOUR'       => '7.8',
);

if ($action === 'update') {
    $error = 0;
    foreach (array_merge($account_consts, $general_consts) as $key => $default_val) {
        $val = trim((string) GETPOST($key, 'alpha'));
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
print '</table><br>';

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

print dol_get_fiche_end();
llxFooter();
$db->close();
