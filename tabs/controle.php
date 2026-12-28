<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "accountancy", "analysechantier@analysechantier"));

$year          = GETPOSTISSET('year') ? GETPOSTINT('year') : (int) dol_print_date(dol_now(), '%Y');
$project_id    = GETPOSTINT('project_id');
$status_filter = GETPOST('status_filter', 'alpha');
$show_all      = ($project_id > 0) ? 1 : GETPOSTINT('show_all');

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

$data       = $analyse->getConsolidatedData($year, $project_id);
$projets    = $data['projets'];
$has_compta = $data['has_compta'];
$seuil      = $analyse->getSeuilEcart();
$url_ajax   = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

if ($status_filter !== '') {
    $projets = array_filter($projets, static fn(array $p): bool => ($p['status_label'] ?? 'Non démarré') === $status_filter);
}

// Par défaut, n'affiche que les chantiers avec au moins une anomalie (écart ou orphelin FAC/FAF)
$nb_total_projets = count($projets);
$nb_ok_hidden     = 0;
if (!$show_all) {
    $projets_errors = array();
    foreach ($projets as $pid => $p) {
        $has_pb = false;
        foreach (($p['months'] ?? array()) as $m) {
            if (!empty($m['has_alert_fac']) || !empty($m['has_alert_faf'])) {
                $has_pb = true;
                break;
            }
        }
        if ($has_pb) {
            $projets_errors[$pid] = $p;
        } else {
            $nb_ok_hidden++;
        }
    }
    $projets = $projets_errors;
}

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', $langs->trans('ControleCompta'), '', '', 0, 0, $arrayofjs);

