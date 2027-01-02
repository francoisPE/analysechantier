<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "analysechantier@analysechantier"));

$end_ym = GETPOST('end_ym', 'alpha');
if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
    $end_ym = dol_print_date(dol_now(), '%Y-%m');
}
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(24, GETPOST('nb_prev_months', 'int'))) : 6;
$project_id     = GETPOSTINT('project_id');
$status_filter  = GETPOST('status_filter', 'alpha');
$status_options = array(
    ''            => $langs->trans('StatusAll'),
    'Non démarré' => $langs->trans('StatusNotStarted').' (0 %)',
    'En cours'    => $langs->trans('StatusInProgress').' (0 < 95 %)',
    'FAE'         => $langs->trans('StatusFAE').' (95 %+)',
    'Terminé'     => $langs->trans('StatusCompleted').' (100 %)',
);

$form        = new Form($db);
$formproject = new FormProjets($db);
$analyse     = new AnalyseChantier($db);

$report       = $analyse->getRollingMonthsReport($end_ym, $nb_prev_months, $project_id);
$months       = $report['months'];
$synthese     = $report['synthese'];
$projets      = $report['projets'];
$faf_products = $report['faf_products'];
$url_ajax     = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

if ($status_filter !== '') {
    $projets = array_filter($projets, static fn(array $p): bool => ($p['status_label'] ?? 'Non démarré') === $status_filter);
}

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', $langs->trans('RollingReportTitle'), '', '', 0, 0, $arrayofjs);

print load_fiche_titre($langs->trans('RollingReportTitle'), '', 'bill');

