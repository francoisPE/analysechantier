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
        print '<td'.$makeTtAttrs($pid, 'fac_brute', 'FAC vente brute', $ym, $val).' style="border-right:'.$b_light.'; border-bottom:'.$b_bot_brute.'; white-space:nowrap;">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_bot_brute.'; white-space:nowrap;">'.price($tot_fac_brute).' €</td>';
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
            print '<td'.$makeTtAttrs($pid, $skey, $slabel, $ym, $val).' style="border-right:'.$b_light.'; border-bottom:'.$b_bot.'; white-space:nowrap;">'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_bot.'; white-space:nowrap;">'.price($tot_sp).' €</td>';
        print '</tr>';
    }

    // 3. FAC vente nette (Haut du Cadre 3)
    $bg_cadre3   = 'background-color:#e4e7ed;';
    $bg_cadre3_t = 'background-color:#d8dce4;';
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3.' border-top:'.$b_thick.'; border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px;">'.$langs->trans('FacNetSales').'</td>';
    $tot_fac = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac'][$ym] ?? 0.0);
        $tot_fac += $val;
        print '<td'.$makeTtAttrs($pid, 'tab_fac', $langs->trans('FacNetSales'), $ym, $val).' style="'.$bg_cadre3.' border-top:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px; white-space:nowrap;">'.price($val).' €</td>';
    }
    print '<td class="right" style="'.$bg_cadre3_t.' border-top:'.$b_thick.'; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; padding-top:7px; padding-bottom:7px; white-space:nowrap;">'.price($tot_fac).' €</td>';
    print '</tr>';

    // 4. Wec/FAE (Milieu du Cadre 3)
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3.' border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px;">'.$langs->trans('WecFaeTitle').' <span class="opacitymedium small">'.$langs->trans('WecFaeSub').'</span></td>';
    $tot_wec = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['wec_fae'][$ym] ?? 0.0);
        $tot_wec += $val;
        print '<td'.$makeTtAttrs($pid, 'wec_fae', $langs->trans('WecFaeTitle').' '.$langs->trans('WecFaeSub'), $ym, $val).' style="'.$bg_cadre3.' border-right:'.$b_light.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px; white-space:nowrap;">'.price($val).' €</td>';
    }
    print '<td class="right" style="'.$bg_cadre3_t.' border-right:'.$b_thick.'; border-bottom:'.$b_light.'; padding-top:6px; padding-bottom:6px; white-space:nowrap;">'.price($tot_wec).' €</td>';
    print '</tr>';

    // 4bis. FAC vente nette + Wec/FAE (Bas du Cadre 3 - EN GRAS)
    print '<tr class="oddeven">';
    print '<td style="'.$bg_cadre3_t.' border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px;"><strong>'.$langs->trans('FacNetSales').' + '.$langs->trans('WecFaeTitle').'</strong></td>';
    $tot_ca_prod = 0.0;
    foreach ($months as $ym) {
        $val = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $tot_ca_prod += $val;
        print '<td class="right" style="'.$bg_cadre3_t.' border-right:'.$b_light.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px; white-space:nowrap;"><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right" style="background-color:#cdd3de; border-right:'.$b_thick.'; border-bottom:'.$b_thick.'; padding-top:7px; padding-bottom:7px; white-space:nowrap;"><strong>'.price($tot_ca_prod).' €</strong></td>';
    print '</tr>';
    // 5. Achats Fournisseurs par produit (hors Z_INTERIM qui est dans le Cadre 4 ci-dessous)
    $tot_faf_by_month = array_fill_keys($months, 0.0);
    foreach ($faf_products as $pkey => $plabel) {
        if ($pkey === 'Z_INTERIM') { continue; }
        $pdata   = $block['faf_products'][$pkey]['months'] ?? array();
        $row_sum = 0.0;
        foreach ($months as $ym) { $row_sum += (float) ($pdata[$ym] ?? 0.0); }
        if (abs($row_sum) < 0.005) { continue; }

        print '<tr class="oddeven">';
        print '<td style="padding-left:15px;">'.dol_escape_htmltag($plabel).'</td>';
        foreach ($months as $ym) {
            $val = (float) ($pdata[$ym] ?? 0.0);
            $tot_faf_by_month[$ym] += $val;
            print '<td'.$makeTtAttrs($pid, 'faf_prod_'.$pkey, $plabel, $ym, $val).' style="white-space:nowrap;">'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; white-space:nowrap;">'.price($row_sum).' €</td>';
        print '</tr>';
    }

    // 5bis. Achats Stock (projets Stock / Frais généraux ex: 0 %)
    $stock_m   = $block['stock'] ?? array();
    $tot_stock = 0.0;
    foreach ($months as $ym) { $tot_stock += (float) ($stock_m[$ym] ?? 0.0); }
    if (abs($tot_stock) >= 0.005) {
        print '<tr class="oddeven">';
        print '<td style="padding-left:15px;"><strong>Achats Stock</strong></td>';
        foreach ($months as $ym) {
            $val = (float) ($stock_m[$ym] ?? 0.0);
            $tot_faf_by_month[$ym] += $val;
            print '<td'.$makeTtAttrs($pid, 'faf_stock', 'Achats Stock', $ym, $val).' style="white-space:nowrap;">'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; white-space:nowrap;"><strong>'.price($tot_stock).' €</strong></td>';
        print '</tr>';
    }

    // 6. Cadre 4 : Temps passé + Coût main-d'œuvre + Temps intérimaires + FAF Intérimaires (+ Heures FG si présentes)
    $hj        = $analyse->getHeuresParJour();
    $interim_m = $block['faf_products']['Z_INTERIM']['months'] ?? array();
    foreach ($months as $ym) {
        $tot_faf_by_month[$ym] += (float) ($interim_m[$ym] ?? 0.0);
    }

    print '<tr class="oddeven">';
    print '<td style="border-top:'.$b_thick.'; border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">Temps passé (Chantiers)</td>';
    $tot_h = 0.0;
    foreach ($months as $ym) {
        $h = (float) ($block['heures'][$ym] ?? 0.0);
        $tot_h += $h;
        print '<td class="right" style="border-top:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; border-top:'.$b_thick.'; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($tot_h).' h <span class="opacitymedium small">('.price($tot_h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">'.$langs->trans('LaborCost').'</td>';
    $tot_mo = 0.0;
    foreach ($months as $ym) {
        $c = (float) ($block['cout_mo'][$ym] ?? 0.0);
        $tot_mo += $c;
        print '<td class="right" style="border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.price($c).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.price($tot_mo).' €</td>';
    print '</tr>';

    // Lignes Heures Frais généraux (projets 0 %) si présentes
    $tot_hfg  = array_sum($block['heures_fg'] ?? array());
    $tot_mofg = array_sum($block['cout_mo_fg'] ?? array());
    if (abs($tot_hfg) >= 0.01) {
        print '<tr class="oddeven">';
        print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">Temps Frais généraux</td>';
        foreach ($months as $ym) {
            $h = (float) ($block['heures_fg'][$ym] ?? 0.0);
            print '<td class="right" style="border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($tot_hfg).' h <span class="opacitymedium small">('.price($tot_hfg / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        print '</tr>';

        print '<tr class="oddeven">';
        print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">Coût MO Frais généraux</td>';
        foreach ($months as $ym) {
            $c = (float) ($block['cout_mo_fg'][$ym] ?? 0.0);
            print '<td class="right" style="border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.price($c).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.price($tot_mofg).' €</td>';
        print '</tr>';
    }

    print '<tr class="oddeven">';
    print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">Temps intérimaires (Chantiers)</td>';
    $tot_hi = 0.0;
    foreach ($months as $ym) {
        $hi = (float) ($block['heures_interim'][$ym] ?? 0.0);
        $tot_hi += $hi;
        print '<td class="right" style="border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($hi).' h <span class="opacitymedium small">('.price($hi / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($tot_hi).' h <span class="opacitymedium small">('.price($tot_hi / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    print '</tr>';

    $tot_hifg = array_sum($block['heures_interim_fg'] ?? array());
    if (abs($tot_hifg) >= 0.01) {
        print '<tr class="oddeven">';
        print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_light.';">Temps intérimaires (Dépôt)</td>';
        foreach ($months as $ym) {
            $h = (float) ($block['heures_interim_fg'][$ym] ?? 0.0);
            print '<td class="right" style="border-right:'.$b_light.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        }
        print '<td class="right" style="background-color:#f9f9f9; border-right:'.$b_thick.'; border-bottom:'.$b_light.'; white-space:nowrap;">'.round($tot_hifg).' h <span class="opacitymedium small">('.price($tot_hifg / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        print '</tr>';
    }

    print '<tr class="oddeven">';
    print '<td style="border-left:'.$b_thick.'; border-right:'.$b_light.'; border-bottom:'.$b_thick.';"><strong>FAF Intérimaires</strong></td>';
    $tot_fi = 0.0;
    foreach ($months as $ym) {
        $fi = (float) ($interim_m[$ym] ?? 0.0);
        $tot_fi += $fi;
        print '<td'.$makeTtAttrs($pid, 'faf_prod_Z_INTERIM', 'FAF Intérimaires', $ym, $fi).' style="border-right:'.$b_light.'; border-bottom:'.$b_thick.'; white-space:nowrap;"><strong>'.price($fi).' €</strong></td>';
    }
    print '<td class="right" style="background-color:#eef4fa; border-right:'.$b_thick.'; border-bottom:'.$b_thick.'; white-space:nowrap;"><strong>'.price($tot_fi).' €</strong></td>';
    print '</tr>';

    // 7. Marge brute chantier & Frais généraux & Résultat net
    print '<tr class="liste_total">';
    print '<td><strong>'.$langs->trans('GrossSiteMargin').'</strong></td>';
    $tot_mb = 0.0;
    foreach ($months as $ym) {
        $ca_m = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $mb   = $ca_m - $tot_faf_by_month[$ym] - ((float) ($block['cout_mo'][$ym] ?? 0.0));
        $tot_mb += $mb;
        print '<td class="right" style="white-space:nowrap;"><strong>'.price($mb).' €</strong></td>';
    }
    print '<td class="right" style="white-space:nowrap;"><strong>'.price($tot_mb).' €</strong></td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td>'.$langs->trans('GeneralExpenses').'</td>';
    $tot_fg = 0.0;
    foreach ($months as $ym) {
        $fg = (float) ($block['frais_generaux'][$ym] ?? 0.0) + ((float) ($block['cout_mo_fg'][$ym] ?? 0.0));
        $tot_fg += $fg;
        print '<td class="right" style="white-space:nowrap;">'.price($fg).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; white-space:nowrap;">'.price($tot_fg).' €</td>';
    print '</tr>';

    print '<tr class="liste_total">';
    print '<td><strong>'.$langs->trans('NetSiteResult').'</strong></td>';
    $tot_rn = 0.0;
    foreach ($months as $ym) {
        $ca_m = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $fg   = (float) ($block['frais_generaux'][$ym] ?? 0.0) + ((float) ($block['cout_mo_fg'][$ym] ?? 0.0));
        $rn   = $ca_m - $tot_faf_by_month[$ym] - ((float) ($block['cout_mo'][$ym] ?? 0.0)) - $fg;
        $tot_rn += $rn;
        print '<td class="right" style="white-space:nowrap;"><strong>'.price($rn).' €</strong></td>';
    }
    print '<td class="right" style="white-space:nowrap;"><strong>'.price($tot_rn).' €</strong></td>';
    print '</tr>';

    print '</table>';
    print '</div>';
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
        $badge_html = !empty($p['is_stock_fg'])
            ? ' <span class="badge badge-status1 marginleftonly">Stock / Frais généraux</span>'
            : ' <span class="badge '.dol_escape_htmltag($p['status_badge'] ?? 'badge-status0').' marginleftonly">'.dol_escape_htmltag($st_trans).' ('.price((float) ($p['progress_pct'] ?? 0.0)).' %)</span>';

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
