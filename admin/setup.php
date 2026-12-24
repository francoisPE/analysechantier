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
    $thm   = price2num(GETPOST('MAIN_TASK_COUTHORAIREMOYEN', 'alpha'));
    $hpj   = price2num(GETPOST('MAIN_TASK_HEURE_JOUR', 'alpha'));
    $seuil = price2num(GETPOST('ANALYSECHANTIER_SEUIL_ECART', 'alpha'));

    $cpt_penalite    = preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_PENALITE', 'alpha'));
    $cpt_rg          = preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_RG', 'alpha'));
    $cpt_cie         = preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_CIE', 'alpha'));
    $cpt_revision    = preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_REVISION', 'alpha'));
    $cpt_cotraitance = preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_COTRAITANCE', 'alpha'));

    dolibarr_set_const($db, 'MAIN_TASK_COUTHORAIREMOYEN', $thm, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'MAIN_TASK_HEURE_JOUR', $hpj, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_SEUIL_ECART', $seuil, 'chaine', 0, '', $conf->entity);

    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_PENALITE', $cpt_penalite, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_RG', $cpt_rg, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_CIE', $cpt_cie, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_REVISION', $cpt_revision, 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_COTRAITANCE', $cpt_cotraitance, 'chaine', 0, '', $conf->entity);

    setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
}

llxHeader('', 'Configuration Analyse Chantier');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre('Configuration du module Analyse Chantier', $linkback, 'title_setup');

$val_thm   = (getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('MAIN_TASK_COUTHORAIREMOYEN') : 30;
$val_hpj   = (getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') > 0) ? getDolGlobalFloat('MAIN_TASK_HEURE_JOUR') : 7;
$val_seuil = (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART') : 0.01;

$val_penalite    = (getDolGlobalString('ANALYSECHANTIER_COMPTES_PENALITE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_PENALITE') : '70473';
$val_rg          = (getDolGlobalString('ANALYSECHANTIER_COMPTES_RG') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_RG') : '4117';
$val_cie         = (getDolGlobalString('ANALYSECHANTIER_COMPTES_CIE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_CIE') : '70471';
$val_revision    = (getDolGlobalString('ANALYSECHANTIER_COMPTES_REVISION') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_REVISION') : '70472';
$val_cotraitance = (getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE') : '704001';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

// SECTION 1 : PARAMETRES GENERAUX
print load_fiche_titre('1. Paramètres généraux & tolérances', '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètre</td>';
print '<td>Description</td>';
print '<td class="right">Valeur</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>MAIN_TASK_COUTHORAIREMOYEN</strong></td>';
print '<td>Taux Horaire Moyen (THM) utilisé pour valoriser les temps passés sur les tâches</td>';
print '<td class="right"><input type="number" step="any" min="0" name="MAIN_TASK_COUTHORAIREMOYEN" value="'.$val_thm.'" class="flat width100 right"> € HT / h</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>MAIN_TASK_HEURE_JOUR</strong></td>';
print '<td>Nombre d\'heures travaillées par jour pour convertir le cumul d\'heures en jours/heures (défaut : 7 h/j)</td>';
print '<td class="right"><input type="number" step="any" min="0.1" max="24" name="MAIN_TASK_HEURE_JOUR" value="'.$val_hpj.'" class="flat width100 right"> h / jour</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>ANALYSECHANTIER_SEUIL_ECART</strong></td>';
print '<td>Seuil de tolérance (€ HT) en dessous duquel un écart d\'arrondi est considéré comme valide (vert)</td>';
print '<td class="right"><input type="number" step="any" min="0" name="ANALYSECHANTIER_SEUIL_ECART" value="'.$val_seuil.'" class="flat width100 right"> €</td>';
print '</tr>';
print '</table><br>';

// SECTION 2 : COMPTES SPECIAUX
print load_fiche_titre('2. Comptes comptables spéciaux (Colonnes dédiées & Cotraitance)', '', '');
print '<div class="opacitymedium small" style="margin-bottom: 6px;">Saisissez les préfixes ou numéros de comptes complets séparés par des virgules (ex. : <code>4117</code> ou <code>70471,70472</code>).</div>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Type de ligne</td>';
print '<td>Constante Dolibarr</td>';
print '<td class="right">Numéros / Préfixes de comptes</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>Pénalités (FAC)</strong></td>';
print '<td><code>ANALYSECHANTIER_COMPTES_PENALITE</code></td>';
print '<td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_PENALITE" value="'.dol_escape_htmltag($val_penalite).'" placeholder="ex: 70473" class="flat width200 right"></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>Retenue de Garantie (RG - FAC)</strong></td>';
print '<td><code>ANALYSECHANTIER_COMPTES_RG</code></td>';
print '<td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_RG" value="'.dol_escape_htmltag($val_rg).'" placeholder="ex: 4117" class="flat width200 right"></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>CIE</strong></td>';
print '<td><code>ANALYSECHANTIER_COMPTES_CIE</code></td>';
print '<td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_CIE" value="'.dol_escape_htmltag($val_cie).'" placeholder="ex: 70471" class="flat width200 right"></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>Révision de prix (FAC)</strong></td>';
print '<td><code>ANALYSECHANTIER_COMPTES_REVISION</code></td>';
print '<td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_REVISION" value="'.dol_escape_htmltag($val_revision).'" placeholder="ex: 70472" class="flat width200 right"></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>Cotraitance (FAF déduite du CA)</strong></td>';
print '<td><code>ANALYSECHANTIER_COMPTES_COTRAITANCE</code></td>';
print '<td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_COTRAITANCE" value="'.dol_escape_htmltag($val_cotraitance).'" placeholder="ex: 704001" class="flat width200 right"></td>';
print '</tr>';
print '</table>';

print '<div class="center"><br><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
print '</form>';

llxFooter();
$db->close();
