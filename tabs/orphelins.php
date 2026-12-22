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
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

if (!$user->rights->facture->creer) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "products", "analysechantier@analysechantier"));
$action = GETPOST('action', 'aZ09');
$form = new Form($db);
$formproject = new FormProjets($db);

function setFacdetLinkTask($db, $facdet_id, $task_val) {
    $sql_check = "SELECT rowid FROM ".MAIN_DB_PREFIX."facturedet_extrafields WHERE fk_object = ".((int) $facdet_id);
    $res_check = $db->query($sql_check);
    if ($db->num_rows($res_check) > 0) {
        $sql_upd = "UPDATE ".MAIN_DB_PREFIX."facturedet_extrafields SET linktask = ".((int) $task_val)." WHERE fk_object = ".((int) $facdet_id);
    } else {
        $sql_upd = "INSERT INTO ".MAIN_DB_PREFIX."facturedet_extrafields (fk_object, linktask) VALUES (".((int) $facdet_id).", ".((int) $task_val).")";
    }
    return $db->query($sql_upd);
}

// =========================================================================
// TRAITEMENT 1 : AFFECTATION PROJET PAR TIERS (BLOC 1 - SANS PROJET)
// =========================================================================
if ($action == 'assign_tiers_projets') {
    $fac_projets = GETPOST('fac_projet', 'array');
    $db->begin();
    $error = 0;
    $updated = 0;

    if (!empty($fac_projets)) {
        foreach ($fac_projets as $fac_id => $projet_id) {
            $fac_id    = (int) $fac_id;
            $projet_id = (int) $projet_id;
            if ($fac_id > 0 && $projet_id > 0) {
                $fac = new Facture($db);
                if ($fac->fetch($fac_id) > 0) {
                    if ($fac->setProject($projet_id) > 0) {
                        $updated++;
                    } else {
                        $error++;
                    }
                }
            }
        }
    }

    if (!$error && $updated > 0) {
        $db->commit();
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'ok', 'message' => $updated.' facture(s) rattachée(s) au projet.'));
            exit;
        }
        setEventMessages($updated." facture(s) rattachée(s) au projet.", null, 'mesgs');
    } else {
        $db->rollback();
        $msg = ($updated == 0) ? "Aucun projet sélectionné." : "Erreur lors de l'affectation.";
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'error', 'message' => $msg));
            exit;
        }
        setEventMessages($msg, null, 'errors');
    }
}

// =========================================================================
// TRAITEMENT 2 : AFFECTATION TACHES PAR TIERS DANS UN PROJET (BLOC 2)
// =========================================================================
if ($action == 'assign_tiers_tasks') {
    $line_tasks = GETPOST('line_task', 'array');
    $db->begin();
    $error = 0;
    $updated = 0;

    if (!empty($line_tasks)) {
        foreach ($line_tasks as $facdet_id => $t_id) {
            $facdet_id = (int) $facdet_id;
            $t_id      = (int) $t_id;
            if ($facdet_id > 0 && ($t_id > 0 || $t_id == -1)) {
                if (setFacdetLinkTask($db, $facdet_id, $t_id)) {
                    $updated++;
                } else {
                    $error++;
                }
            }
        }
    }

    if (!$error && $updated > 0) {
        $db->commit();
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'ok', 'message' => $updated.' ligne(s) rattachée(s).'));
            exit;
        }
        setEventMessages($updated." ligne(s) rattachée(s).", null, 'mesgs');
    } else {
        $db->rollback();
        $msg = ($updated == 0) ? "Aucune tâche sélectionnée." : "Erreur lors du rattachement.";
        if (GETPOST('ajax', 'int') == 1) {
            header('Content-Type: application/json');
            echo json_encode(array('status' => 'error', 'message' => $msg));
            exit;
        }
        setEventMessages($msg, null, 'errors');
    }
}

// =========================================================================
// CHARGEMENT DES TACHES PAR PROJET
// =========================================================================
$tasks_by_project = array();
$sql_tasks = "SELECT t.rowid, t.ref, t.label, t.fk_projet ";
$sql_tasks .= "FROM ".MAIN_DB_PREFIX."projet_task t ";
$sql_tasks .= "INNER JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet ";
$sql_tasks .= "WHERE p.entity = ".((int) $conf->entity)." ";
$sql_tasks .= "ORDER BY t.ref ASC, t.label ASC";
$res_t = $db->query($sql_tasks);
while ($obj_t = $db->fetch_object($res_t)) {
    $tasks_by_project[(int) $obj_t->fk_projet][] = array(
        'id' => (int) $obj_t->rowid,
        'label' => $obj_t->ref.' : '.$obj_t->label
    );
}

