<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

// En-tête des droits (remplace les lignes 13-22) :
if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("projects", "propal", "companies", "products", "analysechantier@analysechantier"));

$id              = GETPOSTINT('id');
$ref             = GETPOST('ref', 'alpha');
$action          = GETPOST('action', 'aZ09');
$can_write       = $user->hasRight('analysechantier', 'project', 'write');
$can_create_task = ($user->admin || $user->hasRight('projet', 'creer'));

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

if ($action === 'create_task' && $can_create_task) {
    $task_label = trim(GETPOST('new_task_label', 'alphanohtml'));
    $task_ref   = trim(GETPOST('new_task_ref', 'alpha'));
    $date_start = dol_mktime(0, 0, 0, GETPOSTINT('task_startmonth'), GETPOSTINT('task_startday'), GETPOSTINT('task_startyear'));
    $date_end   = dol_mktime(23, 59, 59, GETPOSTINT('task_endmonth'), GETPOSTINT('task_endday'), GETPOSTINT('task_endyear'));

    if ($task_label !== '') {
        $newtask = new Task($db);
        if ($task_ref === '') {
            $defaultref = '';
            $objref     = getDolGlobalString('PROJECT_TASK_ADDON', 'mod_task_simple');
            if ($objref !== '' && is_readable(DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$objref.'.php')) {
                require_once DOL_DOCUMENT_ROOT.'/core/modules/project/task/'.$objref.'.php';
                $modTask = new $objref();
                if (is_object($modTask)) {
                    $defaultref = $modTask->getNextValue($object->thirdparty, $newtask);
                }
            }
            $task_ref = ($defaultref !== '' && (int) $defaultref >= 0) ? $defaultref : ('TK'.dol_print_date(dol_now(), '%y%m%d%H%M%S'));
        }
        $newtask->fk_project = (int) $object->id;
        $newtask->ref        = $task_ref;
        $newtask->label      = $task_label;
        $newtask->date_start = $date_start ?: null;
        $newtask->date_end   = $date_end ?: null;
        $newtask->fk_statut  = 1;

        if ($newtask->create($user) > 0) {
            setEventMessages($langs->trans('TaskCreatedSuccess', $newtask->ref.' - '.$newtask->label), null, 'mesgs');
        } else {
            setEventMessages($newtask->error, $newtask->errors, 'errors');
        }
    }
    header("Location: ".$_SERVER['PHP_SELF']."?id=".$object->id);
    exit;
}

if ($action === 'save_links' && $can_write) {
    $links_task = GETPOST('linktask', 'array');
    $links_st   = GETPOST('linksoustraitance', 'array');
    $u1         = $analyse->dispatch->saveExtrafieldColumn('propaldet', 'linktask', $links_task, true);
    $u2         = $analyse->dispatch->saveExtrafieldColumn('propaldet', 'linksoustraitance', $links_st, false);
    $u3         = ($user->hasRight('facture', 'creer') && GETPOSTISSET('fac_linktask'))
        ? $analyse->saveExtrafieldLinks('facturedet', GETPOST('fac_linktask', 'array'), true)
        : 0;
    setEventMessages($langs->trans('LinksSavedCount', max($u1, $u2) + $u3), null, 'mesgs');
    header("Location: ".$_SERVER['PHP_SELF']."?id=".$object->id);
    exit;
}

