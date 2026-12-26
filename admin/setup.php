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

$const_list = array(
    'ANALYSECHANTIER_COMPTES_COTRAITANCE' => '704001%',
    'ANALYSECHANTIER_COMPTES_PENALITE'    => '70473%',
    'ANALYSECHANTIER_COMPTES_CIE'         => '70471%',
    'ANALYSECHANTIER_COMPTES_REVISION'    => '70472%',
    'ANALYSECHANTIER_COMPTES_RG'          => '4117%',
    'ANALYSECHANTIER_SEUIL_ECART'         => '0.01',
);

if ($action === 'update') {
    $error = 0;
    foreach ($const_list as $key => $default_val) {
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

llxHeader('', $langs->trans("AnalyseChantierSetup"));

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("AnalyseChantierSetup"), $linkback, 'title_setup');

$head = array();
$head[0][0] = dol_buildpath('/analysechantier/admin/setup.php', 1);
$head[0][1] = $langs->trans("Settings");
$head[0][2] = 'settings';

print dol_get_fiche_head($head, 'settings', $langs->trans("Module500100Name"), -1, 'bill');

print '<div class="opacitymedium">'.$langs->trans("AnalyseChantierSetupPage").'</div><br>';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("AccountancyParameters").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '<td>'.$langs->trans("Description").'</td>';
print '</tr>';

foreach ($const_list as $key => $default_val) {
    $cur_val = (getDolGlobalString($key) !== '') ? getDolGlobalString($key) : $default_val;
    print '<tr class="oddeven">';
    print '<td class="titlefield"><strong>'.$langs->trans($key).'</strong></td>';
    print '<td><input type="text" name="'.$key.'" value="'.dol_escape_htmltag($cur_val).'" class="flat minwidth200"></td>';
    print '<td class="opacitymedium">'.$langs->trans($key.'Tooltip').'</td>';
    print '</tr>';
}

print '</table>';

print '<div class="center"><br><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
print '</form>';

print dol_get_fiche_end();
llxFooter();
$db->close();