// Barre de filtres
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print $langs->trans('EndMonth').' : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
print '<span class="marginleftonly">'.$langs->trans('PreviousMonthsCount').' : </span>';
print '<input type="number" name="nb_prev_months" value="'.((int) $nb_prev_months).'" min="0" max="24" class="flat width50"> ';
print '<span class="marginleftonly">'.$langs->trans('ProjectFilter').' : </span>';
$formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'maxwidth250');
print '<span class="marginleftonly">'.$langs->trans('ProgressFilter').' : </span>';
print $form->selectarray('status_filter', $status_options, $status_filter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
print ' <input type="submit" class="button marginleftonly" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
print '</div><br>';
print '</form>';

/**
 * Affiche un tableau mensuel glissant (Synthèse globale ou bloc Projet)
 */
function renderRollingTable(int $pid, array $block, array $months, array $faf_products, string $url_ajax, AnalyseChantier $analyse, Translate $langs): void
{
    $heure_jour   = $analyse->getHeuresParJour();
    $cout_horaire = $analyse->getCoutHoraireMoyen();

    $makeTtAttrs = static function (int $proj_id, string $type, string $title, string $ym, float $val): string {
        if (abs($val) < 0.005) {
            return ' class="right"';
        }
        return ' class="right ac-tt-cell" data-tt-projet="'.$proj_id.'" data-tt-type="'.dol_escape_htmltag($type).'" data-tt-title="'.dol_escape_htmltag($title).'" data-tt-mois="'.dol_escape_htmltag($ym).'"';
    };

    $b_thick = '2px solid #2c3e50';
    $b_light = '1px solid #cfd5dd';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste" data-ajax-url="'.$url_ajax.'" style="border-collapse:collapse;">';
    print '<tr class="liste_titre">';
    print '<th style="border-top:'.$b_thick.'; border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">'.$langs->trans('RubricCol').'</th>';
    foreach ($months as $ym) {
        $al_fac = !empty($block['alerts'][$ym]['has_alert_fac']);
        $al_faf = !empty($block['alerts'][$ym]['has_alert_faf']);
        $badge  = '';
        if ($al_fac || $al_faf) {
            $tips = array();
            if ($al_fac) { $tips[] = 'Écart/Orphelin FAC'; }
            if ($al_faf) { $tips[] = 'Écart/Orphelin FAF'; }
            $badge = ' <span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $tips)).'">!</span>';
        }
        print '<th class="right" style="border-top:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">'.dol_escape_htmltag($ym).$badge.'</th>';
    }
    print '<th class="right" style="background-color:#eef4fa; border-top:'.$b_thick.'; border-right:'.$b_thick.'; border-bottom:'.$b_light.';">'.$langs->trans('TotalPeriodCol').'</th>';
    print '</tr>';

    $dont_keys = array('autre_tiers', 'cotraitance_fac');
    $specials  = array(
        'autre_tiers'     => 'dont Autre tiers (Hors tiers projet)',
        'cotraitance_fac' => 'dont '.$langs->transnoentitiesnoconv('CotraitanceFac'),
        'cotraitance'     => $langs->transnoentitiesnoconv('CotraitanceFaf'),
        'revision'        => $langs->transnoentitiesnoconv('PriceRevision'),
        'penalite'        => $langs->transnoentitiesnoconv('PenaltiesFac'),
        'cie'             => $langs->transnoentitiesnoconv('CieFacFaf'),
    );

    $last_cadre1_key = 'fac_brute';
    foreach ($dont_keys as $dk) {
        $sum_d = 0.0;
        foreach ($months as $ym) { $sum_d += (float) ($block[$dk][$ym] ?? 0.0); }
        if (abs($sum_d) >= 0.005) {
            $last_cadre1_key = $dk;
        }
    }

    // 1. FAC vente brute (Cadre 1)
    $b_bot_brute = ($last_cadre1_key === 'fac_brute') ? $b_thick : $b_light;
    print '<tr class="oddeven">';
    print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_bot_brute.';">FAC vente brute</td>';
    $tot_fac_brute = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac_brute'][$ym] ?? 0.0);
        $tot_fac_brute += $val;
        print '<td'.$makeTtAttrs($pid, 'fac_brute', 'FAC vente brute', $ym, $val).' style="border-right:'.$b_light.'; border-bottom:'.$b_bot_brute.';">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_bot_brute.';">'.price($tot_fac_brute).' €</td>';
    print '</tr>';

    // 2. Détails : fin du Cadre 1 (dont ...) puis Cadre 2 (CotraitanceFaf -> CIE)
    foreach ($specials as $skey => $slabel) {
        $tot_sp = 0.0;
        foreach ($months as $ym) { $tot_sp += (float) ($block[$skey][$ym] ?? 0.0); }
        if (abs($tot_sp) < 0.005) { continue; }

        $b_bot = ($skey === $last_cadre1_key) ? $b_thick : $b_light;
        print '<tr class="oddeven">';
        print '<td style="padding-left:15px; border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_bot.';" class="opacitymedium">'.dol_escape_htmltag($slabel).'</td>';
        foreach ($months as $ym) {
            $val = (float) ($block[$skey][$ym] ?? 0.0);
            print '<td'.$makeTtAttrs($pid, $skey, $slabel, $ym, $val).' style="border-right:'.$b_light.'; border-bottom:'.$b_bot.';">'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_bot.';">'.price($tot_sp).' €</td>';
        print '</tr>';
    }

    // 3. FAC vente nette (Haut du Cadre 3 - fond gris, texte normal)
    $bg_cadre3   = 'background-color:#e4e7ed;';
    $bg_cadre3_t = 'background-color:#d8dce4;';
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3.' border-top:'.$b_thick.'; border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px;">'.$langs->trans('FacNetSales').'</td>';
    $tot_fac = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac'][$ym] ?? 0.0);
        $tot_fac += $val;
        print '<td'.$makeTtAttrs($pid, 'tab_fac', $langs->trans('FacNetSales'), $ym, $val).' style="'.$bg_cadre3.' border-top:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px;">'.price($val).' €</td>';
    }
    print '<td class="right" style="'.$bg_cadre3_t.' border-top:'.$b_thick.'; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px;">'.price($tot_fac).' €</td>';
    print '</tr>';

    // 4. Wec/FAE (Milieu du Cadre 3 - même fond gris, texte normal)
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3.' border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px;">'.$langs->trans('WecFaeTitle').' <span class="opacitymedium small">'.$langs->trans('WecFaeSub').'</span></td>';
    $tot_wec = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['wec_fae'][$ym] ?? 0.0);
        $tot_wec += $val;
        print '<td'.$makeTtAttrs($pid, 'wec_fae', $langs->trans('WecFaeTitle').' '.$langs->trans('WecFaeSub'), $ym, $val).' style="'.$bg_cadre3.' border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px;">'.price($val).' €</td>';
    }
    print '<td class="right" style="'.$bg_cadre3_t.' border-right:'.$b_thick.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px;">'.price($tot_wec).' €</td>';
    print '</tr>';

    // 5. FAC vente nette + Wec/FAE (Bas du Cadre 3 - EN GRAS + bordure épaisse en bas)
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3_t.' border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px;"><strong>'.$langs->trans('FacNetSales').' + '.$langs->trans('WecFaeTitle').'</strong></td>';
    $tot_ca_prod = 0.0;
    foreach ($months as $ym) {
        $val = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $tot_ca_prod += $val;
        print '<td class="right" style="'.$bg_cadre3_t.' border-right:'.$b_light.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px;"><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right" style="background-color:#cdd3de; border-right:'.$b_thick.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px;"><strong>'.price($tot_ca_prod).' €</strong></td>';
    print '</tr>';
    // Temps passé (Heures / Jours)
    print '<tr class="oddeven">';
    print '<td><strong>'.$langs->trans('RowHoursAndDays').'</strong></td>';
    $tot_h = 0.0;
    foreach ($months as $ym) {
        $h_val  = (float) ($block['heures'][$ym] ?? 0.0);
        $tot_h += $h_val;
        $days   = $h_val / $heure_jour;
        print '<td class="right">'.convertSecondToTime((int) round($h_val * 3600), 'allhourmin').' <span class="opacitymedium small">('.price(round($days, 1)).' '.$langs->trans('DaysShort').')</span></td>';
    }
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.convertSecondToTime((int) round($tot_h * 3600), 'allhourmin').'</strong> <span class="opacitymedium small">('.price(round($tot_h / $heure_jour, 1)).' '.$langs->trans('DaysShort').')</span></td>';
    print '</tr>';

    // Coût Main-d'œuvre (MO)
    print '<tr class="oddeven">';
    print '<td><strong>'.$langs->trans('RowLaborCost').'</strong> <span class="opacitymedium small">('.price($cout_horaire).' €/h)</span></td>';
    $tot_mo = 0.0;
    foreach ($months as $ym) {
        $mo_val  = (float) ($block['cout_mo'][$ym] ?? 0.0);
        $tot_mo += $mo_val;
        print '<td class="right">'.price($mo_val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($tot_mo).' €</strong></td>';
    print '</tr>';
    $tot_faf_by_month = array_fill_keys($months, 0.0);
    foreach ($faf_products as $pkey => $plabel) {
        if (!isset($block['faf_products'][$pkey])) { continue; }
        $prow    = $block['faf_products'][$pkey];
        $tot_p   = 0.0;
        $tt_type = 'disp_faf_prod_'.$pkey;

        print '<tr class="oddeven">';
        print '<td style="padding-left:15px;"><strong>FAF :</strong> '.dol_escape_htmltag($plabel).'</td>';
        foreach ($months as $ym) {
            $val = (float) ($prow['months'][$ym] ?? 0.0);
            $tot_p += $val;
            $tot_faf_by_month[$ym] += $val;
            print '<td '.$makeTtAttrs($pid, $tt_type, 'FAF : '.$plabel, $ym, $val).'>'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9;">'.price($tot_p).' €</td>';
        print '</tr>';
    }

    print '<tr class="oddeven" style="background-color:#f8f9fa;">';
    print '<td><strong>'.$langs->trans('TotalFafPurchases').'</strong></td>';
    $tot_faf_all = 0.0;
    foreach ($months as $ym) {
        $val = $tot_faf_by_month[$ym];
        $tot_faf_all += $val;
        print '<td '.$makeTtAttrs($pid, 'disp_faf', $langs->trans('TotalFafPurchases'), $ym, $val).'><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right" style="background-color:#eef4fa;"><strong>'.price($tot_faf_all).' €</strong></td>';
    print '</tr>';

    //marge brute
    print '<tr class="liste_total">';
    print '<td><strong>'.$langs->trans('GrossMarginTitle').'</strong></td>';
    $tot_marge = 0.0;
    foreach ($months as $ym) {
        $m_val = ((float) ($block['fac'][$ym] ?? 0.0))
               + ((float) ($block['wec_fae'][$ym] ?? 0.0))
               - $tot_faf_by_month[$ym]
               - ((float) ($block['cout_mo'][$ym] ?? 0.0));
        $tot_marge += $m_val;
        $color = ($m_val < 0) ? ' style="color:#c00;"' : '';
        print '<td class="right"'.$color.'><strong>'.price($m_val).' €</strong></td>';
    }
    $tot_color = ($tot_marge < 0) ? ' style="color:#c00;"' : '';
    print '<td class="right"'.$tot_color.'><strong>'.price($tot_marge).' €</strong></td>';
    print '</tr>';


    $tot_fg_all = 0.0;
    foreach ($months as $ym) { $tot_fg_all += (float) ($block['frais_generaux'][$ym] ?? 0.0); }

    if (abs($tot_fg_all) >= 0.005) {
        print '<tr class="oddeven" style="background-color:#f8f6fc;">';
        print '<td><strong><span class="fas fa-building paddingright opacitymedium"></span>Frais généraux</strong></td>';
        foreach ($months as $ym) {
            $fg_val = (float) ($block['frais_generaux'][$ym] ?? 0.0);
            print '<td '.$makeTtAttrs($pid, 'frais_generaux', 'Frais généraux', $ym, $fg_val).'>'.price($fg_val).' €</td>';
        }
        print '<td class="right" style="background-color:#f3effa;"><strong>'.price($tot_fg_all).' €</strong></td>';
        print '</tr>';

        print '<tr class="liste_total">';
        print '<td><strong>Résultat net (après frais généraux)</strong></td>';
        $tot_net_fg = 0.0;
        foreach ($months as $ym) {
            $m_val      = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0)) - $tot_faf_by_month[$ym] - ((float) ($block['cout_mo'][$ym] ?? 0.0));
            $net_val    = $m_val - ((float) ($block['frais_generaux'][$ym] ?? 0.0));
            $tot_net_fg += $net_val;
            $color      = ($net_val < 0) ? ' style="color:#c00;"' : '';
            print '<td class="right"'.$color.'><strong>'.price($net_val).' €</strong></td>';
        }
        $tot_net_color = ($tot_net_fg < 0) ? ' style="color:#c00;"' : '';
        print '<td class="right"'.$tot_net_color.'><strong>'.price($tot_net_fg).' €</strong></td>';
        print '</tr>';
    }

    print '</table></div><br>';
}

if ($project_id <= 0 && $status_filter === '') {
    print '<div class="fichecenter">';
    print '<div class="titre" style="margin-bottom:6px;"><strong>'.$langs->trans('GlobalSynthesisTitle').'</strong></div>';
    renderRollingTable(0, $synthese, $months, $faf_products, $url_ajax, $analyse, $langs);
    print '</div>';
}

if (empty($projets)) {
    print '<div class="opacitymedium">'.$langs->trans('NoProjectMatching').'</div>';
} else {
    $status_key_map = array('Non démarré' => 'StatusNotStarted', 'En cours' => 'StatusInProgress', 'FAE' => 'StatusFAE', 'Terminé' => 'StatusCompleted');
    foreach ($projets as $pid => $p) {
        $proj_link = ($pid > 0)
            ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        $raw_st     = $p['status_label'] ?? 'Non démarré';
        $st_trans   = isset($status_key_map[$raw_st]) ? $langs->trans($status_key_map[$raw_st]) : $raw_st;
        $badge_html = ' <span class="badge '.dol_escape_htmltag($p['status_badge'] ?? 'badge-status0').' marginleftonly">'.dol_escape_htmltag($st_trans).' ('.price((float) ($p['progress_pct'] ?? 0.0)).' %)</span>';

        print '<div class="fichecenter">';
        print '<div class="titre" style="margin-bottom:4px;">'.$proj_link.$badge_html.'</div>';
        print $analyse->renderMarketLotsHeader($p['market_lots'] ?? array(), array('devis_ht' => $p['market_devis_ht'] ?? 0.0, 'os_ht' => $p['market_os_ht'] ?? 0.0, 'fac_ht' => $p['market_fac_ht'] ?? 0.0, 'cotraitance_ht' => $p['market_cotraitance_ht'] ?? 0.0));
        $tt_pid = ((int) $pid === 0) ? -1 : (int) $pid;
        renderRollingTable($tt_pid, $p['data'], $months, $faf_products, $url_ajax, $analyse, $langs);
        print '</div>';
    }
}

llxFooter();
$db->close();
