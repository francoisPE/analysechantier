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

if (!$user->rights->propal->lire || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("propal", "projects", "bills", "analysechantier@analysechantier"));

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) {
        accessforbidden('Project not found');
    }
    $id = $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form = new Form($db);
$analyse = new AnalyseChantier($db);

if ($action == 'save_links' && $user->rights->propal->creer) {
    $updated = $analyse->saveExtrafieldLinks('propaldet', GETPOST('linktask', 'array'), false);
    setEventMessages("Ventilation des devis enregistrée (".$updated." ligne(s) mise(s) à jour).", null, 'mesgs');
}

$tasks_options = $analyse->getProjectTasksOptions($id, '-- À ventiler (Non affecté) --');
$propal_lines  = $analyse->getPropalLinesByProject($id);

llxHeader('', 'Devis & Tâches - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'devis_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';
print load_fiche_titre('Ventilation des Lignes de Devis sur les Tâches du Chantier', '', 'propal');

if (empty($propal_lines)) {
    print '<div class="opacitymedium">Aucune ligne de devis rattachée à ce projet.</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste">';
    print '<tr class="liste_titre">';
    print '<th>Date</th><th>Devis</th><th>Produit / Description</th><th class="right">Qté</th><th class="right">P.U. HT</th><th class="right">Total HT</th><th>Statut</th><th>Tâche affectée</th>';
    print '</tr>';

    foreach ($propal_lines as $line) {
        $dev_url = DOL_URL_ROOT.'/comm/propal/card.php?id='.$line->propal_id;
        $dev_link = '<a href="'.$dev_url.'"><strong>'.dol_escape_htmltag($line->propal_ref).'</strong></a>';

        $desc = '';
        if (!empty($line->prod_ref)) {
            $desc .= '<strong>'.dol_escape_htmltag($line->prod_ref).'</strong> - ';
        }
        $desc .= dol_htmlentitiesbr(dol_trunc($line->description, 140));

        $selected_val = (int) $line->raw_linktask;
        if ($selected_val == 0) {
            $badge = '<span class="badge badge-status8">À ventiler</span>';
        } elseif ($selected_val == -1) {
            $badge = '<span class="badge badge-status1">Projet seul</span>';
        } else {
            $badge = '<span class="badge badge-status4">Affecté</span>';
        }

        print '<tr class="oddeven">';
        print '<td class="nowrap">'.dol_print_date($line->datep, 'day').'</td>';
        print '<td>'.$dev_link.'</td>';
        print '<td>'.$desc.'</td>';
        print '<td class="right">'.$line->qty.'</td>';
        print '<td class="right">'.price($line->subprice).' €</td>';
        print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
        print '<td>'.$badge.'</td>';
        print '<td>'.$form->selectarray('linktask['.$line->propaldet_id.']', $tasks_options, $selected_val, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400').'</td>';
        print '</tr>';
    }

    print '</table></div>';

    if ($user->rights->propal->creer) {
        print '<div class="center"><br><input type="submit" class="button" value="Enregistrer la ventilation"></div>';
    }
    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();