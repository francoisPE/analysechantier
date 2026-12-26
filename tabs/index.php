<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "analysechantier@analysechantier"));

$end_ym = GETPOST('end_ym', 'alpha');
if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
    $end_ym = dol_print_date(dol_now(), '%Y-%m');
}
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(24, GETPOST('nb_prev_months', 'int'))) : 6;
$project_id     = GETPOST('project_id', 'int');
$status_filter  = GETPOST('status_filter', 'alpha');

$status_options = array(
    ''            => '-- Tous les états --',
    'Non démarré' => 'Non démarré (0 %)',
    'En cours'    => 'En cours (0 < 95 %)',
    'FAE'         => 'FAE (95 %+)',
    'Terminé'     => 'Terminé (100 %)',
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
llxHeader('', 'Suivi Mensuel Glissant Chantier', '', '', 0, 0, $arrayofjs);

print load_fiche_titre('Suivi Mensuel Glissant par Chantier', '', 'bill');

// Barre de filtres
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print 'Mois de fin : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
print '<span class="marginleftonly">Mois antérieurs : </span>';
print '<input type="number" name="nb_prev_months" value="'.((int) $nb_prev_months).'" min="0" max="24" class="flat width50"> ';
print '<span class="marginleftonly">Chantier : </span>';
$formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'maxwidth250');
print '<span class="marginleftonly">État avancement : </span>';
print $form->selectarray('status_filter', $status_options, $status_filter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
print ' <input type="submit" class="button marginleftonly" value="Filtrer">';
print '</div><br>';
print '</form>';
/**
 * Affiche un tableau mensuel glissant (Synthèse globale ou bloc Projet)
 */
function renderRollingTable(int $pid, array $block, array $months, array $faf_products, string $url_ajax): void
{
    $makeTtAttrs = static function (int $pid, string $type, string $title, string $ym, float $val): string {
        if ($pid <= 0 || abs($val) < 0.005) { return ''; }
        return ' style="cursor:help;" data-tt-type="'.dol_escape_htmltag($type).'" data-tt-title="'.dol_escape_htmltag($title).'" data-tt-projet="'.$pid.'" data-tt-mois="'.dol_escape_htmltag($ym).'"';
    };

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste" data-ajax-url="'.$url_ajax.'">';

    // Ligne 1 : En-têtes des mois + Total période
    print '<tr class="liste_titre">';
    print '<th>Rubrique</th>';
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
    print '<th class="right" style="background-color:#eef4fa;">Total Période</th>';
    print '</tr>';

    // Ligne FAC (Ventes nettes hors spéciaux)
    print '<tr class="oddeven">';
    print '<td><strong>FAC (Ventes nettes)</strong></td>';
    $tot_fac = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['fac'][$ym] ?? 0.0);
        $tot_fac += $val;
        print '<td class="right"'.$makeTtAttrs($pid, 'disp_fac', 'FAC (Ventes nettes)', $ym, $val).'>'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($tot_fac).' €</strong></td>';
    print '</tr>';

    // Lignes Comptes spéciaux (Pénalités, Révision, RG, CIE)
    $specials = array(
        'penalite' => 'Pénalités (FAC)',
        'revision' => 'Révision de prix',
        'rg'       => 'Retenue de Garantie (RG)',
        'cie'      => 'CIE (FAC & FAF)',
    );
    foreach ($specials as $skey => $slabel) {
        $tot_sp = 0.0;
        foreach ($months as $ym) { $tot_sp += (float) ($block[$skey][$ym] ?? 0.0); }
        if (abs($tot_sp) < 0.005) { continue; }

        print '<tr class="oddeven">';
        print '<td style="padding-left:15px;" class="opacitymedium">'.dol_escape_htmltag($slabel).'</td>';
        foreach ($months as $ym) {
            $val = (float) ($block[$skey][$ym] ?? 0.0);
            print '<td class="right"'.$makeTtAttrs($pid, $skey, $slabel, $ym, $val).'>'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9;">'.price($tot_sp).' €</td>';
        print '</tr>';
    }

    // Ligne Wec / FAE (Reliquat non facturé >= 95%)
    print '<tr class="oddeven">';
    print '<td><strong>Wec / FAE</strong> <span class="opacitymedium small">(Reliquat ≥ 95%)</span></td>';
    $tot_wec = 0.0;
    foreach ($months as $ym) {
        $val = (float) ($block['wec_fae'][$ym] ?? 0.0);
        $tot_wec += $val;
        print '<td class="right"'.$makeTtAttrs($pid, 'wec_fae', 'Wec / FAE (Reliquat ≥ 95%)', $ym, $val).'>'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($tot_wec).' €</strong></td>';
    print '</tr>';
    // Lignes FAF par produit d'achat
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
            print '<td class="right"'.$makeTtAttrs($pid, $tt_type, 'FAF : '.$plabel, $ym, $val).'>'.price($val).' €</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9;">'.price($tot_p).' €</td>';
        print '</tr>';
    }

    // Ligne Total FAF
    print '<tr class="oddeven" style="background-color:#f8f9fa;">';
    print '<td><strong>Total FAF (Achats)</strong></td>';
    $tot_faf_all = 0.0;
    foreach ($months as $ym) {
        $val = $tot_faf_by_month[$ym];
        $tot_faf_all += $val;
        print '<td class="right"'.$makeTtAttrs($pid, 'disp_faf', 'Total FAF (Achats)', $ym, $val).'><strong>'.price($val).' €</strong></td>';
    }
    print '<td class="right" style="background-color:#eef4fa;"><strong>'.price($tot_faf_all).' €</strong></td>';
    print '</tr>';

    // Ligne Marge Brute (FAC + Wec/FAE - Total FAF)
    print '<tr class="liste_total">';
    print '<td><strong>Marge Brute (FAC + Wec/FAE - FAF)</strong></td>';
    $tot_marge = 0.0;
    foreach ($months as $ym) {
        $m_val = ((float) ($block['fac'][$ym] ?? 0.0)) + ((float) ($block['wec_fae'][$ym] ?? 0.0)) - $tot_faf_by_month[$ym];
        $tot_marge += $m_val;
        $color = ($m_val < 0) ? ' style="color:#c00;"' : '';
        print '<td class="right"'.$color.'><strong>'.price($m_val).' €</strong></td>';
    }
    $tot_color = ($tot_marge < 0) ? ' style="color:#c00;"' : '';
    print '<td class="right"'.$tot_color.'><strong>'.price($tot_marge).' €</strong></td>';
    print '</tr>';

    print '</table>';
    print '</div><br>';
}
// =========================================================================
// 1. SYNTHÈSE GLOBALE (Tous chantiers confondus)
// =========================================================================
if ($project_id <= 0 && $status_filter === '') {
    print '<div class="fichecenter">';
    print '<div class="titre" style="margin-bottom:6px;"><strong>SYNTHÈSE GLOBALE (Tous chantiers)</strong></div>';
    renderRollingTable(0, $synthese, $months, $faf_products, $url_ajax);
    print '</div>';
}

// =========================================================================
// 2. DÉTAIL PAR CHANTIER (Trié par CA décroissant sur le mois de fin)
// =========================================================================
if (empty($projets)) {
    print '<div class="opacitymedium">Aucun chantier ne correspond aux critères sélectionnés sur cette période.</div>';
} else {
    foreach ($projets as $pid => $p) {
        $proj_link = ($pid > 0)
            ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        $st_badge = $p['status_badge'] ?? 'badge-status0';
        $st_label = $p['status_label'] ?? 'Non démarré';
        $st_pct   = (float) ($p['progress_pct'] ?? 0.0);

        $badge_html = ' <span class="badge '.dol_escape_htmltag($st_badge).' marginleftonly">';
        $badge_html .= dol_escape_htmltag($st_label).' ('.price($st_pct).' %)';
        $badge_html .= '</span>';

        print '<div class="fichecenter">';
        print '<div class="titre" style="margin-bottom:4px;">'.$proj_link.$badge_html.'</div>';
        print '<div class="fichecenter" style="background:#f8f9fa; border:1px solid #d8d8d8; border-radius:4px; padding:5px 10px; margin-bottom:6px; font-size:12px;">';
        print '<strong>Valeur du marché :</strong> ';
        print '<span class="marginleftonly">1. Devis signés : <strong>'.price($p['market_devis_ht'] ?? 0).' € HT</strong></span>';
        print '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">2. OS (Commandes clients) : <strong>'.price($p['market_os_ht'] ?? 0).' € HT</strong></span>';
        print '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">3. Cumul FAC nettes (hors pénalité, CIE, RG, révision) : <strong>'.price($p['market_fac_ht'] ?? 0).' € HT</strong></span>';
        print '</div>';

        renderRollingTable((int) $pid, $p['data'], $months, $faf_products, $url_ajax);
        print '</div>';
    }
}

llxFooter();
$db->close();
