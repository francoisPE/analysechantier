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

$langs->loadLangs(array("bills", "orders", "propal", "projects", "companies", "analysechantier@analysechantier"));

$id  = GETPOSTINT('id');
$ref = GETPOST('ref', 'alpha');

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) { accessforbidden('Project not found'); }
    $id = (int) $project->id;
} else {
    accessforbidden('Missing project ID');
}

$analyse   = new AnalyseChantier($db);
$can_write = $user->hasRight('analysechantier', 'project', 'write');

$matrix           = $analyse->dispatch->getProjectDocumentsMatrix($id);
$propals_main     = $matrix['propals_main'];
$factures_main    = $matrix['factures_main'];
$other_tiers      = $matrix['other_tiers'];
$commandes        = $matrix['commandes'];
$links_propal_cde = $matrix['links_propal_cde'];
$links_fac_cde    = $matrix['links_fac_cde'];
$nb_os            = count($commandes);
$ajax_url         = dol_buildpath('/analysechantier/ajax/toggle_lien_marche.php', 1);

$icon_linked   = img_picto('Lié', 'link', 'class="valignmiddle"');
$icon_unlinked = img_picto('Non lié', 'link', 'class="valignmiddle" style="opacity:0.2; filter:grayscale(100%);"');

$renderOsHeaderCells = static function (array $commandes): string {
    $out = '';
    foreach ($commandes as $cde) {
        $out .= '<th class="center" style="border-left:1px solid #ccc; min-width:125px;">';
        $out .= '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.$cde->id.'" target="_blank"><strong>'.dol_escape_htmltag($cde->ref).'</strong></a><br>';
        if (!empty($cde->ref_client)) {
            $out .= '<span class="small"><strong>'.dol_escape_htmltag($cde->ref_client).'</strong></span><br>';
        }
        $out .= '<span class="small opacitymedium">'.price($cde->total_ht).' € HT</span><br>';
        $out .= $cde->getLibStatut(2);
        $out .= '</th>';
    }
    return $out;
};

$renderDocRow = static function (object $doc, string $doc_type, array $commandes, array $links_map, array $links_fac_cde, array $all_factures, string $icon_linked, string $icon_unlinked, Translate $langs): string {
    $badge = '';
    $url   = DOL_URL_ROOT.'/comm/propal/card.php?id='.$doc->id;
    if ($doc_type === 'facture') {
        $url = DOL_URL_ROOT.'/compta/facture/card.php?facid='.$doc->id;
        if ((int) $doc->type === Facture::TYPE_SITUATION) {
            $cycle_ref  = (string) ($doc->situation_cycle_ref ?? '');
            $target_ids = array((int) $doc->id => (int) $doc->id);
            if ($cycle_ref !== '') {
                foreach ($all_factures as $f_item) {
                    if ((string) ($f_item->situation_cycle_ref ?? '') === $cycle_ref) {
                        $target_ids[(int) $f_item->id] = (int) $f_item->id;
                    }
                }
            }
            $best_cde = null;
            foreach ($commandes as $cde) {
                $is_attached = false;
                foreach ($target_ids as $fid_check) {
                    if (!empty($links_fac_cde[$fid_check.'_'.$cde->id])) {
                        $is_attached = true;
                        break;
                    }
                }
                if ($is_attached) {
                    if ($best_cde === null || (float) $cde->total_ht > (float) $best_cde->total_ht) {
                        $best_cde = $cde;
                    }
                }
            }

            $lot_label = ($best_cde !== null && trim((string) $best_cde->ref_client) !== '')
                ? trim((string) $best_cde->ref_client)
                : 'Lot sans nom';
            $badge = ' <span class="badge badge-status4">'.dol_escape_htmltag($lot_label).'</span>';
        } elseif ((int) $doc->type === Facture::TYPE_DEPOSIT) {
            $badge = ' <span class="badge badge-status1">'.$langs->trans("InvoiceDeposit").'</span>';
        } elseif ((int) $doc->type === Facture::TYPE_CREDIT_NOTE) {
            $badge = ' <span class="badge badge-status8">'.$langs->trans("InvoiceAvoir").'</span>';
        }
    }

    $out  = '<tr class="oddeven">';
    $out .= '<td><a href="'.$url.'" target="_blank"><strong>'.dol_escape_htmltag($doc->ref).'</strong></a>'.$badge.'<br><span class="small opacitymedium">'.price($doc->total_ht).' € HT</span></td>';
    $out .= '<td>'.(!empty($doc->ref_client) ? dol_escape_htmltag($doc->ref_client) : '<span class="opacitymedium">-</span>').'</td>';
    $out .= '<td>'.$doc->getLibStatut(2).'</td>';

    foreach ($commandes as $cde) {
        $is_linked = !empty($links_map[$doc->id.'_'.$cde->id]);
        $bg_style  = $is_linked ? 'background-color:#eaf7ed;' : '';
        $out .= '<td class="center ac-link-cell" data-doc-type="'.$doc_type.'" data-doc-id="'.$doc->id.'" data-cde-id="'.$cde->id.'" data-linked="'.($is_linked ? '1' : '0').'" style="border-left:1px solid #ddd; '.$bg_style.'">';
        $out .= $is_linked ? $icon_linked : $icon_unlinked;
        $out .= '</td>';
    }
    $out .= '</tr>';
    return $out;
};

