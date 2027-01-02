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
    if ($total_saved > 0) {
        setEventMessages($total_saved.' '.$langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
        $analyse->syncDirtyCache();
    }
}

$orphans        = $analyse->getOrphanLines($project_id);
$fac_list       = $orphans['fac'] ?? array();
$to_assign_list = $orphans['fac_to_assign'] ?? array();

if (!empty($to_assign_list)) {
    print '<div class="fichecenter" style="margin-bottom:18px;">';
    print load_fiche_titre('Devis liés aux factures mais non ventilés sur les tâches ('.count($to_assign_list).' chantier(s))', '', 'propal');
    print '<div class="div-table-responsive-no-min">';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre"><th>Chantier / Projet</th><th>Devis concerné(s)</th><th>Liste des tâches du chantier</th><th class="right">Montant FAC en attente</th><th class="center">Action</th></tr>';
    foreach ($to_assign_list as $ta) {
        $pid       = (int) $ta['projet_id'];
        $url_dev   = dol_buildpath('/analysechantier/tabs/devis_tache_st.php', 1).'?id='.$pid;
        $tasks_str = !empty($ta['tasks'])
            ? '<ul style="margin:0; padding-left:16px;"><li>'.implode('</li><li>', array_map('dol_escape_htmltag', $ta['tasks'])).'</li></ul>'
            : '<span class="opacitymedium">Aucune tâche</span>';
        $devis_str = !empty($ta['devis']) ? implode(', ', array_map('dol_escape_htmltag', $ta['devis'])) : '-';

        print '<tr class="oddeven">';
        print '<td class="valigntop"><a href="'.$url_dev.'"><strong>'.dol_escape_htmltag($ta['projet_ref']).'</strong></a><br><span class="opacitymedium small">'.dol_escape_htmltag($ta['projet_titre']).'</span></td>';
        print '<td class="valigntop"><strong>'.$devis_str.'</strong><br><span class="opacitymedium small">'.$ta['nb_lignes'].' ligne(s) de facture</span></td>';
        print '<td class="valigntop small">'.$tasks_str.'</td>';
        print '<td class="right valigntop nowraponall"><strong>'.price((float) $ta['total_ht']).' €</strong></td>';
        print '<td class="center valigntop nowraponall"><a href="'.$url_dev.'" class="badge badge-status1" style="text-decoration:none; padding:5px 10px;"><span class="fas fa-tasks paddingright"></span>À affecter</a></td>';
        print '</tr>';
    }
    print '</table></div></div>';
}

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


if ($can_write && !empty($fac_list)) {
    print '<div class="center tabsAction"><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
}

print '</form>';

llxFooter();
$db->close();