print load_fiche_titre($langs->trans('ControlePageTitle'), '', 'accountancy');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print $langs->trans('YearLabel').' : <input type="number" name="year" value="'.((int) $year).'" min="2000" max="2100" class="flat width75"> ';
print '<span class="marginleftonly">'.$langs->trans('ProjectFilter').' : </span>';
print $formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'maxwidth250', 0, 0, '', 1);
print '<span class="marginleftonly">'.$langs->trans('ProgressFilter').' : </span>';
print $form->selectarray('status_filter', $status_options, $status_filter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
print '<label class="marginleftonly" style="cursor:pointer;"><input type="checkbox" name="show_all" value="1" '.($show_all ? 'checked' : '').'> '.$langs->trans('ShowAllProjects').'</label>';
print ' <input type="submit" class="button marginleftonly" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
print '</div><br>';
print '</form>';

if (!$show_all && $nb_ok_hidden > 0) {
    print '<div class="info" style="margin-bottom:10px;">';
    print '<strong>'.count($projets).'</strong> chantier(s) avec anomalie affiché(s) — <strong>'.$nb_ok_hidden.'</strong> chantier(s) conforme(s) masqué(s). ';
    print '<a href="'.$_SERVER["PHP_SELF"].'?year='.((int) $year).'&status_filter='.urlencode((string) $status_filter).'&show_all=1">'.$langs->trans('ShowAllProjects').'</a>';
    print '</div>';
}

if (empty($projets)) {
    $empty_msg = (!$show_all && $nb_total_projets > 0)
        ? $langs->trans('NoAnomalyForYear', (string) $year)
        : $langs->trans('NoDataForYear', (string) $year);
    print '<div class="opacitymedium">'.$empty_msg.'</div>';
} else {
    $status_key_map = array('Non démarré' => 'StatusNotStarted', 'En cours' => 'StatusInProgress', 'FAE' => 'StatusFAE', 'Terminé' => 'StatusCompleted');
    foreach ($projets as $pid => $p) {
        $proj_link = ($pid > 0)
            ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        $raw_st     = $p['status_label'] ?? 'Non démarré';
        $st_trans   = isset($status_key_map[$raw_st]) ? $langs->trans($status_key_map[$raw_st]) : $raw_st;
        $badge_html = ' <span class="badge '.dol_escape_htmltag($p['status_badge']).' marginleftonly">'.dol_escape_htmltag($st_trans).' ('.price($p['progress_pct']).' %)</span>';

        print '<div class="fichecenter">';
        print '<div class="titre" style="margin-bottom:6px;">'.$proj_link.$badge_html.'</div>';
        print $analyse->renderMarketLotsHeader($p['market_lots'] ?? array(), array('devis_ht' => $p['market_devis_ht'] ?? 0.0, 'os_ht' => $p['market_os_ht'] ?? 0.0, 'fac_ht' => $p['market_fac_ht'] ?? 0.0, 'cotraitance_ht' => $p['market_cotraitance_ht'] ?? 0.0));
        print '<div class="div-table-responsive">';
        print '<table class="tagtable liste" data-projet-id="'.((int) $pid).'" data-ajax-url="'.$url_ajax.'">';

        print '<tr class="liste_titre">';
        print '<th></th>';
        print '<th colspan="10" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupSalesFac').'</th>';
        print '<th colspan="3" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupSpecialsSit').'</th>';
        print '<th colspan="5" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupPurchasesFaf').'</th>';
        print '</tr>';

        print '<tr class="liste_titre">';
        print '<th>'.$langs->trans('Month').'</th>';
        print '<th class="right" data-tt-type="disp_fac" style="border-left:1px solid #ccc;">'.$langs->trans('ColFacByDev').'</th>';
        print '<th class="right" data-tt-type="cotraitance">'.$langs->trans('ColCotraitanceFaf').'</th>';
        print '<th class="right" data-tt-type="cotraitance_fac">'.$langs->trans('ColCotraitanceFac').'</th>';
        print '<th class="right" data-tt-type="penalite">'.$langs->trans('ColPenalties').'</th>';
        print '<th class="right" data-tt-type="cie">'.$langs->trans('ColCie').'</th>';
        print '<th class="right" data-tt-type="revision">'.$langs->trans('ColRevision').'</th>';
        print '<th class="right" data-tt-type="orph_fac">'.$langs->trans('ColOrphDev').'</th>';
        print '<th class="right" style="border-left:1px dashed #ccc;">'.$langs->trans('ColTabFac').'</th>';
        print '<th class="right">'.$langs->trans('ColCptFac').'</th>';
        print '<th class="center">'.$langs->trans('ColStatusFac').'</th>';
        print '<th class="right" data-tt-type="wec_fae" style="border-left:1px solid #ccc;">'.$langs->trans('WecFaeTitle').'</th>';
        print '<th class="right" data-tt-type="rg">'.$langs->trans('ColRg').'</th>';
        print '<th class="right" data-tt-type="prorata">'.$langs->trans('ColProrata').'</th>';
        print '<th class="right" data-tt-type="disp_faf" style="border-left:1px solid #ccc;">'.$langs->trans('ColDispFaf').'</th>';
        print '<th class="right" data-tt-type="orph_faf">'.$langs->trans('ColOrphFaf').'</th>';
        print '<th class="right">'.$langs->trans('ColTabFaf').'</th>';
        print '<th class="right">'.$langs->trans('ColCptFaf').'</th>';
        print '<th class="center">'.$langs->trans('ColStatusFaf').'</th>';
        print '</tr>';

        foreach ($p['months'] as $ym => $m) {
            $alert_fac = !empty($m['has_alert_fac']);
            $alert_faf = !empty($m['has_alert_faf']);

            $fac_tips = array();
            if (abs($m['orph_fac']) >= $seuil)      { $fac_tips[] = $langs->transnoentitiesnoconv('ColOrphDev').' : '.price($m['orph_fac']).' €'; }
            if (abs($m['ecart_fac_tab']) >= $seuil) { $fac_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColTabFac').' : '.price($m['ecart_fac_tab']).' €'; }
            if (abs($m['ecart_fac_cpt']) >= $seuil) { $fac_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColCptFac').' : '.price($m['ecart_fac_cpt']).' €'; }

            $faf_tips = array();
            if (abs($m['orph_faf']) >= $seuil)      { $faf_tips[] = $langs->transnoentitiesnoconv('ColOrphFaf').' : '.price($m['orph_faf']).' €'; }
            if (abs($m['ecart_faf_tab']) >= $seuil) { $faf_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColTabFaf').' : '.price($m['ecart_faf_tab']).' €'; }
            if (abs($m['ecart_faf_cpt']) >= $seuil) { $faf_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColCptFaf').' : '.price($m['ecart_faf_cpt']).' €'; }

            print '<tr class="oddeven">';
            print '<td data-ym="'.dol_escape_htmltag($ym).'"><strong>'.dol_escape_htmltag($ym).'</strong></td>';

            // 1. Bloc Ventes
            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_fac']).' €</td>';
            print '<td class="right">'.price($m['cotraitance']).' €</td>';
            print '<td class="right">'.price($m['cotraitance_fac']).' €</td>';
            print '<td class="right">'.price($m['penalite']).' €</td>';
            print '<td class="right">'.price($m['cie']).' €</td>';
            print '<td class="right">'.price($m['revision']).' €</td>';
            print '<td class="right"'.(abs($m['orph_fac']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_fac']).' €</td>';
            print '<td class="right" style="border-left:1px dashed #eee;">'.price($m['tab_fac']).' €</td>';
            print '<td class="right">'.($has_compta ? price($m['cpt_fac']).' €' : '<span class="opacitymedium">-</span>').'</td>';
            print '<td class="center">';
            if ($alert_fac) {
                $fac_ecart_val = 0.0;
                if (abs($m['ecart_fac_tab']) >= $seuil) {
                    $fac_ecart_val = (float) $m['ecart_fac_tab'];
                } elseif (abs($m['ecart_fac_cpt']) >= $seuil) {
                    $fac_ecart_val = (float) $m['ecart_fac_cpt'];
                } elseif (abs($m['orph_fac']) >= $seuil) {
                    $fac_ecart_val = (float) $m['orph_fac'];
                }
                $badge_txt = $langs->trans('BadgeGap').' ('.price($fac_ecart_val).' €)';
                print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $fac_tips)).'">'.dol_escape_htmltag($badge_txt).'</span>';
            } else {
                print '<span class="badge badge-status4">'.$langs->trans('BadgeOk').'</span>';
            }
            print '</td>';

            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['wec_fae']).' €</td>';
            print '<td class="right">'.price($m['rg']).' €</td>';
            print '<td class="right">'.price($m['prorata']).' €</td>';

            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_faf']).' €</td>';
            print '<td class="right"'.(abs($m['orph_faf']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_faf']).' €</td>';
            print '<td class="right">'.price($m['tab_faf']).' €</td>';
            print '<td class="right">'.($has_compta ? price($m['cpt_faf']).' €' : '<span class="opacitymedium">-</span>').'</td>';
            print '<td class="center">';
            if ($alert_faf) {
                $faf_ecart_val = 0.0;
                if (abs($m['ecart_faf_tab']) >= $seuil) {
                    $faf_ecart_val = (float) $m['ecart_faf_tab'];
                } elseif (abs($m['ecart_faf_cpt']) >= $seuil) {
                    $faf_ecart_val = (float) $m['ecart_faf_cpt'];
                } elseif (abs($m['orph_faf']) >= $seuil) {
                    $faf_ecart_val = (float) $m['orph_faf'];
                }
                $badge_faf_txt = $langs->trans('BadgeGap').' ('.price($faf_ecart_val).' €)';
                print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $faf_tips)).'">'.dol_escape_htmltag($badge_faf_txt).'</span>';
            } else {
                print '<span class="badge badge-status4">'.$langs->trans('BadgeOk').'</span>';
            }
            print '</td>';
            print '</tr>';
        }

        print '<tr class="liste_total">';
        print '<td><strong>'.$langs->trans('Total').' '.$year.'</strong></td>';
        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_disp_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_cotraitance']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_cotraitance_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_penalite']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_cie']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_revision']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_fac']).' €</strong></td>';
        print '<td class="right" style="border-left:1px dashed #ccc;"><strong>'.price($p['tot_tab_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.($has_compta ? price($p['tot_cpt_fac']).' €' : '-').'</strong></td>';
        print '<td></td>';
        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_wec_fae']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_rg']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_prorata']).' €</strong></td>';
        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_disp_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.($has_compta ? price($p['tot_cpt_faf']).' €' : '-').'</strong></td>';
        print '<td></td>';
        print '</tr>';

        print '</table></div><br></div>';
    }
}

llxFooter();
$db->close();
