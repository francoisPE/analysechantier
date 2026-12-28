<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("projects", "propal", "companies", "analysechantier@analysechantier"));

$id        = GETPOSTINT('id');
$ref       = GETPOST('ref', 'alpha');
$action    = GETPOST('action', 'aZ09');
$can_write = $user->hasRight('analysechantier', 'menu', 'write');

$object = new Project($db);
if ($id > 0 || !empty($ref)) {
    $object->fetch($id, $ref);
    $object->fetch_thirdparty();
}
if (empty($object->id)) {
    accessforbidden();
}

$analyse = new AnalyseChantier($db);
$form    = new Form($db);

if ($action === 'save_links' && $can_write) {
    $links   = GETPOST('linktask', 'array');
    $updated = $analyse->saveExtrafieldLinks('propaldet', $links, true);
    setEventMessages($langs->trans('LinksSavedCount', $updated), null, 'mesgs');
    header("Location: ".$_SERVER['PHP_SELF']."?id=".$object->id);
    exit;
}

$arrayofjs = array('/analysechantier/js/devis_tache.js');
llxHeader('', $langs->trans('TabDevisTaches').' - '.$object->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($object);
print dol_get_fiche_head($head, 'devis_taches', $langs->trans("Project"), -1, ($object->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div>';
print dol_get_fiche_end();

$tasks_options = $analyse->getProjectTasksOptions($object->id, $langs->trans('SelectTaskPlaceholder'));
$propals       = $analyse->getPropalLinesByProject($object->id);

print load_fiche_titre($langs->trans('DevisTachesTitle'), '', 'propal');

if (empty($propals)) {
    print '<div class="opacitymedium">'.$langs->trans('NoQuoteForProjectTier').'</div>';
} else {
    print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    $first_block = true;
    foreach ($propals as $pid => $prop) {
        $margin_top  = $first_block ? '4px' : '18px';
        $first_block = false;

        print '<div style="margin-top:'.$margin_top.'; margin-bottom:6px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px;">';
        print '<div>';
        print '<a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$pid.'" target="_blank"><strong>'.dol_escape_htmltag($prop['ref']).'</strong></a>';
        if (!empty($prop['ref_client'])) {
            print ' <span class="opacitymedium">('.dol_escape_htmltag($prop['ref_client']).')</span>';
        }
        if (!empty($prop['statut_html'])) {
            print ' — '.$prop['statut_html'];
        }
        print ' — <strong>'.price($prop['total_ht']).' € HT</strong>';
        print '</div>';

        if ($can_write) {
            print '<div style="display:flex; align-items:center; gap:6px;">';
            print '<span class="opacitymedium small">'.$langs->trans('AssignWholeQuote').' :</span>';
            print $form->selectarray('bulk_propal_'.$pid, $tasks_options, 0, 0, 0, 0, 'data-propal-id="'.$pid.'"', 0, 0, 0, '', 'flat minwidth200 ac-bulk-propal-select');
            print '</div>';
        }
        print '</div>';

        print '<div>';
        print '<table class="noborder centpercent ac-propal-table" data-propal-id="'.$pid.'" style="margin-bottom:0; width:100%; table-layout:fixed; border-collapse:separate; border-spacing:0;">';
        print '<colgroup>';
        print '<col style="width:auto;">';
        print '<col style="width:70px;">';
        print '<col style="width:95px;">';
        print '<col style="width:105px;">';
        print '<col style="width:270px;">';
        print '</colgroup>';
        print '<thead style="position:sticky; top:48px; z-index:10; background-color:#f4f5f7; box-shadow:0 1px 2px rgba(0,0,0,0.08);">';
        print '<tr class="liste_titre">';
        print '<th style="background-color:#f4f5f7;">'.$langs->trans('DescriptionSection').'</th>';
        print '<th class="right" style="background-color:#f4f5f7;">'.$langs->trans('Qty').'</th>';
        print '<th class="right" style="background-color:#f4f5f7;">'.$langs->trans('UnitPriceHT').'</th>';
        print '<th class="right" style="background-color:#f4f5f7;">'.$langs->trans('TotalHT').'</th>';
        print '<th style="background-color:#f4f5f7;">'.$langs->trans('TargetProjectTask').'</th>';
        print '</tr>';
        print '</thead><tbody>';

        $current_section_id = 0;
        foreach ($prop['lines'] as $l) {
            $lid         = (int) $l['propaldet_id'];
            $lvl         = min(5, max(0, (int) ($l['level'] ?? 0)));
            $indent_px   = $lvl * 16;
            $is_title    = !empty($l['is_title']);
            $is_subtotal = !empty($l['is_subtotal']);
            $is_text     = !empty($l['is_text']);
            $fk_prod     = (int) ($l['fk_product'] ?? 0);

            if ($is_title) {
                $current_section_id = $lid;
                $bg_color = ($lvl === 0) ? '#e8eef5' : '#f2f5f9';
                print '<tr class="oddeven" style="background-color:'.$bg_color.'; font-weight:bold;">';
                print '<td colspan="4" style="padding-left:'.(8 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td>';
                if ($can_write) {
                    print $form->selectarray('bulk_sec_'.$lid, $tasks_options, 0, 0, 0, 0, 'data-section-id="'.$lid.'" data-section-level="'.$lvl.'" style="width:100%; max-width:255px;"', 0, 0, 0, '', 'flat ac-bulk-section-select');
                }
                print '</td></tr>';
                continue;
            }

            if ($is_subtotal) {
                print '<tr class="oddeven" style="background-color:#f9f9f9; font-style:italic; color:#555;">';
                print '<td colspan="3" style="padding-left:'.(8 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td class="right nowraponall"><strong>'.price($l['total_ht']).' €</strong></td>';
                print '<td></td>';
                print '</tr>';
                continue;
            }

            if ($is_text) {
                print '<tr class="oddeven" style="color:#555; font-style:italic;">';
                print '<td colspan="4" style="padding-left:'.(12 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td></td>';
                print '</tr>';
                continue;
            }

            $desc_html  = !empty($l['description']) ? dol_htmlentitiesbr($l['description']) : dol_escape_htmltag((string) ($l['prod_label'] ?? ''));
            $label_line = '<div><strong>'.$desc_html.'</strong></div>';
            if ($fk_prod > 0 && (!empty($l['prod_ref']) || !empty($l['prod_label']))) {
                $prod_info   = trim(dol_escape_htmltag($l['prod_ref']).' - '.dol_escape_htmltag($l['prod_label']), ' -');
                $label_line .= '<div class="small opacitymedium" style="margin-top:2px;">'.$prod_info.'</div>';
            }

            print '<tr class="oddeven" data-parent-section="'.$current_section_id.'" data-line-level="'.$lvl.'">';
            print '<td style="padding-left:'.(12 + $indent_px).'px; white-space:normal; word-break:break-word;">'.$label_line.'</td>';
            print '<td class="right nowraponall">'.price($l['qty']).'</td>';
            print '<td class="right nowraponall">'.price($l['subprice']).' €</td>';
            print '<td class="right nowraponall"><strong>'.price($l['total_ht']).' €</strong></td>';
            print '<td>';
            if ($can_write) {
                print $form->selectarray('linktask['.$lid.']', $tasks_options, (int) $l['current_linktask'], 0, 0, 0, 'style="width:100%; max-width:255px;"', 0, 0, 0, '', 'flat ac-line-task-select');
            } else {
                print dol_escape_htmltag($tasks_options[(int) $l['current_linktask']] ?? '-');
            }
            print '</td></tr>';
        }
        print '</tbody></table></div>';
    }

    if ($can_write) {
        print '<div class="center" style="margin-top:14px;"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('SaveLinksButton')).'"></div>';
    }
    print '</form>';
}

llxFooter();
$db->close();
