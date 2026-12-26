<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->fournisseur->facture->lire || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "propal", "suppliers", "analysechantier@analysechantier"));

$id     = GETPOST('id', 'int');
$ref    = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$end_ym = GETPOST('end_ym', 'alpha');
if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
    $end_ym = dol_print_date(dol_now(), '%Y-%m');
}
$nb_prev_months = GETPOSTISSET('nb_prev_months') ? max(0, min(24, GETPOST('nb_prev_months', 'int'))) : 6;

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) { accessforbidden('Project not found'); }
    $id = (int) $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form    = new Form($db);
$analyse = new AnalyseChantier($db);

if ($action === 'save_all') {
    $msg_parts = array();

    if ($user->rights->fournisseur->facture->creer && GETPOSTISSET('raf')) {
        $saved_raf = $analyse->saveProjectToBeDone($id, GETPOST('raf', 'array'));
        $msg_parts[] = $saved_raf." ligne(s) de Reste à faire enregistrée(s)";
    }

    if ($user->rights->propal->creer && GETPOSTISSET('linktask')) {
        $saved_dev = $analyse->saveExtrafieldLinks('propaldet', GETPOST('linktask', 'array'), false);
        if ($saved_dev > 0) { $msg_parts[] = $saved_dev." ligne(s) de devis ventilée(s)"; }
    }

    if (!empty($msg_parts)) {
        setEventMessages(implode(' — ', $msg_parts).'.', null, 'mesgs');
    }
}

$recap            = $analyse->getProjectRecapWithToBeDone($id, $end_ym, $nb_prev_months);
$months           = $recap['months'];
$catalog          = $recap['catalog'];
$complet          = $recap['complet'];
$heures_complet   = $recap['heures_complet'];
$tasks_list       = $recap['tasks_list'];
$by_task          = $recap['by_task'];
$heures_by_task   = $recap['heures_by_task'];
$devis_unassigned = $recap['devis_unassigned'];
$devis_by_task    = $recap['devis_by_task'];
$status_info      = $recap['status_info'];
$market_values    = $recap['market_values'];

$tasks_options = $analyse->getProjectTasksOptions($id, '-- Non affecté --');