// =========================================================================
// LECTURE DE LA SOURCE DE VERITE UNIQUE : FACTURES HORS DEVIS
// =========================================================================
$sql = "SELECT v.* FROM ".MAIN_DB_PREFIX."x_facdet_task v ";
$sql .= "WHERE v.statut_lien = 'ORPHELIN' ";
$sql .= "AND (v.dev IS NULL OR v.dev = 0) ";
$sql .= "AND (v.fk_prev_id IS NULL OR v.fk_prev_id = 0) ";
$sql .= "AND v.entity = ".((int) $conf->entity)." ";
$sql .= "ORDER BY v.projet_ref ASC, v.client_nom ASC, v.datef DESC, v.fac_ref DESC, v.rang ASC";

$resql = $db->query($sql);

$sans_projet_par_tiers = array();
$projets_groupes       = array();

if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $pid = (int) $obj->projet;
        $sid = (int) $obj->soc_id;
        $fid = (int) $obj->fac;

        if ($pid == 0) {
            if (!isset($sans_projet_par_tiers[$sid])) {
                $sans_projet_par_tiers[$sid] = array(
                    'soc_id' => $sid,
                    'client_nom' => $obj->client_nom,
                    'total_ht' => 0,
                    'facs' => array()
                );
            }
            if (!isset($sans_projet_par_tiers[$sid]['facs'][$fid])) {
                $sans_projet_par_tiers[$sid]['facs'][$fid] = array(
                    'fac_id' => $fid,
                    'fac_ref' => $obj->fac_ref,
                    'fac_ref_client' => $obj->fac_ref_client,
                    'datef' => $obj->datef,
                    'total_ht' => 0,
                    'lines' => array()
                );
            }
            $sans_projet_par_tiers[$sid]['facs'][$fid]['lines'][] = $obj;
            $sans_projet_par_tiers[$sid]['facs'][$fid]['total_ht'] += (float) $obj->total_ht;
            $sans_projet_par_tiers[$sid]['total_ht'] += (float) $obj->total_ht;
        } else {
            if (!isset($projets_groupes[$pid])) {
                $projets_groupes[$pid] = array(
                    'projet_id' => $pid,
                    'projet_ref' => !empty($obj->projet_ref) ? $obj->projet_ref : 'PROJ-'.$pid,
                    'projet_titre' => $obj->projet_titre,
                    'total_ht' => 0,
                    'tiers' => array()
                );
            }
            if (!isset($projets_groupes[$pid]['tiers'][$sid])) {
                $projets_groupes[$pid]['tiers'][$sid] = array(
                    'soc_id' => $sid,
                    'client_nom' => $obj->client_nom,
                    'total_ht' => 0,
                    'facs' => array()
                );
            }
            if (!isset($projets_groupes[$pid]['tiers'][$sid]['facs'][$fid])) {
                $projets_groupes[$pid]['tiers'][$sid]['facs'][$fid] = array(
                    'fac_id' => $fid,
                    'fac_ref' => $obj->fac_ref,
                    'fac_ref_client' => $obj->fac_ref_client,
                    'datef' => $obj->datef,
                    'total_ht' => 0,
                    'lines' => array()
                );
            }
            $projets_groupes[$pid]['tiers'][$sid]['facs'][$fid]['lines'][] = $obj;
            $projets_groupes[$pid]['tiers'][$sid]['facs'][$fid]['total_ht'] += (float) $obj->total_ht;
            $projets_groupes[$pid]['tiers'][$sid]['total_ht'] += (float) $obj->total_ht;
            $projets_groupes[$pid]['total_ht'] += (float) $obj->total_ht;
        }
    }
}

$arrayofjs = array('/analysechantier/js/analysechantier.js');
llxHeader('', 'Analyse Chantier - Orphelins', '', '', 0, 0, $arrayofjs);

print load_fiche_titre('Factures & Lignes Orphelines (Hors devis)', '', 'warning');

$head = array();
$head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
$head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
print dol_get_fiche_head($head, 'orphelins', 'Analyse Chantier', -1, 'bill');

