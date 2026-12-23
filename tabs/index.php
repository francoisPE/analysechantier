<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "propal", "analysechantier@analysechantier"));

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$end_ym = GETPOST('end_ym', 'alpha');
if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
    $end_ym = dol_print_date(dol_now(), '%Y-%m');
}
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(24, GETPOST('nb_prev_months', 'int'))) : 6;

$project = new Project($db);
$is_project_tab = false;

if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) > 0) {
        $is_project_tab = true;
        $id = $project->id;
    }
}

$form = new Form($db);
$analyse = new AnalyseChantier($db);
$seuil = $analyse->getSeuilEcart();

$target_pid = $is_project_tab ? $id : 0;
$report = $analyse->getRollingMonthsReport($end_ym, $nb_prev_months, $target_pid);

$months       = $report['months'];
$synthese     = $report['synthese'];
$projets      = $report['projets'];
$faf_products = $report['faf_products'];
$has_compta   = $report['has_compta'];

$dev_unassigned_by_proj = $analyse->getUnassignedPropalCounts($target_pid);

/**
 * Helper d'affichage d'un bloc complet (Synthèse ou Projet) conforme à la maquette
 */
function renderRollingBlock($title_html, $block, $months, $faf_products, $has_compta, $seuil, $is_synthese = false)
{
    $colspan = count($months) + 2; // Libellé + N mois + Total période
    $row_bg  = $is_synthese ? 'background-color:#eef4fa;' : 'background-color:#f4f4f4;';

    print '<tr class="liste_titre" style="'.$row_bg.'">';
    print '<td colspan="'.$colspan.'"><strong>'.$title_html.'</strong></td>';
    print '</tr>';

    // Ligne 1 : Somme FAC dispatché (avec suppression sous-traitance)
    print '<tr class="oddeven">';
    print '<td><strong>Somme FAC dispatché (avec suppression sous-traitance)</strong></td>';
    $tot_fac = 0;
    foreach ($months as $ym) {
        $val = isset($block['fac'][$ym]) ? (float) $block['fac'][$ym] : 0;
        $tot_fac += $val;
        $yr = substr($ym, 0, 4);
        $badge = '';
        if (!empty($block['alerts'][$ym]['has_alert_fac'])) {
            $url_c = dol_buildpath('/analysechantier/tabs/controle.php?year='.$yr, 1);
            $badge = ' <a href="'.$url_c.'" title="Écart ou orphelins détectés sur '.$ym.' — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>';
        }
        print '<td class="right"><strong>'.price($val).' €</strong>'.$badge.'</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($tot_fac).' €</strong></td>';
    print '</tr>';

    // Ligne 2 : Pénalité
    print '<tr class="oddeven">';
    print '<td style="padding-left:20px;">Pénalité</td>';
    $tot_pen = 0;
    foreach ($months as $ym) {
        $val = isset($block['penalite'][$ym]) ? (float) $block['penalite'][$ym] : 0;
        $tot_pen += $val;
        print '<td class="right" style="color:#0055aa;">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; color:#0055aa;">'.price($tot_pen).' €</td>';
    print '</tr>';

    // Ligne 3 : Correction prix (Révision)
    print '<tr class="oddeven">';
    print '<td style="padding-left:20px;">Correction prix</td>';
    $tot_rev = 0;
    foreach ($months as $ym) {
        $val = isset($block['revision'][$ym]) ? (float) $block['revision'][$ym] : 0;
        $tot_rev += $val;
        print '<td class="right" style="color:#0055aa;">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; color:#0055aa;">'.price($tot_rev).' €</td>';
    print '</tr>';

    // Ligne 4 : RG
    print '<tr class="oddeven">';
    print '<td style="padding-left:20px;">RG</td>';
    $tot_rg = 0;
    foreach ($months as $ym) {
        $val = isset($block['rg'][$ym]) ? (float) $block['rg'][$ym] : 0;
        $tot_rg += $val;
        print '<td class="right" style="color:#0055aa;">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; color:#0055aa;">'.price($tot_rg).' €</td>';
    print '</tr>';

    // Séparateur léger entre ventes et achats
    print '<tr><td colspan="'.$colspan.'" style="height:4px; background-color:#fafafa; padding:0;"></td></tr>';

    // Lignes 5 : Somme FAF dispatché -> une ligne par produit d'achat
    $block_products = isset($block['faf_products']) ? $block['faf_products'] : array();
    $keys_to_show = $is_synthese ? array_keys($faf_products) : array_keys($block_products);

    if (empty($keys_to_show)) {
        print '<tr class="oddeven">';
        print '<td><strong>Somme FAF dispatché</strong> <span class="opacitymedium">(aucun achat)</span></td>';
        foreach ($months as $ym) {
            $yr = substr($ym, 0, 4);
            $badge = '';
            if (!empty($block['alerts'][$ym]['has_alert_faf'])) {
                $url_c = dol_buildpath('/analysechantier/tabs/controle.php?year='.$yr, 1);
                $badge = ' <a href="'.$url_c.'" title="Écart ou orphelins achats sur '.$ym.'"><span class="badge badge-status8 marginleftonlyshort">!</span></a>';
            }
            print '<td class="right">0,00 €'.$badge.'</td>';
        }
        print '<td class="right" style="background-color:#f9f9f9;">0,00 €</td>';
        print '</tr>';
    } else {
        $first_prod = true;
        foreach ($keys_to_show as $pkey) {
            $plabel = isset($faf_products[$pkey]) ? $faf_products[$pkey] : (isset($block_products[$pkey]['label']) ? $block_products[$pkey]['label'] : $pkey);
            print '<tr class="oddeven">';
            print '<td><strong>FAF :</strong> '.dol_escape_htmltag($plabel).'</td>';
            $tot_p = 0;
            foreach ($months as $ym) {
                $val = isset($block_products[$pkey]['months'][$ym]) ? (float) $block_products[$pkey]['months'][$ym] : 0;
                $tot_p += $val;
                $yr = substr($ym, 0, 4);
                $badge = '';
                if ($first_prod && !empty($block['alerts'][$ym]['has_alert_faf'])) {
                    $url_c = dol_buildpath('/analysechantier/tabs/controle.php?year='.$yr, 1);
                    $badge = ' <a href="'.$url_c.'" title="Écart ou orphelins achats sur '.$ym.' — Voir Contrôle Compta"><span class="badge badge-status8 marginleftonlyshort">!</span></a>';
                }
                print '<td class="right">'.price($val).' €'.$badge.'</td>';
            }
            print '<td class="right" style="background-color:#f9f9f9;">'.price($tot_p).' €</td>';
            print '</tr>';
            $first_prod = false;
        }
    }

    // Ligne 6 : CIE (provenant d'une FAC ou d'une FAF)
    print '<tr class="oddeven">';
    print '<td style="padding-left:20px;">CIE</td>';
    $tot_cie = 0;
    foreach ($months as $ym) {
        $val = isset($block['cie'][$ym]) ? (float) $block['cie'][$ym] : 0;
        $tot_cie += $val;
        print '<td class="right" style="color:#0055aa;">'.price($val).' €</td>';
    }
    print '<td class="right" style="background-color:#f9f9f9; color:#0055aa;">'.price($tot_cie).' €</td>';
    print '</tr>';

    // Espace entre blocs
    print '<tr><td colspan="'.$colspan.'" style="height:10px; background-color:#fff; border:none;"></td></tr>';
}

// =========================================================================
// AFFICHAGE DOLIBARR
// =========================================================================
llxHeader('', 'Analyse Chantier - Suivi Glissant');

if ($is_project_tab) {
    $head = project_prepare_head($project);
    print dol_get_fiche_head($head, 'analysechantier', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));
    $linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
    dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');
    print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

    if (!empty($dev_unassigned_by_proj[$id])) {
        $url_dt = dol_buildpath('/analysechantier/tabs/devis_taches.php?id='.$id, 1);
        print '<div class="warning">Il reste <strong>'.$dev_unassigned_by_proj[$id].' ligne(s) de devis</strong> non affectée(s) à une tâche sur ce projet. ';
        print '<a href="'.$url_dt.'"><strong>Cliquer ici pour ventiler dans Devis & Tâches &rarr;</strong></a></div>';
    }
} else {
    print load_fiche_titre('Analyse Chantier : Synthèse & Suivi par Projet', '', 'bill');
    $head = array();
    $head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
    $head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
    $head[2] = array(dol_buildpath('/analysechantier/tabs/controle.php', 1), 'Contrôle Compta', 'controle');
    print dol_get_fiche_head($head, 'report', 'Analyse Chantier', -1, 'bill');
}

// Barre de filtres : Mois n + Nombre de mois affichés
$action_url = $_SERVER["PHP_SELF"].($is_project_tab ? '?id='.$id : '');
print '<form method="POST" action="'.$action_url.'">';
print '<div class="fichecenter">';
print 'Mois de référence (mois n) : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
// Barre de filtres : Mois n + Nombre de mois affichés
$action_url = $_SERVER["PHP_SELF"].($is_project_tab ? '?id='.$id : '');
print '<form method="POST" action="'.$action_url.'">';
print '<div class="fichecenter">';
print 'Mois de référence (mois n) : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
print '<span class="marginleftonly">Nombre de mois antérieurs affichés : </span>';
print '<input type="number" name="nb_prev_months" value="'.$nb_prev_months.'" min="0" max="24" class="flat width50"> ';
print '<input type="submit" class="button marginleftonly" value="Filtrer">';
print '</div><br>';
print '</form>';

// Tableau principal glissant
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';

// En-tête des colonnes : Rubrique + mois n-X ... mois n-1, mois n + Total période
print '<tr class="liste_titre">';
print '<th>Rubrique / Projet</th>';
$nb_cols_months = count($months);
foreach ($months as $idx => $ym) {
    $offset = ($nb_cols_months - 1) - $idx;
    $sub_label = ($offset === 0) ? 'mois n' : 'mois n-'.$offset;
    print '<th class="right">'.$ym.'<br><span class="opacitymedium small">('.$sub_label.')</span></th>';
}
print '<th class="right">Total période</th>';
print '</tr>';

// 1. BLOC SYNTHESE (uniquement en vue globale multi-projets)
if (!$is_project_tab) {
    renderRollingBlock('SYNTHÈSE GLOBALE', $synthese, $months, $faf_products, $has_compta, $seuil, true);

    $colspan_sep = count($months) + 2;
    print '<tr class="liste_titre"><td colspan="'.$colspan_sep.'"><strong>DÉTAIL PAR PROJET (Classé par CA décroissant sur '.$end_ym.')</strong></td></tr>';
}

// 2. BLOCS PROJETS (triés du plus gros CA au plus petit sur mois n)
if (empty($projets)) {
    $colspan_empty = count($months) + 2;
    print '<tr><td colspan="'.$colspan_empty.'" class="opacitymedium">Aucune donnée sur cette période.</td></tr>';
} else {
    foreach ($projets as $pid => $p) {
        if ($pid > 0) {
            $proj_title = '<a href="'.dol_buildpath('/analysechantier/tabs/index.php?id='.$pid.'&end_ym='.$end_ym.'&nb_prev_months='.$nb_prev_months, 1).'" style="color:inherit;">'.dol_escape_htmltag($p['ref'].' - '.$p['titre']).'</a>';
            if (!empty($dev_unassigned_by_proj[$pid])) {
                $nb_lig_dev = $dev_unassigned_by_proj[$pid];
                $url_dev_taches = dol_buildpath('/analysechantier/tabs/devis_taches.php?id='.$pid, 1);
                $proj_title .= ' <a href="'.$url_dev_taches.'" title="Ventiler les lignes de devis sur les tâches"><span class="badge badge-status1 marginleftonlyshort">'.$nb_lig_dev.' lig. devis à ventiler</span></a>';
            }
        } else {
            $proj_title = dol_escape_htmltag($p['ref'].' - '.$p['titre']);
        }

        renderRollingBlock($proj_title, $p['data'], $months, $faf_products, $has_compta, $seuil, false);
    }
}

print '</table>';
print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
