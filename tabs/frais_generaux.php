<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

if (!$user->hasRight('analysechantier', 'menu', 'read')) {
    accessforbidden();
}

$langs->loadLangs(array("products", "accountancy", "analysechantier@analysechantier"));

$action      = GETPOST('action', 'aZ09');
$search_ref  = trim(GETPOST('search_ref', 'alpha'));
$search_fg   = GETPOST('search_fg', 'alpha');   // '', '1', '0'
$search_type = GETPOST('search_type', 'alpha'); // '', '0', '1'
$can_write   = ($user->admin || $user->hasRight('produit', 'creer') || $user->hasRight('service', 'creer'));

if ($action === 'save_frais_generaux' && $can_write) {
    $displayed_ids = GETPOST('displayed_ids', 'array');
    $checked_map   = GETPOST('is_fg', 'array');
    $updated       = 0;

    foreach ($displayed_ids as $raw_id) {
        $pid = (int) $raw_id;
        if ($pid <= 0) { continue; }
        $new_val = !empty($checked_map[$pid]) ? 1 : 0;

        $prod = new Product($db);
        if ($prod->fetch($pid) > 0) {
            $old_val = !empty($prod->array_options['options_fraisgeneraux']) ? 1 : 0;
            if ($old_val !== $new_val) {
                $prod->array_options['options_fraisgeneraux'] = $new_val;
                if ($prod->insertExtraFields() > 0) {
                    $updated++;
                }
            }
        }
    }

    setEventMessages($langs->trans('FraisGenerauxSavedCount', $updated), null, 'mesgs');
    $qs = ($search_ref !== '' ? '&search_ref='.urlencode($search_ref) : '')
        . ($search_fg !== '' ? '&search_fg='.urlencode($search_fg) : '')
        . ($search_type !== '' ? '&search_type='.urlencode($search_type) : '');
    header("Location: ".$_SERVER['PHP_SELF'].($qs !== '' ? '?'.ltrim($qs, '&') : ''));
    exit;
}

llxHeader('', $langs->trans('FraisGenerauxPageTitle'));
print load_fiche_titre($langs->trans('FraisGenerauxPageTitle'), '', 'product');
print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans('FraisGenerauxHelp').'</div>';

$form = new Form($db);
$fg_filter_options   = array('' => $langs->trans('FilterShowAllLines'), '1' => $langs->trans('OnlyFraisGenerauxYes'), '0' => $langs->trans('OnlyFraisGenerauxNo'));
$type_filter_options = array('' => $langs->trans('All'), '0' => $langs->trans('Product'), '1' => $langs->trans('Service'));

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" style="margin-bottom:12px;">';
print '<div class="fichecenter" style="display:flex; flex-wrap:wrap; align-items:center; gap:10px;">';
print '<span><strong>'.$langs->trans('Search').' :</strong></span>';
print '<input type="text" name="search_ref" class="flat minwidth200" value="'.dol_escape_htmltag($search_ref).'" placeholder="'.dol_escape_htmltag($langs->trans('RefOrLabel')).'">';
print '<span><strong>'.$langs->trans('Type').' :</strong></span>';
print $form->selectarray('search_type', $type_filter_options, $search_type, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'flat minwidth125');
print '<span><strong>'.$langs->trans('FraisGenerauxStatusCol').' :</strong></span>';
print $form->selectarray('search_fg', $fg_filter_options, $search_fg, 0, 0, 0, 'onchange="this.form.submit()"', 0, 0, 0, '', 'flat minwidth175');
print '<input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('FilterButton')).'">';
if ($search_ref !== '' || $search_fg !== '' || $search_type !== '') {
    print '<a class="button small" href="'.$_SERVER['PHP_SELF'].'">'.$langs->trans('ResetFilter').'</a>';
}
print '</div></form>';
$sql  = "SELECT p.rowid, p.ref, p.label, p.fk_product_type, p.price, p.accountancy_code_sell, p.accountancy_code_buy, ";
$sql .= "COALESCE(pe.fraisgeneraux, 0) AS is_fraisgeneraux ";
$sql .= "FROM ".MAIN_DB_PREFIX."product p ";
$sql .= "LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = p.rowid ";
$sql .= "WHERE p.fk_product_type IN (0, 1) AND p.entity IN (".getEntity('product').") ";
$sql .= "AND (p.accountancy_code_sell LIKE '6%' OR p.accountancy_code_buy LIKE '6%') ";
if ($search_ref !== '') {
    $esc = $db->escape($search_ref);
    $sql .= "AND (p.ref LIKE '%".$esc."%' OR p.label LIKE '%".$esc."%') ";
}

