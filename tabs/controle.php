<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "accountancy", "analysechantier@analysechantier"));
$year = GETPOST('year', 'int') ? GETPOST('year', 'int') : date('Y');
$show_all = GETPOST('show_all', 'int') ? 1 : 0;

$analyse = new AnalyseChantier($db);
$seuil = $analyse->getSeuilEcart();
$res_data = $analyse->getConsolidatedData($year, 0);
$projets = $res_data['projets'];
$has_compta = $res_data['has_compta'];

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', 'Contrôle Cohérence par Projet & Mois', '', '', 0, 0, $arrayofjs);
print load_fiche_titre('Contrôle de Cohérence par Projet & Mois (Source de vérité unique — Tolérance : '.price($seuil).' €)', '', 'check');

$head = array();
$head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
$head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
$head[2] = array(dol_buildpath('/analysechantier/tabs/controle.php', 1), 'Contrôle Compta', 'controle');
print dol_get_fiche_head($head, 'controle', 'Analyse Chantier', -1, 'bill');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<div class="fichecenter">';
print 'Année : <input type="number" name="year" value="'.$year.'" min="2000" max="2100" class="flat width75"> ';
print '<label class="marginleftonly"><input type="checkbox" name="show_all" value="1" '.($show_all ? 'checked' : '').'> Afficher aussi les projets sans erreur (OK)</label> ';
print '<input type="submit" class="button marginleftonly" value="Vérifier">';
print '</div><br>';
print '</form>';

$nb_displayed = 0;
$url_ctrl = dol_buildpath('/analysechantier/tabs/controle.php', 1);
$url_ajax = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

