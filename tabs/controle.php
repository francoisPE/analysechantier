<?php
$res = 0;
if (!$res && file_exists("../main.inc.php")) $res = @include "../main.inc.php";
if (!$res && file_exists("../../main.inc.php")) $res = @include "../../main.inc.php";
if (!$res && file_exists("../../../main.inc.php")) $res = @include "../../../main.inc.php";
if (!$res) die("Include of main fails");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once dol_buildpath('/analysechantier/class/analysechantier.class.php', 0);

if (!$user->rights->facture->lire || !$user->rights->fournisseur->facture->lire) {
    accessforbidden();
}

$langs->loadLangs(array("bills", "projects", "accountancy", "analysechantier@analysechantier"));
$year = GETPOST('year', 'int') ? GETPOST('year', 'int') : date('Y');
$analyse = new AnalyseChantier($db);

function initControleRow($ref, $titre) {
    return array(
        'ref' => $ref, 'titre' => $titre, 'months' => array(),
        'tot_disp_fac' => 0, 'tot_orph_fac' => 0, 'tot_tab_fac' => 0, 'tot_cpt_fac' => 0,
        'tot_disp_faf' => 0, 'tot_orph_faf' => 0, 'tot_tab_faf' => 0, 'tot_cpt_faf' => 0
    );
}

function initControleMonth() {
    return array(
        'disp_fac' => 0, 'orph_fac' => 0, 'tab_fac' => 0, 'cpt_fac' => 0,
        'disp_faf' => 0, 'orph_faf' => 0, 'tab_faf' => 0, 'cpt_faf' => 0
    );
}

$projets = array();

// =========================================================================
// 1. VENTES ANALYSE CHANTIER (via Source de Vérité Unique)
// =========================================================================
$ventes = $analyse->getVentesLines($year, 0, false);
foreach ($ventes as $obj) {
    $pid = (int) $obj->projet;
    $ym  = $obj->mois;
    $net = $obj->net_total_ht;

    if (!isset($projets[$pid])) {
        $projets[$pid] = initControleRow($obj->projet_ref ?: 'SANS-PROJ', $obj->projet_titre ?: 'Sans projet rattaché');
    }
    if (!isset($projets[$pid]['months'][$ym])) {
        $projets[$pid]['months'][$ym] = initControleMonth();
    }

    if ($obj->statut_lien === 'ORPHELIN') {
        $projets[$pid]['months'][$ym]['orph_fac'] += $net;
        $projets[$pid]['tot_orph_fac'] += $net;
    } else {
        $projets[$pid]['months'][$ym]['disp_fac'] += $net;
        $projets[$pid]['tot_disp_fac'] += $net;
    }
}

// =========================================================================
// 2. VENTES TABLE NATIVE llx_facture (Hors acomptes type 3, réintégration déductions d'acomptes)
// =========================================================================
$sql_t_fac = "SELECT DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
$sql_t_fac .= "COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, ";
$sql_t_fac .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, ";
$sql_t_fac .= "COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ";
$sql_t_fac .= "ROUND(SUM(f.total_ht + COALESCE(ac_ded.tot_acompte_deduit_ht, 0) - COALESCE(f.prorata_discount, 0)), 2) AS tot_ht ";
$sql_t_fac .= "FROM ".MAIN_DB_PREFIX."facture f ";
$sql_t_fac .= "LEFT JOIN ( ";
$sql_t_fac .= "  SELECT fd_ac.fk_facture, SUM(ABS(fd_ac.total_ht)) AS tot_acompte_deduit_ht ";
$sql_t_fac .= "  FROM ".MAIN_DB_PREFIX."facturedet fd_ac ";
$sql_t_fac .= "  INNER JOIN ".MAIN_DB_PREFIX."societe_remise_except rem ON rem.fk_facture_line = fd_ac.rowid ";
$sql_t_fac .= "  INNER JOIN ".MAIN_DB_PREFIX."facture src_fac ON src_fac.rowid = rem.fk_facture_source ";
$sql_t_fac .= "  WHERE src_fac.type = 3 ";
$sql_t_fac .= "  GROUP BY fd_ac.fk_facture ";
$sql_t_fac .= ") ac_ded ON ac_ded.fk_facture = f.rowid ";
$sql_t_fac .= "LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
$sql_t_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
$sql_t_fac .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(f.fk_projet, dev.fk_projet) ";
$sql_t_fac .= "WHERE f.fk_statut IN (1, 2) ";
$sql_t_fac .= "AND f.type != 3 ";
$sql_t_fac .= "AND YEAR(f.datef) = ".((int) $year)." AND f.entity = ".((int) $conf->entity)." ";
$sql_t_fac .= "AND EXISTS ( ";
$sql_t_fac .= "  SELECT 1 FROM ".MAIN_DB_PREFIX."facturedet fd ";
$sql_t_fac .= "  LEFT JOIN ".MAIN_DB_PREFIX."accounting_account aa ON aa.rowid = fd.fk_code_ventilation ";
$sql_t_fac .= "  LEFT JOIN ".MAIN_DB_PREFIX."product prod ON prod.rowid = fd.fk_product ";
$sql_t_fac .= "  WHERE fd.fk_facture = f.rowid AND fd.product_type IN (0, 1) ";
$sql_t_fac .= "  AND COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_sell, ''), '700000') LIKE '7%' ";
$sql_t_fac .= ") ";
$sql_t_fac .= "GROUP BY projet_id, mois";

