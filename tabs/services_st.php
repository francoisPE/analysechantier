<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("products", "accountancy", "analysechantier@analysechantier"));

$action      = GETPOST('action', 'aZ09');
$search_ref  = trim(GETPOST('search_ref', 'alpha'));
$search_st   = GETPOST('search_st', 'alpha'); // '', '1', '0'
$can_write   = ($user->admin || $user->hasRight('produit', 'creer') || $user->hasRight('service', 'creer'));
$ent         = (int) $conf->entity;

// Enregistrement en masse des cases à cocher soustraitance
if ($action === 'save_services_st' && $can_write) {
    $displayed_ids = GETPOST('displayed_ids', 'array');
    $checked_map   = GETPOST('is_st', 'array');
    $updated       = 0;

    foreach ($displayed_ids as $raw_id) {
        $pid = (int) $raw_id;
        if ($pid <= 0) {
            continue;
        }
        $new_val = !empty($checked_map[$pid]) ? 1 : 0;

        $prod = new Product($db);
        if ($prod->fetch($pid) > 0) {
            $old_val = !empty($prod->array_options['options_soustraitance']) ? 1 : 0;
            if ($old_val !== $new_val) {
                $prod->array_options['options_soustraitance'] = $new_val;
                if ($prod->insertExtraFields() > 0) {
                    $updated++;
                }
            }
        }
    }

    setEventMessages($langs->trans('ServicesStSavedCount', $updated), null, 'mesgs');
    $qs = ($search_ref !== '' ? '&search_ref='.urlencode($search_ref) : '')
        . ($search_st !== '' ? '&search_st='.urlencode($search_st) : '');
    header("Location: ".$_SERVER['PHP_SELF'].($qs !== '' ? '?'.ltrim($qs, '&') : ''));
    exit;
}

llxHeader('', $langs->trans('ServicesStPageTitle'));

print load_fiche_titre($langs->trans('ServicesStPageTitle'), '', 'service');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans('ServicesStHelp').'</div>';

// Barre de filtres
$form = new Form($db);
$st_filter_options = array(
    ''  => $langs->trans('FilterShowAllLines'),
    '1' => $langs->trans('OnlySoustraitanceYes'),
    '0' => $langs->trans('OnlySoustraitanceNo'),
);

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" style="margin-bottom:12px;">';
print '<div class="fichecenter" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px;">';
print '<span><strong>'.$langs->trans('Search').' :</strong></span>';
print '<input type="text" name="search_ref" class="flat minwidth200" value="'.dol_escape_htmltag($search_ref).'" placeholder="'.dol_escape_htmltag($langs->trans('RefOrLabel')).'">';
print '<span><strong>'.$langs->trans('SoustraitanceStatusCol').' :</strong></span>';
print $form->selectarray('search_st', $st_filter_options, $search_st, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'flat minwidth175');
print '<input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
if ($search_ref !== '' || $search_st !== '') {
    print '<a class="button small" href="'.$_SERVER['PHP_SELF'].'">'.$langs->trans('ResetFilter').'</a>';
}
print '</div>';
print '</form>';

// Récupération de tous les services (fk_product_type = 1)
$sql  = "SELECT p.rowid, p.ref, p.label, p.price, p.accountancy_code_sell, p.accountancy_code_buy, p.tosell, p.tobuy, ";
$sql .= "COALESCE(pe.soustraitance, 0) AS is_soustraitance ";
$sql .= "FROM ".MAIN_DB_PREFIX."product p ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = p.rowid ";
$sql .= "WHERE p.fk_product_type = 1 AND p.entity IN (".getEntity('product').") ";
if ($search_ref !== '') {
    $esc = $db->escape($search_ref);
    $sql .= "AND (p.ref LIKE '%".$esc."%' OR p.label LIKE '%".$esc."%') ";
}
if ($search_st === '1') {
    $sql .= "AND COALESCE(pe.soustraitance, 0) = 1 ";
} elseif ($search_st === '0') {
    $sql .= "AND COALESCE(pe.soustraitance, 0) = 0 ";
}
$sql .= "ORDER BY COALESCE(pe.soustraitance, 0) DESC, p.ref ASC";

