<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->hasRight('analysechantier', 'menu', 'read')) { accessforbidden(); }
$langs->loadLangs(array("analysechantier@analysechantier", "projects", "users"));

$analyse        = new AnalyseChantier($db);
$formproject    = new FormProjets($db);
$action         = GETPOST('action', 'aZ09');
$default_end_ym = dol_print_date(dol_now(), '%Y-%m');
$end_ym         = preg_match('/^\d{4}-\d{2}$/', GETPOST('end_ym', 'alpha')) ? GETPOST('end_ym', 'alpha') : $default_end_ym;
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(36, GETPOSTINT('nb_prev_months'))) : 6;
$project_id     = GETPOSTINT('project_id');

if ($action === 'save_interim_users' && $user->admin) {
    $flags = array();
    foreach ((array) GETPOST('shown_users', 'array') as $uid) {
        if ((int) $uid > 0) { $flags[(int) $uid] = isset($_POST['interim_users'][(int) $uid]) ? 1 : 0; }
    }
    setEventMessages($analyse->interim->saveUsersInterimExtrafield($flags).' fiche(s) mise(s) à jour.', null, 'mesgs');
}

if ($action === 'merge_user' && $user->admin) {
    $src_id = GETPOSTINT('source_user_id');
    $tgt_id = GETPOSTINT('target_user_id');
    $res_m  = $analyse->interim->mergeUsers($src_id, $tgt_id);
    if ($res_m === 'deleted') {
        setEventMessages('Utilisateur #'.$src_id.' fusionné vers #'.$tgt_id.' (temps transférés et doublon supprimé).', null, 'mesgs');
    } elseif ($res_m === 'disabled') {
        setEventMessages('Utilisateur #'.$src_id.' fusionné vers #'.$tgt_id.' (temps transférés ; doublon désactivé car lié à d\'autres éléments Dolibarr).', null, 'warnings');
    } else {
        setEventMessages('Impossible de fusionner ces deux utilisateurs.', null, 'errors');
    }
}

$report      = $analyse->interim->getInterimVerificationReport($end_ym, $nb_prev_months, $project_id);
$months      = $report['months'];
$audit_users = $report['audit_users'];
$by_project  = $report['by_project'];

$arrayofjs = array('/analysechantier/js/verif_interimaire.js');
llxHeader('', 'Vérification Intérimaires', '', '', 0, 0, $arrayofjs);
print load_fiche_titre('Vérification des Intérimaires (Heures exclues vs Factures '.$report['account_pat'].')', '', 'user');

print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'"><div class="fichecenter" style="background:#f8f9fa; padding:10px; border:1px solid #ddd; border-radius:4px; margin-bottom:14px;">';
print '<span style="margin-right:15px;"><strong>Mois fin :</strong> <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"></span>';
print '<span style="margin-right:15px;"><strong>Mois préc. :</strong> <input type="number" name="nb_prev_months" min="0" max="36" value="'.$nb_prev_months.'" class="flat width50"></span>';
print '<span style="margin-right:15px;"><strong>Chantier :</strong> ';
$formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1);
print '</span><input type="submit" class="button small" value="'.$langs->trans('Refresh').'"></div></form>';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save_interim_users">';
print '<input type="hidden" name="end_ym" value="'.dol_escape_htmltag($end_ym).'"><input type="hidden" name="nb_prev_months" value="'.$nb_prev_months.'"><input type="hidden" name="project_id" value="'.$project_id.'">';
print '<div class="titre" style="margin-bottom:6px;"><strong>1. Salariés, Intérimaires et Doublons ('.count($audit_users).')</strong> ';
if ($user->admin) { print '<input type="submit" class="button small" value="Appliquer en masse">'; }
print '</div><div class="div-table-responsive" style="margin-bottom:18px;"><table class="tagtable liste">';
print '<tr class="liste_titre"><th>Utilisateur</th><th>Fonction (job)</th><th>Doublons / Similarités</th><th class="right">Heures (Période / Total)</th><th class="center">Extrafield Intérimaire</th><th class="center">Fusionner doublon</th></tr>';

