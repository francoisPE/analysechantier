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

$langs->loadLangs(array("admin", "analysechantier@analysechantier"));
$action = GETPOST('action', 'aZ09');

if ($action == 'update') {
    $thm = price2num(GETPOST('MAIN_TASK_COUTHORAIREMOYEN', 'alpha'));
    $hpj = price2num(GETPOST('MAIN_TASK_HEURE_JOUR', 'alpha'));

    if ($thm === '' || $thm < 0) $thm = 30;
    if ($hpj === '' || $hpj <= 0) $hpj = 7;

    $res1 = dolibarr_set_const($db, 'MAIN_TASK_COUTHORAIREMOYEN', $thm, 'chaine', 0, '', $conf->entity);
    $res2 = dolibarr_set_const($db, 'MAIN_TASK_HEURE_JOUR', $hpj, 'chaine', 0, '', $conf->entity);

    if ($res1 > 0 && $res2 > 0) {
        setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
    } else {
        setEventMessages($langs->trans("Error"), null, 'errors');
    }
}

llxHeader('', 'Configuration - Analyse Chantier');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre('Configuration du module Analyse Chantier', $linkback, 'title_setup');

$val_thm = getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') !== '' ? getDolGlobalFloat('MAIN_TASK_COUTHORAIREMOYEN') : 30;
$val_hpj = getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') > 0 ? getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') : 7;

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètre</td>';
print '<td>Description</td>';
print '<td class="right">Valeur</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>MAIN_TASK_COUTHORAIREMOYEN</strong></td>';
print '<td>Coût horaire moyen de la main-d\'œuvre utilisé pour valoriser les heures affectées aux tâches (défaut : 30 € HT/h)</td>';
print '<td class="right"><input type="number" step="0.01" min="0" name="MAIN_TASK_COUTHORAIREMOYEN" value="'.$val_thm.'" class="flat width100 right"> € HT/h</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>MAIN_TASK_HEURE_JOUR</strong></td>';
print '<td>Nombre d\'heures travaillées par jour pour convertir le cumul d\'heures en jours/heures (défaut : 7 h/j)</td>';
print '<td class="right"><input type="number" step="any" min="0.1" max="24" name="MAIN_TASK_HEURE_JOUR" value="'.$val_hpj.'" class="flat width100 right"> h / jour</td>';
print '</tr>';

print '</table>';
print '<br><div class="center"><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
print '</form>';

llxFooter();
$db->close();