$res = $db->query($sql_t_fac);
if ($res) {
    while ($obj = $db->fetch_object($res)) {
        $pid = (int) $obj->projet_id;
        $ym  = $obj->mois;
        $val = (float) $obj->tot_ht;

        if (!isset($projets[$pid])) {
            $projets[$pid] = initControleRow($obj->projet_ref, $obj->projet_titre);
        }
        if (!isset($projets[$pid]['months'][$ym])) {
            $projets[$pid]['months'][$ym] = initControleMonth();
        }
        $projets[$pid]['months'][$ym]['tab_fac'] += $val;
        $projets[$pid]['tot_tab_fac'] += $val;
    }
}

// =========================================================================
// 3. ACHATS ANALYSE CHANTIER (via Source de Vérité Unique)
// =========================================================================
$achats = $analyse->getAchatsLines($year, 0, false);
foreach ($achats as $obj) {
    $pid = (int) $obj->projet;
    $ym  = $obj->mois;
    $net = $obj->net_total_ht;

    if (!isset($projets[$pid])) {
        $projets[$pid] = initControleRow($obj->projet_ref ?: 'SANS-PROJ', $obj->projet_titre ?: 'Sans projet rattaché');
    }
    if (!isset($projets[$pid]['months'][$ym])) {
        $projets[$pid]['months'][$ym] = initControleMonth();
    }

    if ($obj->statut_lien === 'ORPHELIN') {
        $projets[$pid]['months'][$ym]['orph_faf'] += $net;
        $projets[$pid]['tot_orph_faf'] += $net;
    } else {
        $projets[$pid]['months'][$ym]['disp_faf'] += $net;
        $projets[$pid]['tot_disp_faf'] += $net;
    }
}

// =========================================================================
// 4. ACHATS TABLE NATIVE llx_facture_fourn (Hors acomptes type 3, réintégration déductions d'acomptes)
// =========================================================================
$sql_t_faf = "SELECT DATE_FORMAT(ff.datef, '%Y-%m') AS mois, ";
$sql_t_faf .= "COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, ";
$sql_t_faf .= "COALESCE(p.ref, 'SANS-PROJ') AS projet_ref, ";
$sql_t_faf .= "COALESCE(p.title, 'Sans projet rattaché') AS projet_titre, ";
$sql_t_faf .= "ROUND(SUM(ff.total_ht + COALESCE(ac_ded_f.tot_acompte_deduit_ht, 0)), 2) AS tot_ht ";
$sql_t_faf .= "FROM ".MAIN_DB_PREFIX."facture_fourn ff ";
$sql_t_faf .= "LEFT JOIN ( ";
$sql_t_faf .= "  SELECT ffd_ac.fk_facture_fourn, SUM(ABS(ffd_ac.total_ht)) AS tot_acompte_deduit_ht ";
$sql_t_faf .= "  FROM ".MAIN_DB_PREFIX."facture_fourn_det ffd_ac ";
$sql_t_faf .= "  INNER JOIN ".MAIN_DB_PREFIX."societe_remise_except rem ON rem.fk_invoice_supplier_line = ffd_ac.rowid ";
$sql_t_faf .= "  INNER JOIN ".MAIN_DB_PREFIX."facture_fourn src_faf ON src_faf.rowid = rem.fk_invoice_supplier_source ";
$sql_t_faf .= "  WHERE src_faf.type = 3 ";
$sql_t_faf .= "  GROUP BY ffd_ac.fk_facture_fourn ";
$sql_t_faf .= ") ac_ded_f ON ac_ded_f.fk_facture_fourn = ff.rowid ";
$sql_t_faf .= "LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
$sql_t_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
$sql_t_faf .= "LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = COALESCE(ff.fk_projet, cde.fk_projet) ";
$sql_t_faf .= "WHERE ff.fk_statut IN (1, 2) ";
$sql_t_faf .= "AND ff.type != 3 ";
$sql_t_faf .= "AND YEAR(ff.datef) = ".((int) $year)." AND ff.entity = ".((int) $conf->entity)." ";
$sql_t_faf .= "GROUP BY projet_id, mois";

