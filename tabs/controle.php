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

$langs->loadLangs(array("bills", "projects", "suppliers", "accountancy", "analysechantier@analysechantier"));

$year          = GETPOSTISSET('year') ? GETPOST('year', 'int') : (int) dol_print_date(dol_now(), '%Y');
$project_id    = GETPOST('project_id', 'int');
$status_filter = GETPOST('status_filter', 'alpha');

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

$data       = $analyse->getConsolidatedData($year, $project_id);
$projets    = $data['projets'];
$has_compta = $data['has_compta'];
$seuil      = $analyse->getSeuilEcart();
$url_ajax   = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

if ($status_filter !== '') {
    $projets = array_filter($projets, static fn(array $p): bool => ($p['status_label'] ?? 'Non démarré') === $status_filter);
}

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', 'Contrôle Compta & Ventilation Chantier', '', '', 0, 0, $arrayofjs);

print load_fiche_titre('Contrôle de Cohérence Comptable & Ventilation par Chantier', '', 'accountancy');

// Barre de filtres
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="fichecenter">';
print 'Année : <input type="number" name="year" value="'.((int) $year).'" min="2000" max="2100" class="flat width75"> ';
print '<span class="marginleftonly">Chantier : </span>';
$formproject->select_projects(-1, $project_id, 'project_id', 0, 0, 1, 1, 0, 0, 0, '', 1, 0, 'maxwidth250');
print '<span class="marginleftonly">État avancement : </span>';
print $form->selectarray('status_filter', $status_options, $status_filter, 0, 0, 0, '', 0, 0, 0, '', 'minwidth150');
print ' <input type="submit" class="button marginleftonly" value="Filtrer">';
print '</div><br>';
print '</form>';

