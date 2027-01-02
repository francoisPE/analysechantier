<?php
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';

require_once __DIR__.'/analysechantier_debours.class.php';
require_once __DIR__.'/analysechantier_calcul.class.php';
require_once __DIR__.'/analysechantier_categorie.class.php';
require_once __DIR__.'/analysechantier_controle.class.php';
require_once __DIR__.'/analysechantier_recap.class.php';
require_once __DIR__.'/analysechantier_dispatch.class.php';
require_once __DIR__.'/analysechantier_interim.class.php';

class AnalyseChantier
{
    public DoliDB $db;
    public AnalyseChantierDebours $debours;
    public AnalyseChantierCalcul $calcul;
    public AnalyseChantierCategorie $categorie;
    public AnalyseChantierControle $controle;
    public AnalyseChantierRecap $recap;
    public AnalyseChantierDispatch $dispatch;
    public AnalyseChantierInterim $interim;

    public function __construct(DoliDB $db)
    {
        $this->db        = $db;
        $this->debours   = new AnalyseChantierDebours($db);
        $this->calcul    = new AnalyseChantierCalcul($this);
        $this->categorie = new AnalyseChantierCategorie($this);
        $this->controle  = new AnalyseChantierControle($this);
        $this->recap     = new AnalyseChantierRecap($this);
        $this->dispatch  = new AnalyseChantierDispatch($this);
        $this->interim = new AnalyseChantierInterim($this);

        $this->syncDirtyCache();
    }

