<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "analysechantier@analysechantier"));

$action = GETPOST('action', 'aZ09');
$form = new Form($db);
$analyse = new AnalyseChantier($db);

if ($action == 'save_orphans' && $user->rights->facture->creer) {
    $updated = $analyse->saveExtrafieldLinks('facturedet', GETPOST('linktask', 'array'), true);
    setEventMessages($updated." ligne(s) orpheline(s) ventilée(s).", null, 'mesgs');
}

$orphans = $analyse->getOrphanLines();

llxHeader('', 'Lignes Orphelines (Hors devis)');
print load_fiche_titre('Lignes de Factures Clients Orphelines (Hors devis & hors comptes spéciaux)', '', 'bill');

$head = array();
$head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
$head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
$head[2] = array(dol_buildpath('/analysechantier/tabs/controle.php', 1), 'Contrôle Compta', 'controle');
print dol_get_fiche_head($head, 'orphelins', 'Analyse Chantier', -1, 'bill');

if (empty($orphans)) {
    print '<div class="info">Aucune ligne orpheline en attente de ventilation.</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_orphans">';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste">';
    print '<tr class="liste_titre">';
    print '<th>Date</th><th>Facture</th><th>Client</th><th>Projet</th><th>Description</th><th class="right">Net HT</th><th>Tâche cible</th>';
    print '</tr>';

    $tasks_by_proj = array();

    foreach ($orphans as $line) {
        $pid = (int) $line->projet;
        if (!isset($tasks_by_proj[$pid])) {
            $tasks_by_proj[$pid] = $analyse->getProjectTasksOptions($pid, '-- À ventiler --');
        }

        $fac_link = '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.$line->fac.'"><strong>'.dol_escape_htmltag($line->fac_ref).'</strong></a>';

        print '<tr class="oddeven">';
        print '<td class="nowrap">'.dol_print_date($db->jdate($line->datef), 'day').'</td>';
        print '<td>'.$fac_link.'</td>';
        print '<td>'.dol_escape_htmltag($line->client_nom).'</td>';
        print '<td>'.dol_escape_htmltag($line->projet_ref).'</td>';
        print '<td>'.dol_htmlentitiesbr(dol_trunc($line->description, 100)).'</td>';
        print '<td class="right"><strong>'.price($line->net_ht).' €</strong></td>';
        print '<td>'.$form->selectarray('linktask['.$line->facdet.']', $tasks_by_proj[$pid], 0, 0, 0, 0, '', 0, 0, 0, '', 'minwidth200').'</td>';
        print '</tr>';
    }

    print '</table></div>';
    if ($user->rights->facture->creer) {
        print '<div class="center"><br><input type="submit" class="button" value="Enregistrer"></div>';
    }
    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