if (empty($projets)) {
    print '<div class="opacitymedium">Aucune donnée enregistrée sur l\'année '.((int) $year).' pour ces critères.</div>';
} else {
    foreach ($projets as $pid => $p) {
        $proj_link = ($pid > 0)
            ? '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        $badge_html = ' <span class="badge '.dol_escape_htmltag($p['status_badge']).' marginleftonly">';
        $badge_html .= dol_escape_htmltag($p['status_label']).' ('.price($p['progress_pct']).' %)';
        $badge_html .= '</span>';

        $market_bar  = '<div class="fichecenter" style="background:#f8f9fa; border:1px solid #d8d8d8; border-radius:4px; padding:6px 10px; margin-bottom:6px;">';
        $market_bar .= '<strong>Valeur du marché :</strong> ';
        $market_bar .= '<span class="marginleftonly">1. Devis signés : <strong>'.price($p['market_devis_ht']).' € HT</strong></span>';
        $market_bar .= '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">2. OS (Commandes clients) : <strong>'.price($p['market_os_ht']).' € HT</strong></span>';
        $market_bar .= '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">3. Cumul FAC nettes (hors pénalité, CIE, RG, révision) : <strong>'.price($p['market_fac_ht']).' € HT</strong></span>';
        $market_bar .= '</div>';

        print '<div class="fichecenter">';
        print '<div class="titre" style="margin-bottom:6px;">'.$proj_link.$badge_html.'</div>';
        print $market_bar;
        print '<div class="div-table-responsive">';
        print '<table class="tagtable liste" data-projet-id="'.((int) $pid).'" data-ajax-url="'.$url_ajax.'">';

        // Ligne 1 : Groupes de colonnes
        print '<tr class="liste_titre">';
        print '<th></th>';
        print '<th colspan="5" class="center" style="border-left:1px solid #ccc;">Ventes / Factures Clients (FAC)</th>';
        print '<th colspan="6" class="center" style="border-left:1px solid #ccc;">Comptes Spéciaux & Situations</th>';
        print '<th colspan="5" class="center" style="border-left:1px solid #ccc;">Achats / Factures Fournisseurs (FAF)</th>';
        print '</tr>';

        // Ligne 2 : En-têtes exacts synchronisés avec js/controle_tooltip.js
        print '<tr class="liste_titre">';
        print '<th>Mois</th>';

        // Groupe FAC
        print '<th class="right" style="border-left:1px solid #ccc;">Depuis Détails FAC/Tâches</th>';
        print '<th class="right">FAC Orphelins</th>';
        print '<th class="right">Depuis FAC</th>';
        print '<th class="right">Compta FAC</th>';
        print '<th class="center">Statut FAC</th>';

        // Groupe Spéciaux + Wec / FAE
        print '<th class="right" style="border-left:1px solid #ccc;">Pénalités</th>';
        print '<th class="right">RG</th>';
        print '<th class="right">CIE</th>';
        print '<th class="right">Révision</th>';
        print '<th class="right">Prorata</th>';
        print '<th class="right">Wec / FAE</th>';

        // Groupe FAF
        print '<th class="right" style="border-left:1px solid #ccc;">Détail Des FAF/Tâche</th>';
        print '<th class="right">FAF Orphelins</th>';
        print '<th class="right">Depuis FAF</th>';
        print '<th class="right">Compta FAF</th>';
        print '<th class="center">Statut FAF</th>';
        print '</tr>';
        foreach ($p['months'] as $ym => $m) {
            $alert_fac = !empty($m['has_alert_fac']);
            $alert_faf = !empty($m['has_alert_faf']);

            $fac_tips = array();
            if (abs($m['orph_fac']) >= $seuil)      { $fac_tips[] = 'Orphelin : '.price($m['orph_fac']).' €'; }
            if (abs($m['ecart_fac_tab']) >= $seuil) { $fac_tips[] = 'Écart FAC : '.price($m['ecart_fac_tab']).' €'; }
            if (abs($m['ecart_fac_cpt']) >= $seuil) { $fac_tips[] = 'Écart Compta : '.price($m['ecart_fac_cpt']).' €'; }

            $faf_tips = array();
            if (abs($m['orph_faf']) >= $seuil)      { $faf_tips[] = 'Orphelin : '.price($m['orph_faf']).' €'; }
            if (abs($m['ecart_faf_tab']) >= $seuil) { $faf_tips[] = 'Écart FAF : '.price($m['ecart_faf_tab']).' €'; }
            if (abs($m['ecart_faf_cpt']) >= $seuil) { $faf_tips[] = 'Écart Compta : '.price($m['ecart_faf_cpt']).' €'; }

            print '<tr class="oddeven">';
            print '<td><strong>'.dol_escape_htmltag($ym).'</strong></td>';

            // FAC
            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_fac']).' €</td>';
            print '<td class="right"'.(abs($m['orph_fac']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_fac']).' €</td>';
            print '<td class="right">'.price($m['tab_fac']).' €</td>';
            print '<td class="right">'.($has_compta ? price($m['cpt_fac']).' €' : '<span class="opacitymedium">-</span>').'</td>';
            print '<td class="center">';
            if ($alert_fac) {
                print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $fac_tips)).'">Écart</span>';
            } else {
                print '<span class="badge badge-status4">OK</span>';
            }
            print '</td>';

            // Spéciaux + Wec / FAE
            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['penalite']).' €</td>';
            print '<td class="right">'.price($m['rg']).' €</td>';
            print '<td class="right">'.price($m['cie']).' €</td>';
            print '<td class="right">'.price($m['revision']).' €</td>';
            print '<td class="right">'.price($m['prorata']).' €</td>';
            print '<td class="right">'.price($m['wec_fae']).' €</td>';

            // FAF
            print '<td class="right" style="border-left:1px solid #eee;">'.price($m['disp_faf']).' €</td>';
            print '<td class="right"'.(abs($m['orph_faf']) >= $seuil ? ' style="color:#b35900; font-weight:bold;"' : '').'>'.price($m['orph_faf']).' €</td>';
            print '<td class="right">'.price($m['tab_faf']).' €</td>';
            print '<td class="right">'.($has_compta ? price($m['cpt_faf']).' €' : '<span class="opacitymedium">-</span>').'</td>';
            print '<td class="center">';
            if ($alert_faf) {
                print '<span class="badge badge-status8" title="'.dol_escape_htmltag(implode(' | ', $faf_tips)).'">Écart</span>';
            } else {
                print '<span class="badge badge-status4">OK</span>';
            }
            print '</td>';

            print '</tr>';
        }

        // Ligne Total annuel du projet
        print '<tr class="liste_total">';
        print '<td><strong>Total '.$year.'</strong></td>';

        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_disp_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.($has_compta ? price($p['tot_cpt_fac']).' €' : '-').'</strong></td>';
        print '<td></td>';

        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_penalite']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_rg']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_cie']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_revision']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_prorata']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_wec_fae']).' €</strong></td>';

        print '<td class="right" style="border-left:1px solid #ccc;"><strong>'.price($p['tot_disp_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.($has_compta ? price($p['tot_cpt_faf']).' €' : '-').'</strong></td>';
        print '<td></td>';

        print '</tr>';

        print '</table>';
        print '</div><br>';
        print '</div>';
    }
}

llxFooter();
$db->close();
