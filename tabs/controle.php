<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "accountancy", "analysechantier@analysechantier"));

$year          = GETPOSTISSET('year') ? GETPOSTINT('year') : (int) dol_print_date(dol_now(), '%Y');
$project_id    = GETPOSTINT('project_id');
$status_filter = GETPOST('status_filter', 'alpha');
$show_all      = ($project_id > 0) ? 1 : GETPOSTINT('show_all');

$status_options = array(
    ''            => $langs->trans('StatusAll'),
    'Non démarré' => $langs->trans('StatusNotStarted').' (0 %)',
    'En cours'    => $langs->trans('StatusInProgress').' (0 < 95 %)',
    'FAE'         => $langs->trans('StatusFAE').' (95 %+)',
    'Terminé'     => $langs->trans('StatusCompleted').' (100 %)',
);

$form        = new Form($db);
$formproject = new FormProjets($db);
$step_url    = dol_buildpath('/analysechantier/ajax/controle_step.php', 1);

$arrayofjs = array('/analysechantier/js/controle_tooltip.js', '/analysechantier/js/controle_progress.js');
llxHeader('', $langs->trans('ControleCompta'), '', '', 0, 0, $arrayofjs);

print load_fiche_titre($langs->trans('ControlePageTitle'), '', 'accountancy');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print $langs->trans('YearLabel').' : <input type="number" name="year" value="'.((int) $year).'" min="2000" max="2100" class="flat width75"> ';
print '<span class="marginleftonly">'.$langs->trans('ProjectFilter').' : </span>';
print $formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'maxwidth250', 0, 0, '', 1);
print '<span class="marginleftonly">'.$langs->trans('ProgressFilter').' : </span>';
print $form->selectarray('status_filter', $status_options, $status_filter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
print '<label class="marginleftonly" style="cursor:pointer;"><input type="checkbox" name="show_all" value="1" '.($show_all ? 'checked' : '').'> '.$langs->trans('ShowAllProjects').'</label>';
print ' <input type="submit" class="button marginleftonly" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
print '</div><br>';
print '</form>';

print '<div id="ac-progress-box" class="fichecenter" style="margin-bottom:12px;"';
print ' data-step-url="'.dol_escape_htmltag($step_url).'"';
print ' data-year="'.((int) $year).'"';
print ' data-project-id="'.((int) $project_id).'"';
print ' data-status-filter="'.dol_escape_htmltag((string) $status_filter).'"';
print ' data-show-all="'.((int) $show_all).'"';
print ' data-self-url="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'"';
print ' data-msg-no-data="'.dol_escape_htmltag($langs->transnoentitiesnoconv('NoDataForYear', (string) $year)).'"';
print ' data-msg-no-anomaly="'.dol_escape_htmltag($langs->transnoentitiesnoconv('NoAnomalyForYear', (string) $year)).'"';
print ' data-msg-show-all="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ShowAllProjects')).'">';
print '<div style="display:flex; justify-content:space-between; font-size:12px; margin-bottom:4px;">';
print '<span id="ac-progress-label">Recherche des chantiers actifs sur '.$year.'...</span>';
print '<strong id="ac-progress-pct">0 %</strong>';
print '</div>';
print '<div style="width:100%; background:#e9ecef; border-radius:4px; height:14px; overflow:hidden; border:1px solid #ccc;">';
print '<div id="ac-progress-bar" style="width:0%; height:100%; background:#263c5c; transition:width 0.15s ease;"></div>';
print '</div></div>';

print '<div id="ac-summary-box"></div>';
print '<div id="ac-results-container"></div>';

llxFooter();
$db->close();