$res = $db->query($sql);
$services = array();
if ($res) {
    while ($obj = $db->fetch_object($res)) {
        $services[] = $obj;
    }
}

if (empty($services)) {
    print '<div class="opacitymedium">'.$langs->trans('NoServiceFound').'</div>';
} else {
    print '<form id="ac-services-st-form" method="POST" action="'.$_SERVER['PHP_SELF'].'" style="padding-bottom:54px;">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_services_st">';
    print '<input type="hidden" name="search_ref" value="'.dol_escape_htmltag($search_ref).'">';
    print '<input type="hidden" name="search_st" value="'.dol_escape_htmltag($search_st).'">';

    print '<div class="div-table-responsive">';
    print '<table class="noborder centpercent">';
    print '<thead>';
    print '<tr class="liste_titre">';
    print '<th>'.$langs->trans('Ref').'</th>';
    print '<th>'.$langs->trans('Label').'</th>';
    print '<th class="center">'.$langs->trans('AccountingCodeSell').'</th>';
    print '<th class="center">'.$langs->trans('AccountingCodeBuy').'</th>';
    print '<th class="right">'.$langs->trans('SellingPriceHT').'</th>';
    print '<th class="center" style="width:140px;">';
    if ($can_write) {
        print '<label style="cursor:pointer;"><input type="checkbox" id="ac-check-all-st" onclick="jQuery(\'.ac-st-checkbox\').prop(\'checked\', this.checked);"> '.$langs->trans('SoustraitanceStatusCol').'</label>';
    } else {
        print $langs->trans('SoustraitanceStatusCol');
    }
    print '</th>';
    print '</tr>';
    print '</thead><tbody>';

    foreach ($services as $srv) {
        $pid     = (int) $srv->rowid;
        $checked = ((int) $srv->is_soustraitance === 1);
        $url     = DOL_URL_ROOT.'/product/card.php?id='.$pid;

        print '<tr class="oddeven"'.($checked ? ' style="background-color:#eef6ee;"' : '').'>';
        print '<td class="nowraponall"><input type="hidden" name="displayed_ids[]" value="'.$pid.'"><a href="'.$url.'" target="_blank"><strong>'.dol_escape_htmltag($srv->ref).'</strong></a></td>';
        print '<td>'.dol_escape_htmltag($srv->label).'</td>';
        print '<td class="center"><code>'.dol_escape_htmltag((string) ($srv->accountancy_code_sell ?? '')).'</code></td>';
        print '<td class="center"><code>'.dol_escape_htmltag((string) ($srv->accountancy_code_buy ?? '')).'</code></td>';
        print '<td class="right nowraponall">'.price((float) $srv->price).' €</td>';
        print '<td class="center">';
        if ($can_write) {
            print '<input type="checkbox" class="ac-st-checkbox" name="is_st['.$pid.']" value="1"'.($checked ? ' checked' : '').' style="transform:scale(1.2); cursor:pointer;">';
        } else {
            print ($checked ? '<span class="badge badge-status4">'.$langs->trans('Yes').'</span>' : '<span class="badge badge-status0">'.$langs->trans('No').'</span>');
        }
        print '</td>';
        print '</tr>';
    }

    print '</tbody></table></div>';
    print '</form>';

    if ($can_write) {
        print '<div style="position:fixed; bottom:14px; right:18px; z-index:200;">';
        print '<button type="submit" form="ac-services-st-form" class="button button-save" style="box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 18px;">';
        print '<span class="fas fa-save paddingright"></span>'.dol_escape_htmltag($langs->trans('SaveLinksButton'));
        print '</button>';
        print '</div>';
    }
}

llxFooter();
$db->close();
