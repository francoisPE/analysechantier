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

$refs_json = GETPOST('refs_json', 'none');
$items     = json_decode($refs_json, true);

if (!is_array($items)) {
    http_response_code(400);
    echo json_encode(array('status' => 'error', 'message' => 'Invalid payload'));
    exit;
}

$table_map = array('propal' => 'propal', 'commande' => 'commande', 'facture' => 'facture');
$updated   = 0;

$db->begin();
foreach ($items as $entry) {
    $dtype = $entry['doc_type'] ?? '';
    $did   = (int) ($entry['doc_id'] ?? 0);
    $val   = trim((string) ($entry['ref_client'] ?? ''));

    if (!isset($table_map[$dtype]) || $did <= 0) {
        continue;
    }

    $tbl   = MAIN_DB_PREFIX.$table_map[$dtype];
    $sql_u = "UPDATE ".$tbl." SET ref_client = ".($val === '' ? "NULL" : "'".$db->escape($val)."'")." WHERE rowid = ".$did." AND entity = ".((int) $conf->entity);
    if (!$db->query($sql_u)) {
        $db->rollback();
        http_response_code(500);
        echo json_encode(array('status' => 'error', 'message' => $db->lasterror()));
        exit;
    }
    if ($db->affected_rows($db->db) > 0) {
        $updated++;
    }
}
$db->commit();

echo json_encode(array('status' => 'ok', 'updated' => $updated));
$db->close();
