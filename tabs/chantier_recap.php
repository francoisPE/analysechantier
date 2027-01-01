<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('projet', 'lire') || !$user->hasRight('analysechantier', 'project', 'read')) {
    accessforbidden();
}
$can_write = $user->hasRight('analysechantier', 'project', 'write');

global $langs;
$langs->loadLangs(array("bills", "projects", "propal", "suppliers", "analysechantier@analysechantier"));

$id     = GETPOSTINT('id');
$ref    = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$end_ym = GETPOST('end_ym', 'alpha');
if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
    $end_ym = dol_print_date(dol_now(), '%Y-%m');
}
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(24, GETPOST('nb_prev_months', 'int'))) : 6;

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) { accessforbidden('Project not found'); }
    $id = (int) $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form         = new Form($db);
$analyse      = new AnalyseChantier($db);
$cout_horaire = $analyse->getCoutHoraireMoyen();
$heure_jour   = $analyse->getHeuresParJour();

if ($action === 'save_all' && $can_write) {
    $msg_parts = array();

    if (GETPOSTISSET('raf')) {
        $saved_raf   = $analyse->saveProjectToBeDone($id, GETPOST('raf', 'array'));
        $msg_parts[] = $saved_raf." ".$langs->trans("RecordSaved");
    }

    if (GETPOSTISSET('linktask')) {
        $saved_dev = $analyse->saveExtrafieldLinks('propaldet', GETPOST('linktask', 'array'), false);
        if ($saved_dev > 0) { $msg_parts[] = $saved_dev." ".$langs->trans("RecordModifiedSuccessfully"); }
    }

    if (!empty($msg_parts)) {
        setEventMessages(implode(' — ', $msg_parts), null, 'mesgs');
    }
}

$recap            = $analyse->getProjectRecapWithToBeDone($id, $end_ym, $nb_prev_months);
$months           = $recap['months'];
$catalog          = $recap['catalog'];
$complet          = $recap['complet'];
$heures_complet   = $recap['heures_complet'];
$tasks_list       = $recap['tasks_list'];
$by_task          = $recap['by_task'];
$heures_by_task   = $recap['heures_by_task'];
$devis_unassigned = $recap['devis_unassigned'];
$devis_by_task    = $recap['devis_by_task'];
$status_info      = $recap['status_info'];
$market_values    = $recap['market_values'];

$tasks_options = $analyse->getProjectTasksOptions($id, '-- '.$langs->trans("None").' --');

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', $langs->trans("RecapChantier").' - '.$project->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'chantier_recap', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

$status_key_map = array('Non démarré' => 'StatusNotStarted', 'En cours' => 'StatusInProgress', 'FAE' => 'StatusFAE', 'Terminé' => 'StatusCompleted');
$raw_st         = $status_info['label'] ?? 'Non démarré';
$st_trans       = isset($status_key_map[$raw_st]) ? $langs->trans($status_key_map[$raw_st]) : $raw_st;
$market_mode    = (string) ($market_values['mode'] ?? 'os');
$mode_badge     = ($market_mode === 'devis_seul')
    ? '<span class="badge badge-status1 marginleftonly">Base : Devis signés/facturés (sans OS)</span>'
    : '<span class="badge badge-status4 marginleftonly">Base : Marché OS + Avenants</span>';
$orph_ht        = (float) ($status_info['orphan_ht'] ?? 0.0);
$orph_badge     = (abs($orph_ht) >= $analyse->getSeuilEcart())
    ? ' <a href="'.dol_buildpath('/analysechantier/tabs/devis_tache_st.php', 1).'?id='.$id.'" class="badge badge-status8 marginleftonly" style="text-decoration:none;" title="Des lignes de factures clients ne sont pas rattachées à un devis/tâche ('.price($orph_ht).' € HT). Cliquez pour affecter."><span class="fas fa-exclamation-triangle paddingright"></span>Dispatch incomplet ('.price($orph_ht).' € orphelins)</a>'
    : '';

