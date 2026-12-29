<?php
if (!defined('NOCSRFCHECK')) {define('NOCSRFCHECK', 1);}
if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', 1);
if (!defined('NOREQUIREMENU')) define('NOREQUIREMENU', 1);
if (!defined('NOREQUIREHTML')) define('NOREQUIREHTML', 1);
if (!defined('NOREQUIREAJAX')) define('NOREQUIREAJAX', 1);

$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

header('Content-Type: application/json; charset=UTF-8');

if (!$user->hasRight('analysechantier', 'project', 'write')) {
    http_response_code(403);
    echo json_encode(array('status' => 'error', 'message' => 'Permission denied'));
    exit;
}

$doc_type = GETPOST('doc_type', 'aZ09');
$doc_id   = GETPOSTINT('doc_id');
$col_type = GETPOST('col_type', 'aZ09') ?: 'commande';
$col_id   = GETPOSTINT('cde_id');
$linked   = GETPOSTINT('linked');

if ($doc_id <= 0 || $col_id <= 0 || !in_array($doc_type, array('propal', 'facture'), true) || !in_array($col_type, array('commande', 'propal'), true)) {
    http_response_code(400);
    echo json_encode(array('status' => 'error', 'message' => 'Invalid parameters'));
    exit;
}

// Détermination des couples (sourcetype -> targettype) selon le mode (OS ou direct Devis <-> Facture)
if ($col_type === 'propal' && $doc_type === 'facture') {
    $src_type = 'propal';
    $src_id   = $col_id;
    $tgt_type = 'facture';
    $tgt_id   = $doc_id;
} elseif ($doc_type === 'propal' && $col_type === 'commande') {
    $src_type = 'propal';
    $src_id   = $doc_id;
    $tgt_type = 'commande';
    $tgt_id   = $col_id;
} else {
    $src_type = 'commande';
    $src_id   = $col_id;
    $tgt_type = 'facture';
    $tgt_id   = $doc_id;
}

$db->begin();

// Suppression systématique dans les deux sens pour éviter tout doublon ou lien inversé
$sql_del  = "DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE ";
$sql_del .= "(fk_source = ".$src_id." AND sourcetype = '".$db->escape($src_type)."' AND fk_target = ".$tgt_id." AND targettype = '".$db->escape($tgt_type)."') ";
$sql_del .= "OR (fk_source = ".$tgt_id." AND sourcetype = '".$db->escape($tgt_type)."' AND fk_target = ".$src_id." AND targettype = '".$db->escape($src_type)."')";
$ok = (bool) $db->query($sql_del);

if ($ok && $linked === 1) {
    $sql_ins  = "INSERT INTO ".MAIN_DB_PREFIX."element_element (fk_source, sourcetype, fk_target, targettype) ";
    $sql_ins .= "VALUES (".$src_id.", '".$db->escape($src_type)."', ".$tgt_id.", '".$db->escape($tgt_type)."')";
    $ok = (bool) $db->query($sql_ins);
}

if ($ok) {
    $db->commit();
    echo json_encode(array('status' => 'ok', 'linked' => $linked));
} else {
    $db->rollback();
    http_response_code(500);
    echo json_encode(array('status' => 'error', 'message' => $db->lasterror()));
}
$db->close();
