<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}
$can_write = $user->hasRight('analysechantier', 'project', 'write');

$langs->loadLangs(array("bills", "orders", "propal", "projects", "analysechantier@analysechantier"));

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

$analyse  = new AnalyseChantier($db);

if ($action === 'toggle_link' && $can_write) {
    $doc_type    = GETPOST('doc_type', 'aZ09');
    $doc_id      = GETPOST('doc_id', 'int');
    $cde_id      = GETPOST('cde_id', 'int');
    $should_link = (GETPOST('linked', 'int') === 1);

    if ($analyse->dispatch->toggleDocumentLink($doc_type, $doc_id, $cde_id, $should_link)) {
        setEventMessages($langs->trans($should_link ? 'LinkAddedMsg' : 'LinkRemovedMsg'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('LinkErrorMsg'), null, 'errors');
    }
}

$matrix           = $analyse->dispatch->getProjectDocumentsMatrix($id);
$propals          = $matrix['propals'];
$commandes        = $matrix['commandes'];
$factures         = $matrix['factures'];
$links_propal_cde = $matrix['links_propal_cde'];
$links_fac_cde    = $matrix['links_fac_cde'];
$nb_os            = count($commandes);

llxHeader('', $langs->trans("LiensDevisOsFac").' - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'liens_marche', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

print load_fiche_titre($langs->trans("LinksMatrixTitle"), '', 'link');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans("LinksMatrixHelp").'</div>';

print '<div class="div-table-responsive">';
print '<table class="tagtable liste" style="border-collapse:collapse;">';

// PARTIE HAUTE : DEVIS x OS
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Proposals").'</th>';
print '<th>'.$langs->trans("Status").' / '.$langs->trans("AmountHT").'</th>';
foreach ($commandes as $cde) {
    print '<th class="center" style="border-left:1px solid #ccc; min-width:110px;">';
    print '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.$cde->id.'" target="_blank"><strong>'.dol_escape_htmltag($cde->ref).'</strong></a>';
    print '</th>';
}
print '</tr>';

if (empty($propals)) {
    print '<tr class="oddeven"><td colspan="'.(2 + $nb_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
} else {
    foreach ($propals as $prop) {
        print '<tr class="oddeven">';
        print '<td><a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$prop->id.'" target="_blank"><strong>'.dol_escape_htmltag($prop->ref).'</strong></a></td>';
        print '<td>'.$prop->getLibStatut(2).' <span class="opacitymedium marginleftonly">('.price($prop->total_ht).' €)</span></td>';

        foreach ($commandes as $cde) {
            $is_linked = !empty($links_propal_cde[$prop->id.'_'.$cde->id]);
            $bg_style  = $is_linked ? 'background-color:#eaf7ed;' : '';
            print '<td class="center" style="border-left:1px solid #ddd; '.$bg_style.'">';
            if ($can_edit) {
                $url_toggle = $_SERVER["PHP_SELF"].'?id='.$id.'&action=toggle_link&token='.newToken().'&doc_type=propal&doc_id='.$prop->id.'&cde_id='.$cde->id.'&linked='.($is_linked ? 0 : 1);
                print '<a href="'.$url_toggle.'" style="text-decoration:none; display:block;"><input type="checkbox" '.($is_linked ? 'checked' : '').' style="pointer-events:none; transform:scale(1.2);"></a>';
            } else {
                print '<input type="checkbox" '.($is_linked ? 'checked' : '').' disabled>';
            }
            print '</td>';
        }
        print '</tr>';
    }
}

// LIGNE PIVOT CENTRALE : EN-TÊTE DES OS
print '<tr class="liste_titre" style="background-color:#e3ecf5; border-top:2px solid #99b3cc; border-bottom:2px solid #99b3cc;">';
print '<th><strong>'.$langs->trans("BillsCustomers").'</strong></th>';
print '<th><strong>'.$langs->trans("Type").' / '.$langs->trans("Status").'</strong></th>';
foreach ($commandes as $cde) {
    print '<th class="center" style="border-left:1px solid #99b3cc;">';
    print '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.$cde->id.'" target="_blank"><strong>'.dol_escape_htmltag($cde->ref).'</strong></a><br>';
    print '<span class="small opacitymedium">'.price($cde->total_ht).' € HT</span><br>'.$cde->getLibStatut(2);
    print '</th>';
}
print '</tr>';

// PARTIE BASSE : FACTURES CLIENTS x OS
if (empty($factures)) {
    print '<tr class="oddeven"><td colspan="'.(2 + $nb_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
} else {
    foreach ($factures as $fac) {
        $cycle_badge = '';
        if ((int) $fac->type === Facture::TYPE_SITUATION) {
            $cycle_badge = ' <span class="badge badge-status4">'.dol_escape_htmltag(!empty($fac->situation_cycle_ref) ? $fac->situation_cycle_ref : $langs->trans("InvoiceSituation")).'</span>';
        } elseif ((int) $fac->type === Facture::TYPE_DEPOSIT) {
            $cycle_badge = ' <span class="badge badge-status1">'.$langs->trans("InvoiceDeposit").'</span>';
        } elseif ((int) $fac->type === Facture::TYPE_CREDIT_NOTE) {
            $cycle_badge = ' <span class="badge badge-status8">'.$langs->trans("InvoiceAvoir").'</span>';
        }

        print '<tr class="oddeven">';
        print '<td><a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fac->id.'" target="_blank"><strong>'.dol_escape_htmltag($fac->ref).'</strong></a>'.$cycle_badge.'</td>';
        print '<td>'.$fac->getLibStatut(2).' <span class="opacitymedium marginleftonly">('.price($fac->total_ht).' €)</span></td>';

        foreach ($commandes as $cde) {
            $is_linked = !empty($links_fac_cde[$fac->id.'_'.$cde->id]);
            $bg_style  = $is_linked ? 'background-color:#eaf7ed;' : '';
            print '<td class="center" style="border-left:1px solid #ddd; '.$bg_style.'">';
            if ($can_edit) {
                $url_toggle = $_SERVER["PHP_SELF"].'?id='.$id.'&action=toggle_link&token='.newToken().'&doc_type=facture&doc_id='.$fac->id.'&cde_id='.$cde->id.'&linked='.($is_linked ? 0 : 1);
                print '<a href="'.$url_toggle.'" style="text-decoration:none; display:block;"><input type="checkbox" '.($is_linked ? 'checked' : '').' style="pointer-events:none; transform:scale(1.2);"></a>';
            } else {
                print '<input type="checkbox" '.($is_linked ? 'checked' : '').' disabled>';
            }
            print '</td>';
        }
        print '</tr>';
    }
}

print '</table>';
print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