$arrayofjs = array('/custom/analysechantier/js/devis_tache_st.js');
llxHeader('', $langs->trans('TabDevisTachesSt').' - '.$object->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($object);
print dol_get_fiche_head($head, 'devis_tache_st', $langs->trans("Project"), -1, ($object->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div>';
print dol_get_fiche_end();

$tasks_options     = $analyse->getProjectTasksOptions($object->id, $langs->trans('SelectTaskPlaceholder'));
$st_options        = $analyse->dispatch->getSoustraitanceProductsOptions($langs->trans('SelectStProductPlaceholder'));
$propals           = $analyse->getPropalLinesByProject($object->id);
$orphans_proj      = $analyse->getOrphanLines((int) $object->id);
$orphan_facs       = $orphans_proj['fac'] ?? array();
$to_assign_proj    = $orphans_proj['fac_to_assign'][0] ?? null;
$can_edit_fac      = ($can_write && $user->hasRight('facture', 'creer'));
$has_any_form_data = (!empty($propals) || !empty($orphan_facs));

if (!empty($to_assign_proj)) {
    $devis_str = !empty($to_assign_proj['devis']) ? implode(', ', array_map('dol_escape_htmltag', $to_assign_proj['devis'])) : '-';
    print '<div class="fichecenter" style="margin-bottom:14px; padding:10px 12px; background:#f0f6fc; border:1px solid #b6d4fe; border-left:4px solid #0d6efd; border-radius:4px;">';
    print '<div style="color:#084298; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">';
    print '<div><span class="fas fa-info-circle paddingright"></span><strong>Devis à affecter aux tâches : '.$devis_str.'</strong> — '.$to_assign_proj['nb_lignes'].' ligne(s) de facture (<strong>'.price((float) $to_assign_proj['total_ht']).' € HT</strong>) sont en attente d\'affectation ci-dessous.</div>';
    print '<span class="badge badge-status1"><span class="fas fa-tasks paddingright"></span>À affecter</span>';
    print '</div></div>';
}

if ($has_any_form_data) {
    print '<form id="ac-save-links-form" method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'" style="padding-bottom:54px;">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';
}

if (!empty($orphan_facs)) {
    print '<div class="fichecenter" style="margin-bottom:18px; padding:10px 12px; background:#fff8f6; border:1px solid #e6b0aa; border-left:4px solid #b30000; border-radius:4px;">';
    print '<div class="titre" style="color:#8f0000; margin-bottom:6px;"><span class="fas fa-exclamation-triangle paddingright"></span><strong>Lignes de factures clients orphelines (sans devis correspondant) ('.count($orphan_facs).')</strong></div>';
    print '<div class="opacitymedium small" style="margin-bottom:8px;">Ces lignes de factures clients du projet ne correspondent à aucune ligne de devis. Affectez-les directement à une tâche (ou <em>Hors tâche</em>) puis cliquez sur Enregistrer.</div>';
    print '<div class="div-table-responsive-no-min">';
    print '<table class="noborder centpercent" style="margin-bottom:0; background:#ffffff;">';
    print '<tr class="liste_titre"><th>'.$langs->trans('Bill').'</th><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('AccountCol').'</th><th>'.$langs->trans('Description').'</th><th class="right">'.$langs->trans('TotalHT').'</th><th>'.$langs->trans('TargetProjectTask').'</th></tr>';
    foreach ($orphan_facs as $of) {
        $fac_url = DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $of->fac);
        print '<tr class="oddeven">';
        print '<td class="nowraponall"><a href="'.$fac_url.'" target="_blank"><strong>'.dol_escape_htmltag((string) $of->fac_ref).'</strong></a></td>';
        print '<td class="nowraponall">'.dol_print_date($db->jdate($of->datef), 'day').'</td>';
        print '<td><code>'.dol_escape_htmltag((string) $of->account_number).'</code></td>';
        print '<td style="white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr(dol_trunc((string) $of->description, 140)).'</td>';
        print '<td class="right nowraponall"><strong>'.price((float) ($of->net_ht ?? $of->total_ht)).' €</strong></td>';
        print '<td>';
        if ($can_edit_fac) {
            print $form->selectarray('fac_linktask['.((int) $of->facdet).']', $tasks_options, 0, 0, 0, 0, '', 0, 0, 0, '', 'flat widthcentpercentminusx');
        } else {
            print '<span class="opacitymedium">-</span>';
        }
        print '</td></tr>';
    }
    print '</table></div></div>';
}

print load_fiche_titre($langs->trans('DevisTachesStTitle'), '', 'propal');
if (empty($propals)) {
    print '<div class="opacitymedium">'.$langs->trans('NoQuoteForProjectTier').'</div>';
} else {
    $first_block = true;

    foreach ($propals as $pid => $prop) {
        $margin_top  = $first_block ? '4px' : '22px';
        $first_block = false;

        print '<div class="ac-quote-wrapper" data-propal-id="'.$pid.'" style="margin-top:'.$margin_top.';">';

        // Bandeau complet du devis sticky en entier
        print '<div class="ac-quote-sticky-head" data-propal-id="'.$pid.'" style="background:#ffffff; border-bottom:1px solid #ccc; padding-top:6px;">';
        print '<div style="margin-bottom:6px;">';
        print '<a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$pid.'" target="_blank"><strong>'.dol_escape_htmltag($prop['ref']).'</strong></a>';
        if (!empty($prop['ref_client'])) {
            print ' <span class="opacitymedium">('.dol_escape_htmltag($prop['ref_client']).')</span>';
        }
        if (!empty($prop['statut_html'])) {
            print ' — '.$prop['statut_html'];
        }
        print ' — <strong>'.price($prop['total_ht']).' € HT</strong>';
        print '</div>';

        print '<table class="noborder centpercent ac-propal-head-table" style="margin-bottom:0; width:100%; table-layout:fixed;">';
        print '<colgroup>';
        print '<col style="width:36%;">';
        print '<col style="width:6%;">';
        print '<col style="width:9%;">';
        print '<col style="width:9%;">';
        print '<col style="width:20%;">';
        print '<col style="width:20%;">';
        print '</colgroup>';
        print '<thead>';
        if ($can_write) {
            print '<tr class="oddeven" style="background:#f8f9fa;">';
            print '<td colspan="4" class="right opacitymedium small" style="padding:5px 10px;"><strong>'.$langs->trans('AssignWholeQuote').' / '.$langs->trans('AssignWholeQuoteSt').' :</strong></td>';
            print '<td style="padding:4px 6px;">'.$form->selectarray('bulk_propal_'.$pid, $tasks_options, 0, 0, 0, 0, 'data-propal-id="'.$pid.'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-bulk-propal-select').'</td>';
            print '<td style="padding:4px 6px;">'.$form->selectarray('bulk_propal_st_'.$pid, $st_options, 0, 0, 0, 0, 'data-propal-id="'.$pid.'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-bulk-propal-st-select').'</td>';
            print '</tr>';
        }
        print '<tr class="liste_titre">';
        print '<th>'.$langs->trans('DescriptionSection').'</th>';
        print '<th class="right">'.$langs->trans('Qty').'</th>';
        print '<th class="right">'.$langs->trans('UnitPriceHT').'</th>';
        print '<th class="right">'.$langs->trans('TotalHT').'</th>';
        print '<th>'.$langs->trans('TargetProjectTask').'</th>';
        print '<th>'.$langs->trans('TargetSoustraitanceCol').'</th>';
        print '</tr></thead></table>';
        print '</div>';

        // Corps du tableau du devis
        print '<table class="noborder centpercent ac-propal-table" data-propal-id="'.$pid.'" style="margin-bottom:0; width:100%; table-layout:fixed;">';
        print '<colgroup>';
        print '<col style="width:36%;">';
        print '<col style="width:6%;">';
        print '<col style="width:9%;">';
        print '<col style="width:9%;">';
        print '<col style="width:20%;">';
        print '<col style="width:20%;">';
        print '</colgroup>';
        print '<tbody>';

        $current_section_id = 0;
        foreach ($prop['lines'] as $l) {
            $lid         = (int) $l['propaldet_id'];
            $lvl         = min(5, max(0, (int) ($l['level'] ?? 0)));
            $indent_px   = $lvl * 14;
            $is_title    = !empty($l['is_title']);
            $is_subtotal = !empty($l['is_subtotal']);
            $is_text     = !empty($l['is_text']);
            $fk_prod     = (int) ($l['fk_product'] ?? 0);

            if ($is_title) {
                $current_section_id = $lid;
                $bg_color = ($lvl === 0) ? '#dbe6f2' : '#eef3f9';
                print '<tr class="ac-section-title-row" data-section-id="'.$lid.'" data-section-level="'.$lvl.'" style="font-weight:bold;">';
                print '<td colspan="4" style="background-color:'.$bg_color.' !important; padding-left:'.(8 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td style="background-color:'.$bg_color.' !important;">';
                if ($can_write) {
                    print $form->selectarray('bulk_sec_'.$lid, $tasks_options, 0, 0, 0, 0, 'data-section-id="'.$lid.'" data-section-level="'.$lvl.'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-bulk-section-select');
                }
                print '</td>';
                print '<td style="background-color:'.$bg_color.' !important;">';
                if ($can_write) {
                    print $form->selectarray('bulk_sec_st_'.$lid, $st_options, 0, 0, 0, 0, 'data-section-id="'.$lid.'" data-section-level="'.$lvl.'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-bulk-section-st-select');
                }
                print '</td></tr>';
                continue;
            }

            if ($is_subtotal) {
                print '<tr style="font-style:italic; color:#444;">';
                print '<td colspan="3" style="background-color:#f4f4f4 !important; padding-left:'.(8 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td class="right nowraponall" style="background-color:#f4f4f4 !important;"><strong>'.price($l['total_ht']).' €</strong></td>';
                print '<td style="background-color:#f4f4f4 !important;"></td>';
                print '<td style="background-color:#f4f4f4 !important;"></td>';
                print '</tr>';
                continue;
            }

            if ($is_text) {
                print '<tr class="oddeven" style="color:#555; font-style:italic;">';
                print '<td colspan="4" style="padding-left:'.(12 + $indent_px).'px; white-space:normal; word-break:break-word;">'.dol_htmlentitiesbr($l['title_text']).'</td>';
                print '<td></td>';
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
                print $form->selectarray('linktask['.$lid.']', $tasks_options, (int) $l['current_linktask'], 0, 0, 0, '', 0, 0, 0, '', 'flat widthcentpercentminusx ac-line-task-select');
            } else {
                print dol_escape_htmltag($tasks_options[(int) $l['current_linktask']] ?? '-');
            }
            print '</td>';
            print '<td>';
            if ($can_write) {
                print $form->selectarray('linksoustraitance['.$lid.']', $st_options, (int) ($l['current_linksoustraitance'] ?? 0), 0, 0, 0, '', 0, 0, 0, '', 'flat widthcentpercentminusx ac-line-st-select');
            } else {
                print dol_escape_htmltag($st_options[(int) ($l['current_linksoustraitance'] ?? 0)] ?? '-');
            }
            print '</td></tr>';
        }
        print '</tbody></table></div>';
    }

    print '</form>';
}

$show_save_btn = ($can_write && $has_any_form_data);
if ($can_create_task || $show_save_btn) {
    print '<div style="position:fixed; bottom:14px; right:18px; z-index:200; display:flex; align-items:center; gap:10px;">';
    if ($can_create_task) {
        print '<button type="button" id="ac-toggle-quicktask-btn" class="button" style="background:#b30000 !important; border-color:#8f0000 !important; color:#ffffff !important; box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 16px;">';
        print '<span class="fas fa-plus-circle paddingright"></span>'.$langs->trans('QuickCreateTaskTitle');
        print '</button>';
    }
    if ($show_save_btn) {
        print '<button type="submit" form="ac-save-links-form" class="button" style="background:#b30000 !important; border-color:#8f0000 !important; color:#ffffff !important; box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 18px;">';
        print '<span class="fas fa-save paddingright"></span>'.dol_escape_htmltag($langs->trans('SaveLinksButton'));
        print '</button>';
    }
    print '</div>';
}

if ($can_create_task) {
    $def_start = dol_now();
    $def_end   = dol_time_plus_duree($def_start, 1, 'm');

    print '<div id="ac-quicktask-drawer" style="display:none; position:fixed; bottom:58px; right:18px; z-index:201; width:380px; max-width:92vw; background:#ffffff; border:1px solid #c5cdd6; border-radius:6px; box-shadow:0 6px 20px rgba(0,0,0,0.22); padding:14px;">';
    print '<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; border-bottom:1px solid #eee; padding-bottom:6px;">';
    print '<strong><span class="fas fa-plus-circle paddingright"></span>'.$langs->trans('QuickCreateTaskTitle').'</strong>';
    print '<button type="button" id="ac-close-quicktask-btn" style="background:none; border:none; font-size:18px; line-height:1; cursor:pointer; color:#666;">&times;</button>';
    print '</div>';

    print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="create_task">';

    print '<div style="margin-bottom:8px;">';
    print '<input type="text" name="new_task_ref" class="flat" style="width:100%; box-sizing:border-box;" placeholder="'.dol_escape_htmltag($langs->trans('NewTaskRefOptional')).'">';
    print '</div>';

    print '<div style="margin-bottom:10px;">';
    print '<input type="text" name="new_task_label" class="flat" style="width:100%; box-sizing:border-box;" required placeholder="'.dol_escape_htmltag($langs->trans('NewTaskLabelPlaceholder')).'">';
    print '</div>';

    print '<div style="margin-bottom:8px; display:flex; align-items:center; justify-content:space-between; gap:6px;">';
    print '<span class="small opacitymedium">'.$langs->trans('DateStart').' :</span>';
    print '<div>'.$form->selectDate($def_start, 'task_start', 0, 0, 1, '', 1, 1).'</div>';
    print '</div>';

    print '<div style="margin-bottom:12px; display:flex; align-items:center; justify-content:space-between; gap:6px;">';
    print '<span class="small opacitymedium">'.$langs->trans('DateEnd').' :</span>';
    print '<div>'.$form->selectDate($def_end, 'task_end', 0, 0, 1, '', 1, 1).'</div>';
    print '</div>';

    print '<div class="right">';
    print '<input type="submit" class="button small" style="background:#b30000 !important; border-color:#8f0000 !important; color:#ffffff !important;" value="'.dol_escape_htmltag($langs->trans('CreateTaskButton')).'">';
    print '</div>';

    print '</form>';
    print '</div>';
}

llxFooter();
$db->close();