print '<div style="margin-bottom:6px;"><strong>'.$langs->trans('GlobalProgressState').' :</strong> <span class="badge '.dol_escape_htmltag($status_info['badge']).'">'.dol_escape_htmltag($st_trans).' ('.price($status_info['pct']).' %)</span>'.$mode_badge.$orph_badge.'</div>';
print $analyse->renderMarketLotsHeader($market_values['lots'] ?? array(), $market_values['totals'] ?? array());
print load_fiche_titre($langs->trans('ChantierRecapTitle'), '', 'supplier_invoice');
// Filtres période
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print $langs->trans('RefMonthN').' : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
print '<span class="marginleftonly">'.$langs->trans('FoldablePrevMonths').' : </span>';
print '<input type="number" name="nb_prev_months" value="'.$nb_prev_months.'" min="0" max="24" class="flat width50"> ';
print '<input type="submit" class="button marginleftonly" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
print '</div><br>';
print '</form>';

$renderHoursAndCostRows = static function (array $h_bucket, array $months, float $cout_horaire, float $heure_jour, Translate $langs, bool $is_task = false): void {
    $pad     = $is_task ? ' style="padding-left:15px;"' : '';
    $fmtCell = static function (float $h) use ($heure_jour, $langs): string {
        return convertSecondToTime((int) round($h * 3600), 'allhourmin').' <span class="opacitymedium small">('.price(round($h / $heure_jour, 1)).' '.$langs->trans('DaysShort').')</span>';
    };

    print '<tr class="oddeven">';
    print '<td'.$pad.'><strong>'.$langs->trans('RowSumHours').'</strong></td>';
    print '<td class="right opacitymedium">-</td><td class="right opacitymedium">-</td><td class="right opacitymedium">-</td><td class="right opacitymedium">-</td>';
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.$fmtCell((float) $h_bucket['cumul_total']).'</strong></td>';
    foreach ($months as $idx => $ym) {
        $h_val = (float) ($h_bucket['months'][$ym] ?? 0.0);
        $cls   = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
        $stl   = ($idx === 0) ? '' : ' style="display:none;"';
        print '<td class="'.$cls.'"'.$stl.'>'.$fmtCell($h_val).'</td>';
    }
    print '<td class="right ac-col-prev-month" style="display:none;">'.$fmtCell((float) $h_bucket['avant_debut']).'</td>';
    print '<td class="right" style="background-color:#e9ecef; color:#555;">-</td></tr>';

    print '<tr class="oddeven">';
    print '<td'.$pad.'><strong>'.$langs->trans('RowLaborCost').'</strong> <span class="opacitymedium small">('.price($cout_horaire).' €/h)</span></td>';
    print '<td class="right opacitymedium">-</td><td class="right opacitymedium">-</td><td class="right opacitymedium">-</td><td class="right opacitymedium">-</td>';
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price(((float) $h_bucket['cumul_total']) * $cout_horaire).' €</strong></td>';
    foreach ($months as $idx => $ym) {
        $h_val = (float) ($h_bucket['months'][$ym] ?? 0.0);
        $cls   = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
        $stl   = ($idx === 0) ? '' : ' style="display:none;"';
        print '<td class="'.$cls.'"'.$stl.'>'.price($h_val * $cout_horaire).' €</td>';
    }
    print '<td class="right ac-col-prev-month" style="display:none;">'.price(((float) $h_bucket['avant_debut']) * $cout_horaire).' €</td>';
    print '<td class="right" style="background-color:#e9ecef; color:#555;">-</td></tr>';
};

// Formulaire global
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_all">';
print '<input type="hidden" name="end_ym" value="'.dol_escape_htmltag($end_ym).'">';
print '<input type="hidden" name="nb_prev_months" value="'.$nb_prev_months.'">';

$colspan  = 8 + count($months);
$url_ajax = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

print '<div class="div-table-responsive"><table class="tagtable liste" data-ajax-url="'.$url_ajax.'">';

// Bouton '+' au-dessus de "Cumul tous les mois" (6e colonne)
print '<tr class="liste_titre"><th colspan="5"></th><th class="right">';
print '<a href="#" id="ac-toggle-months" data-expanded="0" class="badge badge-status4" style="font-size:13px; text-decoration:none;">+</a>';
print '</th><th></th>';
for ($i = 1; $i < count($months); $i++) { print '<th class="ac-col-prev-month" style="display:none;"></th>'; }
print '<th class="ac-col-prev-month" style="display:none;"></th><th></th></tr>';