foreach ($audit_users as $u) {
    $uid = (int) $u['id'];
    $chk = ($u['ef_interim'] === 1 || strtoupper(trim($u['job'])) === 'INTERIMAIRE' || !empty($u['dup_interim']));
    $bg  = ($u['ef_interim'] !== 1 && $chk) ? ' style="background-color:#fff8e5;"' : '';
    print '<tr class="oddeven"'.$bg.'>';
    print '<td><input type="hidden" name="shown_users[]" value="'.$uid.'"><a href="'.DOL_URL_ROOT.'/user/card.php?id='.$uid.'" target="_blank"><strong>'.dol_escape_htmltag($u['fullname']).'</strong></a> (#'.$uid.')'.($u['statut'] === 0 ? ' <span class="badge badge-status0">Inactif</span>' : '').'</td>';
    print '<td>'.dol_escape_htmltag($u['job'] ?: '-').'</td>';
    print '<td>'.(!empty($u['duplicates']) ? '<span class="badge badge-status8">Similaire</span> '.dol_escape_htmltag(implode(', ', $u['duplicates'])) : '-').'</td>';
    print '<td class="right nowraponall"><strong>'.price($u['hours']).' h</strong> <span class="opacitymedium small">(Tot: '.price($u['hours_total']).' h)</span></td>';
    print '<td class="center"><input type="checkbox" name="interim_users['.$uid.']" value="1"'.($chk ? ' checked' : '').($user->admin ? '' : ' disabled').'></td>';
    print '<td class="center">';
    if (!empty($u['duplicates']) && $user->admin && $uid !== (int) $user->id) {
        print '<select class="flat small merge-target-'.$uid.'" style="max-width:160px;">';
        foreach ($audit_users as $cand) {
            $cid = (int) $cand['id'];
            if ($cid === $uid) { continue; }
            $sel = (in_array($cand['fullname'].' (#'.$cid.')', $u['duplicates'], true)) ? ' selected' : '';
            print '<option value="'.$cid.'"'.$sel.'>'.dol_escape_htmltag($cand['fullname']).' (#'.$cid.')</option>';
        }
        $src_label = dol_escape_htmltag($u['fullname'].' (#'.$uid.')');
        print '</select> <button type="button" class="butAction small ac-merge-user-btn" data-src-id="'.$uid.'" data-src-name="'.$src_label.'" title="Supprime/désactive '.$src_label.' et transfère ses heures vers le compte sélectionné">Fusionner</button>';
    } else { print '<span class="opacitymedium">-</span>'; }
    print '</td></tr>';
}
print '</table></div></form>';
print '<form id="ac-merge-form" method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="merge_user">';
print '<input type="hidden" name="end_ym" value="'.dol_escape_htmltag($end_ym).'">';
print '<input type="hidden" name="nb_prev_months" value="'.$nb_prev_months.'">';
print '<input type="hidden" name="project_id" value="'.$project_id.'">';
print '<input type="hidden" name="source_user_id" id="ac-merge-src" value="0">';
print '<input type="hidden" name="target_user_id" id="ac-merge-tgt" value="0">';
print '</form>';

// Tableau 2 : Contrôle global mensuel
$hj = $report['heures_jour'];
print '<div class="titre" style="margin-bottom:6px;"><strong>2. Contrôle global mensuel : Heures intérimaires pointées vs Factures '.$report['account_pat'].'</strong></div>';
print '<div class="div-table-responsive" style="margin-bottom:18px;"><table class="tagtable liste"><tr class="liste_titre">';
print '<th>Rubrique</th>';
foreach ($months as $ym) { print '<th class="right">'.dol_escape_htmltag($ym).'</th>'; }
print '<th class="right" style="background-color:#eef4fa;">Total Période</th></tr>';

