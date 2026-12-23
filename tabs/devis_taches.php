<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';

if (!$user->rights->propal->lire || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("propal", "projects", "bills", "analysechantier@analysechantier"));

$id = GETPOST('id', 'int');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');

$project = new Project($db);
if ($id > 0 || !empty($ref)) {
    if ($project->fetch($id, $ref) <= 0) {
        accessforbidden('Project not found');
    }
    $id = $project->id;
} else {
    accessforbidden('Missing project ID');
}

$form = new Form($db);

// =========================================================================
// TRAITEMENT DE L'ENREGISTREMENT DES LIAISONS LIGNES DEVIS <-> TACHES
// =========================================================================
if ($action == 'save_links' && $user->rights->propal->creer) {
    $links = GETPOST('linktask', 'array');
    $updated = 0;

    if (is_array($links)) {
        $db->begin();
        foreach ($links as $propaldet_id => $task_id) {
            $propaldet_id = (int) $propaldet_id;
            $task_id      = (int) $task_id;

            // 1. Mise à jour de llx_propaldet_extrafields
            $sql_chk = "SELECT fk_object FROM ".MAIN_DB_PREFIX."propaldet_extrafields WHERE fk_object = ".$propaldet_id;
            $res_chk = $db->query($sql_chk);
            if ($res_chk && $db->num_rows($res_chk) > 0) {
                if ($task_id == 0) {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."propaldet_extrafields SET linktask = NULL WHERE fk_object = ".$propaldet_id;
                } else {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."propaldet_extrafields SET linktask = ".$task_id." WHERE fk_object = ".$propaldet_id;
                }
            } else {
                if ($task_id != 0) {
                    $sql_upd = "INSERT INTO ".MAIN_DB_PREFIX."propaldet_extrafields (fk_object, linktask) VALUES (".$propaldet_id.", ".$task_id.")";
                } else {
                    $sql_upd = "";
                }
            }

            if (!empty($sql_upd)) {
                if ($db->query($sql_upd)) {
                    $updated++;
                }
            }
        }
        $db->commit();
        setEventMessages("Ventilation des devis enregistrée (".$updated." ligne(s) mise(s) à jour).", null, 'mesgs');
    }
}

// =========================================================================
// CHARGEMENT DES TACHES DU PROJET
// =========================================================================
$tasks_options = array(
    0  => '-- À ventiler (Non affecté) --',
    -1 => 'Affecter au Projet uniquement (Hors tâche)'
);

$sql_tasks = "SELECT rowid, ref, label FROM ".MAIN_DB_PREFIX."projet_task ";
$sql_tasks .= "WHERE fk_projet = ".((int) $id)." ORDER BY rang ASC, ref ASC";
$res_t = $db->query($sql_tasks);
if ($res_t) {
    while ($obj_t = $db->fetch_object($res_t)) {
        $tasks_options[(int) $obj_t->rowid] = $obj_t->ref.' - '.$obj_t->label;
    }
}

// =========================================================================
// LECTURE DES LIGNES DE DEVIS DU PROJET
// =========================================================================
$propal_lines = array();
$sql_dev = "SELECT p.rowid AS propal_id, p.ref AS propal_ref, p.datep, p.fk_statut, ";
$sql_dev .= "pd.rowid AS propaldet_id, pd.rang, pd.description, pd.qty, pd.subprice, pd.total_ht, ";
$sql_dev .= "prod.ref AS prod_ref, prod.label AS prod_label, ";
$sql_dev .= "COALESCE(pde.linktask, 0) AS raw_linktask ";
$sql_dev .= "FROM ".MAIN_DB_PREFIX."propal p ";
$sql_dev .= "INNER JOIN ".MAIN_DB_PREFIX."propaldet pd ON pd.fk_propal = p.rowid ";
$sql_dev .= "LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = pd.fk_product ";
$sql_dev .= "LEFT JOIN ".MAIN_DB_PREFIX."propaldet_extrafields pde ON pde.fk_object = pd.rowid ";
$sql_dev .= "WHERE p.fk_projet = ".((int) $id)." ";
$sql_dev .= "AND p.entity = ".((int) $conf->entity)." ";
$sql_dev .= "AND pd.product_type IN (0, 1) ";
$sql_dev .= "ORDER BY p.datep DESC, p.ref DESC, pd.rang ASC, pd.rowid ASC";

$res_d = $db->query($sql_dev);
if ($res_d) {
    while ($obj = $db->fetch_object($res_d)) {
        $propal_lines[] = $obj;
    }
}

// =========================================================================
// AFFICHAGE DOLIBARR
// =========================================================================
llxHeader('', 'Devis & Tâches - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'devis_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

print load_fiche_titre('Ventilation des Lignes de Devis sur les Tâches du Chantier', '', 'propal');

if (empty($propal_lines)) {
    print '<div class="opacitymedium">Aucune ligne de devis rattachée à ce projet.</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste">';
    print '<tr class="liste_titre">';
    print '<th>Date</th>';
    print '<th>Devis</th>';
    print '<th>Produit / Description</th>';
    print '<th class="right">Qté</th>';
    print '<th class="right">P.U. HT</th>';
    print '<th class="right">Total HT</th>';
    print '<th>Statut</th>';
    print '<th>Tâche affectée</th>';
    print '</tr>';

    foreach ($propal_lines as $line) {
        $dev_url = DOL_URL_ROOT.'/comm/propal/card.php?id='.$line->propal_id;
        $dev_link = '<a href="'.$dev_url.'"><strong>'.dol_escape_htmltag($line->propal_ref).'</strong></a>';

        $desc = '';
        if (!empty($line->prod_ref)) {
            $desc .= '<strong>'.dol_escape_htmltag($line->prod_ref).'</strong> - ';
        }
        $desc .= dol_htmlentitiesbr(dol_trunc($line->description, 140));

        $selected_val = (int) $line->raw_linktask;
        if ($selected_val == 0) {
            $badge = '<span class="badge badge-status8">À ventiler</span>';
        } elseif ($selected_val == -1) {
            $badge = '<span class="badge badge-status1">Projet seul</span>';
        } else {
            $badge = '<span class="badge badge-status4">Affecté</span>';
        }

        print '<tr class="oddeven">';
        print '<td class="nowrap">'.dol_print_date($db->jdate($line->datep), 'day').'</td>';
        print '<td>'.$dev_link.'</td>';
        print '<td>'.$desc.'</td>';
        print '<td class="right">'.$line->qty.'</td>';
        print '<td class="right">'.price($line->subprice).' €</td>';
        print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
        print '<td>'.$badge.'</td>';
        print '<td>';
        print $form->selectarray('linktask['.$line->propaldet_id.']', $tasks_options, $selected_val, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400');
        print '</td>';
        print '</tr>';
    }

    print '</table>';
    print '</div>';

    if ($user->rights->propal->creer) {
        print '<div class="center"><br><input type="submit" class="button" value="Enregistrer la ventilation"></div>';
    }

    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
