<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}
$can_write = $user->hasRight('analysechantier', 'project', 'write');

$langs->loadLangs(array("bills", "suppliers", "projects", "accountancy", "analysechantier@analysechantier"));

$project_id = GETPOSTINT('id');
$action     = GETPOST('action', 'aZ09');
$form       = new Form($db);
$analyse    = new AnalyseChantier($db);

if ($action === 'save_orphans' && $can_write) {
    $total_saved = 0;
    if ($user->hasRight('facture', 'creer') && GETPOSTISSET('fac_linktask')) {
        $total_saved += $analyse->saveExtrafieldLinks('facturedet', GETPOST('fac_linktask', 'array'), true);
    }
    if ($user->hasRight('fournisseur', 'facture', 'creer') && GETPOSTISSET('faf_linktask')) {
        $total_saved += $analyse->saveExtrafieldLinks('facture_fourn_det', GETPOST('faf_linktask', 'array'), true);
    }
    if ($total_saved > 0) {
        setEventMessages($total_saved.' '.$langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
        $analyse->syncDirtyCache();
    }
}

$orphans  = $analyse->getOrphanLines($project_id);
$fac_list = $orphans['fac'] ?? array();
$faf_list = $orphans['faf'] ?? array();

$tasks_cache = array();
$getTasksForProj = static function (int $pid) use (&$tasks_cache, $analyse, $langs): array {
    if ($pid <= 0) { return array(); }
    if (!isset($tasks_cache[$pid])) {
        $tasks_cache[$pid] = $analyse->getProjectTasksOptions($pid, '-- '.$langs->trans("None").' --');
    }
    return $tasks_cache[$pid];
};

llxHeader('', $langs->trans("OrphelinsHorsDevis"));

print load_fiche_titre($langs->trans("OrphansPageTitle"), '', 'warning');
print '<div class="opacitymedium" style="margin-bottom:12px;">'.$langs->trans("OrphansPageHelp").'</div>';

$form_action = $_SERVER["PHP_SELF"].($project_id > 0 ? '?id='.$project_id : '');
print '<form method="POST" action="'.$form_action.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_orphans">';

// Section 1 : FAC Orphelines
print '<div class="titre" style="margin-bottom:6px;"><strong>'.$langs->trans("OrphanFacSection").' ('.count($fac_list).')</strong></div>';
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Project").'</th><th>'.$langs->trans("Bill").'</th><th>'.$langs->trans("Date").'</th><th>'.$langs->trans("AccountCol").'</th>';
print '<th>'.$langs->trans("Description").'</th><th class="right">'.$langs->trans("TotalHT").'</th><th>'.$langs->trans("TargetTaskCol").'</th>';
print '</tr>';

$can_edit_fac = ($can_write && $user->hasRight('facture', 'creer'));
$can_edit_faf = ($can_write && $user->hasRight('fournisseur', 'facture', 'creer'));

if (empty($fac_list)) {
    print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans("NoOrphanFac").'</td></tr>';
} else {
    foreach ($fac_list as $l) {
        $pid       = (int) $l->projet;
        $proj_html = ($pid > 0)
            ? '<a href="'.dol_buildpath('/analysechantier/tabs/devis_tache_st.php', 1).'?id='.$pid.'" title="Ouvrir l\'onglet Devis / Tâches du projet"><strong>'.dol_escape_htmltag((string) $l->projet_ref).'</strong></a>'
              .' <a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'" target="_blank" class="opacitymedium" title="Fiche projet"><span class="fas fa-external-link-alt"></span></a>'
            : '<span class="badge badge-status8">'.$langs->trans("None").'</span>';
        $fac_url   = DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $l->fac);

        print '<tr class="oddeven">';
        print '<td class="nowraponall">'.$proj_html.'</td>';
        print '<td class="nowraponall"><a href="'.$fac_url.'" target="_blank"><strong>'.dol_escape_htmltag((string) $l->fac_ref).'</strong></a></td>';
        print '<td class="nowraponall">'.dol_print_date($db->jdate($l->datef), 'day').'</td>';
        print '<td><code>'.dol_escape_htmltag((string) $l->account_number).'</code></td>';
        print '<td>'.dol_htmlentitiesbr(dol_trunc((string) $l->description, 120)).'</td>';
        print '<td class="right nowraponall"><strong>'.price((float) ($l->net_ht ?? $l->total_ht)).' €</strong></td>';
        print '<td>';
        if ($pid > 0 && $can_edit_fac) {
            print $form->selectarray('fac_linktask['.((int) $l->facdet).']', $getTasksForProj($pid), 0, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200 maxwidth350');
        } else {
            print '<span class="opacitymedium">-</span>';
        }
        print '</td></tr>';
    }
}
print '</table></div><br>';

// Section 2 : FAF Orphelines
print '<div class="titre" style="margin-bottom:6px;"><strong>'.$langs->trans("OrphanFafSection").' ('.count($faf_list).')</strong></div>';
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Project").'</th><th>'.$langs->trans("SupplierInvoiceCol").'</th><th>'.$langs->trans("Date").'</th><th>'.$langs->trans("AccountCol").'</th>';
print '<th>'.$langs->trans("Description").'</th><th class="right">'.$langs->trans("TotalHT").'</th><th>'.$langs->trans("TargetTaskCol").'</th>';
print '</tr>';

if (empty($faf_list)) {
    print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans("NoOrphanFaf").'</td></tr>';
} else {
    foreach ($faf_list as $l) {
        $pid       = (int) $l->projet;
        $proj_html = ($pid > 0)
            ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'" target="_blank"><strong>'.dol_escape_htmltag($l->projet_ref).'</strong></a>'
            : '<span class="badge badge-status8">'.$langs->trans("None").'</span>';
        $faf_url   = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$l->faf;

        print '<tr class="oddeven">';
        print '<td>'.$proj_html.'</td>';
        print '<td><a href="'.$faf_url.'" target="_blank"><strong>'.dol_escape_htmltag($l->faf_ref).'</strong></a></td>';
        print '<td>'.dol_print_date($db->jdate($l->datef), 'day').'</td>';
        print '<td><code>'.dol_escape_htmltag($l->account_number).'</code></td>';
        print '<td>'.dol_htmlentitiesbr(dol_trunc($l->description, 120)).'</td>';
        print '<td class="right"><strong>'.price($l->total_ht).' €</strong></td>';
        print '<td>';
        if ($pid > 0 && $can_edit_faf) {
            print $form->selectarray('faf_linktask['.$l->fafdet.']', $getTasksForProj($pid), 0, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200 maxwidth350');
        } else {
            print '<span class="opacitymedium">-</span>';
        }
        print '</td></tr>';
    }
}
print '</table></div>';

if ($can_write && (!empty($fac_list) || !empty($faf_list))) {
    print '<div class="center"><br><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("Save")).'"></div>';
}

print '</form>';
llxFooter();
$db->close();