print '<tr class="liste_titre">';
print '<th>'.$langs->trans('RubricCol').'</th><th class="right">'.$langs->trans('ColBudgetDebours').'</th><th class="right">'.$langs->trans('SupplierOrders').'</th><th class="right">'.$langs->trans('ColUnusedDeposit').'</th><th class="right">'.$langs->trans('ColDraftInvoices').'</th><th class="right">'.$langs->trans('ColAllMonthsCumul').'</th>';
foreach ($months as $idx => $ym) {
    if ($idx === 0) { print '<th class="right">'.$ym.'<br><span class="opacitymedium small">(n)</span></th>'; }
    else { print '<th class="right ac-col-prev-month" style="display:none;">'.$ym.'<br><span class="opacitymedium small">(n-'.$idx.')</span></th>'; }
}
print '<th class="right ac-col-prev-month" style="display:none;">'.$langs->trans('ColUntilProjectStart').'</th><th class="right">'.$langs->trans('ColToBeDone').'</th></tr>';

// BLOC 1 : COMPLET
print '<tr class="liste_titre" style="background-color:#eef4fa;"><td colspan="'.$colspan.'"><strong>'.$langs->trans('BlockComplete').'</strong></td></tr>';
$renderHoursAndCostRows($heures_complet, $months, $cout_horaire, $heure_jour, $langs, false);

