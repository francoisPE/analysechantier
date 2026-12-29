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
$links_fac_propal = $matrix['links_fac_propal'];
$ajax_url         = '../ajax/toggle_lien_marche.php';
$ajax_refs_url    = '../ajax/save_refs_client.php';

$icon_linked   = img_picto('Lié', 'link', 'class="valignmiddle"');
$icon_unlinked = img_picto('Non lié', 'link', 'class="valignmiddle" style="opacity:0.2; filter:grayscale(100%);"');

$renderColHeaderCells = static function (array $cols, string $col_type): string {
    $out = '';
    $base_url = ($col_type === 'propal') ? DOL_URL_ROOT.'/comm/propal/card.php?id=' : DOL_URL_ROOT.'/commande/card.php?id=';
    $marche_badges = array(
        'osmarche'    => '<span class="badge badge-status4" style="font-size:0.78em;">Marché</span>',
        'osavenant'   => '<span class="badge badge-status1" style="font-size:0.78em;">Avenant</span>',
        'osevolution' => '<span class="badge badge-status8" style="font-size:0.78em;">Évolution</span>',
    );
    foreach ($cols as $col) {
        $rc       = (string) ($col->ref_client ?? '');
        $m_badge  = '';
        $lot_line = '';
        if ($col_type === 'commande') {
            $marche_val = (string) ($col->array_options['options_marche'] ?? '');
            if ($marche_val !== '' && isset($marche_badges[$marche_val])) {
                $m_badge = '<br>'.$marche_badges[$marche_val];
            }
            $lot_val = trim((string) ($col->array_options['options_lot'] ?? ''));
            if ($lot_val !== '') {
                $lot_line = '<br><span style="font-size:0.78em; color:#2c5e8a;">marché '.dol_escape_htmltag($lot_val).'</span>';
            }
        }
        $out .= '<th class="center" style="border-left:1px solid #ccc; width:135px; min-width:135px; max-width:135px;">';
        $out .= '<a href="'.$base_url.$col->id.'" target="_blank"><strong>'.dol_escape_htmltag($col->ref).'</strong></a>'.$m_badge.$lot_line.'<br>';
        $out .= '<span class="small ac-refclient-view">'.($rc !== '' ? '<strong>'.dol_escape_htmltag($rc).'</strong>' : '<span class="opacitymedium">-</span>').'</span>';
        $out .= '<input type="text" class="flat small ac-refclient-input" data-doc-type="'.$col_type.'" data-doc-id="'.$col->id.'" data-orig-val="'.dol_escape_htmltag($rc).'" data-bold="1" value="'.dol_escape_htmltag($rc).'" placeholder="Réf. client" style="display:none; width:115px; margin:2px auto; text-align:center;">';
        $out .= '<br><span class="small opacitymedium">'.price($col->total_ht).' € HT</span><br>';
        $out .= $col->getLibStatut(2);
        $out .= '</th>';
    }
    return $out;
};

