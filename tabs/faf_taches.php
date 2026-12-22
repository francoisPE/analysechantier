<?php
if (!empty($_POST['ajax']) || !empty($_GET['ajax'])) {
    define('NOREQUIREHTML', '1');
    define('NOREQUIREMENU', '1');
    define('NOREQUIREAJAX', '1');
}

$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';

if (!$user->rights->fournisseur->facture->creer || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "products", "analysechantier@analysechantier"));

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($project->fetch($id, $ref) <= 0) {
    accessforbidden("Projet introuvable");
}
$id = $project->id;
$form = new Form($db);

// ACTION : ENREGISTRER LES TACHES SUR LES LIGNES D'UNE FACTURE FOURNISSEUR
if ($action == 'save_faf_tasks' && GETPOST('faf_id', 'int') > 0) {
    $faf_id     = GETPOST('faf_id', 'int');
    $line_tasks = GETPOST('dev_line_task', 'array');

    $db->begin();
    $error = 0;

    if (!empty($line_tasks)) {
        foreach ($line_tasks as $fafdet_id => $t_id) {
            $fafdet_id = (int) $fafdet_id;
            $t_id      = (int) $t_id;

            $sql_check = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture_fourn_det_extrafields WHERE fk_object = ".$fafdet_id;
            $res_check = $db->query($sql_check);

            if ($t_id > 0 || $t_id == -1) {
                if ($db->num_rows($res_check) > 0) {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."facture_fourn_det_extrafields SET linktask = ".$t_id." WHERE fk_object = ".$fafdet_id;
                } else {
                    $sql_upd = "INSERT INTO ".MAIN_DB_PREFIX."facture_fourn_det_extrafields (fk_object, linktask) VALUES (".$fafdet_id.", ".$t_id.")";
                }
            } else {
                $sql_upd = "UPDATE ".MAIN_DB_PREFIX."facture_fourn_det_extrafields SET linktask = NULL WHERE fk_object = ".$fafdet_id;
            }

            if (!$db->query($sql_upd)) {
                $error++;
            }
        }
    }

    if (!$error) {
        $db->commit();
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'ok', 'message' => 'Facture fournisseur enregistrée.'));
            exit;
        }
        setEventMessages("Affectations de la facture fournisseur enregistrées.", null, 'mesgs');
    } else {
        $db->rollback();
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'error', 'message' => 'Erreur lors de l\'enregistrement.'));
            exit;
        }
        setEventMessages("Erreur lors de l'enregistrement.", null, 'errors');
    }
}

// CHARGEMENT DES TACHES DU PROJET
$proj_tasks = array();
$sql_tasks = "SELECT rowid, ref, label, description FROM ".MAIN_DB_PREFIX."projet_task ";
$sql_tasks .= "WHERE fk_projet = ".((int) $id)." ORDER BY ref ASC, label ASC";
$res_t = $db->query($sql_tasks);
while ($obj_t = $db->fetch_object($res_t)) {
    $proj_tasks[(int) $obj_t->rowid] = array(
        'id' => (int) $obj_t->rowid,
        'ref' => $obj_t->ref,
        'label' => $obj_t->label,
        'description' => $obj_t->description,
        'full_label' => $obj_t->ref.' : '.$obj_t->label,
        'lines' => array(),
        'total_ht' => 0
    );
}
$nb_real_tasks = count($proj_tasks);

$proj_tasks[-1] = array(
    'id' => -1,
    'ref' => 'HORS-TACHE',
    'label' => 'Frais généraux / Hors tâche',
    'description' => '',
    'full_label' => 'HORS-TACHE : Projet global',
    'lines' => array(),
    'total_ht' => 0
);

// CHARGEMENT DES FACTURES FOURNISSEURS VIA LA SOURCE DE VERITE UNIQUE
$faf_list = array();
$sql_faf = "SELECT * FROM ".MAIN_DB_PREFIX."x_fafdet_task ";
$sql_faf .= "WHERE projet = ".((int) $id)." AND entity = ".((int) $conf->entity)." ";
$sql_faf .= "AND faf_type != 3 ";
$sql_faf .= "ORDER BY datef DESC, faf_ref DESC, rang ASC";