// =========================================================================
// BLOC 1 : FACTURES SANS PROJET (REGROUPEES PAR TIERS)
// =========================================================================
print load_fiche_titre('1. Factures hors devis sans projet affecté (Regroupées par Tiers)', '', '');
if (empty($sans_projet_par_tiers)) {
    print '<div class="opacitymedium" style="margin-bottom:12px;">Aucune facture hors devis sans projet.</div>';
} else {
    foreach ($sans_projet_par_tiers as $sid => $tiers_data) {
        $tiers_link = '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$sid.'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($tiers_data['client_nom']).'</strong></a>';

        print '<form method="POST" class="ajax-save-form is-orphelin-form" action="'.$_SERVER["PHP_SELF"].'">';
        print '<input type="hidden" name="token" value="'.newToken().'">';
        print '<input type="hidden" name="action" value="assign_tiers_projets">';

        print '<div class="div-table-responsive" style="margin-bottom: 10px;">';
        print '<table class="tagtable liste" style="margin-bottom: 0;">';

        print '<tr class="liste_titre">';
        print '<th colspan="2">TIERS : '.$tiers_link.' <span class="opacitymedium" style="font-weight:normal;">('.count($tiers_data['facs']).' facture(s) &mdash; Total : '.price($tiers_data['total_ht']).' € HT)</span></th>';
        print '<th colspan="3" class="right">';
        $formproject->select_projects(-1, 0, 'tiers_master_proj_'.$sid, 0, 0, 1, 0, 0, 0, 0, '', 1, 0, 'maxwidth250 select-tiers-projet');
        print ' <button type="button" class="button small btn-assign-tiers-projet" style="margin-right:10px;">Affecter tout le tiers</button>';
        print '<input type="submit" class="button small" value="Enregistrer">';
        print '</th>';
        print '</tr>';

        print '<tr class="liste_titre">';
        print '<th>Facture (REF / Réf. client)</th>';
        print '<th>Date</th>';
        print '<th>Aperçu produits / lignes</th>';
        print '<th class="right">Montant HT</th>';
        print '<th class="right">Projet affecté</th>';
        print '</tr>';

        foreach ($tiers_data['facs'] as $fid => $f) {
            $fac_link = '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid.'" target="_blank"><strong>'.dol_escape_htmltag($f['fac_ref']).'</strong></a>';
            if (!empty($f['fac_ref_client'])) {
                $fac_link .= ' <span class="opacitymedium">('.dol_escape_htmltag($f['fac_ref_client']).')</span>';
            }

            $apercu_arr = array();
            foreach ($f['lines'] as $l) {
                $apercu_arr[] = ($l->prod_id > 0) ? $l->prod_ref.' - '.$l->prod_label : dol_trunc(strip_tags($l->description), 50);
            }

            print '<tr class="oddeven">';
            print '<td>'.$fac_link.'</td>';
            print '<td>'.dol_print_date($db->jdate($f['datef']), 'day').'</td>';
            print '<td>'.dol_escape_htmltag(implode(' | ', $apercu_arr)).'</td>';
            print '<td class="right"><strong>'.price($f['total_ht']).' €</strong></td>';
            print '<td class="right">';
            $formproject->select_projects(-1, 0, 'fac_projet['.$fid.']', 0, 0, 1, 0, 0, 0, 0, '', 1, 0, 'maxwidth250');
            print '</td>';
            print '</tr>';
        }

        print '</table>';
        print '</div>';
        print '</form>';
    }
}