if ($search_type === '0' || $search_type === '1') {
    $sql .= "AND p.fk_product_type = ".((int) $search_type)." ";
}
if ($search_fg === '1') {
    $sql .= "AND COALESCE(pe.fraisgeneraux, 0) = 1 ";
} elseif ($search_fg === '0') {
    $sql .= "AND COALESCE(pe.fraisgeneraux, 0) = 0 ";
}
$sql .= "ORDER BY COALESCE(pe.fraisgeneraux, 0) DESC, p.fk_product_type ASC, p.ref ASC";

$res   = $db->query($sql);
$items = array();
if ($res) {
    while ($obj = $db->fetch_object($res)) { $items[] = $obj; }
}

if (empty($items)) {
    print '<div class="opacitymedium">'.$langs->trans('NoProductOrServiceFound').'</div>';
} else {
    print '<form id="ac-frais-generaux-form" method="POST" action="'.$_SERVER['PHP_SELF'].'" style="padding-bottom:54px;">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="action" value="save_frais_generaux">';
    print '<input type="hidden" name="search_ref" value="'.dol_escape_htmltag($search_ref).'">';
    print '<input type="hidden" name="search_fg" value="'.dol_escape_htmltag($search_fg).'">';
    print '<input type="hidden" name="search_type" value="'.dol_escape_htmltag($search_type).'">';

    print '<div class="div-table-responsive"><table class="noborder centpercent"><thead><tr class="liste_titre">';
    print '<th>'.$langs->trans('Ref').'</th>';
    print '<th class="center">'.$langs->trans('Type').'</th>';
    print '<th>'.$langs->trans('Label').'</th>';
    print '<th class="center">'.$langs->trans('AccountingCodeSell').'</th>';
    print '<th class="center">'.$langs->trans('AccountingCodeBuy').'</th>';
    print '<th class="right">'.$langs->trans('SellingPriceHT').'</th>';
    print '<th class="center" style="width:150px;">';
    print $can_write
        ? '<label style="cursor:pointer;"><input type="checkbox" onclick="jQuery(\'.ac-fg-checkbox\').prop(\'checked\', this.checked);"> '.$langs->trans('FraisGenerauxStatusCol').'</label>'
        : $langs->trans('FraisGenerauxStatusCol');
    print '</th></tr></thead><tbody>';

    foreach ($items as $it) {
        $pid     = (int) $it->rowid;
        $checked = ((int) $it->is_fraisgeneraux === 1);
        $url     = DOL_URL_ROOT.'/product/card.php?id='.$pid;
        $type_lb = ((int) $it->fk_product_type === 1) ? $langs->trans('Service') : $langs->trans('Product');

        print '<tr class="oddeven"'.($checked ? ' style="background-color:#eef6ee;"' : '').'>';
        print '<td class="nowraponall"><input type="hidden" name="displayed_ids[]" value="'.$pid.'"><a href="'.$url.'" target="_blank"><strong>'.dol_escape_htmltag($it->ref).'</strong></a></td>';
        print '<td class="center"><span class="badge badge-status'.((int) $it->fk_product_type === 1 ? '1' : '0').'">'.$type_lb.'</span></td>';
        print '<td>'.dol_escape_htmltag($it->label).'</td>';
        print '<td class="center"><code>'.dol_escape_htmltag((string) ($it->accountancy_code_sell ?? '')).'</code></td>';
        print '<td class="center"><code>'.dol_escape_htmltag((string) ($it->accountancy_code_buy ?? '')).'</code></td>';
        print '<td class="right nowraponall">'.price((float) $it->price).' €</td>';
        print '<td class="center">';
        print $can_write
            ? '<input type="checkbox" class="ac-fg-checkbox" name="is_fg['.$pid.']" value="1"'.($checked ? ' checked' : '').' style="transform:scale(1.2); cursor:pointer;">'
            : ($checked ? '<span class="badge badge-status4">'.$langs->trans('Yes').'</span>' : '<span class="badge badge-status0">'.$langs->trans('No').'</span>');
        print '</td></tr>';
    }
    print '</tbody></table></div></form>';

    if ($can_write) {
        print '<div style="position:fixed; bottom:14px; right:18px; z-index:200;">';
        print '<button type="submit" form="ac-frais-generaux-form" class="button button-save" style="box-shadow:0 3px 10px rgba(0,0,0,0.22); border-radius:20px; padding:8px 18px;">';
        print '<span class="fas fa-save paddingright"></span>'.dol_escape_htmltag($langs->trans('SaveLinksButton'));
        print '</button></div>';
    }
}

llxFooter();
$db->close();
