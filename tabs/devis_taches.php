<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}
$can_write = $user->hasRight('analysechantier', 'project', 'write');

$langs->loadLangs(array("propal", "projects", "bills", "analysechantier@analysechantier"));

$id     = GETPOSTINT('id');
$ref    = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) { accessforbidden('Project not found'); }
    $id = (int) $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form    = new Form($db);
$analyse = new AnalyseChantier($db);

// Action 1 : Création d'une tâche à la volée (Nom, Description, Dates début/fin)
if ($action === 'create_task' && $can_write) {
    $t_label = GETPOST('task_label', 'alphanohtml');
    $t_desc  = GETPOST('task_description', 'restricthtml');
    $d_start = GETPOSTISSET('task_datestartyear') && GETPOSTINT('task_datestartyear') > 0
        ? dol_mktime(0, 0, 0, GETPOSTINT('task_datestartmonth'), GETPOSTINT('task_datestartday'), GETPOSTINT('task_datestartyear'))
        : null;
    $d_end   = GETPOSTISSET('task_dateendyear') && GETPOSTINT('task_dateendyear') > 0
        ? dol_mktime(23, 59, 59, GETPOSTINT('task_dateendmonth'), GETPOSTINT('task_dateendday'), GETPOSTINT('task_dateendyear'))
        : null;

    if (trim($t_label) === '') {
        setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesnoconv("Label")), null, 'errors');
    } else {
        $new_tid = $analyse->dispatch->createQuickProjectTask($id, $t_label, $t_desc, $d_start, $d_end);
        if ($new_tid > 0) {
            setEventMessages($langs->trans("TaskCreated"), null, 'mesgs');
        } else {
            setEventMessages($langs->trans("Error"), null, 'errors');
        }
    }
}