$arrayofjs = array('/analysechantier/js/controle_tooltip.js');
llxHeader('', 'Récap Achats, Devis & RAF - '.$project->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'projet_recap', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

// Bandeau Valeur du marché + Badge avancement
$badge_html  = ' <span class="badge '.dol_escape_htmltag($status_info['badge']).' marginleftonly">';
$badge_html .= dol_escape_htmltag($status_info['label']).' ('.price($status_info['pct']).' %)';
$badge_html .= '</span>';

print '<div class="fichecenter" style="background:#f8f9fa; border:1px solid #d8d8d8; border-radius:4px; padding:8px 12px; margin-bottom:10px;">';
print '<strong>Valeur du marché :</strong> ';
print '<span class="marginleftonly">1. Devis signés : <strong>'.price($market_values['devis_ht']).' € HT</strong></span>';
print '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">2. OS (Commandes clients) : <strong>'.price($market_values['os_ht']).' € HT</strong></span>';
print '<span class="marginleftonly" style="border-left:1px solid #ccc; padding-left:10px;">3. Cumul FAC nettes (hors pénalité, CIE, RG, révision) : <strong>'.price($market_values['fac_ht']).' € HT</strong></span>';
print $badge_html;
print '</div>';

print load_fiche_titre('Récapitulatif Chantier : Heures, Achats, Devis & Reste à Faire', '', 'supplier_invoice');

// Filtres période
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
print '<div class="fichecenter">';
print 'Mois de référence (mois n) : <input type="month" name="end_ym" value="'.dol_escape_htmltag($end_ym).'" class="flat"> ';
print '<span class="marginleftonly">Nombre de mois antérieurs dépliables : </span>';
print '<input type="number" name="nb_prev_months" value="'.$nb_prev_months.'" min="0" max="24" class="flat width50"> ';
print '<input type="submit" class="button marginleftonly" value="Filtrer">';
print '</div><br>';
print '</form>';
// Formulaire global
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save_all">';
print '<input type="hidden" name="end_ym" value="'.dol_escape_htmltag($end_ym).'">';
print '<input type="hidden" name="nb_prev_months" value="'.$nb_prev_months.'">';

$colspan  = 7 + count($months);
$url_ajax = dol_buildpath('/analysechantier/ajax/controle_details.php', 1);

print '<div class="div-table-responsive">';
print '<table class="tagtable liste" data-ajax-url="'.$url_ajax.'">';

// Ligne 1 : Bouton "+ pour déplier" au-dessus de mois n
print '<tr class="liste_titre">';
print '<th colspan="5"></th>';
print '<th class="right">';
if ($nb_prev_months > 0) {
    print '<a href="#" id="ac-toggle-months" data-expanded="0" class="badge badge-status4" title="Déplier / Replier les mois précédents (mois n-1 à mois n-'.$nb_prev_months.')" style="font-size:13px; text-decoration:none;">+</a>';
}
print '</th>';
for ($i = 1; $i < count($months); $i++) { print '<th class="ac-col-prev-month" style="display:none;"></th>'; }
print '<th colspan="2"></th>';
print '</tr>';

// Ligne 2 : En-têtes des colonnes
print '<tr class="liste_titre">';
print '<th>Rubrique / Détail</th>';
print '<th class="right">Budget<br><span class="opacitymedium small">(à venir)</span></th>';
print '<th class="right">Cumul factures<br>d\'acompte<br><span class="opacitymedium small">(non utilisé)</span></th>';
print '<th class="right">Cumul factures<br>en brouillons</th>';
print '<th class="right">Cumul tous<br>les mois</th>';
foreach ($months as $idx => $ym) {
    if ($idx === 0) {
        print '<th class="right">'.$ym.'<br><span class="opacitymedium small">(mois n)</span></th>';
    } else {
        print '<th class="right ac-col-prev-month" style="display:none;">'.$ym.'<br><span class="opacitymedium small">(mois n-'.$idx.')</span></th>';
    }
}
print '<th class="right">Jusqu\'au début<br>du projet</th>';
print '<th class="right">Reste à faire</th>';
print '</tr>';

// =========================================================================
// BLOC 1 : COMPLET (Synthèse globale du projet)
// =========================================================================
print '<tr class="liste_titre" style="background-color:#eef4fa;">';
print '<td colspan="'.$colspan.'"><strong>COMPLET</strong></td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td><strong>Somme des heures</strong></td>';
print '<td class="right opacitymedium">-</td>';
print '<td class="right opacitymedium">-</td>';
print '<td class="right opacitymedium">-</td>';
print '<td class="right" style="background-color:#f9f9f9;"><strong>'.convertSecondToTime((int) round($heures_complet['cumul_total'] * 3600), 'allhourmin').'</strong></td>';
foreach ($months as $idx => $ym) {
    $h_val = isset($heures_complet['months'][$ym]) ? $heures_complet['months'][$ym] : 0;
    $cls   = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
    $stl   = ($idx === 0) ? '' : ' style="display:none;"';
    print '<td class="'.$cls.'"'.$stl.'>'.convertSecondToTime((int) round($h_val * 3600), 'allhourmin').'</td>';
}
print '<td class="right">'.convertSecondToTime((int) round($heures_complet['avant_debut'] * 3600), 'allhourmin').'</td>';
print '<td class="right" style="background-color:#e9ecef; color:#555;">-</td>';
print '</tr>';

if (empty($catalog)) {
    print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">Aucun achat fournisseur ni CIE sur ce projet.</td></tr>';
} else {
    foreach ($catalog as $pkey => $plabel) {
        $r      = isset($complet[$pkey]) ? $complet[$pkey] : array('raf' => 0, 'acompte' => 0, 'brouillon' => 0, 'cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
        $is_cie = ($pkey === 'Z_CIE');

        print '<tr class="oddeven">';
        print '<td>'.($is_cie ? '<strong>CIE</strong>' : '<strong>FAF :</strong> '.dol_escape_htmltag($plabel)).'</td>';
        print '<td class="right opacitymedium">-</td>';
        print '<td class="right" style="color:#b35900;">'.price($r['acompte']).' €</td>';
        print '<td class="right opacitymedium">'.price($r['brouillon']).' €</td>';
        print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($r['cumul_total']).' €</strong></td>';
        foreach ($months as $idx => $ym) {
            $mval    = isset($r['months'][$ym]) ? $r['months'][$ym] : 0;
            $cls     = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
            $has_val = (abs((float) $mval) >= 0.001);

            $stl_parts = array();
            if ($idx > 0) { $stl_parts[] = 'display:none'; }
            if ($has_val) { $stl_parts[] = 'cursor:help'; }
            $stl = !empty($stl_parts) ? ' style="'.implode('; ', $stl_parts).';"' : '';

            $tt_attrs = '';
            if ($has_val) {
                $tt_type  = $is_cie ? 'cie' : 'disp_faf_prod_'.$pkey;
                $tt_title = $is_cie ? 'CIE (FAC & FAF)' : 'FAF : '.$plabel;
                $tt_attrs = ' data-tt-type="'.dol_escape_htmltag($tt_type).'" data-tt-title="'.dol_escape_htmltag($tt_title).'" data-tt-projet="'.((int) $id).'" data-tt-mois="'.dol_escape_htmltag($ym).'"';
            }
            print '<td class="'.$cls.'"'.$stl.$tt_attrs.'>'.price($mval).' €</td>';
        }
        print '<td class="right">'.price($r['avant_debut']).' €</td>';
        print '<td class="right" style="background-color:#e9ecef; color:#555;"><strong>'.price($r['raf']).' €</strong></td>';
        print '</tr>';
    }
}

print '<tr><td colspan="'.$colspan.'" style="height:10px; background-color:#fff; border:none;"></td></tr>';
// =========================================================================
// BLOC 2 : LISTE DEVIS NON AFFECTÉS (+ pour déplier)
// =========================================================================
$nb_unassigned = count($devis_unassigned);
print '<tr class="liste_titre" style="background-color:#fdf2e9;">';
print '<td colspan="'.$colspan.'">';
if ($nb_unassigned > 0) {
    print '<a href="#" class="ac-toggle-devis badge badge-status8 marginrightonlyshort" data-target="ac-devis-unassigned" data-expanded="0" style="font-size:13px; text-decoration:none;">+</a> ';
}
print '<strong>Liste devis non affectés ('.$nb_unassigned.')</strong>';
print '</td>';
print '</tr>';

if ($nb_unassigned > 0) {
    print '<tr class="liste_titre ac-devis-unassigned" style="display:none; background-color:#fef9e7;">';
    print '<th>Devis & Ligne</th>';
    print '<th class="right">Qté</th>';
    print '<th class="right">P.U. HT</th>';
    print '<th class="right">Total HT</th>';
    print '<th colspan="'.($colspan - 4).'">Affecter à une tâche</th>';
    print '</tr>';

    foreach ($devis_unassigned as $dl) {
        $dev_url  = DOL_URL_ROOT.'/comm/propal/card.php?id='.$dl->propal_id;
        $dev_link = '<a href="'.$dev_url.'"><strong>'.dol_escape_htmltag($dl->propal_ref).'</strong></a>';
        $desc     = (!empty($dl->prod_ref) ? '<strong>'.dol_escape_htmltag($dl->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($dl->description, 120));

        print '<tr class="oddeven ac-devis-unassigned" style="display:none; background-color:#fffdf7;">';
        print '<td style="padding-left:20px;">'.$dev_link.' : '.$desc.'</td>';
        print '<td class="right">'.$dl->qty.'</td>';
        print '<td class="right">'.price($dl->subprice).' €</td>';
        print '<td class="right"><strong>'.price($dl->total_ht).' €</strong></td>';
        print '<td colspan="'.($colspan - 4).'">';
        if ($user->rights->propal->creer) {
            print $form->selectarray('linktask['.$dl->propaldet_id.']', $tasks_options, 0, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400');
        } else {
            print '<span class="opacitymedium">Non affecté</span>';
        }
        print '</td>';
        print '</tr>';
    }
}

print '<tr><td colspan="'.$colspan.'" style="height:10px; background-color:#fff; border:none;"></td></tr>';

// =========================================================================
// BLOC 3 : PAR TÂCHE (Dépliage des devis + Heures + Achats FAF + CIE + RAF)
// =========================================================================
print '<tr class="liste_titre"><td colspan="'.$colspan.'"><strong>PAR TÂCHE</strong></td></tr>';

foreach ($tasks_list as $tid => $tlabel) {
    $t_devis  = isset($devis_by_task[$tid]) ? $devis_by_task[$tid] : array();
    $nb_t_dev = count($t_devis);
    $t_class  = 'ac-devis-task-'.($tid < 0 ? 'hors' : $tid);
    $t_hours  = isset($heures_by_task[$tid]) ? $heures_by_task[$tid] : array('cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
    $t_rows   = isset($by_task[$tid]) ? $by_task[$tid] : array();

    print '<tr class="liste_titre" style="background-color:#f4f4f4;">';
    print '<td colspan="'.$colspan.'">';
    if ($nb_t_dev > 0) {
        print '<a href="#" class="ac-toggle-devis badge badge-status4 marginrightonlyshort" data-target="'.$t_class.'" data-expanded="0" title="Déplier les lignes de devis de cette tâche" style="font-size:13px; text-decoration:none;">+</a> ';
    }
    print '<strong>'.dol_escape_htmltag($tlabel).'</strong>';
    if ($nb_t_dev > 0) { print ' <span class="opacitymedium small">('.$nb_t_dev.' ligne(s) de devis)</span>'; }
    print '</td>';
    print '</tr>';

    if ($nb_t_dev > 0) {
        print '<tr class="liste_titre '.$t_class.'" style="display:none; background-color:#f8f9fa;">';
        print '<th style="padding-left:20px;">Ligne de devis</th>';
        print '<th class="right">Qté</th>';
        print '<th class="right">P.U. HT</th>';
        print '<th class="right">Total HT</th>';
        print '<th colspan="'.($colspan - 4).'">Tâche affectée (modifier au besoin)</th>';
        print '</tr>';

        foreach ($t_devis as $dl) {
            $dev_url  = DOL_URL_ROOT.'/comm/propal/card.php?id='.$dl->propal_id;
            $dev_link = '<a href="'.$dev_url.'"><strong>'.dol_escape_htmltag($dl->propal_ref).'</strong></a>';
            $desc     = (!empty($dl->prod_ref) ? '<strong>'.dol_escape_htmltag($dl->prod_ref).'</strong> - ' : '').dol_htmlentitiesbr(dol_trunc($dl->description, 120));

            print '<tr class="oddeven '.$t_class.'" style="display:none; background-color:#fcfcfc;">';
            print '<td style="padding-left:25px;">↳ '.$dev_link.' : '.$desc.'</td>';
            print '<td class="right">'.$dl->qty.'</td>';
            print '<td class="right">'.price($dl->subprice).' €</td>';
            print '<td class="right"><strong>'.price($dl->total_ht).' €</strong></td>';
            print '<td colspan="'.($colspan - 4).'">';
            if ($user->rights->propal->creer) {
                print $form->selectarray('linktask['.$dl->propaldet_id.']', $tasks_options, (int) $dl->raw_linktask, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400');
            } else {
                print dol_escape_htmltag($tlabel);
            }
            print '</td>';
            print '</tr>';
        }
    }
    // Ligne Somme des heures de la tâche (convertSecondToTime natif)
    print '<tr class="oddeven">';
    print '<td style="padding-left:15px;">Somme des heures</td>';
    print '<td class="right opacitymedium">-</td>';
    print '<td class="right opacitymedium">-</td>';
    print '<td class="right opacitymedium">-</td>';
    print '<td class="right" style="background-color:#f9f9f9;"><strong>'.convertSecondToTime((int) round($t_hours['cumul_total'] * 3600), 'allhourmin').'</strong></td>';
    foreach ($months as $idx => $ym) {
        $h_val = isset($t_hours['months'][$ym]) ? $t_hours['months'][$ym] : 0;
        $cls   = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
        $stl   = ($idx === 0) ? '' : ' style="display:none;"';
        print '<td class="'.$cls.'"'.$stl.'>'.convertSecondToTime((int) round($h_val * 3600), 'allhourmin').'</td>';
    }
    print '<td class="right">'.convertSecondToTime((int) round($t_hours['avant_debut'] * 3600), 'allhourmin').'</td>';
    print '<td class="right opacitymedium">-</td>';
    print '</tr>';

    // Lignes Somme FAF dispatché par produit d'achat + CIE avec tooltips filtrés par tâche + saisie RAF
    foreach ($catalog as $pkey => $plabel) {
        $r      = isset($t_rows[$pkey]) ? $t_rows[$pkey] : array('raf' => 0, 'acompte' => 0, 'brouillon' => 0, 'cumul_total' => 0, 'months' => array(), 'avant_debut' => 0);
        $is_cie = ($pkey === 'Z_CIE');

        print '<tr class="oddeven">';
        print '<td style="padding-left:15px;">'.($is_cie ? '<strong>CIE</strong>' : '<strong>FAF :</strong> '.dol_escape_htmltag($plabel)).'</td>';
        print '<td class="right opacitymedium">-</td>';
        print '<td class="right" style="color:#b35900;">'.price($r['acompte']).' €</td>';
        print '<td class="right opacitymedium">'.price($r['brouillon']).' €</td>';
        print '<td class="right" style="background-color:#f9f9f9;"><strong>'.price($r['cumul_total']).' €</strong></td>';
        foreach ($months as $idx => $ym) {
            $mval    = isset($r['months'][$ym]) ? $r['months'][$ym] : 0;
            $cls     = ($idx === 0) ? 'right' : 'right ac-col-prev-month';
            $has_val = (abs((float) $mval) >= 0.001);

            $stl_parts = array();
            if ($idx > 0) { $stl_parts[] = 'display:none'; }
            if ($has_val) { $stl_parts[] = 'cursor:help'; }
            $stl = !empty($stl_parts) ? ' style="'.implode('; ', $stl_parts).';"' : '';

            $tt_attrs = '';
            if ($has_val) {
                $tt_type  = $is_cie ? 'cie' : 'disp_faf_prod_'.$pkey;
                $tt_title = $is_cie ? 'CIE (FAC & FAF)' : 'FAF : '.$plabel;
                $tt_attrs = ' data-tt-type="'.dol_escape_htmltag($tt_type).'" data-tt-title="'.dol_escape_htmltag($tt_title).'" data-tt-projet="'.((int) $id).'" data-tt-mois="'.dol_escape_htmltag($ym).'" data-tt-task="'.((int) $tid).'"';
            }
            print '<td class="'.$cls.'"'.$stl.$tt_attrs.'>'.price($mval).' €</td>';
        }
        print '<td class="right">'.price($r['avant_debut']).' €</td>';

        if ($user->rights->fournisseur->facture->creer) {
            $val_str = ($r['raf'] != 0) ? price2num($r['raf']) : '';
            print '<td class="right"><input type="number" step="any" name="raf['.$tid.']['.dol_escape_htmltag($pkey).']" value="'.$val_str.'" placeholder="0,00" class="flat width100 right"> €</td>';
        } else {
            print '<td class="right">'.price($r['raf']).' €</td>';
        }
        print '</tr>';
    }

    print '<tr><td colspan="'.$colspan.'" style="height:8px; background-color:#fff; border:none;"></td></tr>';
}

print '</table>';
print '</div>';

if ($user->rights->fournisseur->facture->creer || $user->rights->propal->creer) {
    print '<div class="center"><br><input type="submit" class="button" value="Enregistrer"></div>';
}

print '</form>';

print dol_get_fiche_end();
llxFooter();
$db->close();

