<?php
ob_start();
@ini_set('display_errors', '0');

if (!defined('NOCSRFCHECK'))    define('NOCSRFCHECK', 1);
if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', 1);
if (!defined('NOREQUIREMENU'))  define('NOREQUIREMENU', 1);
if (!defined('NOREQUIREHTML'))  define('NOREQUIREHTML', 1);
if (!defined('NOREQUIREAJAX'))  define('NOREQUIREAJAX', 1);

$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

function acSendJsonAndExit(array $payload, DoliDB $db): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode($payload);
    $db->close();
    exit;
}

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    acSendJsonAndExit(array('error' => 'Access denied'), $db);
}

// Libère immédiatement le verrou de session PHP pour éviter tout blocage parallèle
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "accountancy", "analysechantier@analysechantier"));

$step          = GETPOST('step', 'aZ09');
$project_id    = GETPOSTINT('project_id');
$ym            = GETPOST('ym', 'alpha');
$status_filter = GETPOST('status_filter', 'alpha');
$has_compta    = (bool) GETPOSTINT('has_compta');

$analyse = new AnalyseChantier($db);

if ($step === 'list') {
    $cand = $analyse->controle->getCandidateProjects($project_id, $status_filter);
    $list = array_map(static fn(array $p): array => array('id' => $p['id'], 'ref' => $p['ref'], 'titre' => $p['titre'], 'months' => $p['months']), $cand['projects']);
    acSendJsonAndExit(array('projects' => $list, 'has_compta' => $cand['has_compta'] ? 1 : 0), $db);
}

if ($step === 'header') {
    $p = $analyse->controle->getSingleProjectHeaderData($project_id);
    if ($p === null) {
        acSendJsonAndExit(array('html' => ''), $db);
    }

    $url_ajax       = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);
    $status_key_map = array('Non démarré' => 'StatusNotStarted', 'En cours' => 'StatusInProgress', 'FAE' => 'StatusFAE', 'Terminé' => 'StatusCompleted');
    $pid            = (int) $p['id'];
    $proj_link      = ($pid > 0)
        ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
        : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

    $raw_st      = $p['status_label'] ?? 'Non démarré';
    $st_trans    = isset($status_key_map[$raw_st]) ? $langs->trans($status_key_map[$raw_st]) : $raw_st;
    $market_mode = (string) ($p['market_mode'] ?? 'os');
    $mode_badge  = ($pid > 0)
        ? (($market_mode === 'devis_seul')
            ? ' <span class="badge badge-status1 marginleftonly">Base : Devis signés/facturés (sans OS)</span>'
            : ' <span class="badge badge-status4 marginleftonly">Base : Marché OS + Avenants</span>')
        : '';
    $orph_ht    = (float) ($p['orphan_ht'] ?? 0.0);
    $orph_badge = ($pid > 0 && abs($orph_ht) >= $analyse->getSeuilEcart())
        ? ' <a href="'.dol_buildpath('/analysechantier/tabs/devis_tache_st.php', 1).'?id='.$pid.'" class="badge badge-status8 marginleftonly" style="text-decoration:none;" title="Des lignes de factures clients ne sont pas rattachées à un devis/tâche ('.price($orph_ht).' € HT). Cliquez pour affecter."><span class="fas fa-exclamation-triangle paddingright"></span>Dispatch incomplet ('.price($orph_ht).' € orphelins)</a>'
        : '';
    $badge_html  = ' <span class="badge '.dol_escape_htmltag($p['status_badge']).' marginleftonly">'.dol_escape_htmltag($st_trans).' ('.price($p['progress_pct']).' %)</span>'.$mode_badge.$orph_badge;

    ob_start();
    print '<div class="fichecenter" id="ac-proj-block-'.$pid.'">';
    print '<div class="titre" style="margin-bottom:6px;">'.$proj_link.$badge_html.'</div>';
    print $analyse->renderMarketLotsHeader($p['market_lots'], $p['market_totals'] ?? array());
    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste" id="ac-proj-table-'.$pid.'" data-projet-id="'.$pid.'" data-ajax-url="'.$url_ajax.'">';
    print '<thead>';
    print '<tr class="liste_titre"><th></th><th colspan="13" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupSalesFac').'</th><th colspan="3" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupSpecialsSit').'</th><th colspan="5" class="center" style="border-left:1px solid #ccc;">'.$langs->trans('GroupPurchasesFaf').'</th></tr>';
    print '<tr class="liste_titre"><th>'.$langs->trans('Month').'</th>';
    print '<th class="right" data-tt-type="disp_fac" style="border-left:1px solid #ccc;">'.$langs->trans('ColFacByDev').'</th>';
    print '<th class="right">Avancement</th>';
    print '<th class="right" data-tt-type="cotraitance_fac">'.$langs->trans('ColCotraitanceFac').'</th>';
    print '<th class="right" data-tt-type="cotraitance">'.$langs->trans('ColCotraitanceFaf').'</th>';
    print '<th class="right" data-tt-type="penalite">'.$langs->trans('ColPenalties').'</th>';
    print '<th class="right" data-tt-type="cie">'.$langs->trans('ColCie').'</th>';
    print '<th class="right" data-tt-type="revision">'.$langs->trans('ColRevision').'</th>';
    print '<th class="right" data-tt-type="autre_tiers">'.$langs->trans('ColOtherTier').'</th>';
    print '<th class="right" data-tt-type="orph_fac">'.$langs->trans('ColOrphDev').'</th>';
    print '<th class="right" data-tt-type="tab_fac" style="border-left:1px dashed #ccc;">'.$langs->trans('ColTabFac').'</th>';
    print '<th class="right" data-tt-type="tab_fac_autre_tiers">'.$langs->trans('ColTabFacOtherTier').'</th>';
    print '<th class="right" data-tt-type="cpt_fac">'.$langs->trans('ColCptFac').'</th>';
    print '<th class="center">'.$langs->trans('ColStatusFac').'</th>';
    print '<th class="right" data-tt-type="wec_fae" style="border-left:1px solid #ccc;">'.$langs->trans('WecFaeTitle').'</th>';
    print '<th class="right" data-tt-type="rg">'.$langs->trans('ColRg').'</th>';
    print '<th class="right" data-tt-type="prorata">'.$langs->trans('ColProrata').'</th>';
    print '<th class="right" data-tt-type="disp_faf" style="border-left:1px solid #ccc;">'.$langs->trans('ColDispFaf').'</th>';
    print '<th class="right" data-tt-type="orph_faf">'.$langs->trans('ColOrphFaf').'</th>';
    print '<th class="right" data-tt-type="tab_faf">'.$langs->trans('ColTabFaf').'</th>';
    print '<th class="right" data-tt-type="cpt_faf">'.$langs->trans('ColCptFaf').'</th>';
    print '<th class="center">'.$langs->trans('ColStatusFaf').'</th></tr>';
    print '</thead><tbody></tbody><tfoot></tfoot></table></div><br></div>';

    $header_html = (string) ob_get_clean();
    acSendJsonAndExit(array('html' => $header_html), $db);
}

