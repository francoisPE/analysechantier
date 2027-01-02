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

function renderRollingTable(int $pid, array $block, array $months, array $faf_products, string $url_ajax, AnalyseChantier $analyse, Translate $langs): void
{
    $sep = 'border-top: 2px solid #8c9ba5;';
    $makeTtAttrs = static function (int $proj_id, string $type, string $title, string $ym, float $val, string $extraStyle = ''): string {
        $st = trim('white-space:nowrap; '.$extraStyle);
        if (abs($val) < 0.005) {
            return ' class="right" style="'.$st.'"';
        }
        return ' class="right ac-tt-cell" style="'.$st.'" data-tt-projet="'.$proj_id.'" data-tt-type="'.dol_escape_htmltag($type).'" data-tt-title="'.dol_escape_htmltag($title).'" data-tt-mois="'.dol_escape_htmltag($ym).'"';
    };

    print '<div class="div-table-responsive">';
    print '<table class="tagtable nobottomiftotal liste" data-ajax-url="'.$url_ajax.'">';
    print '<tr class="liste_titre">';
    print '<th>'.$langs->trans('RubricCol').'</th>';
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
        print '<th class="right">'.dol_escape_htmltag($ym).$badge.'</th>';
    }
    print '<th class="right">'.$langs->trans('TotalPeriodCol').'</th>';
    print '</tr>';

    // === SECTION 1 : VENTES ===
    print '<tr class="oddeven">';
    print '<td><strong>FAC vente brute</strong></td>';
    $tot_fac_brute = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac_brute'][$ym] ?? 0.0);
        $tot_fac_brute += $val;
        print '<td'.$makeTtAttrs($pid, 'fac_brute', 'FAC vente brute', $ym, $val).'><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right nowraponall"><strong>'.price($tot_fac_brute).' €</strong></td>';
    print '</tr>';

    $specials = array(
        'autre_tiers'     => 'dont Autre tiers (Hors tiers projet)',
        'cotraitance_fac' => 'dont '.$langs->transnoentitiesnoconv('CotraitanceFac'),
        'cotraitance'     => $langs->transnoentitiesnoconv('CotraitanceFaf'),
        'revision'        => $langs->transnoentitiesnoconv('PriceRevision'),
        'penalite'        => $langs->transnoentitiesnoconv('PenaltiesFac'),
        'cie'             => $langs->transnoentitiesnoconv('CieFacFaf'),
    );
    $first_deduction_done = false;
    foreach ($specials as $skey => $slabel) {
        $tot_sp = 0.0;
        foreach ($months as $ym) { $tot_sp += (float) ($block[$skey][$ym] ?? 0.0); }
        if (abs($tot_sp) < 0.005) { continue; }

        // Flèche 1 : trait de séparation juste au-dessus de la 1ère ligne après les "dont ..."
        $row_sep = '';
        if (!in_array($skey, array('autre_tiers', 'cotraitance_fac'), true) && !$first_deduction_done) {
            $row_sep = $sep;
            $first_deduction_done = true;
        }

        print '<tr class="oddeven">';
        print '<td class="paddingleft opacitymedium" style="'.$row_sep.'">'.dol_escape_htmltag($slabel).'</td>';
        foreach ($months as $ym) {
            $val = (float) ($block[$skey][$ym] ?? 0.0);
            print '<td'.$makeTtAttrs($pid, $skey, $slabel, $ym, $val, $row_sep.' opacity:0.75;').'>'.price($val).' €</td>';
        }
        print '<td class="right nowraponall opacitymedium" style="'.$row_sep.'">'.price($tot_sp).' €</td>';
        print '</tr>';
    }

    // Flèche 2 : trait au-dessus de FAC (Ventes nettes)
    print '<tr class="oddeven">';
    print '<td style="'.$sep.'">'.$langs->trans('FacNetSales').'</td>';
    $tot_fac = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac'][$ym] ?? 0.0);
        $tot_fac += $val;
        print '<td'.$makeTtAttrs($pid, 'tab_fac', $langs->trans('FacNetSales'), $ym, $val, $sep).'>'.price($val).' €</td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'">'.price($tot_fac).' €</td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td>'.$langs->trans('WecFaeTitle').' <span class="opacitymedium small">'.$langs->trans('WecFaeSub').'</span></td>';
    $tot_wec = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['wec_fae'][$ym] ?? 0.0);
        $tot_wec += $val;
        print '<td'.$makeTtAttrs($pid, 'wec_fae', $langs->trans('WecFaeTitle').' '.$langs->trans('WecFaeSub'), $ym, $val).'>'.price($val).' €</td>';
    }
    print '<td class="right nowraponall">'.price($tot_wec).' €</td>';
    print '</tr>';

    print '<tr class="liste_total">';
    print '<td><strong>'.$langs->trans('FacNetSales').' + '.$langs->trans('WecFaeTitle').'</strong></td>';
    $tot_ca_prod = 0.0;
    foreach ($months as $ym) {
        $val = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $tot_ca_prod += $val;
        print '<td class="right nowraponall"><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right nowraponall"><strong>'.price($tot_ca_prod).' €</strong></td>';
    print '</tr>';
    // === SECTION 2 : ACHATS STOCK, CHANTIER & SOUS-TRAITANCE ===
    $interim_m        = $block['faf_products']['Z_INTERIM']['months'] ?? array();
    $tot_faf_chantier = array_fill_keys($months, 0.0);
    foreach ($months as $ym) {
        $tot_faf_chantier[$ym] = (float) ($block['achats_stock'][$ym] ?? 0.0)
                               + (float) ($block['achats_chantier'][$ym] ?? 0.0)
                               + (float) ($block['achats_st'][$ym] ?? 0.0)
                               + (float) ($interim_m[$ym] ?? 0.0);
    }

    print '<tr class="oddeven">';
    print '<td style="'.$sep.'">Achats Stock</td>';
    $tot_st = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['achats_stock'][$ym] ?? 0.0);
        $tot_st += $val;
        print '<td'.$makeTtAttrs($pid, 'faf_cat_stock', 'Achats Stock', $ym, $val, $sep).'>'.price($val).' €</td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'">'.price($tot_st).' €</td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td>Achats Chantier</td>';
    $tot_ac = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['achats_chantier'][$ym] ?? 0.0);
        $tot_ac += $val;
        print '<td'.$makeTtAttrs($pid, 'faf_cat_chantier', 'Achats Chantier', $ym, $val).'>'.price($val).' €</td>';
    }
    print '<td class="right nowraponall">'.price($tot_ac).' €</td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td>Achats Sous-traitance</td>';
    $tot_ast = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['achats_st'][$ym] ?? 0.0);
        $tot_ast += $val;
        print '<td'.$makeTtAttrs($pid, 'faf_cat_st', 'Achats Sous-traitance', $ym, $val).'>'.price($val).' €</td>';
    }
    print '<td class="right nowraponall">'.price($tot_ast).' €</td>';
    print '</tr>';

    // === SECTION 3 : HEURES & ACHATS INTÉRIM (Flèche 4 au-dessus d'Heures intérim) ===
    $hj       = $analyse->getHeuresParJour();
    $tot_hifg = array_sum($block['heures_interim_fg'] ?? array());

    print '<tr class="oddeven">';
    print '<td style="'.$sep.'">Heures intérim (Chantiers)</td>';
    $tot_hi = 0.0;
    foreach ($months as $ym) {
        $hi = (float) ($block['heures_interim'][$ym] ?? 0.0);
        $tot_hi += $hi;
        print '<td'.$makeTtAttrs($pid, 'time_interim_chantier', 'Heures intérim (Chantiers)', $ym, $hi, $sep).'>'.round($hi).' h <span class="opacitymedium small">('.price($hi / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'">'.round($tot_hi).' h <span class="opacitymedium small">('.price($tot_hi / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    print '</tr>';

    if (abs($tot_hifg) >= 0.01) {
        print '<tr class="oddeven">';
        print '<td>Heures intérim (Dépôt)</td>';
        foreach ($months as $ym) {
            $h = (float) ($block['heures_interim_fg'][$ym] ?? 0.0);
            print '<td'.$makeTtAttrs($pid, 'time_interim_fg', 'Heures intérim (Dépôt)', $ym, $h).'>'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        }
        print '<td class="right nowraponall">'.round($tot_hifg).' h <span class="opacitymedium small">('.price($tot_hifg / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        print '</tr>';
    }

    print '<tr class="oddeven">';
    print '<td><strong>FAF Intérimaires</strong></td>';
    $tot_fi = 0.0;
    foreach ($months as $ym) {
        $fi = (float) ($interim_m[$ym] ?? 0.0);
        $tot_fi += $fi;
        print '<td'.$makeTtAttrs($pid, 'faf_prod_Z_INTERIM', 'FAF Intérimaires', $ym, $fi).'><strong>'.price($fi).' €</strong></td>';
    }
    print '<td class="right nowraponall"><strong>'.price($tot_fi).' €</strong></td>';
    print '</tr>';

    // === SECTION 4 : HEURES & COÛT MO SALARIÉS (Flèche 5 au-dessus d'Heures salariés) ===
    $tot_hfg  = array_sum($block['heures_fg'] ?? array());
    $tot_mofg = array_sum($block['cout_mo_fg'] ?? array());

    print '<tr class="oddeven">';
    print '<td style="'.$sep.'">Heures salariés (Chantiers)</td>';
    $tot_h = 0.0;
    foreach ($months as $ym) {
        $h = (float) ($block['heures'][$ym] ?? 0.0);
        $tot_h += $h;
        print '<td'.$makeTtAttrs($pid, 'time_internal_chantier', 'Heures salariés (Chantiers)', $ym, $h, $sep).'>'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'">'.round($tot_h).' h <span class="opacitymedium small">('.price($tot_h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td><strong>'.$langs->trans('LaborCost').'</strong></td>';
    $tot_mo = 0.0;
    foreach ($months as $ym) {
        $c = (float) ($block['cout_mo'][$ym] ?? 0.0);
        $tot_mo += $c;
        print '<td class="right nowraponall"><strong>'.price($c).' €</strong></td>';
    }
    print '<td class="right nowraponall"><strong>'.price($tot_mo).' €</strong></td>';
    print '</tr>';

    if (abs($tot_hfg) >= 0.01) {
        print '<tr class="oddeven">';
        print '<td>Heures salariés (Dépôt)</td>';
        foreach ($months as $ym) {
            $h = (float) ($block['heures_fg'][$ym] ?? 0.0);
            print '<td'.$makeTtAttrs($pid, 'time_internal_fg', 'Heures salariés (Dépôt)', $ym, $h).'>'.round($h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        }
        print '<td class="right nowraponall">'.round($tot_hfg).' h <span class="opacitymedium small">('.price($tot_hfg / $hj, 0, '', 1, 2, 2).' j)</span></td>';
        print '</tr>';

        print '<tr class="oddeven">';
        print '<td><strong>Coût MO Dépôt</strong></td>';
        foreach ($months as $ym) {
            $c = (float) ($block['cout_mo_fg'][$ym] ?? 0.0);
            print '<td class="right nowraponall"><strong>'.price($c).' €</strong></td>';
        }
        print '<td class="right nowraponall"><strong>'.price($tot_mofg).' €</strong></td>';
        print '</tr>';
    }

    // === SECTION 5 : MARGE BRUTE (Flèche 6), FRAIS GÉNÉRAUX (Flèche 7) & RÉSULTAT NET (Flèche 8) ===
    print '<tr class="liste_total">';
    print '<td style="'.$sep.'"><strong>'.$langs->trans('GrossSiteMargin').'</strong></td>';
    $tot_mb = 0.0;
    foreach ($months as $ym) {
        $ca_m = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $mb   = $ca_m - $tot_faf_chantier[$ym] - ((float) ($block['cout_mo'][$ym] ?? 0.0));
        $tot_mb += $mb;
        print '<td class="right nowraponall" style="'.$sep.'"><strong>'.price($mb).' €</strong></td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'"><strong>'.price($tot_mb).' €</strong></td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td class="paddingleft opacitymedium" style="'.$sep.'">Achats Frais généraux</td>';
    $tot_afg = 0.0;
    foreach ($months as $ym) {
        $afg = (float) ($block['achats_fg'][$ym] ?? 0.0);
        $tot_afg += $afg;
        print '<td'.$makeTtAttrs($pid, 'faf_cat_fg', 'Achats Frais généraux', $ym, $afg, $sep.' opacity:0.75;').'>'.price($afg).' €</td>';
    }
    print '<td class="right nowraponall opacitymedium" style="'.$sep.'">'.price($tot_afg).' €</td>';
    print '</tr>';

    print '<tr class="oddeven">';
    print '<td><strong>Total '.$langs->trans('GeneralExpenses').'</strong> <span class="opacitymedium small">(Achats FG + MO FG)</span></td>';
    $tot_fg = 0.0;
    foreach ($months as $ym) {
        $fg = (float) ($block['frais_generaux'][$ym] ?? 0.0) + (float) ($block['cout_mo_fg'][$ym] ?? 0.0) + (float) ($block['achats_fg'][$ym] ?? 0.0);
        $tot_fg += $fg;
        print '<td class="right nowraponall"><strong>'.price($fg).' €</strong></td>';
    }
    print '<td class="right nowraponall"><strong>'.price($tot_fg).' €</strong></td>';
    print '</tr>';

    print '<tr class="liste_total">';
    print '<td style="'.$sep.'"><strong>'.$langs->trans('NetSiteResult').'</strong></td>';
    $tot_rn = 0.0;
    foreach ($months as $ym) {
        $ca_m = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0));
        $fg   = (float) ($block['frais_generaux'][$ym] ?? 0.0) + (float) ($block['cout_mo_fg'][$ym] ?? 0.0) + (float) ($block['achats_fg'][$ym] ?? 0.0);
        $rn   = $ca_m - $tot_faf_chantier[$ym] - ((float) ($block['cout_mo'][$ym] ?? 0.0)) - $fg;
        $tot_rn += $rn;
        print '<td class="right nowraponall" style="'.$sep.'"><strong>'.price($rn).' €</strong></td>';
    }
    print '<td class="right nowraponall" style="'.$sep.'"><strong>'.price($tot_rn).' €</strong></td>';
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