$res_f = $db->query($sql_faf);
if ($res_f) {
    while ($line = $db->fetch_object($res_f)) {
        $fid = (int) $line->faf;
        if (!isset($faf_list[$fid])) {
            $faf_list[$fid] = array(
                'id' => $fid,
                'ref' => $line->faf_ref,
                'ref_supplier' => $line->faf_ref_supplier,
                'datef' => $line->datef,
                'soc_id' => (int) $line->soc_id,
                'fourn_nom' => $line->fourn_nom,
                'total_ht' => 0,
                'lines' => array()
            );
        }
        $faf_list[$fid]['lines'][] = $line;
        $faf_list[$fid]['total_ht'] += (float) $line->total_ht;

        $tid = (int) $line->task;
        if ($tid != 0 && isset($proj_tasks[$tid])) {
            $proj_tasks[$tid]['lines'][] = $line;
            $proj_tasks[$tid]['total_ht'] += (float) $line->total_ht;
        }
    }
}

$arrayofjs = array('/analysechantier/js/analysechantier.js');
llxHeader('', 'Achats & Tâches - '.$project->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'faftaches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');
print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

if ($nb_real_tasks === 1) {
    $only_task = reset($proj_tasks);
    print '<div class="info">Ce chantier ne comporte qu\'une seule tâche (<strong>'.dol_escape_htmltag($only_task['full_label']).'</strong>) : toutes les factures fournisseurs lui sont associées automatiquement.</div>';
} elseif ($nb_real_tasks === 0) {
    print '<div class="info">Aucune tâche définie sur ce chantier : toutes les factures fournisseurs sont imputées au projet global.</div>';
}

// 1. VENTILATION DES FACTURES FOURNISSEURS PAR TACHE (SI MULTI-TACHES)
if ($nb_real_tasks > 1) {
    print load_fiche_titre('1. Ventilation des Factures Fournisseurs (faf) par Tâche', '', 'bill');

    if (empty($faf_list)) {
        print '<div class="opacitymedium">Aucune facture fournisseur rattachée à ce projet.</div>';
    } else {
        foreach ($faf_list as $fid => $faf) {
            $faf_link = '<a href="'.DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$fid.'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($faf['ref']).'</strong></a>';
            if (!empty($faf['ref_supplier'])) {
                $faf_link .= ' (Réf. fourn. : '.dol_escape_htmltag($faf['ref_supplier']).')';
            }
            $fourn_link = '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$faf['soc_id'].'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($faf['fourn_nom']).'</strong></a>';

            print '<form method="POST" class="ajax-save-form" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="save_faf_tasks">';
            print '<input type="hidden" name="faf_id" value="'.$fid.'">';

            print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
            print '<table class="tagtable liste" style="margin-bottom: 0;">';

            print '<tr class="liste_titre">';
            print '<th colspan="3">FACTURE FOURN. : '.$faf_link.' du '.dol_print_date($db->jdate($faf['datef']), 'day').' &mdash; Fournisseur : '.$fourn_link.' &mdash; Total HT : '.price($faf['total_ht']).' €</th>';
            print '<th colspan="3" class="right">';
            print '<select class="flat maxwidth200 assign-all-devis">';
            print '<option value="">-- Toute la facture à... --</option>';
            print '<option value="-1">[Hors tâche - Projet global]</option>';
            print '<option value="0">[Tout détacher]</option>';
            foreach ($proj_tasks as $tid => $pt) {
                if ($tid > 0) {
                    print '<option value="'.$tid.'">'.dol_escape_htmltag($pt['full_label']).'</option>';
                }
            }
            print '</select> ';
            print '<button type="button" class="button small btn-assign-all-devis" style="margin-right:10px;">Affecter tout</button>';
            print '<input type="submit" class="button small" value="Enregistrer">';
            print '</th>';
            print '</tr>';

            print '<tr class="liste_titre">';
            print '<th>Produit</th>';
            print '<th>Description</th>';
            print '<th class="right">Qté</th>';
            print '<th class="right">Prix unitaire HT</th>';
            print '<th class="right">Prix total HT</th>';
            print '<th class="right">Tâche affectée</th>';
            print '</tr>';

            foreach ($faf['lines'] as $line) {
                if ($line->prod_id > 0) {
                    $prod_txt = '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.$line->prod_id.'" target="_blank"><strong>'.dol_escape_htmltag($line->prod_ref).'</strong></a> - '.dol_escape_htmltag($line->prod_label);
                } else {
                    $prod_txt = '<span class="opacitymedium">Ligne libre</span>';
                }

                print '<tr class="oddeven">';
                print '<td>'.$prod_txt.'</td>';
                print '<td>'.dol_trunc(strip_tags($line->description), 120).'</td>';
                print '<td class="right">'.$line->qty.'</td>';
                print '<td class="right">'.price($line->subprice).' €</td>';
                print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
                print '<td class="right">';
                print '<select name="dev_line_task['.$line->fafdet.']" class="flat maxwidth300">';
                print '<option value="0">-- Non affectée --</option>';
                print '<option value="-1" '.((int) $line->task === -1 ? 'selected' : '').'>[Hors tâche - Projet global]</option>';
                foreach ($proj_tasks as $tid => $pt) {
                    if ($tid > 0) {
                        $sel = ((int) $line->task === $tid) ? 'selected' : '';
                        print '<option value="'.$tid.'" '.$sel.'>'.dol_escape_htmltag($pt['full_label']).'</option>';
                    }
                }
                print '</select>';
                print '</td>';
                print '</tr>';
            }
            print '</table>';
            print '</div>';
            print '</form>';
        }
    }
}

