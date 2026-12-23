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

if (!$user->rights->fournisseur->facture->lire || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "analysechantier@analysechantier"));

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

if ($action == 'save_links' && $user->rights->fournisseur->facture->creer) {
    $updated = $analyse->saveExtrafieldLinks('facture_fourn_det', GETPOST('linktask', 'array'), false);
    setEventMessages("Ventilation enregistrée (".$updated." ligne(s) mise(s) à jour).", null, 'mesgs');
}

$tasks_options = $analyse->getProjectTasksOptions($id, '-- À ventiler (Orphelin) --');
$faf_lines     = $analyse->getFafLinesByProject($id);

llxHeader('', 'Achats & Tâches - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'faf_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';
print load_fiche_titre('Ventilation des Factures Fournisseurs (Achats) sur les Tâches du Chantier', '', 'supplier_invoice');

if (empty($faf_lines)) {
    print '<div class="opacitymedium">Aucune ligne de facture fournisseur (achat) rattachée à ce projet.</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste">';
    print '<tr class="liste_titre">';
    print '<th>Date</th><th>Facture Fourn.</th><th>Fournisseur</th><th>Produit / Description</th>';
    print '<th class="right">Qté</th><th class="right">Total HT</th><th>Statut lien</th><th>Tâche affectée</th>';
    print '</tr>';

    foreach ($faf_lines as $line) {
        $faf_url = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$line->faf;
        $faf_link = '<a href="'.$faf_url.'"><strong>'.dol_escape_htmltag($line->faf_ref).'</strong></a>';
        if (!empty($line->faf_ref_supplier)) {
            $faf_link .= '<br><span class="opacitymedium small">Réf. fourn. : '.dol_escape_htmltag($line->faf_ref_supplier).'</span>';
        }
        if ((int) $line->fk_statut === 3) {
            $faf_link .= ' <span class="badge badge-status5">Abandonnée</span>';
        }

        $desc = '';
        if (!empty($line->prod_ref)) {
            $desc .= '<strong>'.dol_escape_htmltag($line->prod_ref).'</strong> - ';
        }
        $desc .= dol_htmlentitiesbr(dol_trunc($line->description, 120));

        if ($line->statut_lien === 'ORPHELIN') {
            $badge = '<span class="badge badge-status8">Orphelin</span>';
        } elseif ($line->statut_lien === 'AUTO_MONO_TACHE') {
            $badge = '<span class="badge badge-status4">Auto (Mono-tâche)</span>';
        } elseif ($line->statut_lien === 'PROJET_SEUL') {
            $badge = '<span class="badge badge-status1">Projet seul</span>';
        } else {
            $badge = '<span class="badge badge-status4">Manuel</span>';
        }

        $selected_val = (int) $line->raw_linktask;
        if ($selected_val == 0 && (int) $line->task > 0 && $line->statut_lien === 'AUTO_MONO_TACHE') {
            $selected_val = (int) $line->task;
        }

        print '<tr class="oddeven">';
        print '<td class="nowrap">'.dol_print_date($db->jdate($line->datef), 'day').'</td>';
        print '<td>'.$faf_link.'</td>';
        print '<td>'.dol_escape_htmltag($line->fourn_nom).'</td>';
        print '<td>'.$desc.'</td>';
        print '<td class="right">'.$line->qty.'</td>';
        print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
        print '<td>'.$badge.'</td>';
        print '<td>'.$form->selectarray('linktask['.$line->fafdet.']', $tasks_options, $selected_val, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400').'</td>';
        print '</tr>';
    }

    print '</table></div>';

    if ($user->rights->fournisseur->facture->creer) {
        print '<div class="center"><br><input type="submit" class="button" value="Enregistrer la ventilation"></div>';
    }
    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