// Action 2 : Sauvegarde de la ventilation des lignes de devis vers les tâches
if ($action === 'save_links' && $can_write && GETPOSTISSET('linktask')) {
    $saved = $analyse->saveExtrafieldLinks('propaldet', GETPOST('linktask', 'array'), false);
    setEventMessages($saved.' '.$langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
}

$raw_lines     = $analyse->getPropalLinesByProject($id);
$tasks_options = $analyse->getProjectTasksOptions($id, '-- '.$langs->trans("None").' --');

// Regroupement par Devis
$propals_grouped = array();
foreach ($raw_lines as $l) {
    $pid_p = (int) $l->propal_id;
    if (!isset($propals_grouped[$pid_p])) {
        $p_obj           = new Propal($db);
        $p_obj->id       = $pid_p;
        $p_obj->ref      = $l->propal_ref;
        $p_obj->statut   = (int) $l->propal_statut;
        $p_obj->total_ht = (float) $l->propal_total_ht;
        $propals_grouped[$pid_p] = array(
            'propal'     => $p_obj,
            'ref_client' => $l->propal_ref_client,
            'lines'      => array(),
        );
    }
    $propals_grouped[$pid_p]['lines'][] = $l;
}

$arrayofjs = array('/analysechantier/js/devis_taches.js');
llxHeader('', $langs->trans("DevisEtTaches").' - '.$project->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'devis_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';
$btn_quick = '';
if ($can_write) {
    $btn_quick = '<a href="#" id="ac-toggle-quick-task" class="butAction">+ Créer une tâche à la volée</a>';
}
print load_fiche_titre($langs->trans("DispatchQuotesTitle"), $btn_quick, 'propal');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans("DispatchQuotesHelp").'</div>';

// Formulaire dépliable de création rapide de tâche (Nom, Description, Dates début et fin)
if ($can_write) {
    print '<div id="ac-quick-task-box" style="display:none; background:#f8f9fa; border:1px solid #ccc; border-radius:4px; padding:12px; margin-bottom:15px;">';
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="create_task">';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre"><th colspan="4">Nouvelle tâche sur le chantier</th></tr>';
    print '<tr class="oddeven">';
    print '<td class="titlefield"><strong>'.$langs->trans("Label").' *</strong></td>';
    print '<td><input type="text" name="task_label" class="flat minwidth300" required placeholder="Nom de la tâche..."></td>';
    print '<td><strong>'.$langs->trans("DateStart").'</strong></td>';
    print '<td>'.$form->selectDate(-1, 'task_datestart', 0, 0, 1, '', 1, 1).'</td>';
    print '</tr>';
    print '<tr class="oddeven">';
    print '<td><strong>'.$langs->trans("Description").'</strong></td>';
    print '<td><textarea name="task_description" rows="2" class="flat centpercent" placeholder="Description détaillée de la tâche..."></textarea></td>';
    print '<td><strong>'.$langs->trans("DateEnd").'</strong></td>';
    print '<td>'.$form->selectDate(-1, 'task_dateend', 0, 0, 1, '', 1, 1).'</td>';
    print '</tr>';
    print '</table>';
    print '<div class="center" style="margin-top:8px;"><input type="submit" class="button" value="'.$langs->trans("Create").'"></div>';
    print '</form>';
    print '</div>';
}

if (empty($propals_grouped)) {
    print '<div class="opacitymedium">'.$langs->trans("NoQuoteLinesOnProject").'</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    foreach ($propals_grouped as $pid_p => $pdata) {
        $p_obj   = $pdata['propal'];
        $dev_url = DOL_URL_ROOT.'/comm/propal/card.php?id='.$pid_p;

        print '<div class="titre" style="margin-bottom:4px;">';
        print '<a href="'.$dev_url.'" target="_blank"><strong>'.dol_escape_htmltag($p_obj->ref).'</strong></a>';
        if (!empty($pdata['ref_client'])) {
            print ' <span class="opacitymedium">('.dol_escape_htmltag($pdata['ref_client']).')</span>';
        }
        print ' — '.$p_obj->getLibStatut(2).' — <strong>'.price($p_obj->total_ht).' € HT</strong>';
        print '</div>';

        print '<div class="div-table-responsive">';
        print '<table class="tagtable liste">';
        print '<tr class="liste_titre">';
        print '<th>'.$langs->trans("Description").' / Section</th>';
        print '<th class="right">'.$langs->trans("Qty").'</th>';
        print '<th class="right">'.$langs->trans("PriceUHT").'</th>';
        print '<th class="right">'.$langs->trans("TotalHT").'</th>';
        print '<th>'.$langs->trans("TargetTaskCol").'</th>';
        print '</tr>';

        $cur_section_id = 'sec_'.$pid_p.'_0';
        foreach ($pdata['lines'] as $l) {
            $subtotal_scode = getDolGlobalInt('SUBTOTAL_SPECIAL_CODE', 104777);
            $is_title       = ((int) $l->product_type === 9 && (float) $l->qty > 0 && (int) $l->special_code !== 1790);
            $is_subtotal    = ((int) $l->product_type === 9 && !$is_title);

            if ($is_subtotal) {
                continue;
            }

            if ($is_title) {
                $cur_section_id = 'sec_'.$pid_p.'_'.$l->propaldet_id;
                $sec_title      = !empty($l->line_label) ? $l->line_label : strip_tags((string) $l->description);
                print '<tr class="liste_titre" style="background-color:#eef4fa;">';
                print '<td colspan="4"><strong>'.dol_escape_htmltag(dol_trunc($sec_title, 140)).'</strong></td>';
                print '<td>';
                if ($can_write) {
                    print $form->selectarray('section_dummy_'.$l->propaldet_id, $tasks_options, 0, 0, 0, 0, 'data-section-id="'.$cur_section_id.'"', 0, 0, 0, '', 'ac-section-task-select minwidth250 maxwidth400');
                }
                print '</td>';
                print '</tr>';
                continue;
            }

            $desc    = (!empty($l->prod_ref) ? '<strong>'.dol_escape_htmltag($l->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($l->description, 150));
            $cur_tid = (int) $l->raw_linktask;

            print '<tr class="oddeven">';
            print '<td style="padding-left:18px;">'.$desc.'</td>';
            print '<td class="right">'.$l->qty.'</td>';
            print '<td class="right">'.price($l->subprice).' €</td>';
            print '<td class="right"><strong>'.price($l->total_ht).' €</strong></td>';
            print '<td>';
            if ($can_write) {
                print $form->selectarray('linktask['.$l->propaldet_id.']', $tasks_options, $cur_tid, 0, 0, 0, 'data-section-id="'.$cur_section_id.'"', 0, 0, 0, '', 'ac-line-task-select minwidth250 maxwidth400');
            } else {
                print dol_escape_htmltag($tasks_options[$cur_tid] ?? $langs->trans("None"));
            }
            print '</td>';
            print '</tr>';
        }

        print '</table>';
        print '</div><br>';
    }

    if ($can_write) {
        print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("Save")).'"></div>';
    }
    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