// 2. VUE RECAPITULATIVE DES ACHATS FOURNISSEURS PAR TACHE (RECHARGEE EN AJAX)
print load_fiche_titre(($nb_real_tasks > 1 ? '2. ' : '').'Récapitulatif des Achats Fournisseurs par Tâche', '', 'task');
print '<div id="recap-container">';

print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
print '<table class="tagtable liste" style="margin-bottom: 0;">';
print '<tr class="liste_titre">';
print '<th>Tâche / Facture Fournisseur</th>';
print '<th>Produit</th>';
print '<th>Description</th>';
print '<th class="right">Qté</th>';
print '<th class="right">Prix unitaire HT</th>';
print '<th class="right">Total Achat HT</th>';
print '</tr>';

$grand_total_achats = 0;
$is_first_task = true;

foreach ($proj_tasks as $tid => $pt) {
    if ($tid === -1 && empty($pt['lines'])) {
        continue;
    }
    $grand_total_achats += $pt['total_ht'];

    if (!$is_first_task) {
        print '<tr style="background-color: #ffffff; height: 6px;"><td colspan="6" style="border: none; padding: 0;"></td></tr>';
    }
    $is_first_task = false;

    $task_title_html = ($tid > 0)
        ? '<a href="'.DOL_URL_ROOT.'/projet/tasks/task.php?id='.$tid.'" target="_blank">'.dol_escape_htmltag($pt['full_label']).'</a>'
        : dol_escape_htmltag($pt['full_label']);

    print '<tr style="background-color: #dfe6ee; font-weight: bold; border-top: 2px solid #7f8fa6; border-bottom: 1px solid #b2bec3;">';
    print '<td colspan="5" style="padding: 8px;">TÂCHE : '.$task_title_html.' <span class="opacitymedium" style="font-weight:normal;">('.count($pt['lines']).' ligne(s))</span>';
    if (!empty($pt['description'])) {
        print '<div class="opacitymedium" style="font-weight:normal; font-size:0.9em; margin-top:3px;">'.dol_nl2br(dol_escape_htmltag($pt['description'])).'</div>';
    }
    print '</td>';
    print '<td class="right" style="vertical-align:middle; padding: 8px; font-size: 1.05em;">'.price($pt['total_ht']).' €</td>';
    print '</tr>';

    if (empty($pt['lines'])) {
        print '<tr class="oddeven"><td colspan="6" class="opacitymedium" style="padding-left: 30px;">Aucune ligne d\'achat affectée à cette tâche.</td></tr>';
    } else {
        foreach ($pt['lines'] as $tline) {
            if ($tline->prod_id > 0) {
                $prod_txt = '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.$tline->prod_id.'" target="_blank"><strong>'.dol_escape_htmltag($tline->prod_ref).'</strong></a> - '.dol_escape_htmltag($tline->prod_label);
            } else {
                $prod_txt = '<span class="opacitymedium">Ligne libre</span>';
            }

            print '<tr class="oddeven">';
            print '<td style="padding-left: 30px;">↳ <a href="'.DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$tline->faf.'" target="_blank"><strong>'.dol_escape_htmltag($tline->faf_ref).'</strong></a> ('.dol_escape_htmltag($tline->fourn_nom).')</td>';
            print '<td>'.$prod_txt.'</td>';
            print '<td>'.dol_trunc(strip_tags($tline->description), 100).'</td>';
            print '<td class="right">'.$tline->qty.'</td>';
            print '<td class="right">'.price($tline->subprice).' €</td>';
            print '<td class="right">'.price($tline->total_ht).' €</td>';
            print '</tr>';
        }
    }
}

print '<tr class="liste_total">';
print '<td colspan="5"><strong>Total Achats HT ventilés</strong></td>';
print '<td class="right"><strong>'.price($grand_total_achats).' €</strong></td>';
print '</tr>';

print '</table>';
print '</div>';
print '</div>'; // Fin #recap-container

print dol_get_fiche_end();
llxFooter();
$db->close();