if ($step === 'row') {
    $m     = $analyse->controle->getSingleMonthRowData($project_id, $ym, $has_compta);
    $seuil = $analyse->getSeuilEcart();

    $alert_fac = !empty($m['has_alert_fac']);
    $alert_faf = !empty($m['has_alert_faf']);
    $fac_tips  = array();
    if (abs($m['orph_fac']) >= $seuil)      { $fac_tips[] = $langs->transnoentitiesnoconv('ColOrphDev').' : '.price($m['orph_fac']).' €'; }
    if (abs($m['ecart_fac_tab']) >= $seuil) { $fac_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColTabFac').' : '.price($m['ecart_fac_tab']).' €'; }
    if (abs($m['ecart_fac_cpt']) >= $seuil) { $fac_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColCptFac').' : '.price($m['ecart_fac_cpt']).' €'; }
    $faf_tips  = array();
    if (abs($m['orph_faf']) >= $seuil)      { $faf_tips[] = $langs->transnoentitiesnoconv('ColOrphFaf').' : '.price($m['orph_faf']).' €'; }
    if (abs($m['ecart_faf_tab']) >= $seuil) { $faf_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColTabFaf').' : '.price($m['ecart_faf_tab']).' €'; }
    if (abs($m['ecart_faf_cpt']) >= $seuil) { $faf_tips[] = $langs->transnoentitiesnoconv('BadgeGap').' '.$langs->transnoentitiesnoconv('ColCptFaf').' : '.price($m['ecart_faf_cpt']).' €'; }

    $fac_br_html = (abs((float) ($m['tab_fac_brouillon'] ?? 0.0)) >= 0.005)
        ? '<br><span class="opacitymedium small"><em>+ '.price((float) $m['tab_fac_brouillon']).' € (brouillon)</em></span>'
        : '';
    $faf_br_html = (abs((float) ($m['tab_faf_brouillon'] ?? 0.0)) >= 0.005)
        ? '<br><span class="opacitymedium small"><em>+ '.price((float) $m['tab_faf_brouillon']).' € (brouillon)</em></span>'
        : '';
    $prog_cell_html = '<span class="opacitymedium">-</span>';
    $tot_marc       = 0.0;
    if ($project_id > 0) {
        $p_prog = new Project($db);
        if ($p_prog->fetch($project_id) > 0) {
            $mv_p     = $analyse->calcul->computeProjectMarketValues($p_prog);
            $tot_marc = (float) ($mv_p['totals']['grand_total_ht'] ?? 0.0);
            $bd_p     = $analyse->calcul->getProjectDispFacBreakdown($p_prog, $mv_p['lots'] ?? array());
            $cum_disp = 0.0;
            foreach ($bd_p['disp_by_month'] as $k_ym => $v_disp) {
                if ((string) $k_ym <= $ym) { $cum_disp += (float) $v_disp; }
            }
            if ($tot_marc > 0.0) {
                $m_pct = round((((float) $m['disp_fac']) / $tot_marc) * 100.0, 1);
                $c_pct = round(($cum_disp / $tot_marc) * 100.0, 1);
                $prog_cell_html = '<strong>'.price($m_pct).' %</strong><br><span class="opacitymedium small">Cumul : '.price($c_pct).' %</span>';
            }
        }
    }

    ob_start();
    print '<tr class="oddeven"><td data-ym="'.dol_escape_htmltag($ym).'"><strong>'.dol_escape_htmltag($ym).'</strong></td>';
    print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_fac']).' €</td>';
    print '<td class="right nowraponall" data-market-ht="'.((float) ($tot_marc ?? 0.0)).'">'.$prog_cell_html.'</td>';
    print '<td class="right">'.price($m['cotraitance_fac']).' €</td>';
    print '<td class="right">'.price($m['cotraitance']).' €</td>';
    print '<td class="right">'.price($m['penalite']).' €</td>';
    print '<td class="right">'.price($m['cie']).' €</td>';
    print '<td class="right">'.price($m['revision']).' €</td>';
    print '<td class="right">'.price($m['autre_tiers']).' €</td>';
    print '<td class="right"'.(abs($m['orph_fac']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_fac']).' €</td>';
    print '<td class="right" style="border-left:1px dashed #eee;">'.price($m['tab_fac']).' €'.$fac_br_html.'</td>';
    print '<td class="right">'.price($m['tab_fac_autre_tiers']).' €</td>';
    print '<td class="right">'.($has_compta ? price($m['cpt_fac']).' €' : '<span class="opacitymedium">-</span>').'</td>';
    print '<td class="center">';
    if ($alert_fac) {
        $v = (abs($m['ecart_fac_tab']) >= $seuil) ? (float) $m['ecart_fac_tab'] : ((abs($m['ecart_fac_cpt']) >= $seuil) ? (float) $m['ecart_fac_cpt'] : (float) $m['orph_fac']);
        print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $fac_tips)).'">'.dol_escape_htmltag($langs->trans('BadgeGap').' ('.price($v).' €)').'</span>';
    } else { print '<span class="badge badge-status4">'.$langs->trans('BadgeOk').'</span>'; }
    print '</td>';
    print '<td class="right" style="border-left:1px solid #eee;">'.price($m['wec_fae']).' €</td>';
    print '<td class="right">'.price($m['rg']).' €</td>';
    print '<td class="right">'.price($m['prorata']).' €</td>';
    print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_faf']).' €</td>';
    print '<td class="right"'.(abs($m['orph_faf']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_faf']).' €</td>';
    print '<td class="right">'.price($m['tab_faf']).' €'.$faf_br_html.'</td>';
    print '<td class="right">'.($has_compta ? price($m['cpt_faf']).' €' : '<span class="opacitymedium">-</span>').'</td>';
    print '<td class="center">';
    if ($alert_faf) {
        $vf = (abs($m['ecart_faf_tab']) >= $seuil) ? (float) $m['ecart_faf_tab'] : ((abs($m['ecart_faf_cpt']) >= $seuil) ? (float) $m['ecart_faf_cpt'] : (float) $m['orph_faf']);
        print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $faf_tips)).'">'.dol_escape_htmltag($langs->trans('BadgeGap').' ('.price($vf).' €)').'</span>';
    } else { print '<span class="badge badge-status4">'.$langs->trans('BadgeOk').'</span>'; }
    print '</td></tr>';

    $row_html = (string) ob_get_clean();
    acSendJsonAndExit(array('html' => $row_html, 'values' => $m, 'has_problem' => ($alert_fac || $alert_faf)), $db);
}

acSendJsonAndExit(array('error' => 'Invalid step'), $db);