if (empty($catalog[0])) {
    print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">'.$langs->trans('NoActivityProject').'</td></tr>';
} else {
    foreach ($catalog[0] as $pkey => $plabel) {
        $r      = isset($complet[$pkey]) ? $complet[$pkey] : array('budget' => 0, 'raf' => 0, 'acompte' => 0, 'brouillon' => 0, 'cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
        $is_cie = ($pkey === 'Z_CIE');

        print '<tr class="oddeven">';
        print '<td>'.($is_cie ? '<strong>CIE</strong>' : '<strong>FAF :</strong> '.dol_escape_htmltag($plabel)).'</td>';
        print '<td class="right" style="color:#0055aa;"><strong>'.price($r['budget']).' €</strong></td>';
        print '<td class="right" style="color:#b35900;">'.price($r['acompte']).' €</td>';
        print '<td class="right opacitymedium">'.price($r['brouillon']).' €</td>';
        print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($r['cumul_total']).' €</strong></td>';
        foreach ($months as $idx => $ym) {
            $mval     = isset($r['months'][$ym]) ? $r['months'][$ym] : 0;
            $cls      = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
            $has_val  = (abs((float) $mval) >= 0.001);
            $stl      = ($idx > 0 ? 'display:none;' : '').($has_val ? 'cursor:help;' : '');
            $tt_attrs = $has_val ? ' data-tt-type="'.dol_escape_htmltag($is_cie ? 'cie' : 'disp_faf_prod_'.$pkey).'" data-tt-title="'.dol_escape_htmltag($is_cie ? 'CIE' : 'FAF : '.$plabel).'" data-tt-projet="'.((int) $id).'" data-tt-mois="'.dol_escape_htmltag($ym).'"' : '';
            print '<td class="'.$cls.'"'.($stl !== '' ? ' style="'.$stl.'"' : '').$tt_attrs.'>'.price($mval).' €</td>';
        }
        print '<td class="right ac-col-prev-month" style="display:none;">'.price($r['avant_debut']).' €</td>';
        print '<td class="right" style="background-color:#e9ecef; color:#555;"><strong>'.price($r['raf']).' €</strong></td></tr>';
    }
}
print '<tr><td colspan="'.$colspan.'" style="height:10px; background-color:#fff; border:none;"></td></tr>';
// BLOC 2 : LISTE DEVIS NON AFFECTÉS
$nb_unassigned = count($devis_unassigned);
print '<tr class="liste_titre" style="background-color:#fdf2e9;"><td colspan="'.$colspan.'">';
if ($nb_unassigned > 0) {
    print '<a href="#" class="ac-toggle-devis badge badge-status8 marginrightonlyshort" data-target="ac-devis-unassigned" data-expanded="0" style="font-size:13px; text-decoration:none;">+</a> ';
}
print '<strong>'.$langs->trans('BlockUnassignedQuotes').' ('.$nb_unassigned.')</strong></td></tr>';

if ($nb_unassigned > 0) {
    $project_socid     = (int) $project->socid;
    $unassigned_by_soc = array();

    foreach ($devis_unassigned as $dl) {
        $sid   = (int) ($dl->propal_socid ?? 0);
        $sname = !empty($dl->propal_socname) ? (string) $dl->propal_socname : $langs->trans('None');
        if (!isset($unassigned_by_soc[$sid])) {
            $unassigned_by_soc[$sid] = array(
                'is_main' => ($project_socid > 0 && $sid === $project_socid),
                'name'    => $sname,
                'lines'   => array(),
            );
        }
        $unassigned_by_soc[$sid]['lines'][] = $dl;
    }

    uasort($unassigned_by_soc, static function (array $a, array $b): int {
        if ($a['is_main'] !== $b['is_main']) { return $a['is_main'] ? -1 : 1; }
        return strcmp($a['name'], $b['name']);
    });

    print '<tr class="liste_titre ac-devis-unassigned" style="display:none; background-color:#fef9e7;">';
    print '<th>'.$langs->trans('Proposal').'</th><th class="right">'.$langs->trans('Qty').'</th><th class="right">'.$langs->trans('PriceUHT').'</th><th class="right">'.$langs->trans('TotalHT').'</th>';
    print '<th colspan="'.($colspan - 4).'">'.$langs->trans('Task').'</th></tr>';

    foreach ($unassigned_by_soc as $sid => $sgroup) {
        $tier_badge = $sgroup['is_main']
            ? '<span class="badge badge-status4">'.$langs->trans('ThirdParty').' : '.dol_escape_htmltag($sgroup['name']).'</span>'
            : '<span class="badge badge-status8">'.$langs->trans('ThirdParty').' différent : '.dol_escape_htmltag($sgroup['name']).'</span>';

        print '<tr class="liste_titre ac-devis-unassigned" style="display:none; background-color:#fcf3cf;">';
        print '<td colspan="'.$colspan.'" style="padding-left:15px;">'.$tier_badge.' <span class="opacitymedium small">('.count($sgroup['lines']).')</span></td>';
        print '</tr>';

        foreach ($sgroup['lines'] as $dl) {
            $dev_link = '<a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$dl->propal_id.'" target="_blank"><strong>'.dol_escape_htmltag($dl->propal_ref).'</strong></a>';
            $desc     = (!empty($dl->prod_ref) ? '<strong>'.dol_escape_htmltag($dl->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($dl->description, 120));

            print '<tr class="oddeven ac-devis-unassigned" style="display:none; background-color:#fffdf7;">';
            print '<td style="padding-left:25px;">'.$dev_link.' : '.$desc.'</td>';
            print '<td class="right">'.$dl->qty.'</td><td class="right">'.price($dl->subprice).' €</td><td class="right"><strong>'.price($dl->total_ht).' €</strong></td>';
            print '<td colspan="'.($colspan - 4).'">';
            if ($can_write) { print $form->selectarray('linktask['.$dl->propaldet_id.']', $tasks_options, 0, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400'); }
            else { print '<span class="opacitymedium">'.$langs->trans('None').'</span>'; }
            print '</td></tr>';
        }
    }
}

// BLOC 3 : PAR TÂCHE
print '<tr class="liste_titre"><td colspan="'.$colspan.'"><strong>'.$langs->trans('BlockByTask').'</strong></td></tr>';

foreach ($tasks_list as $tid => $tlabel) {
    $t_devis  = isset($devis_by_task[$tid]) ? $devis_by_task[$tid] : array();
    $nb_t_dev = count($t_devis);
    $t_class  = 'ac-devis-task-'.($tid < 0 ? 'hors' : $tid);
    $t_hours  = isset($heures_by_task[$tid]) ? $heures_by_task[$tid] : array('cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
    $t_rows   = isset($by_task[$tid]) ? $by_task[$tid] : array();

    print '<tr class="liste_titre" style="background-color:#f4f4f4;"><td colspan="'.$colspan.'">';
    if ($nb_t_dev > 0) {
        print '<a href="#" class="ac-toggle-devis badge badge-status4 marginrightonlyshort" data-target="'.$t_class.'" data-expanded="0" style="font-size:13px; text-decoration:none;">+</a> ';
    }
    print '<strong>'.dol_escape_htmltag($tlabel).'</strong>';
    if ($nb_t_dev > 0) { print ' <span class="opacitymedium small">('.$nb_t_dev.')</span>'; }
    print '</td></tr>';

    if ($nb_t_dev > 0) {
        print '<tr class="liste_titre '.$t_class.'" style="display:none; background-color:#f8f9fa;">';
        print '<th style="padding-left:20px;">'.$langs->trans('Proposal').'</th><th class="right">'.$langs->trans('Qty').'</th><th class="right">'.$langs->trans('PriceUHT').'</th><th class="right">'.$langs->trans('TotalHT').'</th>';
        print '<th colspan="'.($colspan - 4).'">'.$langs->trans('Task').'</th></tr>';

        foreach ($t_devis as $dl) {
            $dev_link = '<a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$dl->propal_id.'"><strong>'.dol_escape_htmltag($dl->propal_ref).'</strong></a>';
            $desc     = (!empty($dl->prod_ref) ? '<strong>'.dol_escape_htmltag($dl->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($dl->description, 120));

            print '<tr class="oddeven '.$t_class.'" style="display:none; background-color:#fcfcfc;">';
            print '<td style="padding-left:25px;">↳ '.$dev_link.' : '.$desc.'</td>';
            print '<td class="right">'.$dl->qty.'</td><td class="right">'.price($dl->subprice).' €</td><td class="right"><strong>'.price($dl->total_ht).' €</strong></td>';
            print '<td colspan="'.($colspan - 4).'">';
            if ($can_write) { print $form->selectarray('linktask['.$dl->propaldet_id.']', $tasks_options, (int) $dl->raw_linktask, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400'); }
            else { print dol_escape_htmltag($tlabel); }
            print '</td></tr>';
        }
    }

    $renderHoursAndCostRows($t_hours, $months, $cout_horaire, $heure_jour, $langs, true);

    $t_catalog = isset($catalog[$tid]) ? $catalog[$tid] : array();
    if (empty($t_catalog)) {
        print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium" style="padding-left:15px;">'.$langs->trans('NoActivityTask').'</td></tr>';
    } else {
        foreach ($t_catalog as $pkey => $plabel) {
            $r      = isset($t_rows[$pkey]) ? $t_rows[$pkey] : array('budget' => 0, 'raf' => 0, 'acompte' => 0, 'brouillon' => 0, 'cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
            $is_cie = ($pkey === 'Z_CIE');

            print '<tr class="oddeven">';
            print '<td style="padding-left:15px;">'.($is_cie ? '<strong>CIE</strong>' : '<strong>FAF :</strong> '.dol_escape_htmltag($plabel)).'</td>';
            print '<td class="right" style="color:#0055aa;"><strong>'.price($r['budget']).' €</strong></td>';
            print '<td class="right" style="color:#b35900;">'.price($r['acompte']).' €</td>';
            print '<td class="right opacitymedium">'.price($r['brouillon']).' €</td>';
            print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($r['cumul_total']).' €</strong></td>';
            foreach ($months as $idx => $ym) {
                $mval     = isset($r['months'][$ym]) ? $r['months'][$ym] : 0;
                $cls      = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
                $has_val  = (abs((float) $mval) >= 0.001);
                $stl      = ($idx > 0 ? 'display:none;' : '').($has_val ? 'cursor:help;' : '');
                $tt_attrs = $has_val ? ' data-tt-type="'.dol_escape_htmltag($is_cie ? 'cie' : 'disp_faf_prod_'.$pkey).'" data-tt-title="'.dol_escape_htmltag($is_cie ? 'CIE' : 'FAF : '.$plabel).'" data-tt-projet="'.((int) $id).'" data-tt-mois="'.dol_escape_htmltag($ym).'" data-tt-task="'.((int) $tid).'"' : '';
                print '<td class="'.$cls.'"'.($stl !== '' ? ' style="'.$stl.'"' : '').$tt_attrs.'>'.price($mval).' €</td>';
            }
            print '<td class="right ac-col-prev-month" style="display:none;">'.price($r['avant_debut']).' €</td>';
            if ($can_write) {
                $val_str = ($r['raf'] != 0) ? price2num($r['raf']) : '';
                print '<td class="right"><input type="number" step="any" name="raf['.$tid.']['.dol_escape_htmltag($pkey).']" value="'.$val_str.'" placeholder="0,00" class="flat width100 right"> €</td>';
            } else {
                print '<td class="right">'.price($r['raf']).' €</td>';
            }
            print '</tr>';
        }
    }
    print '<tr><td colspan="'.$colspan.'" style="height:8px; background-color:#fff; border:none;"></td></tr>';
}

print '</table></div>';
if ($can_write) { print '<div class="center"><br><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>'; }
print '</form>';
print dol_get_fiche_end();
llxFooter();
$db->close();