if (empty($projets)) {
    print '<div class="opacitymedium">Aucune donnée sur l\'année '.$year.'.</div>';
} else {
    foreach ($projets as $pid => $p) {
        if (!$show_all) {
            $proj_has_alert = false;
            foreach ($p['months'] as $m_chk) {
                if ($m_chk['has_alert_fac'] || $m_chk['has_alert_faf']) {
                    $proj_has_alert = true;
                    break;
                }
            }
            if (!$proj_has_alert) continue;
        }
        $nb_displayed++;

        $proj_link = ($pid > 0)
            ? '<a href="'.dol_buildpath('/analysechantier/tabs/index.php?id='.$pid.'&year='.$year, 1).'" style="color:inherit;"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        print '<div class="div-table-responsive" style="margin-bottom: 12px;">';
        print '<table class="tagtable liste" data-projet-id="'.$pid.'" data-seuil="'.$seuil.'" data-controle-url="'.$url_ctrl.'" data-ajax-url="'.$url_ajax.'" style="margin-bottom: 0;">';

        $colspan = $has_compta ? 16 : 14;
        print '<tr class="liste_titre"><th colspan="'.$colspan.'">PROJET : '.$proj_link.'</th></tr>';

        print '<tr class="liste_titre">';
        print '<th>Mois</th>';
        print '<th class="right">FAC Dispatché</th>';
        print '<th class="right">FAC Orphelin</th>';
        print '<th class="right">llx_facture</th>';
        print '<th class="right">Écart FAC</th>';
        if ($has_compta) print '<th class="right">Compta FAC</th>';
        print '<th class="right">Pénalités</th>';
        print '<th class="right">RG</th>';
        print '<th class="right">CIE</th>';
        print '<th class="right">Révision</th>';
        print '<th class="right">Prorata</th>';
        print '<th class="right">FAF Dispatché</th>';
        print '<th class="right">FAF Orphelin</th>';
        print '<th class="right">llx_facture_fourn</th>';
        print '<th class="right">Écart FAF</th>';
        if ($has_compta) print '<th class="right">Compta FAF</th>';
        print '</tr>';

        foreach ($p['months'] as $ym => $m) {
            $badge_fac = (abs($m['ecart_fac_tab']) < $seuil)
                ? '<span class="badge badge-status4">OK</span>'
                : '<span class="badge badge-status8">'.price($m['ecart_fac_tab']).' €</span>';

            $badge_faf = (abs($m['ecart_faf_tab']) < $seuil)
                ? '<span class="badge badge-status4">OK</span>'
                : '<span class="badge badge-status8">'.price($m['ecart_faf_tab']).' €</span>';

            print '<tr class="oddeven">';
            print '<td><strong>'.$ym.'</strong></td>';
            print '<td class="right">'.price($m['disp_fac']).' €</td>';
            print '<td class="right" style="color:'.(abs($m['orph_fac']) >= $seuil ? '#b35900; font-weight:bold' : '#888').';">'.price($m['orph_fac']).' €</td>';
            print '<td class="right">'.price($m['tab_fac']).' €</td>';
            print '<td class="right">'.$badge_fac.'</td>';
            if ($has_compta) {
                if (abs($m['cpt_fac']) < $seuil) {
                    print '<td class="right opacitymedium" title="Non encore transféré en comptabilité">'.price($m['cpt_fac']).' €</td>';
                } else {
                    $ok_cf = (abs($m['ecart_fac_cpt']) < $seuil);
                    print '<td class="right" style="color:'.($ok_cf ? 'green' : 'red; font-weight:bold').';">'.price($m['cpt_fac']).' €</td>';
                }
            }
            print '<td class="right" style="color:#0055aa;">'.price($m['penalite']).' €</td>';
            print '<td class="right" style="color:#0055aa;">'.price($m['rg']).' €</td>';
            print '<td class="right" style="color:#0055aa;">'.price($m['cie']).' €</td>';
            print '<td class="right" style="color:#0055aa;">'.price($m['revision']).' €</td>';
            print '<td class="right" style="color:#b35900;">'.price($m['prorata']).' €</td>';
            print '<td class="right">'.price($m['disp_faf']).' €</td>';
            print '<td class="right" style="color:'.(abs($m['orph_faf']) >= $seuil ? '#b35900; font-weight:bold' : '#888').';">'.price($m['orph_faf']).' €</td>';
            print '<td class="right">'.price($m['tab_faf']).' €</td>';
            print '<td class="right">'.$badge_faf.'</td>';
            if ($has_compta) {
                if (abs($m['cpt_faf']) < $seuil) {
                    print '<td class="right opacitymedium" title="Non encore transféré en comptabilité">'.price($m['cpt_faf']).' €</td>';
                } else {
                    $ok_ca = (abs($m['ecart_faf_cpt']) < $seuil);
                    print '<td class="right" style="color:'.($ok_ca ? 'green' : 'red; font-weight:bold').';">'.price($m['cpt_faf']).' €</td>';
                }
            }
            print '</tr>';
        }

        $tot_ecart_fac = round(($p['tot_disp_fac'] + $p['tot_orph_fac']) - $p['tot_tab_fac'], 2);
        $tot_ecart_faf = round(($p['tot_disp_faf'] + $p['tot_orph_faf']) - $p['tot_tab_faf'], 2);

        print '<tr class="liste_total">';
        print '<td><strong>Total '.$p['ref'].'</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_disp_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_fac']).' €</strong></td>';
        print '<td class="right" style="color:'.(abs($tot_ecart_fac) < $seuil ? 'green' : 'red').';"><strong>'.price($tot_ecart_fac).' €</strong></td>';
        if ($has_compta) {
            if (abs($p['tot_cpt_fac']) < $seuil) {
                print '<td class="right opacitymedium"><strong>'.price($p['tot_cpt_fac']).' €</strong></td>';
            } else {
                $ok_tcf = (abs(round($p['tot_disp_fac_cpt_only'] - $p['tot_cpt_fac'], 2)) < $seuil);
                print '<td class="right" style="color:'.($ok_tcf ? 'green' : 'red').';"><strong>'.price($p['tot_cpt_fac']).' €</strong></td>';
            }
        }
        print '<td class="right" style="color:#0055aa;"><strong>'.price($p['tot_penalite']).' €</strong></td>';
        print '<td class="right" style="color:#0055aa;"><strong>'.price($p['tot_rg']).' €</strong></td>';
        print '<td class="right" style="color:#0055aa;"><strong>'.price($p['tot_cie']).' €</strong></td>';
        print '<td class="right" style="color:#0055aa;"><strong>'.price($p['tot_revision']).' €</strong></td>';
        print '<td class="right" style="color:#b35900;"><strong>'.price($p['tot_prorata']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_disp_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_faf']).' €</strong></td>';
        print '<td class="right" style="color:'.(abs($tot_ecart_faf) < $seuil ? 'green' : 'red').';"><strong>'.price($tot_ecart_faf).' €</strong></td>';
        if ($has_compta) {
            if (abs($p['tot_cpt_faf']) < $seuil) {
                print '<td class="right opacitymedium"><strong>'.price($p['tot_cpt_faf']).' €</strong></td>';
            } else {
                $ok_tca = (abs(round($p['tot_disp_faf_cpt_only'] - $p['tot_cpt_faf'], 2)) < $seuil);
                print '<td class="right" style="color:'.($ok_tca ? 'green' : 'red').';"><strong>'.price($p['tot_cpt_faf']).' €</strong></td>';
            }
        }
        print '';
        print '';
    }
    if ($nb_displayed === 0 && !$show_all) {
        print 'Aucun projet en erreur ou avec des lignes orphelines sur l année '.$year.' (cochez « Afficher aussi les projets sans erreur » pour tout voir).';
    }
}
print dol_get_fiche_end();
llxFooter();
$db->close();