    /** Rafraîchit uniquement les projets marqués modifiés par les triggers MariaDB */
    /** Rafraîchit uniquement les projets marqués modifiés par les triggers MariaDB (protégé contre la concurrence) */
    public function syncDirtyCache(): void
    {
        static $already_synced = false;
        if ($already_synced) {
            return;
        }
        $already_synced = true;

        // Vérification ultra-rapide sans verrou si aucun projet n'est en attente
        $res_check = $this->db->query("SELECT 1 FROM ".MAIN_DB_PREFIX."an_cache_dirty LIMIT 1", 1);
        if (!$res_check || $this->db->num_rows($res_check) === 0) {
            return;
        }

        // Verrou exclusif MariaDB (attente max 5s) pour éviter tout double INSERT simultané
        $res_lock = $this->db->query("SELECT GET_LOCK('an_sync_dirty_cache', 5) AS lck", 1);
        if (!$res_lock || (int) ($this->db->fetch_object($res_lock)->lck ?? 0) !== 1) {
            return;
        }

        try {
            $res = $this->db->query("SELECT DISTINCT projet_id FROM ".MAIN_DB_PREFIX."an_cache_dirty", 1);
            if ($res && $this->db->num_rows($res) > 0) {
                $dirty_ids = array();
                while ($obj = $this->db->fetch_object($res)) {
                    $dirty_ids[] = (int) $obj->projet_id;
                }

                $this->db->query("DELETE FROM ".MAIN_DB_PREFIX."an_cache_dirty", 1);

                foreach ($dirty_ids as $pid) {
                    $this->db->query("DELETE FROM ".MAIN_DB_PREFIX."an_cache_facdet_task WHERE projet IN (".$pid.", 0)", 1);
                    $this->db->query("INSERT INTO ".MAIN_DB_PREFIX."an_cache_facdet_task SELECT * FROM ".MAIN_DB_PREFIX."an_facdet_task WHERE projet IN (".$pid.", 0)", 1);

                    $this->db->query("DELETE FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE projet IN (".$pid.", 0)", 1);
                    $this->db->query("INSERT INTO ".MAIN_DB_PREFIX."an_cache_fafdet_task SELECT * FROM ".MAIN_DB_PREFIX."an_fafdet_task WHERE projet IN (".$pid.", 0)", 1);
                }
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('an_sync_dirty_cache')", 1);
        }
    }

    public function getSeuilEcart(): float
    {
        return (float) price2num(getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART', '0.10'));
    }

    public function getCoutHoraireMoyen(): float
    {
        return (float) price2num(getDolGlobalString('ANALYSECHANTIER_COUTHORAIREMOYEN', '30'));
    }

    public function getHeuresParJour(): float
    {
        $val = (float) price2num(getDolGlobalString('ANALYSECHANTIER_HEURE_JOUR', '7.8'));
        return ($val > 0.0) ? $val : 7.8;
    }

    public function matchAccountPattern(string $account_number, string $patterns_csv): bool
    {
        $acc = trim($account_number);
        if ($acc === '' || trim($patterns_csv) === '') {
            return false;
        }
        foreach (explode(',', $patterns_csv) as $raw_pat) {
            $pat = trim($raw_pat);
            if ($pat === '') { continue; }
            if (str_ends_with($pat, '%')) {
                $prefix = substr($pat, 0, -1);
                if ($prefix !== '' && str_starts_with($acc, $prefix)) { return true; }
            } elseif ($acc === $pat) {
                return true;
            }
        }
        return false;
    }

    public function isCotraitanceAccount(string $account_number): bool
    {
        return $this->matchAccountPattern($account_number, getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF'));
    }

    /** @return array<int, Project> */
    public function getEntityProjects(int $project_id = 0, array $only_ids = array()): array
    {
        $list = array();
        if ($project_id > 0) {
            $p = new Project($this->db);
            if ($p->fetch($project_id) > 0) {
                $list[(int) $p->id] = $p;
            }
            return $list;
        }

        $sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."projet WHERE entity IN (".getEntity('project').")";
        if (!empty($only_ids)) {
            $clean_ids = array_filter(array_map('intval', array_keys($only_ids)), static fn($id) => $id > 0);
            if (empty($clean_ids)) {
                return $list;
            }
            $sql .= " AND rowid IN (".implode(',', $clean_ids).")";
        }

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $pid = (int) $obj->rowid;
                $p   = new Project($this->db);
                if ($p->fetch($pid) > 0) {
                    $list[$pid] = $p;
                }
            }
        }
        return $list;
    }

    /** @return array<int, string> */
    public function getProjectTasksOptions(int $project_id, string $empty_label = '-- Aucune --'): array
    {
        $options     = array(0 => $empty_label, -1 => 'Hors tâche (Affecté directement au projet)');
        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (is_array($raw_tasks)) {
            foreach ($raw_tasks as $t) {
                $tref   = trim((string) $t->ref);
                $tlabel = trim((string) $t->label);
                $options[(int) $t->id] = ($tref !== '' && $tref !== $tlabel) ? ($tref.' - '.$tlabel) : $tlabel;
            }
        }
        return $options;
    }

    public function resolveLineAccountNumber(object $line, string $mode = 'sell'): string
    {
        static $acc_cache  = array();
        static $prod_cache = array();

        $fk_vent = (int) ($line->fk_code_ventilation ?? 0);
        if ($fk_vent > 0) {
            if (!isset($acc_cache[$fk_vent])) {
                $aa = new AccountingAccount($this->db);
                $acc_cache[$fk_vent] = ($aa->fetch($fk_vent) > 0) ? (string) $aa->account_number : '';
            }
            if ($acc_cache[$fk_vent] !== '') {
                return $acc_cache[$fk_vent];
            }
        }

        $fk_prod = (int) ($line->fk_product ?? 0);
        if ($fk_prod > 0) {
            if (!isset($prod_cache[$fk_prod])) {
                $prod = new Product($this->db);
                if ($prod->fetch($fk_prod) > 0) {
                    $prod_cache[$fk_prod] = array(
                        'sell' => (string) $prod->accountancy_code_sell,
                        'buy'  => (string) $prod->accountancy_code_buy,
                    );
                } else {
                    $prod_cache[$fk_prod] = array('sell' => '', 'buy' => '');
                }
            }
            $code = $prod_cache[$fk_prod][$mode] ?? '';
            if ($code !== '') {
                return $code;
            }
        }

        return ($mode === 'buy') ? '600000' : '700000';
    }

    public function getNetLineTotalHT(int $facdet_id, int $fac_type, float $raw_total_ht): float
    {
        if (empty($facdet_id)) {
            return ($fac_type === Facture::TYPE_CREDIT_NOTE && $raw_total_ht > 0.0) ? -$raw_total_ht : $raw_total_ht;
        }
        if ($fac_type !== Facture::TYPE_SITUATION) {
            $val = ($fac_type === Facture::TYPE_CREDIT_NOTE && $raw_total_ht > 0.0) ? -$raw_total_ht : $raw_total_ht;
            return round($val, 2);
        }

        static $net_cache = array();
        if (isset($net_cache[$facdet_id])) {
            return $net_cache[$facdet_id];
        }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) <= 0) {
            return $net_cache[$facdet_id] = round($raw_total_ht, 2);
        }

