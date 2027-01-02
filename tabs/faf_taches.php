<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

// En-tête des droits (remplace les lignes 14-25) :
if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "suppliers", "projects", "accountancy", "analysechantier@analysechantier"));

$id              = GETPOSTINT('id');
$ref             = GETPOST('ref', 'alpha');
$action          = GETPOST('action', 'aZ09');
$socid_filter    = GETPOSTINT('socid_filter');
$only_unassigned = GETPOSTINT('only_unassigned');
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

$filter_qs = ($socid_filter > 0 ? "&socid_filter=".$socid_filter : "")
           . ($only_unassigned > 0 ? "&only_unassigned=1" : "");

if ($action === 'create_task' && $can_write) {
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
    header("Location: ".$_SERVER['PHP_SELF']."?id=".$object->id.$filter_qs);
    exit;
}

if ($action === 'save_links' && $can_write && GETPOSTISSET('linktask')) {
    $saved = $analyse->saveExtrafieldLinks('facture_fourn_det', GETPOST('linktask', 'array'), false);
    setEventMessages($langs->trans('LinksSavedCount', $saved), null, 'mesgs');
    header("Location: ".$_SERVER['PHP_SELF']."?id=".$object->id.$filter_qs);
    exit;
}

$arrayofjs = array('/custom/analysechantier/js/faf_tache.js');
llxHeader('', $langs->trans("AchatsEtTaches").' - '.$object->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($object);
print dol_get_fiche_head($head, 'faf_taches', $langs->trans("Project"), -1, ($object->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div>';
print dol_get_fiche_end();

$tasks_options = $analyse->getProjectTasksOptions($object->id, $langs->trans('SelectTaskPlaceholder'));
unset($tasks_options[-1]);

$raw_lines         = $analyse->getFafLinesByProject($object->id);
$suppliers_options = array();
$invoices          = array();
foreach ($raw_lines as $l) {
    $fid = (int) $l->faf_id;
    if (!isset($invoices[$fid])) {
        $faf_obj     = new FactureFournisseur($db);
        $statut_html = '';
        $soc_id      = 0;
        $soc_nom     = '';
        if ($faf_obj->fetch($fid) > 0) {
            $statut_html = $faf_obj->getLibStatut(2);
            $soc_id      = (int) $faf_obj->socid;
            $faf_obj->fetch_thirdparty();
            if (is_object($faf_obj->thirdparty)) {
                $soc_nom = (string) $faf_obj->thirdparty->name;
                if ($soc_id > 0 && $soc_nom !== '') {
                    $suppliers_options[$soc_id] = $soc_nom;
                }
            }
        }
        $invoices[$fid] = array(
            'id'          => $fid,
            'ref'         => (string) $l->faf_ref,
            'datef'       => $l->datef,
            'soc_id'      => $soc_id,
            'soc_nom'     => $soc_nom,
            'statut_html' => $statut_html,
            'total_ht'    => 0.0,
            'lines'       => array(),
        );
    }
    $invoices[$fid]['total_ht'] += (float) $l->total_ht;
    $invoices[$fid]['lines'][]   = $l;
}

asort($suppliers_options);
$suppliers_options = array(0 => $langs->trans('AllSuppliers')) + $suppliers_options;

if ($socid_filter > 0) {
    $invoices = array_filter($invoices, static fn(array $inv): bool => ((int) $inv['soc_id']) === $socid_filter);
}
if ($only_unassigned > 0) {
    foreach ($invoices as $fid => &$inv) {
        $inv['lines'] = array_values(array_filter($inv['lines'], static fn(object $l): bool => ((int) $l->raw_linktask) <= 0 && ((int) ($l->is_frais_generaux ?? 0)) !== 1));
    }
    unset($inv);
    $invoices = array_filter($invoices, static fn(array $inv): bool => !empty($inv['lines']));
}
print load_fiche_titre($langs->trans("DispatchPurchasesTitle"), '', 'supplier_invoice');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans("DispatchPurchasesHelp").'</div>';

// Barre de filtres : Fournisseur + Toutes / Non affectées uniquement
$assign_filter_options = array(
    0 => $langs->trans('FilterShowAllLines'),
    1 => $langs->trans('FilterOnlyNotAffected'),
);

print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'" style="margin-bottom:12px;">';
print '<input type="hidden" name="id" value="'.((int) $object->id).'">';
print '<div class="fichecenter" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px;">';
print '<span><strong>'.$langs->trans("Supplier").' :</strong></span>';
print $form->selectarray('socid_filter', $suppliers_options, $socid_filter, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'flat minwidth250');
print '<span class="marginleftonly"><strong>'.$langs->trans("Status").' :</strong></span>';
print $form->selectarray('only_unassigned', $assign_filter_options, $only_unassigned, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'flat minwidth200');
if ($socid_filter > 0 || $only_unassigned > 0) {
    print '<a class="button small" href="'.$_SERVER["PHP_SELF"].'?id='.((int) $object->id).'">'.$langs->trans("ResetFilter").'</a>';
}
print '</div>';
print '</form>';

if (empty($invoices)) {
    print '<div class="opacitymedium">'.$langs->trans("NoPurchaseLinesOnProject").'</div>';
} else {
    print '<form id="ac-save-faf-links-form" method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$object->id.'" style="padding-bottom:54px;">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';
    print '<input type="hidden" name="socid_filter" value="'.((int) $socid_filter).'">';
    print '<input type="hidden" name="only_unassigned" value="'.((int) $only_unassigned).'">';

    $first_block = true;

    foreach ($invoices as $fid => $inv) {
        $margin_top  = $first_block ? '4px' : '22px';
        $first_block = false;
        $faf_url     = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid;

        print '<div class="ac-faf-wrapper" data-faf-id="'.$fid.'" style="margin-top:'.$margin_top.';">';

        // Bandeau complet de la facture fournisseur sticky en entier
        print '<div class="ac-faf-sticky-head" data-faf-id="'.$fid.'" style="background:#ffffff; border-bottom:1px solid #ccc; padding-top:6px;">';
        print '<div style="margin-bottom:6px;">';
        print '<a href="'.$faf_url.'" target="_blank"><strong>'.dol_escape_htmltag($inv['ref']).'</strong></a>';
        if (!empty($inv['soc_nom'])) {
            print ' — <strong>'.dol_escape_htmltag($inv['soc_nom']).'</strong>';
        }
        print ' <span class="opacitymedium">('.dol_print_date($db->jdate($inv['datef']), 'day').')</span>';
        if (!empty($inv['statut_html'])) {
            print ' — '.$inv['statut_html'];
        }
        print ' — <strong>'.price($inv['total_ht']).' € HT</strong>';
        print '</div>';

        print '<table class="noborder centpercent ac-faf-head-table" style="margin-bottom:0; width:100%; table-layout:fixed;">';
        print '<colgroup>';
        print '<col style="width:11%;">';
        print '<col style="width:51%;">';
        print '<col style="width:12%;">';
        print '<col style="width:26%;">';
        print '</colgroup>';
        print '<thead>';
        if ($can_write) {
            print '<tr class="oddeven" style="background:#f8f9fa;">';
            print '<td colspan="3" class="right opacitymedium small" style="padding:5px 10px;"><strong>'.$langs->trans('AssignWholeInvoice').' :</strong></td>';
            print '<td style="padding:4px 6px;">'.$form->selectarray('bulk_faf_'.$fid, $tasks_options, 0, 0, 0, 0, 'data-faf-id="'.$fid.'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-bulk-faf-select').'</td>';
            print '</tr>';
        }
        print '<tr class="liste_titre">';
        print '<th>'.$langs->trans("AccountCol").'</th>';
        print '<th>'.$langs->trans("Description").'</th>';
        print '<th class="right">'.$langs->trans("TotalHT").'</th>';
        print '<th>'.$langs->trans("TargetTaskCol").'</th>';
        print '</tr></thead></table>';
        print '</div>';

        // Corps du tableau des lignes de la facture fournisseur
        print '<table class="noborder centpercent ac-faf-table" data-faf-id="'.$fid.'" style="margin-bottom:0; width:100%; table-layout:fixed;">';
        print '<colgroup>';
        print '<col style="width:11%;">';
        print '<col style="width:51%;">';
        print '<col style="width:12%;">';
        print '<col style="width:26%;">';
        print '</colgroup>';
        print '<tbody>';

        foreach ($inv['lines'] as $l) {
            $lid     = (int) $l->fafdet_id;
            $cur_tid = (int) $l->raw_linktask;
            $is_fg   = ((int) ($l->is_frais_generaux ?? 0) === 1);

            $desc_html  = !empty($l->description) ? dol_htmlentitiesbr($l->description) : dol_escape_htmltag((string) ($l->prod_label ?? ''));
            $label_line = '<div><strong>'.$desc_html.'</strong></div>';
            if (!empty($l->prod_ref) || !empty($l->prod_label) || $is_fg) {
                $prod_info   = trim(dol_escape_htmltag((string) ($l->prod_ref ?? '')).' - '.dol_escape_htmltag((string) ($l->prod_label ?? '')), ' -');
                $fg_badge    = $is_fg ? '<span class="badge badge-status5 marginrightonly" title="Produit/service classé en Frais généraux"><span class="fas fa-building paddingright"></span>Frais généraux</span>' : '';
                $label_line .= '<div class="small opacitymedium" style="margin-top:2px;">'.$fg_badge.$prod_info.'</div>';
            }

            $line_opts = $is_fg
                ? (array(0 => '— Frais généraux (hors tâche) —') + array_slice($tasks_options, 1, null, true))
                : $tasks_options;

            print '<tr class="oddeven"'.($is_fg ? ' style="background-color:#f8f6fc;"' : '').'>';
            print '<td class="nowraponall"><code>'.dol_escape_htmltag((string) $l->account_number).'</code></td>';
            print '<td style="white-space:normal; word-break:break-word;">'.$label_line.'</td>';
            print '<td class="right nowraponall"><strong>'.price($l->total_ht).' €</strong></td>';
            print '<td>';
            if ($can_write) {
                print $form->selectarray('linktask['.$lid.']', $line_opts, $cur_tid, 0, 0, 0, 'data-is-fg="'.($is_fg ? '1' : '0').'"', 0, 0, 0, '', 'flat widthcentpercentminusx ac-line-task-select');
            } else {
                print dol_escape_htmltag($line_opts[$cur_tid] ?? '-');
            }
            print '</td>';
            print '</tr>';
        }

        print '</tbody></table></div>';
    }

    print '</form>';
}

if ($can_create_task) {
    $def_start = dol_now();
    $def_end   = dol_time_plus_duree($def_start, 1, 'm');

    print '<div style="position:fixed; bottom:14px; right:18px; z-index:200; display:flex; align-items:center; gap:10px;">';
    print '<button type="button" id="ac-toggle-quicktask-btn" class="button" style="background:#b30000 !important; border-color:#8f0000 !important; color:#ffffff !important; box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 16px;">';
    print '<span class="fas fa-plus-circle paddingright"></span>'.$langs->trans('QuickCreateTaskTitle');
    print '</button>';
    if (!empty($invoices)) {
        print '<button type="submit" form="ac-save-faf-links-form" class="button button-save" style="box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 18px;">';
        print '<span class="fas fa-save paddingright"></span>'.dol_escape_htmltag($langs->trans('SaveLinksButton'));
        print '</button>';
    }
    print '</div>';

    print '<div id="ac-quicktask-drawer" style="display:none; position:fixed; bottom:58px; right:18px; z-index:201; width:380px; max-width:92vw; background:#ffffff; border:1px solid #c5cdd6; border-radius:6px; box-shadow:0 6px 20px rgba(0,0,0,0.22); padding:14px;">';
    print '<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; border-bottom:1px solid #eee; padding-bottom:6px;">';
    print '<strong><span class="fas fa-plus-circle paddingright"></span>'.$langs->trans('QuickCreateTaskTitle').'</strong>';
    print '<button type="button" id="ac-close-quicktask-btn" style="background:none; border:none; font-size:18px; line-height:1; cursor:pointer; color:#666;">&times;</button>';
    print '</div>';

    print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="create_task">';
    print '<input type="hidden" name="socid_filter" value="'.((int) $socid_filter).'">';
    print '<input type="hidden" name="only_unassigned" value="'.((int) $only_unassigned).'">';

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

