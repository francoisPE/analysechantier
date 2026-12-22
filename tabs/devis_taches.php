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

if (!$user->rights->propal->creer || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "propal", "products", "analysechantier@analysechantier"));

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($project->fetch($id, $ref) <= 0) {
    accessforbidden("Projet introuvable");
}
$id = $project->id;
$form = new Form($db);

// ACTION 1 : CREER UNE NOUVELLE TACHE SUR LE PROJET
if ($action == 'create_task') {
    $raw_name  = trim(GETPOST('new_task_label', 'alphanohtml'));
    $task_desc = trim(GETPOST('new_task_desc', 'restricthtml'));

    if (!empty($raw_name)) {
        $sql_nb = "SELECT COUNT(rowid) as nb FROM ".MAIN_DB_PREFIX."projet_task WHERE fk_projet = ".((int) $id);
        $res_nb = $db->query($sql_nb);
        $next_num = ($res_nb ? (int) $db->fetch_object($res_nb)->nb : 0) + 1;
        $task_ref = $project->ref.'-T'.str_pad($next_num, 2, '0', STR_PAD_LEFT);

        $full_task_label = $raw_name.' '.$project->ref;

        $task = new Task($db);
        $task->fk_project  = $id;
        $task->ref         = $task_ref;
        $task->label       = $full_task_label;
        $task->description = $task_desc;
        $task->status      = 1;

        if ($task->create($user) > 0) {
            setEventMessages("Tâche '".$full_task_label."' (Réf: ".$task_ref.") créée avec succès.", null, 'mesgs');
        } else {
            setEventMessages($task->error, $task->errors, 'errors');
        }
    } else {
        setEventMessages("Veuillez saisir un nom pour la tâche.", null, 'warnings');
    }
}