$renderDocRow = static function (object $doc, string $doc_type, array $cols, string $col_type, array $links_map, array $links_fac_cde, array $all_factures, string $icon_linked, string $icon_unlinked, Translate $langs): string {
    // Repérer les OS qui possèdent déjà au moins une facture de situation
    $os_with_situation = array();
    if ($col_type === 'commande') {
        foreach ($all_factures as $f_chk) {
            if ((int) $f_chk->type === Facture::TYPE_SITUATION) {
                foreach ($cols as $c_chk) {
                    if (!empty($links_fac_cde[$f_chk->id.'_'.$c_chk->id])) {
                        $os_with_situation[(int) $c_chk->id] = true;
                    }
                }
            }
        }
    }

    $badge            = '';
    $forbidden_cde_id = array();
    $url              = DOL_URL_ROOT.'/comm/propal/card.php?id='.$doc->id;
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
            $lot_label = '';
            $check_map = ($col_type === 'propal') ? $links_map : $links_fac_cde;
            foreach ($cols as $col_item) {
                $is_attached = false;
                foreach ($target_ids as $fid_check) {
                    if (!empty($check_map[$fid_check.'_'.$col_item->id])) {
                        $is_attached = true;
                        break;
                    }
                }
                if ($is_attached) {
                    if ($col_type === 'commande') {
                        $opt_lot = trim((string) ($col_item->array_options['options_lot'] ?? ''));
                        if ($opt_lot !== '') { $lot_label = $opt_lot; break; }
                    } elseif (trim((string) ($col_item->ref_client ?? '')) !== '') {
                        $lot_label = trim((string) $col_item->ref_client);
                        break;
                    }
                }
            }
            if ($lot_label === '') { $lot_label = 'sansnom'; }
            $badge = ' <span class="badge badge-status4">marché '.dol_escape_htmltag($lot_label).'</span>';
        } elseif ((int) $doc->type === Facture::TYPE_DEPOSIT) {
            $badge = ' <span class="badge badge-status1">'.$langs->trans("InvoiceDeposit").'</span>';
        } elseif ((int) $doc->type === Facture::TYPE_CREDIT_NOTE) {
            $badge = ' <span class="badge badge-status8">'.$langs->trans("InvoiceAvoir").'</span>';
        } elseif ((int) $doc->type === Facture::TYPE_STANDARD && $col_type === 'commande') {
            foreach ($cols as $c_chk) {
                if (!empty($links_map[$doc->id.'_'.$c_chk->id]) && !empty($os_with_situation[(int) $c_chk->id])) {
                    $forbidden_cde_id[(int) $c_chk->id] = true;
                }
            }
            if (!empty($forbidden_cde_id)) {
                $badge = ' <span class="badge badge-status8" title="Une facture standard ne doit pas être liée à un OS déjà suivi en situation">Interdit sur OS situation</span>';
            }
        }
    }

    $rc   = (string) ($doc->ref_client ?? '');
    $out  = '<tr class="oddeven">';
    $out .= '<td><a href="'.$url.'" target="_blank"><strong>'.dol_escape_htmltag($doc->ref).'</strong></a>'.$badge.'<br><span class="small opacitymedium">'.price($doc->total_ht).' € HT</span></td>';
    $out .= '<td>';
    $out .= '<span class="ac-refclient-view">'.($rc !== '' ? dol_escape_htmltag($rc) : '<span class="opacitymedium">-</span>').'</span>';
    $out .= '<input type="text" class="flat small ac-refclient-input" data-doc-type="'.$doc_type.'" data-doc-id="'.$doc->id.'" data-orig-val="'.dol_escape_htmltag($rc).'" data-bold="0" value="'.dol_escape_htmltag($rc).'" placeholder="Réf. client" style="display:none; width:100px;">';
    $out .= '</td>';
    $out .= '<td>'.$doc->getLibStatut(2).'</td>';

    foreach ($cols as $col) {
        $is_linked = !empty($links_map[$doc->id.'_'.$col->id]);
        $is_err    = ($is_linked && !empty($forbidden_cde_id[(int) $col->id]));
        $bg_style  = $is_err ? 'background-color:#f8d7da; outline:1px solid #dc3545;' : ($is_linked ? 'background-color:#eaf7ed;' : '');
        $out .= '<td class="center ac-link-cell" data-doc-type="'.$doc_type.'" data-doc-id="'.$doc->id.'" data-col-type="'.$col_type.'" data-cde-id="'.$col->id.'" data-linked="'.($is_linked ? '1' : '0').'" style="border-left:1px solid #ddd; '.$bg_style.'">';
        $out .= $is_linked ? $icon_linked : $icon_unlinked;
        $out .= '</td>';
    }
    $out .= '</tr>';
    return $out;
};

    $rc   = (string) ($doc->ref_client ?? '');
    $out  = '<tr class="oddeven">';
    $out .= '<td><a href="'.$url.'" target="_blank"><strong>'.dol_escape_htmltag($doc->ref).'</strong></a>'.$badge.'<br><span class="small opacitymedium">'.price($doc->total_ht).' € HT</span></td>';
    $out .= '<td>';
    $out .= '<span class="ac-refclient-view">'.($rc !== '' ? dol_escape_htmltag($rc) : '<span class="opacitymedium">-</span>').'</span>';
    $out .= '<input type="text" class="flat small ac-refclient-input" data-doc-type="'.$doc_type.'" data-doc-id="'.$doc->id.'" data-orig-val="'.dol_escape_htmltag($rc).'" data-bold="0" value="'.dol_escape_htmltag($rc).'" placeholder="Réf. client" style="display:none; width:100px;">';
    $out .= '</td>';
    $out .= '<td>'.$doc->getLibStatut(2).'</td>';

    foreach ($cols as $col) {
        $is_linked = !empty($links_map[$doc->id.'_'.$col->id]);
        $bg_style  = $is_linked ? 'background-color:#eaf7ed;' : '';
        $out .= '<td class="center ac-link-cell" data-doc-type="'.$doc_type.'" data-doc-id="'.$doc->id.'" data-col-type="'.$col_type.'" data-cde-id="'.$col->id.'" data-linked="'.($is_linked ? '1' : '0').'" style="border-left:1px solid #ddd; '.$bg_style.'">';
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
print load_fiche_titre($langs->trans("LinksMatrixTitle"), '', 'link');
print '<div id="ac-links-status-bar" class="opacitymedium" style="margin-bottom:10px;" data-msg-readonly="Mode lecture seule : utilisez les boutons en bas de page pour modifier les liens ou les références client." data-msg-edit="Mode édition des liens activé : cliquez sur une icône de lien pour modifier la liaison." data-msg-ref="Mode édition des réf. client activé : saisissez vos modifications puis cliquez sur Enregistrer les réf. client.">Mode lecture seule : utilisez les boutons en bas de page pour modifier les liens ou les références client.</div>';

print '<template id="ac-tpl-icon-linked">'.$icon_linked.'</template>';
print '<template id="ac-tpl-icon-unlinked">'.$icon_unlinked.'</template>';

print '<div id="ac-links-wrapper"';
print ' data-ajax-url="'.dol_escape_htmltag($ajax_url).'"';
print ' data-ajax-refs-url="'.dol_escape_htmltag($ajax_refs_url).'"';
print ' data-token="'.newToken().'"';
print ' data-msg-added="'.dol_escape_htmltag($langs->trans('LinkAddedMsg')).'"';
print ' data-msg-removed="'.dol_escape_htmltag($langs->trans('LinkRemovedMsg')).'"';
print ' data-msg-error="'.dol_escape_htmltag($langs->trans('LinkErrorMsg')).'">';
// TABLE 1 : TIERS DIFFÉRENT
if (!empty($other_tiers)) {
    print '<div class="titre" style="margin-bottom:6px;"><strong>Tiers différent ('.count($other_tiers).')</strong></div>';
    foreach ($other_tiers as $socid => $tier_data) {
        $tier_url = ($socid > 0) ? '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$socid.'" target="_blank"><strong>'.dol_escape_htmltag($tier_data['name']).'</strong></a>' : '<strong>'.dol_escape_htmltag($tier_data['name']).'</strong>';
        $t_props  = $tier_data['propals'];
        $t_facs   = $tier_data['factures'];

        $tier_os = array();
        foreach ($commandes as $cde) {
            if ($analyse->isSameTier((int) $cde->socid, (int) $socid)) { $tier_os[$cde->id] = $cde; continue; }
            foreach ($t_props as $p_chk) { if (!empty($links_propal_cde[$p_chk->id.'_'.$cde->id])) $tier_os[$cde->id] = $cde; }
            foreach ($t_facs as $f_chk) { if (!empty($links_fac_cde[$f_chk->id.'_'.$cde->id])) $tier_os[$cde->id] = $cde; }
        }

        print '<div class="div-table-responsive" style="margin-bottom:12px;">';
        print '<table class="tagtable liste ac-links-matrix" style="border-collapse:collapse; width:auto !important;">';
        if (!empty($tier_os)) {
            print '<tr class="liste_titre" style="background-color:#f4f4f4;"><th colspan="'.(3 + count($tier_os)).'">'.$langs->trans("ThirdParty").' : '.$tier_url.'</th></tr>';
            print '<tr class="liste_titre"><th style="width:185px; min-width:185px;">'.$langs->trans("Proposals").'</th><th style="width:110px; min-width:110px;">'.$langs->trans("RefCustomer").'</th><th style="width:125px; min-width:125px;">'.$langs->trans("Status").'</th>';
            print $renderColHeaderCells($tier_os, 'commande').'</tr>';
            foreach ($t_props as $prop) print $renderDocRow($prop, 'propal', $tier_os, 'commande', $links_propal_cde, $links_fac_cde, $t_facs, $icon_linked, $icon_unlinked, $langs);
            foreach ($t_facs as $fac) print $renderDocRow($fac, 'facture', $tier_os, 'commande', $links_fac_cde, $links_fac_cde, $t_facs, $icon_linked, $icon_unlinked, $langs);
        } else {
            print '<tr class="liste_titre" style="background-color:#f4f4f4;"><th colspan="'.(3 + count($t_props)).'">'.$langs->trans("ThirdParty").' : '.$tier_url.'</th></tr>';
            print '<tr class="liste_titre"><th style="width:185px; min-width:185px;">'.$langs->trans("BillsCustomers").'</th><th style="width:110px; min-width:110px;">'.$langs->trans("RefCustomer").'</th><th style="width:125px; min-width:125px;">'.$langs->trans("Status").'</th>';
            print $renderColHeaderCells($t_props, 'propal').'</tr>';
            if (empty($t_facs)) print '<tr class="oddeven"><td colspan="'.(3 + count($t_props)).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
            else foreach ($t_facs as $fac) print $renderDocRow($fac, 'facture', $t_props, 'propal', $links_fac_propal, $links_fac_cde, $t_facs, $icon_linked, $icon_unlinked, $langs);
        }
        print '</table></div>';
    }
}

// TABLE 2 : TIERS DU PROJET
$main_os = array();
foreach ($commandes as $cde) {
    if ($analyse->isSameTier((int) $cde->socid, (int) $project->socid)) { $main_os[$cde->id] = $cde; continue; }
    foreach ($propals_main as $p_chk) { if (!empty($links_propal_cde[$p_chk->id.'_'.$cde->id])) $main_os[$cde->id] = $cde; }
    foreach ($factures_main as $f_chk) { if (!empty($links_fac_cde[$f_chk->id.'_'.$cde->id])) $main_os[$cde->id] = $cde; }
}

print '<div class="titre" style="margin-bottom:6px;"><strong>'.$langs->trans("ThirdParty").' du projet</strong></div>';
print '<div class="div-table-responsive">';
print '<table class="tagtable liste ac-links-matrix" style="border-collapse:collapse; width:auto !important;">';
if (!empty($main_os)) {
    $nb_m_os = count($main_os);
    print '<tr class="liste_titre"><th style="width:185px; min-width:185px;">'.$langs->trans("Proposals").'</th><th style="width:110px; min-width:110px;">'.$langs->trans("RefCustomer").'</th><th style="width:125px; min-width:125px;">'.$langs->trans("Status").'</th>';
    print $renderColHeaderCells($main_os, 'commande').'</tr>';
    if (empty($propals_main)) print '<tr class="oddeven"><td colspan="'.(3 + $nb_m_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
    else foreach ($propals_main as $prop) print $renderDocRow($prop, 'propal', $main_os, 'commande', $links_propal_cde, $links_fac_cde, $factures_main, $icon_linked, $icon_unlinked, $langs);

    print '<tr class="liste_titre" style="border-top:2px solid #bbb; border-bottom:2px solid #bbb;"><th style="width:185px; min-width:185px;">'.$langs->trans("BillsCustomers").'</th><th style="width:110px; min-width:110px;">'.$langs->trans("RefCustomer").'</th><th style="width:125px; min-width:125px;">'.$langs->trans("Type").' / '.$langs->trans("Status").'</th>';
    print $renderColHeaderCells($main_os, 'commande').'</tr>';
    if (empty($factures_main)) print '<tr class="oddeven"><td colspan="'.(3 + $nb_m_os).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
    else foreach ($factures_main as $fac) print $renderDocRow($fac, 'facture', $main_os, 'commande', $links_fac_cde, $links_fac_cde, $factures_main, $icon_linked, $icon_unlinked, $langs);
} else {
    print '<tr class="liste_titre"><th style="width:185px; min-width:185px;">'.$langs->trans("BillsCustomers").'</th><th style="width:110px; min-width:110px;">'.$langs->trans("RefCustomer").'</th><th style="width:125px; min-width:125px;">'.$langs->trans("Status").'</th>';
    print $renderColHeaderCells($propals_main, 'propal').'</tr>';
    if (empty($factures_main)) print '<tr class="oddeven"><td colspan="'.(3 + count($propals_main)).'" class="opacitymedium">'.$langs->trans("None").'</td></tr>';
    else foreach ($factures_main as $fac) print $renderDocRow($fac, 'facture', $propals_main, 'propal', $links_fac_propal, $links_fac_cde, $factures_main, $icon_linked, $icon_unlinked, $langs);
}
print '</table></div></div>';

if ($can_write) {
    print '<div style="height:64px;"></div>';
    print '<div id="ac-floating-actions" style="position:fixed; bottom:0; left:0; right:0; z-index:180; background:#ffffff; border-top:2px solid #c5cdd6; box-shadow:0 -3px 12px rgba(0,0,0,0.14); padding:10px 24px; display:flex; justify-content:flex-end; align-items:center; gap:10px;">';
    print '<button type="button" id="ac-btn-unlock-links" class="butAction" style="cursor:pointer; margin:0;" data-unlocked="0" data-label-unlock="Modifier les liens" data-label-lock="Terminer les liens">Modifier les liens</button>';
    print '<button type="button" id="ac-btn-toggle-refs" class="butAction" style="cursor:pointer; margin:0;" data-editing="0" data-label-edit="Modifier les réf. client" data-label-cancel="Annuler réf. client">Modifier les réf. client</button>';
    print '<button type="button" id="ac-btn-save-refs" class="butAction" style="display:none; cursor:pointer; margin:0; background:#28a745 !important; color:#fff !important; border-color:#28a745 !important;">Enregistrer les réf. client</button>';
    print '</div>';
}

print '<script src="../js/lien_marche.js"></script>';
print dol_get_fiche_end();
llxFooter();
$db->close();