$res = $db->query($sql_t_faf);
if ($res) {
    while ($obj = $db->fetch_object($res)) {
        $pid = (int) $obj->projet_id;
        $ym  = $obj->mois;
        $val = (float) $obj->tot_ht;

        if (!isset($projets[$pid])) {
            $projets[$pid] = initControleRow($obj->projet_ref, $obj->projet_titre);
        }
        if (!isset($projets[$pid]['months'][$ym])) {
            $projets[$pid]['months'][$ym] = initControleMonth();
        }
        $projets[$pid]['months'][$ym]['tab_faf'] += $val;
        $projets[$pid]['tot_tab_faf'] += $val;
    }
}
// =========================================================================
// 5. COMPTABILITE : GRAND LIVRE PAR PROJET ET MOIS (Exact : hors tiers 411/417/401 et hors TVA 445)
// =========================================================================
$has_compta = false;
$sql_check_bk = "SHOW TABLES LIKE '".MAIN_DB_PREFIX."accounting_bookkeeping'";
$res_chk = $db->query($sql_check_bk);
if ($res_chk && $db->num_rows($res_chk) > 0) {
    // Ventes comptabilisees (tous comptes de la piece client hors tiers 411/417 et hors TVA 445)
    // Inclut automatiquement la classe 7, les acomptes 4191 et le compte prorata 60491 de la facture client !
    // Ventes comptabilisees (uniquement les comptes de classe 7)
    $sql_bk_fac = "SELECT sub.mois, sub.projet_id, ROUND(SUM(sub.credit - sub.debit), 2) AS montant_ht ";
    $sql_bk_fac .= "FROM ( ";
    $sql_bk_fac .= "  SELECT DISTINCT bk.rowid, ";
    $sql_bk_fac .= "  DATE_FORMAT(f.datef, '%Y-%m') AS mois, ";
    $sql_bk_fac .= "  COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, ";
    $sql_bk_fac .= "  bk.credit, bk.debit ";
    $sql_bk_fac .= "  FROM ".MAIN_DB_PREFIX."accounting_bookkeeping bk ";
    $sql_bk_fac .= "  INNER JOIN ".MAIN_DB_PREFIX."facture f ON f.rowid = bk.fk_doc ";
    $sql_bk_fac .= "  LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM ".MAIN_DB_PREFIX."x_devfac GROUP BY fac) df ON df.fac = f.rowid ";
    $sql_bk_fac .= "  LEFT JOIN ".MAIN_DB_PREFIX."propal dev ON dev.rowid = df.dev ";
    $sql_bk_fac .= "  WHERE bk.doc_type = 'customer_invoice' ";
    $sql_bk_fac .= "  AND bk.numero_compte LIKE '7%' ";
    $sql_bk_fac .= "  AND YEAR(f.datef) = ".((int) $year)." AND bk.entity = ".((int) $conf->entity)." ";
    $sql_bk_fac .= ") sub ";
    $sql_bk_fac .= "GROUP BY sub.projet_id, sub.mois";

    $res_bk_f = $db->query($sql_bk_fac);
    if ($res_bk_f) {
        while ($obj = $db->fetch_object($res_bk_f)) {
            $pid = (int) $obj->projet_id;
            $ym  = $obj->mois;
            $val = (float) $obj->montant_ht;
            if ($val != 0) $has_compta = true;

            if (isset($projets[$pid])) {
                if (!isset($projets[$pid]['months'][$ym])) {
                    $projets[$pid]['months'][$ym] = initControleMonth();
                }
                $projets[$pid]['months'][$ym]['cpt_fac'] += $val;
                $projets[$pid]['tot_cpt_fac'] += $val;
            }
        }
    }

    // Achats comptabilises (tous comptes de la piece fournisseur hors tiers 401 et hors TVA 445)
    // Achats comptabilises (uniquement les comptes de classe 6)
    $sql_bk_faf = "SELECT sub.mois, sub.projet_id, ROUND(SUM(sub.debit - sub.credit), 2) AS montant_ht ";
    $sql_bk_faf .= "FROM ( ";
    $sql_bk_faf .= "  SELECT DISTINCT bk.rowid, ";
    $sql_bk_faf .= "  DATE_FORMAT(ff.datef, '%Y-%m') AS mois, ";
    $sql_bk_faf .= "  COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, ";
    $sql_bk_faf .= "  bk.debit, bk.credit ";
    $sql_bk_faf .= "  FROM ".MAIN_DB_PREFIX."accounting_bookkeeping bk ";
    $sql_bk_faf .= "  INNER JOIN ".MAIN_DB_PREFIX."facture_fourn ff ON ff.rowid = bk.fk_doc ";
    $sql_bk_faf .= "  LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM ".MAIN_DB_PREFIX."x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid ";
    $sql_bk_faf .= "  LEFT JOIN ".MAIN_DB_PREFIX."commande_fournisseur cde ON cde.rowid = cf.cde ";
    $sql_bk_faf .= "  WHERE bk.doc_type = 'supplier_invoice' ";
    $sql_bk_faf .= "  AND bk.numero_compte LIKE '6%' ";
    $sql_bk_faf .= "  AND YEAR(ff.datef) = ".((int) $year)." AND bk.entity = ".((int) $conf->entity)." ";
    $sql_bk_faf .= ") sub ";
    $sql_bk_faf .= "GROUP BY sub.projet_id, sub.mois";

    $res_bk_a = $db->query($sql_bk_faf);
    if ($res_bk_a) {
        while ($obj = $db->fetch_object($res_bk_a)) {
            $pid = (int) $obj->projet_id;
            $ym  = $obj->mois;
            $val = (float) $obj->montant_ht;
            if ($val != 0) $has_compta = true;

            if (isset($projets[$pid])) {
                if (!isset($projets[$pid]['months'][$ym])) {
                    $projets[$pid]['months'][$ym] = initControleMonth();
                }
                $projets[$pid]['months'][$ym]['cpt_faf'] += $val;
                $projets[$pid]['tot_cpt_faf'] += $val;
            }
        }
    }
}