llxHeader('', $langs->trans("LiensDevisOsFac").' - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'liens_marche', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';
$edit_btn = '';
if ($can_write) {
    $edit_btn = '<button type="button" id="ac-btn-unlock-links" class="butAction" style="cursor:pointer;" data-unlocked="0" data-label-unlock="Corriger les liens" data-label-lock="Verrouiller les liens">Corriger les liens</button>';
}
print load_fiche_titre($langs->trans("LinksMatrixTitle"), $edit_btn, 'link');
print '<div id="ac-links-status-bar" class="opacitymedium" style="margin-bottom:10px;" data-msg-readonly="Mode lecture seule : cliquez sur Corriger les liens pour activer la modification." data-msg-edit="Mode édition activé : cliquez sur une icône de lien pour ajouter ou supprimer immédiatement la liaison.">Mode lecture seule : cliquez sur <strong>Corriger les liens</strong> pour activer la modification des liens.</div>';

print '<template id="ac-tpl-icon-linked">'.$icon_linked.'</template>';
print '<template id="ac-tpl-icon-unlinked">'.$icon_unlinked.'</template>';

print '<div id="ac-links-wrapper"';
print ' data-ajax-url="'.dol_escape_htmltag($ajax_url).'"';
print ' data-token="'.newToken().'"';
print ' data-msg-added="'.dol_escape_htmltag($langs->trans('LinkAddedMsg')).'"';
print ' data-msg-removed="'.dol_escape_htmltag($langs->trans('LinkRemovedMsg')).'"';
print ' data-msg-error="'.dol_escape_htmltag($langs->trans('LinkErrorMsg')).'">';
// =========================================================================
// TABLE 1 : TIERS DIFFÉRENT (Sous-tables par tiers : Devis en premier, puis Factures)
// =========================================================================
if (!empty($other_tiers)) {
    print '<div class="titre" style="margin-bottom:6px;"><strong>Tiers différent ('.count($other_tiers).')</strong></div>';
    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste ac-links-matrix" style="border-collapse:collapse;">';

    print '<tr class="liste_titre">';
    print '<th>'.$langs->trans("Proposals").'</th>';
    print '<th>'.$langs->trans("RefCustomer").'</th>';
    print '<th>'.$langs->trans("Status").'</th>';
    print $renderOsHeaderCells($commandes);
    print '</tr>';

    foreach ($other_tiers as $socid => $tier_data) {
        $tier_url  = ($socid > 0) ? '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$socid.'" target="_blank"><strong>'.dol_escape_htmltag($tier_data['name']).'</strong></a>' : '<strong>'.dol_escape_htmltag($tier_data['name']).'</strong>';
        $nb_docs   = count($tier_data['propals']) + count($tier_data['factures']);

        // Sous-table par tiers
        print '<tr class="liste_titre" style="background-color:#f4f4f4; border-top:2px solid #bbb;">';
        print '<th colspan="'.(3 + $nb_os).'">'.$langs->trans("ThirdParty").' : '.$tier_url.' <span class="opacitymedium small">('.$nb_docs.')</span></th>';
        print '</tr>';

        // 1. En premier : les devis de ce tiers
        foreach ($tier_data['propals'] as $prop) {
            print $renderDocRow($prop, 'propal', $commandes, $links_propal_cde, $links_fac_cde, $tier_data['factures'], $icon_linked, $icon_unlinked, $langs);
        }

        // 2. Ensuite : les factures de ce tiers
        foreach ($tier_data['factures'] as $fac) {
            print $renderDocRow($fac, 'facture', $commandes, $links_fac_cde, $links_fac_cde, $tier_data['factures'], $icon_linked, $icon_unlinked, $langs);
        }
    }

    print '</table>';
    print '</div><br>';
}

// =========================================================================
// TABLE 2 : TIERS DU PROJET (Devis x OS en haut, Ligne pivot OS, Factures x OS en bas)
// =========================================================================
print '<div class="titre" style="margin-bottom:6px;"><strong>'.$langs->trans("ThirdParty").' du projet</strong></div>';
print '<div class="div-table-responsive">';
print '<table class="tagtable liste ac-links-matrix" style="border-collapse:collapse;">';

// En-tête haut : Devis x OS
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Proposals").'</th>';
print '<th>'.$langs->trans("RefCustomer").'</th>';
print '<th>'.$langs->trans("Status").'</th>';
print $renderOsHeaderCells($commandes);
print '</tr>';

if (empty($propals_main)) {
    print '<tr class="oddeven"><td colspan="'.(3 + $nb_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
} else {
    foreach ($propals_main as $prop) {
        print $renderDocRow($prop, 'propal', $commandes, $links_propal_cde, $links_fac_cde, $factures_main, $icon_linked, $icon_unlinked, $langs);
    }
}

// Ligne pivot centrale : En-tête des OS
print '<tr class="liste_titre" style="border-top:2px solid #bbb; border-bottom:2px solid #bbb;">';
print '<th>'.$langs->trans("BillsCustomers").'</th>';
print '<th>'.$langs->trans("RefCustomer").'</th>';
print '<th>'.$langs->trans("Type").' / '.$langs->trans("Status").'</th>';
print $renderOsHeaderCells($commandes);
print '</tr>';

// Partie basse : Factures x OS
if (empty($factures_main)) {
    print '<tr class="oddeven"><td colspan="'.(3 + $nb_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
} else {
    foreach ($factures_main as $fac) {
        print $renderDocRow($fac, 'facture', $commandes, $links_fac_cde, $links_fac_cde, $factures_main, $icon_linked, $icon_unlinked, $langs);
    }
}

print '</table>';
print '</div>';
print '</div>';

print '<script src="'.dol_buildpath('/custom/analysechantier/js/lien_marche.js', 1).'"></script>';
print dol_get_fiche_end();
llxFooter();
$db->close();
