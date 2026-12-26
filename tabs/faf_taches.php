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

if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}
$can_write = $user->hasRight('analysechantier', 'project', 'write');

$langs->loadLangs(array("bills", "suppliers", "projects", "accountancy", "analysechantier@analysechantier"));

$id     = GETPOST('id', 'int');
$ref    = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) { accessforbidden('Project not found'); }
    $id = (int) $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form    = new Form($db);
$analyse = new AnalyseChantier($db);

if ($action === 'save_links' && $can_write && GETPOSTISSET('linktask')) {
    $saved = $analyse->saveExtrafieldLinks('facture_fourn_det', GETPOST('linktask', 'array'), false);
    setEventMessages($saved.' '.$langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
}

$lines         = $analyse->getFafLinesByProject($id);
$tasks_options = $analyse->getProjectTasksOptions($id, '-- '.$langs->trans("None").' --');

llxHeader('', $langs->trans("AchatsEtTaches").' - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'faf_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

print load_fiche_titre($langs->trans("DispatchPurchasesTitle"), '', 'supplier_invoice');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans("DispatchPurchasesHelp").'</div>';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_links">';

print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("SupplierInvoiceCol").'</th>';
print '<th>'.$langs->trans("Date").'</th>';
print '<th>'.$langs->trans("AccountCol").'</th>';
print '<th>'.$langs->trans("Description").'</th>';
print '<th class="right">'.$langs->trans("TotalHT").'</th>';
print '<th>'.$langs->trans("TargetTaskCol").'</th>';
print '</tr>';

if (empty($lines)) {
    print '<tr class="oddeven"><td colspan="6" class="opacitymedium">'.$langs->trans("NoPurchaseLinesOnProject").'</td></tr>';
} else {
    foreach ($lines as $l) {
        $faf_url = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$l->faf_id;
        $desc    = (!empty($l->prod_ref) ? '<strong>'.dol_escape_htmltag($l->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($l->description, 150));
        $cur_tid = (int) $l->raw_linktask;

        print '<tr class="oddeven">';
        print '<td><a href="'.$faf_url.'" target="_blank"><strong>'.dol_escape_htmltag($l->faf_ref).'</strong></a></td>';
        print '<td>'.dol_print_date($db->jdate($l->datef), 'day').'</td>';
        print '<td><code>'.dol_escape_htmltag($l->account_number).'</code></td>';
        print '<td>'.$desc.'</td>';
        print '<td class="right"><strong>'.price($l->total_ht).' €</strong></td>';
        print '<td>';
        if ($can_write) {
            print $form->selectarray('linktask['.$l->fafdet_id.']', $tasks_options, $cur_tid, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400');
        } else {
            print dol_escape_htmltag($tasks_options[$cur_tid] ?? $langs->trans("None"));
        }
        print '</td>';
        print '</tr>';
    }
}

print '</table>';
print '</div>';

if ($can_write && !empty($lines)) {
    print '<div class="center"><br><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("Save")).'"></div>';
}

print '</form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