// ACTION 2 : ENREGISTRER LES TACHES SUR LES LIGNES D'UN DEVIS (AJAX + Classique)
if ($action == 'save_dev_tasks' && GETPOST('dev_id', 'int') > 0) {
    $dev_id     = GETPOST('dev_id', 'int');
    $line_tasks = GETPOST('dev_line_task', 'array');

    $db->begin();
    $error = 0;

    if (!empty($line_tasks)) {
        foreach ($line_tasks as $devdet_id => $t_id) {
            $devdet_id = (int) $devdet_id;
            $t_id      = (int) $t_id;

            $sql_check = "SELECT rowid FROM ".MAIN_DB_PREFIX."propaldet_extrafields WHERE fk_object = ".$devdet_id;
            $res_check = $db->query($sql_check);

            if ($t_id > 0) {
                if ($db->num_rows($res_check) > 0) {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."propaldet_extrafields SET linktask = ".$t_id." WHERE fk_object = ".$devdet_id;
                } else {
                    $sql_upd = "INSERT INTO ".MAIN_DB_PREFIX."propaldet_extrafields (fk_object, linktask) VALUES (".$devdet_id.", ".$t_id.")";
                }
            } else {
                $sql_upd = "UPDATE ".MAIN_DB_PREFIX."propaldet_extrafields SET linktask = NULL WHERE fk_object = ".$devdet_id;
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
            echo json_encode(array('status' => 'ok', 'message' => 'Affectations du devis enregistrées.'));
            exit;
        }
        setEventMessages("Affectations du devis enregistrées.", null, 'mesgs');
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

// CHARGEMENT DES DEVIS DU PROJET ET DE LEURS LIGNES
$devis_list = array();
$sql_dev = "SELECT rowid, ref, ref_client, datep, fk_statut, total_ht ";
$sql_dev .= "FROM ".MAIN_DB_PREFIX."propal ";
$sql_dev .= "WHERE fk_projet = ".((int) $id)." AND entity = ".((int) $conf->entity)." ";
$sql_dev .= "ORDER BY datep ASC, ref ASC";
$res_d = $db->query($sql_dev);

if ($res_d) {
    while ($d = $db->fetch_object($res_d)) {
        $did = (int) $d->rowid;
        $devis_list[$did] = array(
            'id' => $did,
            'ref' => $d->ref,
            'ref_client' => $d->ref_client,
            'datep' => $d->datep,
            'statut' => $d->fk_statut,
            'total_ht' => (float) $d->total_ht,
            'lines' => array()
        );

        $sql_l = "SELECT pd.rowid AS devdet_id, pd.product_type, pd.label, pd.description, pd.qty, pd.subprice, pd.total_ht, ";
        $sql_l .= "prod.rowid AS prod_id, prod.ref AS prod_ref, prod.label AS prod_label, ";
        $sql_l .= "COALESCE(pde.linktask, 0) AS current_task ";
        $sql_l .= "FROM ".MAIN_DB_PREFIX."propaldet pd ";
        $sql_l .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
        $sql_l .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
        $sql_l .= "WHERE pd.fk_propal = ".$did." AND pd.product_type IN (0, 1, 9) ";
        $sql_l .= "ORDER BY pd.rang ASC";

        $res_l = $db->query($sql_l);
        if ($res_l) {
            while ($line = $db->fetch_object($res_l)) {
                $line->dev_id  = $did;
                $line->dev_ref = $d->ref;
                $devis_list[$did]['lines'][] = $line;

                if ((int) $line->product_type !== 9) {
                    $tid = (int) $line->current_task;
                    if ($tid > 0 && isset($proj_tasks[$tid])) {
                        $proj_tasks[$tid]['lines'][] = $line;
                        $proj_tasks[$tid]['total_ht'] += (float) $line->total_ht;
                    }
                }
            }
        }
    }
}

$arrayofjs = array('/analysechantier/js/analysechantier.js');
llxHeader('', 'Devis & Tâches - '.$project->ref, '', '', 0, 0, $arrayofjs);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'devistaches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');
print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

// 1. CREATION RAPIDE D'UNE TACHE SUR LE PROJET
print '<div class="fichecenter" style="background-color:#f4f6f9; padding:10px; border:1px solid #d0d7de; border-radius:4px; margin-bottom: 12px;">';
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'" style="margin:0;">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="create_task">';

print '<table class="noborder centpercent" style="margin:0;">';
print '<tr>';
print '<td style="width:220px;"><strong>+ Créer une tâche sur '.$project->ref.' :</strong></td>';
print '<td style="width:320px;">';
print '<input type="text" name="new_task_label" placeholder="Nom de la tâche (ex: Zinguerie)" class="flat centpercent" required>';
print '<div class="opacitymedium" style="font-size:0.85em;">Sera enregistrée sous : <em>[Nom] '.$project->ref.'</em></div>';
print '</td>';
print '<td>';
print '<textarea name="new_task_desc" rows="2" placeholder="Description détaillée de la tâche (optionnel)..." class="flat centpercent"></textarea>';
print '</td>';
print '<td class="right" style="width:160px; vertical-align:middle;">';
print '<input type="submit" class="button" value="Ajouter la tâche">';
print '</td>';
print '</tr>';
print '</table>';

print '</form>';
print '</div>';

// 2. SECTIONS PAR DEVIS POUR AFFECTATION DES LIGNES AUX TACHES
print load_fiche_titre('1. Ventilation des Devis par Tâche', '', 'propal');

if (empty($devis_list)) {
    print '<div class="opacitymedium">Aucun devis rattaché à ce projet.</div>';
} else {
    foreach ($devis_list as $did => $dev) {
        $dev_link = '<a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$did.'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($dev['ref']).'</strong></a>';
        if (!empty($dev['ref_client'])) {
            $dev_link .= ' (Réf. client : '.dol_escape_htmltag($dev['ref_client']).')';
        }

        print '<form method="POST" class="ajax-save-form" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
        print '<input type="hidden" name="token" value="'.newToken().'">';
        print '<input type="hidden" name="action" value="save_dev_tasks">';
        print '<input type="hidden" name="dev_id" value="'.$did.'">';

        print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
        print '<table class="tagtable liste" style="margin-bottom: 0;">';

        print '<tr class="liste_titre">';
        print '<th colspan="3">DEVIS : '.$dev_link.' du '.dol_print_date($db->jdate($dev['datep']), 'day').' &mdash; Total HT : '.price($dev['total_ht']).' €</th>';
        print '<th colspan="3" class="right">';
        if (!empty($proj_tasks)) {
            print '<select class="flat maxwidth200 assign-all-devis">';
            print '<option value="">-- Tout le devis à... --</option>';
            print '<option value="0">[Tout détacher]</option>';
            foreach ($proj_tasks as $tid => $pt) {
                print '<option value="'.$tid.'">'.dol_escape_htmltag($pt['full_label']).'</option>';
            }
            print '</select> ';
            print '<button type="button" class="button small btn-assign-all-devis" style="margin-right:10px;">Affecter tout</button>';
        }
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

        if (empty($dev['lines'])) {
            print '<tr><td colspan="6" class="opacitymedium center">Aucune ligne sur ce devis.</td></tr>';
        } else {
            foreach ($dev['lines'] as $line) {
                if ((int) $line->product_type === 9) {
                    $is_subtotal = ((int) $line->qty === 99);
                    $bg_style    = $is_subtotal ? 'background-color: #eef2f7; font-style: italic;' : 'background-color: #e6e9ed; font-weight: bold;';
                    $raw_titre   = !empty($line->label) ? $line->label : $line->description;
                    $titre_clean = strip_tags($raw_titre);

                    print '<tr class="row-titre-devis" style="'.$bg_style.'">';
                    print '<td colspan="3">'.$titre_clean.'</td>';
                    print '<td class="right">'.($is_subtotal ? price($line->total_ht).' €' : '').'</td>';
                    print '<td colspan="2" class="right">';
                    if (!$is_subtotal && !empty($proj_tasks)) {
                        print '<select class="flat maxwidth200 assign-section-devis">';
                        print '<option value="">-- Section à... --</option>';
                        print '<option value="0">[Détacher section]</option>';
                        foreach ($proj_tasks as $tid => $pt) {
                            print '<option value="'.$tid.'">'.dol_escape_htmltag($pt['full_label']).'</option>';
                        }
                        print '</select> ';
                        print '<button type="button" class="button small btn-assign-section-devis">Affecter section</button>';
                    }
                    print '</td>';
                    print '</tr>';
                    continue;
                }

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
                print '<select name="dev_line_task['.$line->devdet_id.']" class="flat maxwidth300">';
                print '<option value="0">-- Non affectée --</option>';
                foreach ($proj_tasks as $tid => $pt) {
                    $sel = ((int) $line->current_task === $tid) ? 'selected' : '';
                    print '<option value="'.$tid.'" '.$sel.'>'.dol_escape_htmltag($pt['full_label']).'</option>';
                }
                print '</select>';
                print '</td>';
                print '</tr>';
            }
        }
        print '</table>';
        print '</div>';
        print '</form>';
    }
}

// 3. VUE RECAPITULATIVE PAR TACHE (RECHARGEE EN AJAX VIA #recap-container)
print load_fiche_titre('2. Récapitulatif des Devis par Tâche', '', 'task');
print '<div id="recap-container">';

if (empty($proj_tasks)) {
    print '<div class="opacitymedium">Aucune tâche créée sur ce projet. Utilisez le formulaire en haut de page pour créer votre première tâche.</div>';
} else {
    print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
    print '<table class="tagtable liste" style="margin-bottom: 0;">';
    print '<tr class="liste_titre">';
    print '<th>Tâche / Devis d\'origine</th>';
    print '<th>Produit</th>';
    print '<th>Description</th>';
    print '<th class="right">Qté</th>';
    print '<th class="right">Prix unitaire HT</th>';
    print '<th class="right">Total Devis HT</th>';
    print '</tr>';

    $grand_total_taches = 0;
    $is_first_task = true;

    foreach ($proj_tasks as $tid => $pt) {
        $grand_total_taches += $pt['total_ht'];

        if (!$is_first_task) {
            print '<tr style="background-color: #ffffff; height: 6px;"><td colspan="6" style="border: none; padding: 0;"></td></tr>';
        }
        $is_first_task = false;

        print '<tr style="background-color: #dfe6ee; font-weight: bold; border-top: 2px solid #7f8fa6; border-bottom: 1px solid #b2bec3;">';
        print '<td colspan="5" style="padding: 8px;">TÂCHE : <a href="'.DOL_URL_ROOT.'/projet/tasks/task.php?id='.$tid.'" target="_blank">'.dol_escape_htmltag($pt['full_label']).'</a> <span class="opacitymedium" style="font-weight:normal;">('.count($pt['lines']).' ligne(s))</span>';
        if (!empty($pt['description'])) {
            print '<div class="opacitymedium" style="font-weight:normal; font-size:0.9em; margin-top:3px;">'.dol_nl2br(dol_escape_htmltag($pt['description'])).'</div>';
        }
        print '</td>';
        print '<td class="right" style="vertical-align:middle; padding: 8px; font-size: 1.05em;">'.price($pt['total_ht']).' €</td>';
        print '</tr>';

        if (empty($pt['lines'])) {
            print '<tr class="oddeven"><td colspan="6" class="opacitymedium" style="padding-left: 30px;">Aucune ligne de devis affectée à cette tâche.</td></tr>';
        } else {
            foreach ($pt['lines'] as $tline) {
                if ($tline->prod_id > 0) {
                    $prod_txt = '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.$tline->prod_id.'" target="_blank"><strong>'.dol_escape_htmltag($tline->prod_ref).'</strong></a> - '.dol_escape_htmltag($tline->prod_label);
                } else {
                    $prod_txt = '<span class="opacitymedium">Ligne libre</span>';
                }

                print '<tr class="oddeven">';
                print '<td style="padding-left: 30px;">↳ Devis <a href="'.DOL_URL_ROOT.'/comm/propal/card.php?id='.$tline->dev_id.'" target="_blank"><strong>'.dol_escape_htmltag($tline->dev_ref).'</strong></a></td>';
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
    print '<td colspan="5"><strong>Total HT ventilé sur les tâches</strong></td>';
    print '<td class="right"><strong>'.price($grand_total_taches).' €</strong></td>';
    print '</tr>';

    print '</table>';
    print '</div>';
}

print '</div>'; // Fin #recap-container

print dol_get_fiche_end();
llxFooter();
$db->close();