// =========================================================================
// BLOC 2 : CADRE PAR PROJET -> REGROUPE PAR TIERS -> FACTURES DEDANS
// =========================================================================
print load_fiche_titre('2. Factures hors devis sur chantiers multi-tâches (Cadre par Projet & Tiers)', '', '');
if (empty($projets_groupes)) {
    print '<div class="opacitymedium">Aucune facture hors devis multi-tâches en attente.</div>';
} else {
    foreach ($projets_groupes as $pid => $proj_data) {
        $proj_tasks = isset($tasks_by_project[$pid]) ? $tasks_by_project[$pid] : array();
        $proj_link  = '<a href="'.DOL_URL_ROOT.'/projet/card.php?id='.$pid.'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($proj_data['projet_ref']).'</strong></a>';
        if (!empty($proj_data['projet_titre'])) {
            $proj_link .= ' - '.dol_escape_htmltag($proj_data['projet_titre']);
        }

        print '<div class="projet-frame" style="border: 2px solid #8c9ba5; border-radius: 5px; margin-bottom: 14px; background-color: #fafbfc;">';
        print '<div style="background-color: #dfe6ee; padding: 8px 12px; border-bottom: 1px solid #b2bec3; font-weight: bold; display: flex; justify-content: space-between;">';
        print '<span>PROJET : '.$proj_link.'</span>';
        print '<span>Total orphelin projet : '.price($proj_data['total_ht']).' € HT</span>';
        print '</div>';

        print '<div style="padding: 8px;">';

        foreach ($proj_data['tiers'] as $sid => $tiers_data) {
            $tiers_link = '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.$sid.'" target="_blank" style="color:inherit;"><strong>'.dol_escape_htmltag($tiers_data['client_nom']).'</strong></a>';

            print '<form method="POST" class="ajax-save-form is-orphelin-form" action="'.$_SERVER["PHP_SELF"].'">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="assign_tiers_tasks">';

            print '<div class="div-table-responsive" style="margin-bottom: 8px;">';
            print '<table class="tagtable liste" style="margin-bottom: 0;">';

            print '<tr class="liste_titre">';
            print '<th colspan="3">TIERS : '.$tiers_link.' <span class="opacitymedium" style="font-weight:normal;">('.count($tiers_data['facs']).' facture(s) &mdash; '.price($tiers_data['total_ht']).' € HT)</span></th>';
            print '<th colspan="3" class="right">';
            print '<select class="flat maxwidth200 select-tiers-task">';
            print '<option value="">-- Tout ce tiers à... --</option>';
            print '<option value="-1">[Hors tâche - Projet global]</option>';
            foreach ($proj_tasks as $pt) {
                print '<option value="'.$pt['id'].'">'.dol_escape_htmltag($pt['label']).'</option>';
            }
            print '</select> ';
            print '<button type="button" class="button small btn-assign-tiers-task" style="margin-right:10px;">Affecter tout le tiers</button>';
            print '<input type="submit" class="button small" value="Enregistrer">';
            print '</th>';
            print '</tr>';

            print '<tr class="liste_titre">';
            print '<th>Produit</th>';
            print '<th>Description produit</th>';
            print '<th class="right">Qté</th>';
            print '<th class="right">Prix unitaire HT</th>';
            print '<th class="right">Prix total HT</th>';
            print '<th class="right">Tâche liée</th>';
            print '</tr>';

            foreach ($tiers_data['facs'] as $fid => $f) {
                $fac_html = '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.$fid.'" target="_blank"><strong>'.dol_escape_htmltag($f['fac_ref']).'</strong></a>';
                if (!empty($f['fac_ref_client'])) {
                    $fac_html .= ' &mdash; Réf. client : <strong>'.dol_escape_htmltag($f['fac_ref_client']).'</strong>';
                }
                $fac_html .= ' &mdash; Date : '.dol_print_date($db->jdate($f['datef']), 'day');

                print '<tr style="background-color: #eef2f7; font-weight: bold;">';
                print '<td colspan="5">FACTURE : '.$fac_html.'</td>';
                print '<td class="right">'.price($f['total_ht']).' €</td>';
                print '</tr>';

                foreach ($f['lines'] as $line) {
                    if ($line->prod_id > 0) {
                        $prod_txt = '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.$line->prod_id.'" target="_blank"><strong>'.dol_escape_htmltag($line->prod_ref).'</strong></a> - '.dol_escape_htmltag($line->prod_label);
                    } else {
                        $prod_txt = '<span class="opacitymedium">Ligne libre</span>';
                    }

                    print '<tr class="oddeven">';
                    print '<td style="padding-left: 20px;">'.$prod_txt.'</td>';
                    print '<td>'.dol_trunc(strip_tags($line->description), 120).'</td>';
                    print '<td class="right">'.$line->qty.'</td>';
                    print '<td class="right">'.price($line->subprice).' €</td>';
                    print '<td class="right"><strong>'.price($line->total_ht).' €</strong></td>';
                    print '<td class="right">';
                    print '<select name="line_task['.$line->facdet.']" class="flat maxwidth300">';
                    print '<option value="0">-- Choisir la tâche --</option>';
                    print '<option value="-1">[Hors tâche - Projet global]</option>';
                    foreach ($proj_tasks as $pt) {
                        print '<option value="'.$pt['id'].'">'.dol_escape_htmltag($pt['label']).'</option>';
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

        print '</div>';
        print '</div>';
    }
}

print dol_get_fiche_end();
llxFooter();
$db->close();