// Ligne 1a : Temps intérimaires Chantiers
print '<tr class="oddeven"><td>Temps intérimaires pointés — <strong>Chantiers</strong></td>';
$tot_ghc = array_sum($report['global_hours_chantier']);
foreach ($months as $ym) {
    $h = $report['global_hours_chantier'][$ym];
    print '<td class="right nowraponall">'.($h > 0 ? round((float) $h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span>' : '-').'</td>';
}
print '<td class="right nowraponall" style="background-color:#f9f9f9;">'.round((float) $tot_ghc).' h <span class="opacitymedium small">('.price($tot_ghc / $hj, 0, '', 1, 2, 2).' j)</span></td></tr>';

// Ligne 1b : Temps intérimaires Stock / Frais généraux
print '<tr class="oddeven"><td>Temps intérimaires pointés — <strong>Dépôt</strong></td>';
$tot_ghfg = array_sum($report['global_hours_fg']);
foreach ($months as $ym) {
    $h = $report['global_hours_fg'][$ym];
    print '<td class="right nowraponall">'.($h > 0 ? round((float) $h).' h <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span>' : '-').'</td>';
}
print '<td class="right nowraponall" style="background-color:#f9f9f9;">'.round((float) $tot_ghfg).' h <span class="opacitymedium small">('.price($tot_ghfg / $hj, 0, '', 1, 2, 2).' j)</span></td></tr>';

// Ligne 1c : Total Temps intérimaires
print '<tr class="oddeven" style="background-color:#f4f6f9;"><td><strong>Total Temps intérimaires pointés</strong></td>';
$tot_gh = array_sum($report['global_hours']);
foreach ($months as $ym) {
    $h = $report['global_hours'][$ym];
    print '<td class="right nowraponall">'.($h > 0 ? '<strong>'.round((float) $h).' h</strong> <span class="opacitymedium small">('.price($h / $hj, 0, '', 1, 2, 2).' j)</span>' : '-').'</td>';
}
print '<td class="right nowraponall" style="background-color:#eef4fa;"><strong>'.round((float) $tot_gh).' h</strong> <span class="opacitymedium small">('.price($tot_gh / $hj, 0, '', 1, 2, 2).' j)</span></td></tr>';

// Ligne 2 : Valorisation théorique
print '<tr class="oddeven"><td class="opacitymedium">Valorisation théorique ('.$report['cout_horaire'].' €/h)</td>';
$tot_gv = array_sum($report['global_hours_valor']);
foreach ($months as $ym) { print '<td class="right nowraponall opacitymedium">'.($report['global_hours_valor'][$ym] > 0 ? price($report['global_hours_valor'][$ym]).' €' : '-').'</td>'; }
print '<td class="right nowraponall opacitymedium" style="background-color:#f9f9f9;">'.price($tot_gv).' €</td></tr>';

// Ligne 3 : Factures Intérimaires (621%)
print '<tr class="oddeven"><td><strong>Achats Intérimaires ('.$report['account_pat'].')</strong></td>';
$tot_gf = array_sum($report['global_faf_ht']);
foreach ($months as $ym) {
    $f = $report['global_faf_ht'][$ym];
    $links = array();
    foreach (($report['global_faf_items'][$ym] ?? array()) as $fi) {
        $links[] = '<a href="'.DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fi['id'].'" target="_blank" title="'.price($fi['ht']).' €">'.dol_escape_htmltag($fi['ref']).'</a>';
    }
    $sub = !empty($links) ? '<div class="small">'.implode(', ', $links).'</div>' : '';
    print '<td class="right nowraponall">'.(abs($f) >= 0.005 ? '<strong>'.price($f).' €</strong>'.$sub : '-').'</td>';
}
print '<td class="right nowraponall" style="background-color:#eef4fa;"><strong>'.price($tot_gf).' €</strong></td></tr>';

// Ligne 4 : Coût horaire réel constaté
print '<tr class="liste_total"><td><strong>Coût horaire réel intérim (Factures / Heures)</strong></td>';
foreach ($months as $ym) {
    $h = $report['global_hours'][$ym]; $f = $report['global_faf_ht'][$ym];
    print '<td class="right nowraponall">'.($h > 0.01 ? price($f / $h, 0, '', 1, 2, 2).' €/h' : '-').'</td>';
}
print '<td class="right nowraponall">'.($tot_gh > 0.01 ? '<strong>'.price($tot_gf / $tot_gh, 0, '', 1, 2, 2).' €/h</strong>' : '-').'</td></tr>';
print '</table></div>';

// Tableau 3 : Ventilation des heures intérimaires par projet (avec badge Stock / Frais généraux)
print '<div class="titre" style="margin-bottom:6px;"><strong>3. Ventilation des heures intérimaires pointées par chantier / Stock-FG</strong></div>';
print '<div class="div-table-responsive"><table class="tagtable liste"><tr class="liste_titre"><th>Projet</th><th>Type</th>';
foreach ($months as $ym) { print '<th class="right">'.dol_escape_htmltag($ym).'</th>'; }
print '<th class="right" style="background-color:#eef4fa;">Total Période</th></tr>';
foreach ($by_project as $p) {
    $th    = array_sum($p['hours']);
    $plbl  = ($p['id'] > 0) ? '<a href="'.dol_buildpath('/analysechantier/tabs/chantier_recap.php', 1).'?id='.$p['id'].'"><strong>'.dol_escape_htmltag($p['ref'].' - '.$p['titre']).'</strong></a>' : '<strong>'.dol_escape_htmltag($p['ref'].' - '.$p['titre']).'</strong>';
    $tbadg = !empty($p['is_stock_fg']) ? '<span class="badge badge-status1">Stock / Frais généraux</span>' : '<span class="badge badge-status4">Chantier</span>';
    print '<tr class="oddeven"><td>'.$plbl.'</td><td>'.$tbadg.'</td>';
    foreach ($months as $ym) { print '<td class="right nowraponall">'.($p['hours'][$ym] > 0 ? round((float) $p['hours'][$ym]).' h' : '-').'</td>'; }
    print '<td class="right nowraponall" style="background-color:#eef4fa;"><strong>'.round((float) $th).' h</strong> <span class="opacitymedium small">('.price($th / $hj, 0, '', 1, 2, 2).' j)</span></td></tr>';
}
print '</table></div>';
llxFooter();
$db->close();
