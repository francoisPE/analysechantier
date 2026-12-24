<?php
if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', '1');
if (!defined('NOREQUIREMENU'))  define('NOREQUIREMENU', '1');
if (!defined('NOREQUIREHTML'))  define('NOREQUIREHTML', '1');
if (!defined('NOREQUIREAJAX'))  define('NOREQUIREAJAX', '1');

$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

top_httphead('application/json');

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    echo json_encode(array('items' => array()));
    exit;
}

$type      = GETPOST('type', 'aZ09');
$projet_id = GETPOST('projet_id', 'int');
$mois      = GETPOST('mois', 'alpha');
$task_id   = GETPOSTISSET('task_id') ? GETPOST('task_id', 'int') : null;

$analyse = new AnalyseChantier($db);
$items   = $analyse->getControleDetails($type, $projet_id, $mois, $task_id);

echo json_encode(array('items' => $items));
$db->close();