uasort($projets, function($a, $b) {
    return strcmp($a['ref'], $b['ref']);
});
foreach ($projets as &$p_item) {
    ksort($p_item['months']);
}
unset($p_item);

// =========================================================================
// AFFICHAGE DOLIBARR
// =========================================================================
llxHeader('', 'Contrôle Cohérence par Projet & Mois');
print load_fiche_titre('Contrôle de Cohérence par Projet & Mois (Produits classe 7 uniquement)', '', 'check');

$head = array();
$head[0] = array(dol_buildpath('/analysechantier/tabs/index.php', 1), 'Suivi Mensuel', 'report');
$head[1] = array(dol_buildpath('/analysechantier/tabs/orphelins.php', 1), 'Orphelins (Hors devis)', 'orphelins');
$head[2] = array(dol_buildpath('/analysechantier/tabs/controle.php', 1), 'Contrôle Compta', 'controle');
print dol_get_fiche_head($head, 'controle', 'Analyse Chantier', -1, 'bill');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<div class="fichecenter">';
print 'Année : <input type="number" name="year" value="'.$year.'" min="2000" max="2100" class="flat width75"> ';
print '<input type="submit" class="button" value="Vérifier">';
print '</div><br>';
print '</form>';

if (!$has_compta) {
    print '<div class="info">Aucune écriture comptable trouvée dans <code>llx_accounting_bookkeeping</code> pour '.$year.' : le contrôle compare le ventilé tâches/projets avec les tables natives <code>llx_facture</code> et <code>llx_facture_fourn</code>.</div>';
}

