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

if (!$user->rights->fournisseur->facture->lire || !$user->rights->projet->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "suppliers", "analysechantier@analysechantier"));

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
// TRAITEMENT DE L'ENREGISTREMENT DES LIAISONS LIGNES FAF <-> TACHES
// =========================================================================
if ($action == 'save_links' && $user->rights->fournisseur->facture->creer) {
    $links = GETPOST('linktask', 'array');
    $updated = 0;

    if (is_array($links)) {
        $db->begin();
        foreach ($links as $fafdet_id => $task_id) {
            $fafdet_id = (int) $fafdet_id;
            $task_id   = (int) $task_id;

            // Vérification existence ligne extrafield
            $sql_chk = "SELECT fk_object FROM ".MAIN_DB_PREFIX."facture_fourn_det_extrafields WHERE fk_object = ".$fafdet_id;
            $res_chk = $db->query($sql_chk);
            if ($res_chk && $db->num_rows($res_chk) > 0) {
                if ($task_id == 0) {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."facture_fourn_det_extrafields SET linktask = NULL WHERE fk_object = ".$fafdet_id;
                } else {
                    $sql_upd = "UPDATE ".MAIN_DB_PREFIX."facture_fourn_det_extrafields SET linktask = ".$task_id." WHERE fk_object = ".$fafdet_id;
                }
            } else {
                if ($task_id != 0) {
                    $sql_upd = "INSERT INTO ".MAIN_DB_PREFIX."facture_fourn_det_extrafields (fk_object, linktask) VALUES (".$fafdet_id.", ".$task_id.")";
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
        setEventMessages("Ventilation enregistrée (".$updated." ligne(s) mise(s) à jour).", null, 'mesgs');
    }
}

// =========================================================================
// CHARGEMENT DES TACHES DU PROJET
// =========================================================================
$tasks_list = array();
$tasks_options = array(
    0  => '-- À ventiler (Orphelin) --',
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
// LECTURE DES LIGNES DE FACTURES FOURNISSEURS VIA LA VUE llx_x_fafdet_task
// (Inclut fk_statut > 0 : validées, payées et abandonnées comptabilisées)
// =========================================================================
$faf_lines = array();
$sql_faf = "SELECT v.*, COALESCE(ext.linktask, 0) AS raw_linktask ";
$sql_faf .= "FROM ".MAIN_DB_PREFIX."x_fafdet_task v ";
$sql_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn_det_extrafields ext ON ext.fk_object = v.fafdet ";
$sql_faf .= "WHERE v.projet = ".((int) $id)." ";
$sql_faf .= "AND v.fk_statut > 0 ";
$sql_faf .= "AND v.entity = ".((int) $conf->entity)." ";
$sql_faf .= "ORDER BY v.datef DESC, v.faf_ref DESC, v.rang ASC, v.fafdet ASC";

$res_f = $db->query($sql_faf);
if ($res_f) {
    while ($obj = $db->fetch_object($res_f)) {
        $faf_lines[] = $obj;
    }
}

// =========================================================================
// AFFICHAGE DOLIBARR
// =========================================================================
llxHeader('', 'Achats & Tâches - '.$project->ref);

$head = project_prepare_head($project);
print dol_get_fiche_head($head, 'faf_taches', $langs->trans("Project"), -1, ($project->public ? 'projectpub' : 'project'));

$linkback = '<a href="'.DOL_URL_ROOT.'/projet/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
dol_banner_tab($project, 'ref', $linkback, 1, 'ref', 'ref', '');

print '<div class="fichecenter"><div class="underbanner clearboth"></div></div><br>';

print load_fiche_titre('Ventilation des Factures Fournisseurs (Classe 6) sur les Tâches du Chantier', '', 'supplier_invoice');

if (empty($faf_lines)) {
    print '<div class="opacitymedium">Aucune ligne de facture fournisseur (classe 6) rattachée à ce projet.</div>';
} else {
    print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_links">';

    print '<div class="div-table-responsive">';
    print '<table class="tagtable liste">';
    print '<tr class="liste_titre">';
    print '<th>Date</th>';
    print '<th>Facture Fourn.</th>';
    print '<th>Fournisseur</th>';
    print '<th>Produit / Description</th>';
    print '<th class="right">Qté</th>';
    print '<th class="right">Total HT</th>';
    print '<th>Statut lien</th>';
    print '<th>Tâche affectée</th>';
    print '</tr>';

    foreach ($faf_lines as $line) {
        $faf_url = DOL_URL_ROOT.'/fourn/facture/card.php?facid='.$line->faf;
        $faf_link = '<a href="'.$faf_url.'"><strong>'.dol_escape_htmltag($line->faf_ref).'</strong></a>';
        if (!empty($line->faf_ref_supplier)) {
            $faf_link .= '<br><span class="opacitymedium small">Réf. fourn. : '.dol_escape_htmltag($line->faf_ref_supplier).'</span>';
        }
        if ((int) $line->fk_statut === 3) {
            $faf_link .= ' <span class="badge badge-status5">Abandonnée</span>';
        }

        $desc = '';
        if (!empty($line->prod_ref)) {
            $desc .= '<strong>'.dol_escape_htmltag($line->prod_ref).'</strong> - ';
        }
        $desc .= dol_htmlentitiesbr(dol_trunc($line->description, 120));

        // Badge statut
        if ($line->statut_lien === 'ORPHELIN') {
            $badge = '<span class="badge badge-status8">Orphelin</span>';
        } elseif ($line->statut_lien === 'AUTO_MONO_TACHE') {
            $badge = '<span class="badge badge-status4">Auto (Mono-tâche)</span>';
        } elseif ($line->statut_lien === 'PROJET_SEUL') {
            $badge = '<span class="badge badge-status1">Projet seul</span>';
        } else {
            $badge = '<span class="badge badge-status4">Manuel</span>';
        }

        // Valeur sélectionnée dans la liste déroulante
        $selected_val = (int) $line->raw_linktask;
        if ($selected_val == 0 && (int) $line->task > 0 && $line->statut_lien === 'AUTO_MONO_TACHE') {
            $selected_val = (int) $line->task;
        }

        print '<tr class="oddeven">';
        print '<td class="nowrap">'.dol_print_date($db->jdate($line->datef), 'day').'</td>';
        print '<td>'.$faf_link.'</td>';
        print '<td>'.dol_escape_htmltag($line->fourn_nom).'</td>';
        print '<td>'.$desc.'</td>';
        print '<td class="right">'.$line->qty.'</td>';
        print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
        print '<td>'.$badge.'</td>';
        print '<td>';
        print $form->selectarray('linktask['.$line->fafdet.']', $tasks_options, $selected_val, 0, 0, 0, '', 0, 0, 0, '', 'minwidth250 maxwidth400');
        print '</td>';
        print '</tr>';
    }

    print '</table>';
    print '</div>';

    if ($user->rights->fournisseur->facture->creer) {
        print '<div class="center"><br><input type="submit" class="button" value="Enregistrer la ventilation"></div>';
    }

    print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
