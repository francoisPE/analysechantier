<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) { $res = @include "../main.inc.php"; }
if (!$res && file_exists("../../main.inc.php")) { $res = @include "../../main.inc.php"; }
if (!$res && file_exists("../../../main.inc.php")) { $res = @include "../../../main.inc.php"; }
if (!$res) { die("Include of main fails"); }

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
if (!$user->admin) { accessforbidden(); }
$langs->loadLangs(array("admin", "analysechantier@analysechantier"));

if (GETPOST('action', 'aZ09') == 'update') {
    dolibarr_set_const($db, 'ANALYSECHANTIER_TASK_COUTHORAIREMOYEN', price2num(GETPOST('ANALYSECHANTIER_TASK_COUTHORAIREMOYEN', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_TASK_HEURE_JOUR', price2num(GETPOST('ANALYSECHANTIER_TASK_HEURE_JOUR', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_SEUIL_ECART', price2num(GETPOST('ANALYSECHANTIER_SEUIL_ECART', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_PENALITE', preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_PENALITE', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_RG', preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_RG', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_CIE', preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_CIE', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_REVISION', preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_REVISION', 'alpha')), 'chaine', 0, '', $conf->entity);
    dolibarr_set_const($db, 'ANALYSECHANTIER_COMPTES_COTRAITANCE', preg_replace('/[^0-9,]/', '', GETPOST('ANALYSECHANTIER_COMPTES_COTRAITANCE', 'alpha')), 'chaine', 0, '', $conf->entity);
    setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
}

llxHeader('', 'Configuration Analyse Chantier');
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre('Configuration du module Analyse Chantier', $linkback, 'title_setup');

$val_thm = (getDolGlobalString('ANALYSECHANTIER_TASK_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_TASK_COUTHORAIREMOYEN') : 30;
$val_hpj = (getDolGlobalFloat('ANALYSECHANTIER_TASK_HEURE_JOUR') > 0) ? getDolGlobalFloat('ANALYSECHANTIER_TASK_HEURE_JOUR') : 7;
$val_seuil = (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART') : 0.01;
$val_penalite = (getDolGlobalString('ANALYSECHANTIER_COMPTES_PENALITE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_PENALITE') : '70473';
$val_rg = (getDolGlobalString('ANALYSECHANTIER_COMPTES_RG') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_RG') : '4117';
$val_cie = (getDolGlobalString('ANALYSECHANTIER_COMPTES_CIE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_CIE') : '70471';
$val_revision = (getDolGlobalString('ANALYSECHANTIER_COMPTES_REVISION') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_REVISION') : '70472';
$val_cotraitance = (getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE') !== '') ? getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE') : '704001';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="update">';
print load_fiche_titre('1. Paramètres généraux & tolérances', '', '');
print '<table class="noborder centpercent"><tr class="liste_titre"><td>Paramètre</td><td>Description</td><td class="right">Valeur</td></tr>';
print '<tr class="oddeven"><td><strong>ANALYSECHANTIER_TASK_COUTHORAIREMOYEN</strong></td><td>Taux Horaire Moyen (THM)</td><td class="right"><input type="number" step="any" min="0" name="ANALYSECHANTIER_TASK_COUTHORAIREMOYEN" value="'.$val_thm.'" class="flat width100 right"> € HT / h</td></tr>';
print '<tr class="oddeven"><td><strong>ANALYSECHANTIER_TASK_HEURE_JOUR</strong></td><td>Heures par jour (défaut : 7)</td><td class="right"><input type="number" step="any" min="0.1" max="24" name="ANALYSECHANTIER_TASK_HEURE_JOUR" value="'.$val_hpj.'" class="flat width100 right"> h / j</td></tr>';
print '<tr class="oddeven"><td><strong>ANALYSECHANTIER_SEUIL_ECART</strong></td><td>Seuil de tolérance écart (€ HT)</td><td class="right"><input type="number" step="any" min="0" name="ANALYSECHANTIER_SEUIL_ECART" value="'.$val_seuil.'" class="flat width100 right"> €</td></tr></table><br>';

print load_fiche_titre('2. Comptes comptables spéciaux', '', '');
print '<table class="noborder centpercent"><tr class="liste_titre"><td>Type de ligne</td><td>Constante</td><td class="right">Préfixes de comptes</td></tr>';
print '<tr class="oddeven"><td><strong>Pénalités (FAC)</strong></td><td><code>ANALYSECHANTIER_COMPTES_PENALITE</code></td><td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_PENALITE" value="'.dol_escape_htmltag($val_penalite).'" class="flat width200 right"></td></tr>';
print '<tr class="oddeven"><td><strong>Retenue de Garantie (RG)</strong></td><td><code>ANALYSECHANTIER_COMPTES_RG</code></td><td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_RG" value="'.dol_escape_htmltag($val_rg).'" class="flat width200 right"></td></tr>';
print '<tr class="oddeven"><td><strong>CIE</strong></td><td><code>ANALYSECHANTIER_COMPTES_CIE</code></td><td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_CIE" value="'.dol_escape_htmltag($val_cie).'" class="flat width200 right"></td></tr>';
print '<tr class="oddeven"><td><strong>Révision de prix (FAC)</strong></td><td><code>ANALYSECHANTIER_COMPTES_REVISION</code></td><td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_REVISION" value="'.dol_escape_htmltag($val_revision).'" class="flat width200 right"></td></tr>';
print '<tr class="oddeven"><td><strong>Cotraitance (FAF déduite du CA)</strong></td><td><code>ANALYSECHANTIER_COMPTES_COTRAITANCE</code></td><td class="right"><input type="text" name="ANALYSECHANTIER_COMPTES_COTRAITANCE" value="'.dol_escape_htmltag($val_cotraitance).'" class="flat width200 right"></td></tr></table>';
print '<div class="center"><br><input type="submit" class="button" value="'.$langs->trans("Save").'"></div></form>';
llxFooter(); $db->close();