if (empty($projets)) {
    print '<div class="opacitymedium">Aucune donnée sur l\'année '.$year.'.</div>';
} else {
    foreach ($projets as $pid => $p) {
        $proj_link = ($pid > 0)
            ? '<a href="'.dol_buildpath('/analysechantier/tabs/index.php?id='.$pid.'&year='.$year, 1).'" style="color:inherit;"><strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']).'</a>'
            : '<strong>'.dol_escape_htmltag($p['ref']).'</strong> - '.dol_escape_htmltag($p['titre']);

        print '<div class="div-table-responsive" style="margin-bottom: 12px;">';
        print '<table class="tagtable liste" style="margin-bottom: 0;">';

        $colspan = $has_compta ? 11 : 9;
        print '<tr class="liste_titre"><th colspan="'.$colspan.'">PROJET : '.$proj_link.'</th></tr>';

        print '<tr class="liste_titre">';
        print '<th>Mois</th>';
        print '<th class="right">FAC Dispatché</th>';
        print '<th class="right">FAC Orphelin</th>';
        print '<th class="right">llx_facture</th>';
        print '<th class="right">Écart FAC</th>';
        if ($has_compta) {
            print '<th class="right">Compta FAC</th>';
        }
        print '<th class="right">FAF Dispatché</th>';
        print '<th class="right">FAF Orphelin</th>';
        print '<th class="right">llx_facture_fourn</th>';
        print '<th class="right">Écart FAF</th>';
        if ($has_compta) {
            print '<th class="right">Compta FAF</th>';
        }
        print '</tr>';

        foreach ($p['months'] as $ym => $m) {
            $vue_fac   = round($m['disp_fac'] + $m['orph_fac'], 2);
            $ecart_fac = round($vue_fac - $m['tab_fac'], 2);

            $vue_faf   = round($m['disp_faf'] + $m['orph_faf'], 2);
            $ecart_faf = round($vue_faf - $m['tab_faf'], 2);

            $badge_fac = (abs($ecart_fac) <= 0.05) ? '<span class="badge badge-status4">OK</span>' : '<span class="badge badge-status8">'.price($ecart_fac).' €</span>';
            $badge_faf = (abs($ecart_faf) <= 0.05) ? '<span class="badge badge-status4">OK</span>' : '<span class="badge badge-status8">'.price($ecart_faf).' €</span>';

            print '<tr class="oddeven">';
            print '<td><strong>'.$ym.'</strong></td>';
            print '<td class="right">'.price($m['disp_fac']).' €</td>';
            print '<td class="right">'.price($m['orph_fac']).' €</td>';
            print '<td class="right">'.price($m['tab_fac']).' €</td>';
            print '<td class="right">'.$badge_fac.'</td>';
            if ($has_compta) {
                $ok_cf = (abs(round($m['tab_fac'] - $m['cpt_fac'], 2)) <= 0.05);
                $style_cf = $ok_cf ? 'color:green;' : 'color:red; font-weight:bold;';
                print '<td class="right" style="'.$style_cf.'">'.price($m['cpt_fac']).' €</td>';
            }
            print '<td class="right">'.price($m['disp_faf']).' €</td>';
            print '<td class="right">'.price($m['orph_faf']).' €</td>';
            print '<td class="right">'.price($m['tab_faf']).' €</td>';
            print '<td class="right">'.$badge_faf.'</td>';
            if ($has_compta) {
                $ok_ca = (abs(round($m['tab_faf'] - $m['cpt_faf'], 2)) <= 0.05);
                $style_ca = $ok_ca ? 'color:green;' : 'color:red; font-weight:bold;';
                print '<td class="right" style="'.$style_ca.'">'.price($m['cpt_faf']).' €</td>';
            }
            print '</tr>';
        }

        $tot_ecart_fac = round(($p['tot_disp_fac'] + $p['tot_orph_fac']) - $p['tot_tab_fac'], 2);
        $tot_ecart_faf = round(($p['tot_disp_faf'] + $p['tot_orph_faf']) - $p['tot_tab_faf'], 2);

        print '<tr class="liste_total">';
        print '<td><strong>Total '.$p['ref'].'</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_disp_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_fac']).' €</strong></td>';
        print '<td class="right"><strong>'.price($tot_ecart_fac).' €</strong></td>';
        if ($has_compta) {
            print '<td class="right"><strong>'.price($p['tot_cpt_fac']).' €</strong></td>';
        }
        print '<td class="right"><strong>'.price($p['tot_disp_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_orph_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($p['tot_tab_faf']).' €</strong></td>';
        print '<td class="right"><strong>'.price($tot_ecart_faf).' €</strong></td>';
        if ($has_compta) {
            print '<td class="right"><strong>'.price($p['tot_cpt_faf']).' €</strong></td>';
        }
        print '</tr>';

        print '</table>';
        print '</div>';
    }
}

print dol_get_fiche_end();
llxFooter();
$db->close();