        $cur_pct   = (float) ($line->situation_percent ?? 100.0);
        $prev_pct  = (float) $line->get_prev_progress((int) $line->fk_facture);
        $delta_pct = $cur_pct - $prev_pct;
        $full_ht   = ((float) $line->qty) * ((float) $line->subprice) * (1.0 - (((float) ($line->remise_percent ?? 0.0)) / 100.0));

        return $net_cache[$facdet_id] = round($full_ht * ($delta_pct / 100.0), 2);
    }

    public function renderMarketLotsHeader(array $lots, array $totals): string
    {
        global $langs;
        $langs->load('analysechantier@analysechantier');

        $renderDocItemsCell = static function (array $items, string $base_url, float $cell_total): string {
            if (empty($items)) {
                return '<span class="opacitymedium">-</span>';
            }
            $lines = array();
            foreach ($items as $it) {
                $url   = $base_url.((int) $it['id']);
                $rc    = trim((string) ($it['ref_client'] ?? ''));
                $rc_html = ($rc !== '')
                    ? ' <span class="opacitymedium">('.dol_escape_htmltag($rc).')</span>'
                    : '';
                $badge = !empty($it['badge'])
                    ? ' <span class="badge '.($it['badge'] === 'Ouvert' ? 'badge-status1' : 'badge-status0').'" style="font-size:0.85em;">'.dol_escape_htmltag((string) $it['badge']).'</span>'
                    : '';
                $lines[] = '<a href="'.$url.'" target="_blank">'.dol_escape_htmltag((string) $it['ref']).'</a>'.$rc_html.$badge.' : '.price((float) $it['ht']).' €';
            }
            $lines[] = '<div style="border-top:1px solid #d5dbe1; margin-top:3px; padding-top:2px;"><strong>Total : '.price($cell_total).' €</strong></div>';
            return implode('<br>', $lines);
        };

        $grand_tot = (float) ($totals['grand_total_ht'] ?? 0.0);
        $devis_tot = (float) ($totals['devis_ht'] ?? 0.0);
        $fac_tot   = (float) ($totals['fac_ht'] ?? 0.0);
        $ec_dev_os = (float) ($totals['ecart_devis_os'] ?? 0.0);
        $pend      = $totals['pending'] ?? array();
        $has_pend  = (!empty($pend['devis_items']) || !empty($pend['os_items']) || !empty($pend['fac_items']));

        if (empty($lots)) {
            if ($devis_tot <= 0.0 && $fac_tot <= 0.0 && !$has_pend) {
                return '<div class="opacitymedium small" style="margin-bottom:6px;">'.$langs->trans('MarketNoLot').'</div>';
            }
            $badge_df = (abs($ec_dev_os) < 0.01)
                ? '<span class="badge badge-status4">FAC 100% = Devis</span>'
                : '<span class="badge badge-status8">Écart Devis/FAC : '.price($ec_dev_os).' €</span>';

            $html  = '<div class="div-table-responsive-no-min" style="margin-bottom:8px;">';
            $html .= '<table class="noborder centpercent" style="font-size:12px;">';
            $html .= '<tr class="liste_titre"><th>Catégorie</th><th>'.$langs->trans('MarketQuotesDetail').'</th><th>'.$langs->trans('MarketOrdersDetail').'</th><th>'.$langs->trans('MarketInvoicesDetail').'</th><th class="right">Contrôle Devis / FAC 100%</th><th class="right">Total Devis HT</th></tr>';
            $html .= '<tr class="oddeven">';
            $html .= '<td class="valigntop"><span class="badge badge-status1">Sans OS (Devis signés / facturés)</span></td>';
            $html .= '<td class="valigntop">'.$renderDocItemsCell($totals['devis_items'] ?? array(), DOL_URL_ROOT.'/comm/propal/card.php?id=', $devis_tot).'</td>';
            $html .= '<td class="valigntop"><span class="opacitymedium">-</span></td>';
            $html .= '<td class="valigntop">'.$renderDocItemsCell($totals['fac_items'] ?? array(), DOL_URL_ROOT.'/compta/facture/card.php?facid=', $fac_tot).'</td>';
            $html .= '<td class="right valigntop">'.$badge_df.'</td>';
            $html .= '<td class="right valigntop"><strong>'.price($devis_tot).' €</strong></td>';
            $html .= '</tr>';

            if ($has_pend) {
                $html .= '<tr class="oddeven" style="background-color:#fafbfc;">';
                $html .= '<td class="valigntop"><span class="badge badge-status0">En attente / Brouillons</span></td>';
                $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['devis_items'] ?? array(), DOL_URL_ROOT.'/comm/propal/card.php?id=', (float) ($pend['devis_ht'] ?? 0.0)).'</td>';
                $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['os_items'] ?? array(), DOL_URL_ROOT.'/commande/card.php?id=', (float) ($pend['os_ht'] ?? 0.0)).'</td>';
                $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['fac_items'] ?? array(), DOL_URL_ROOT.'/compta/facture/card.php?facid=', (float) ($pend['fac_ht'] ?? 0.0)).'</td>';
                $html .= '<td class="right valigntop"><span class="opacitymedium small">Hors marché validé</span></td>';
                $html .= '<td class="right valigntop"><span class="opacitymedium">-</span></td>';
                $html .= '</tr>';
            }

            $html .= '</table></div>';
            return $html;
        }
        $html  = '<div class="div-table-responsive-no-min" style="margin-bottom:8px;">';
        $html .= '<table class="noborder centpercent" style="font-size:12px;">';
        $html .= '<tr class="liste_titre"><th>'.$langs->trans('MarketLotCycle').'</th><th>'.$langs->trans('MarketQuotesDetail').'</th><th>'.$langs->trans('MarketOrdersDetail').' (Marché + Avenants)</th><th>'.$langs->trans('MarketInvoicesDetail').'</th><th class="right">Contrôle OS / FAC 100%</th><th class="right">'.$langs->trans('MarketGrandTotal').'</th></tr>';

        $use_rowspan = !empty($totals['has_shared_devis']) && count($lots) > 1;
        $nb_lots     = count($lots);

        foreach ($lots as $idx => $lot) {
            $pct_lot       = (float) ($lot['progress_pct'] ?? 0.0);
            $df_lot        = (float) ($lot['disp_fac_ht'] ?? 0.0);
            $orph_lot      = (float) ($lot['orphan_ht'] ?? 0.0);
            $lot_prog_html = '<div style="margin-top:4px;"><span class="badge '.($pct_lot >= 100.0 ? 'badge-status6' : ($pct_lot >= 95.0 ? 'badge-status4' : ($pct_lot > 0.0 ? 'badge-status1' : 'badge-status0'))).'" title="FAC rattachées par dev : '.price($df_lot).' € / Marché : '.price((float) $lot['retained']).' €">Avancement : '.price($pct_lot).' %</span></div>';
            $lot_orph_html = (abs($orph_lot) >= 0.01)
                ? '<div style="margin-top:3px;"><span class="badge badge-status8" title="Montant non dispatché sur ce lot">Dispatch incomplet ('.price($orph_lot).' €)</span></div>'
                : '';
            $ec_lot = (float) ($lot['ecart_ht'] ?? 0.0);
            $badge_lot = !empty($lot['is_ok']) ? '<span class="badge badge-status4">OK</span>' : '<span class="badge badge-status8">Écart '.price($ec_lot).' €</span>';
            $fac_cell_html = $renderDocItemsCell($lot['fac_items'] ?? array(), DOL_URL_ROOT.'/compta/facture/card.php?facid=', (float) ($lot['fac_ht'] ?? 0.0));
            if (!empty($lot['std_fac_warnings'])) {
                $warn_links = array();
                foreach ($lot['std_fac_warnings'] as $wf) {
                    $warn_links[] = '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $wf['id']).'" target="_blank">'.dol_escape_htmltag((string) $wf['ref']).'</a> ('.price((float) $wf['ht']).' €)';
                }
                $fac_cell_html .= '<div style="margin-top:4px; padding:3px 6px; background:#fff3cd; border:1px solid #ffeeba; border-radius:3px; color:#856404; font-size:0.9em;"><strong>Note :</strong> facture(s) standard liée(s) à un OS du lot (interdit) : '.implode(', ', $warn_links).'</div>';
            }

            $html .= '<tr class="oddeven">';
            $html .= '<td class="valigntop"><strong>'.dol_escape_htmltag((string) $lot['cycle_ref']).'</strong>'.$lot_prog_html.$lot_orph_html.'</td>';
            if (!$use_rowspan) {
                $html .= '<td class="valigntop">'.$renderDocItemsCell($lot['devis_items'] ?? array(), DOL_URL_ROOT.'/comm/propal/card.php?id=', (float) ($lot['devis_ht'] ?? 0.0)).'</td>';
            } elseif ($idx === 0) {
                $html .= '<td class="valigntop" rowspan="'.$nb_lots.'" style="border-right:1px solid #e0e0e0; background-color:#fcfcfd;">'.$renderDocItemsCell($totals['devis_items'] ?? array(), DOL_URL_ROOT.'/comm/propal/card.php?id=', $devis_tot).'</td>';
            }
            $html .= '<td class="valigntop">'.$renderDocItemsCell($lot['os_items'] ?? array(), DOL_URL_ROOT.'/commande/card.php?id=', (float) ($lot['os_ht'] ?? 0.0)).'</td>';
            $html .= '<td class="valigntop">'.$fac_cell_html.'</td>';
            $html .= '<td class="right valigntop">'.$badge_lot.'</td>';
            $html .= '<td class="right valigntop"><strong>'.price((float) $lot['retained']).' €</strong></td>';
            $html .= '</tr>';
        }

        if ($has_pend) {
            $html .= '<tr class="oddeven" style="background-color:#fafbfc;">';
            $html .= '<td class="valigntop"><span class="badge badge-status0">En attente / Brouillons</span></td>';
            $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['devis_items'] ?? array(), DOL_URL_ROOT.'/comm/propal/card.php?id=', (float) ($pend['devis_ht'] ?? 0.0)).'</td>';
            $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['os_items'] ?? array(), DOL_URL_ROOT.'/commande/card.php?id=', (float) ($pend['os_ht'] ?? 0.0)).'</td>';
            $html .= '<td class="valigntop">'.$renderDocItemsCell($pend['fac_items'] ?? array(), DOL_URL_ROOT.'/compta/facture/card.php?facid=', (float) ($pend['fac_ht'] ?? 0.0)).'</td>';
            $html .= '<td class="right valigntop"><span class="opacitymedium small">Hors marché validé</span></td>';
            $html .= '<td class="right valigntop"><span class="opacitymedium">-</span></td>';
            $html .= '</tr>';
        }

        $badge_dev = (abs($ec_dev_os) < 0.01)
            ? '<span class="badge badge-status4">Devis = OS ('.price($devis_tot).' €)</span>'
            : '<span class="badge badge-status8">Écart Devis/OS : '.price($ec_dev_os).' € (Devis : '.price($devis_tot).' €)</span>';

        $html .= '<tr class="liste_total"><td colspan="4"><strong>Vérification globale :</strong> '.$badge_dev.'</td><td class="right"><strong>'.$langs->trans('MarketGrandTotal').'</strong></td><td class="right"><strong>'.price($grand_tot).' €</strong></td></tr>';
        $html .= '</table></div>';

        return $html;
    }
    /** Vérifie si un numéro de compte comptable correspond aux intérimaires (défaut 621%) */
    public function isInterimAccount(string $account_number): bool
    {
        return $this->matchAccountPattern($account_number, getDolGlobalString('ANALYSECHANTIER_COMPTES_INTERIM', '621%'));
    }

    /**
     * Retourne les temps passés séparés entre salariés internes et intérimaires (u.job = 'INTERIMAIRE' ou ue.interimaire = 1).
     * @return array{internal: array<int, array<int, array{date: int, duration: float}>>, interim: array<int, array<int, array{date: int, duration: float}>>}
     */
    public function getProjectTasksTimeSpentSplit(int $project_id): array
    {
        $res_split = array('internal' => array(), 'interim' => array());
        if ($project_id <= 0) {
            return $res_split;
        }

        $task_static = new Task($this->db);
        $raw_tasks   = $task_static->getTasksArray(null, null, $project_id);
        if (!is_array($raw_tasks) || empty($raw_tasks)) {
            return $res_split;
        }

        $task_ids = array();
        foreach ($raw_tasks as $t) {
            $task_ids[] = (int) $t->id;
        }

        $sql  = "SELECT et.fk_element, et.element_date, et.element_duration, ";
        $sql .= "CASE WHEN UPPER(TRIM(COALESCE(u.job, ''))) = 'INTERIMAIRE' OR COALESCE(ue.interimaire, 0) = 1 THEN 1 ELSE 0 END AS is_interim ";
        $sql .= "FROM ".MAIN_DB_PREFIX."element_time et ";
        $sql .= "INNER JOIN ".MAIN_DB_PREFIX."user u ON u.rowid = et.fk_user ";
        $sql .= "LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid ";
        $sql .= "WHERE et.elementtype = 'task' AND et.fk_element IN (".implode(',', $task_ids).")";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $tid     = (int) $obj->fk_element;
                $date_ts = $this->db->jdate($obj->element_date);
                if ($tid > 0 && $date_ts > 0) {
                    $bucket = ((int) $obj->is_interim === 1) ? 'interim' : 'internal';
                    $res_split[$bucket][$tid][] = array(
                        'date'     => $date_ts,
                        'duration' => (float) $obj->element_duration,
                    );
                }
            }
        }
        return $res_split;
    }

    /** Compatibilité ascendante : retourne uniquement les temps des salariés internes */
    public function getProjectTasksTimeSpent(int $project_id): array
    {
        return $this->getProjectTasksTimeSpentSplit($project_id)['internal'];
    }

     /**
     * Retourne la configuration ordonnée des comptes spéciaux
     * @return array<string, array{const: string, default: string, label_key: string}>
     */
    public function getSpecialAccountsConfig(): array
    {
        return array(
            'cotraitance_faf' => array('const' => 'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF', 'default' => '704002%', 'label_key' => 'CotraitanceFaf'),
            'cotraitance_fac' => array('const' => 'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC', 'default' => '704001%', 'label_key' => 'CotraitanceFac'),
            'penalite'        => array('const' => 'ANALYSECHANTIER_COMPTES_PENALITE',        'default' => '70473%',  'label_key' => 'PenaltiesFac'),
            'cie'             => array('const' => 'ANALYSECHANTIER_COMPTES_CIE',             'default' => '70471%',  'label_key' => 'CieFacFaf'),
            'revision'        => array('const' => 'ANALYSECHANTIER_COMPTES_REVISION',        'default' => '70472%',  'label_key' => 'PriceRevision'),
            'rg'              => array('const' => 'ANALYSECHANTIER_COMPTES_RG',              'default' => '4117%',   'label_key' => 'RetentionGuarantee'),
        );
    }

    public function getFacSpecialType(string $account_number): ?string
    {
        foreach ($this->getSpecialAccountsConfig() as $type => $cfg) {
            if ($type === 'cotraitance_faf') {
                continue; // Géré côté achats via isCotraitanceAccount()
            }
            if ($this->matchAccountPattern($account_number, getDolGlobalString($cfg['const'], $cfg['default']))) {
                return $type;
            }
        }
        return null;
    }
    /**
     * Retourne les métadonnées ordonnées d'un compte spécial (clé de tri, libellé, type tooltip)
     * @return array{key: string, label: string, tt_type: string}|null
     */
    public function getSpecialAccountMeta(string $account_number, Translate $langs): ?array
    {
        $defs = array(
            'cotraitance_fac' => array('const' => 'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC', 'default' => '704001%', 'key' => 'Z_01_COTRAITANCE_FAC', 'label' => 'CotraitanceFac',     'tt' => 'cotraitance_fac'),
            'cotraitance_faf' => array('const' => 'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF', 'default' => '704002%', 'key' => 'Z_02_COTRAITANCE_FAF', 'label' => 'CotraitanceFaf',     'tt' => 'cotraitance'),
            'revision'        => array('const' => 'ANALYSECHANTIER_COMPTES_REVISION',        'default' => '70472%',  'key' => 'Z_03_REVISION',        'label' => 'PriceRevision',      'tt' => 'revision'),
            'penalite'        => array('const' => 'ANALYSECHANTIER_COMPTES_PENALITE',        'default' => '70473%',  'key' => 'Z_04_PENALITE',        'label' => 'PenaltiesFac',       'tt' => 'penalite'),
            'cie'             => array('const' => 'ANALYSECHANTIER_COMPTES_CIE',             'default' => '70471%',  'key' => 'Z_05_CIE',             'label' => 'CieFacFaf',          'tt' => 'cie'),
        );

        foreach ($defs as $cfg) {
            if ($this->matchAccountPattern($account_number, getDolGlobalString($cfg['const'], $cfg['default']))) {
                return array(
                    'key'     => $cfg['key'],
                    'label'   => $langs->trans($cfg['label']),
                    'tt_type' => $cfg['tt'],
                );
            }
        }
        return null;
    }
    /** Vérifie si un projet est un projet Stock / Frais généraux d'après sa référence (supporte le joker %, défaut : "0 %") */
    public function isStockFgProjectRef(?string $project_ref): bool
    {
        $patterns = trim(getDolGlobalString('ANALYSECHANTIER_REF_STOCK_FG', '0 %'));
        $ref      = trim((string) $project_ref);
        if ($patterns === '' || $ref === '') {
            return false;
        }
        foreach (explode(',', $patterns) as $raw_pat) {
            $pat = trim($raw_pat);
            if ($pat === '') { continue; }
            $regex = '/^'.str_replace('%', '.*', preg_quote($pat, '/')).'$/i';
            if (preg_match($regex, $ref)) {
                return true;
            }
        }
        return false;
    }


    // Délégations façade vers les sous-classes spécialisées
    public function getControleDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array { return $this->controle->getControleDetails($type, $projet_id, $mois, $task_id); }
    public function getRollingMonthsReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array { return $this->recap->getRollingMonthsReport($end_ym, $nb_prev_months, $project_id); }
    public function getProjectRecapWithToBeDone(int $project_id, string $end_ym, int $nb_prev_months = 6): array { return $this->recap->getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months); }
    public function saveProjectToBeDone(int $project_id, array $raf_data): int { return $this->recap->saveProjectToBeDone($project_id, $raf_data); }
    public function getPropalLinesByProject(int $project_id): array { return $this->dispatch->getPropalLinesByProject($project_id); }
    public function getFafLinesByProject(int $project_id): array { return $this->dispatch->getFafLinesByProject($project_id); }
    public function getOrphanLines(int $project_id = 0): array { return $this->dispatch->getOrphanLines($project_id); }
    public function saveExtrafieldLinks(string $table_base, array $links, bool $allow_project_level = true): int { return $this->dispatch->saveExtrafieldLinks($table_base, $links, $allow_project_level); }
    public function isSameTier(int $doc_socid, int $project_socid): bool
    {
        return $this->categorie->isSameTier($doc_socid, $project_socid);
    }

    public function getOsMarcheType(int $commande_id): string
    {
        return $this->categorie->getOsMarcheType($commande_id);
    }
}
