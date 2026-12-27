<?php
if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', 1);
if (!defined('NOREQUIREMENU'))  define('NOREQUIREMENU', 1);
if (!defined('NOREQUIREHTML'))  define('NOREQUIREHTML', 1);
if (!defined('NOREQUIREAJAX'))  define('NOREQUIREAJAX', 1);

$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

header('Content-Type: application/json; charset=UTF-8');

if (!$user->hasRight('analysechantier', 'project', 'write')) {
    http_response_code(403);
    echo json_encode(array('success' => false, 'error' => 'Permission denied'));
    exit;
}

$doc_type = GETPOST('doc_type', 'aZ09');
$doc_id   = GETPOSTINT('doc_id');
$cde_id   = GETPOSTINT('cde_id');
$linked   = (GETPOSTINT('linked') === 1);

if (!in_array($doc_type, array('propal', 'facture'), true) || $doc_id <= 0 || $cde_id <= 0) {
    http_response_code(400);
    echo json_encode(array('success' => false, 'error' => 'Invalid parameters'));
    exit;
}

$analyse = new AnalyseChantier($db);
$ok      = $analyse->dispatch->toggleDocumentLink($doc_type, $doc_id, $cde_id, $linked);

echo json_encode(array(
    'success' => $ok,
    'linked'  => $linked,
));
$db->close();
