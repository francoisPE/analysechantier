<?php
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
if (file_exists(DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php')) { require_once DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php'; }

require_once __DIR__.'/analysechantier_debours.class.php';
require_once __DIR__.'/analysechantier_dispatch.class.php';
require_once __DIR__.'/analysechantier_calcul.class.php';
require_once __DIR__.'/analysechantier_controle.class.php';
require_once __DIR__.'/analysechantier_recap.class.php';

class AnalyseChantier
{
    public AnalyseChantierDispatch $dispatch;
    public AnalyseChantierCalcul $calcul;
    public AnalyseChantierControle $controle;
    public AnalyseChantierRecap $recap;

    public function __construct(public DoliDB $db)
    {
        $this->dispatch = new AnalyseChantierDispatch($this);
        $this->calcul   = new AnalyseChantierCalcul($this);
        $this->controle = new AnalyseChantierControle($this);
        $this->recap    = new AnalyseChantierRecap($this);
    }

    public function getSeuilEcart(): float
    {
        return (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART') : 0.01;
    }

    /** @return string[] */
    public function getAccountPrefixes(string $const_name, string $default = ''): array
    {
        $raw = (getDolGlobalString($const_name) !== '') ? getDolGlobalString($const_name) : $default;
        if ($raw === '') { return array(); }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $p): bool => $p !== ''));
    }

    /** @param string[] $patterns */
    public function matchAccount(string $account_number, array $patterns): bool
    {
        if (empty($patterns) || $account_number === '') { return false; }
        foreach ($patterns as $pat) {
            if (str_ends_with($pat, '%')) {
                $prefix = substr($pat, 0, -1);
                if ($prefix !== '' && str_starts_with($account_number, $prefix)) { return true; }
            } elseif ($account_number === $pat) {
                return true;
            }
        }
        return false;
    }

    public function isCotraitanceAccount(string $account_number): bool
    {
        return $this->matchAccountPattern($account_number, getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF'));
    }

    public function getFacSpecialType(string $account_number): ?string
    {
        $map = array(
            'cotraitance_fac' => 'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC',
            'penalite'        => 'ANALYSECHANTIER_COMPTES_PENALITE',
            'cie'             => 'ANALYSECHANTIER_COMPTES_CIE',
            'revision'        => 'ANALYSECHANTIER_COMPTES_REVISION',
            'rg'              => 'ANALYSECHANTIER_COMPTES_RG',
        );
        foreach ($map as $type => $const_name) {
            if ($this->matchAccountPattern($account_number, getDolGlobalString($const_name))) {
                return $type;
            }
        }
        return null;
    }

    public function resolveLineAccountNumber(object $line, string $side = 'sell'): string
    {
        static $acc_cache  = array();
        static $prod_cache = array();

        if (!empty($line->fk_code_ventilation) && (int) $line->fk_code_ventilation > 0) {
            $aid = (int) $line->fk_code_ventilation;
            if (!isset($acc_cache[$aid])) {
                $accObj = new AccountingAccount($this->db);
                $acc_cache[$aid] = ($accObj->fetch($aid) > 0) ? (string) $accObj->account_number : '';
            }
            if ($acc_cache[$aid] !== '') { return $acc_cache[$aid]; }
        }

        if (!empty($line->fk_product) && (int) $line->fk_product > 0) {
            $pid = (int) $line->fk_product;
            if (!isset($prod_cache[$pid])) {
                $prod = new Product($this->db);
                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
            }
            if ($prod_cache[$pid] !== null) {
                $code = ($side === 'sell') ? $prod_cache[$pid]->accountancy_code_sell : $prod_cache[$pid]->accountancy_code_buy;
                if (!empty($code)) { return (string) $code; }
            }
        }
        return ($side === 'sell') ? '700000' : '600000';
    }
    /** @return array<int, Project> */
    public function getEntityProjects(int $project_id = 0): array
    {
        global $user;
        $list = array();
        if ($project_id > 0) {
            $p = new Project($this->db);
            if ($p->fetch($project_id) > 0) { $list[(int) $p->id] = $p; }
            return $list;
        }

        $p_static = new Project($this->db);
        $allowed  = $p_static->getProjectsAuthorizedForUser($user, 0, 1);

        if (is_array($allowed)) {
            foreach (array_keys($allowed) as $pid) {
                $pid = (int) $pid;
                if ($pid <= 0) { continue; }
                $p = new Project($this->db);
                if ($p->fetch($pid) > 0) {
                    $list[$pid] = $p;
                }
            }
        }
        return $list;
    }

    public function getNetLineTotalHT(int $facdet_id, int $fac_type, float $raw_total_ht): float
    {
        if ($fac_type !== Facture::TYPE_SITUATION) { return $raw_total_ht; }
        static $cache_net = array();
        if (isset($cache_net[$facdet_id])) { return $cache_net[$facdet_id]; }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) > 0 && method_exists($line, 'get_prev_progress') && $line->situation_percent > 0) {
            $prev_percent = (float) $line->get_prev_progress($line->fk_facture);
            $cache_net[$facdet_id] = round(((float) $line->total_ht) * (($line->situation_percent - $prev_percent) / $line->situation_percent), 2);
            return $cache_net[$facdet_id];
        }
        $cache_net[$facdet_id] = $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    /** @return string[] */
    public function buildMonthsRange(string $end_ym, int $nb_prev_months = 6, string $order = 'asc'): array
    {
        $nb_prev_months = max(0, min(24, $nb_prev_months));
        if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) { $end_ym = dol_print_date(dol_now(), '%Y-%m'); }
        $months = array();
        [$y_end, $m_end] = explode('-', $end_ym);
        $base_ts = dol_mktime(12, 0, 0, (int) $m_end, 1, (int) $y_end);
        if ($order === 'desc') {
            for ($i = 0; $i <= $nb_prev_months; $i++) { $months[] = date('Y-m', strtotime('-'.$i.' months', $base_ts)); }
        } else {
            for ($i = $nb_prev_months; $i >= 0; $i--) { $months[] = date('Y-m', strtotime('-'.$i.' months', $base_ts)); }
        }
        return $months;
    }

    /**
     * Génère le tableau HTML récapitulatif des lots du marché avec le détail HT de chaque Devis, OS et Facture (qty * subprice)
     */
    /**
     * Génère le tableau HTML récapitulatif des lots du marché avec le détail HT de chaque Devis, OS et Facture (qty * subprice)
     */
    public function renderMarketLotsHeader(array $lots, array $totals): string
    {
        global $langs;
        $langs->load('analysechantier@analysechantier');

        $formatDocList = static function (array $items): string {
            if (empty($items)) { return '<span class="opacitymedium">-</span>'; }
            $lines = array();
            foreach ($items as $it) {
                $lines[] = '<a href="'.dol_escape_htmltag($it['url']).'" target="_blank">'.dol_escape_htmltag($it['ref']).'</a> : <strong>'.price($it['amount']).' €</strong>';
            }
            return implode('<br>', $lines);
        };

        $html  = '<div class="fichecenter" style="margin-bottom:8px;">';
        $html .= '<table class="noborder centpercent" style="background:#f8f9fa; border:1px solid #d8d8d8;">';
        $html .= '<tr class="liste_titre">';
        $html .= '<th>'.$langs->trans('MarketLotCycle').' (<code>situation_cycle_ref</code>)</th>';
        $html .= '<th>'.$langs->trans('MarketQuotesDetail').'</th>';
        $html .= '<th>'.$langs->trans('MarketOrdersDetail').'</th>';
        $html .= '<th>'.$langs->trans('MarketInvoicesDetail').'</th>';
        $html .= '<th class="right">'.$langs->trans('MarketQuotesTotal').'</th>';
        $html .= '<th class="right">'.$langs->trans('MarketOrdersTotal').'</th>';
        $html .= '<th class="right">'.$langs->trans('MarketInvoicesTotal').'</th>';
        $html .= '</tr>';

        if (empty($lots)) {
            $html .= '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans('MarketNoLot').'</td></tr>';
        } else {
            foreach ($lots as $cycle_key => $lot) {
                $lot_type  = $lot['lot_type'] ?? 'SITUATION';
                $lot_label = match ($lot_type) {
                    'FACTURE_STANDARD' => '<strong>'.dol_escape_htmltag($cycle_key).'</strong> <small class="opacitymedium">('.$langs->trans('InvoiceStandard').')</small>',
                    'OS_SANS_FACTURE'  => '<span style="color:#b35900;">'.dol_escape_htmltag($cycle_key).' <small>(OS)</small></span>',
                    'DEVIS_SEUL'       => '<span style="color:#b35900;">'.dol_escape_htmltag($cycle_key).' <small>('.$langs->trans('Proposal').')</small></span>',
                    default            => '<strong>'.dol_escape_htmltag($cycle_key).'</strong>',
                };

                $html .= '<tr class="oddeven">';
                $html .= '<td>'.$lot_label.'</td>';
                $html .= '<td>'.$formatDocList($lot['devis_items'] ?? array()).'</td>';
                $html .= '<td>'.$formatDocList($lot['os_items'] ?? array()).'</td>';
                $html .= '<td>'.$formatDocList($lot['fac_items'] ?? array()).'</td>';
                $html .= '<td class="right"><strong>'.price($lot['devis_ht']).' €</strong></td>';
                $html .= '<td class="right"><strong>'.price($lot['os_ht']).' €</strong></td>';
                $html .= '<td class="right"><strong>'.price($lot['fac_ht']).' €</strong></td>';
                $html .= '</tr>';
            }
        }

        if (!empty($totals['cotraitance_ht']) && abs((float) $totals['cotraitance_ht']) >= 0.005) {
            $html .= '<tr class="oddeven">';
            $html .= '<td colspan="6" class="right opacitymedium">'.$langs->trans('MarketCotraitanceDed').' :</td>';
            $html .= '<td class="right" style="color:#b35900;">-'.price($totals['cotraitance_ht']).' €</td>';
            $html .= '</tr>';
        }

        $html .= '<tr class="liste_total">';
        $html .= '<td colspan="4"><strong>'.$langs->trans('MarketGrandTotal').'</strong></td>';
        $html .= '<td class="right"><strong>'.price($totals['devis_ht'] ?? 0).' € HT</strong></td>';
        $html .= '<td class="right"><strong>'.price($totals['os_ht'] ?? 0).' € HT</strong></td>';
        $html .= '<td class="right"><strong>'.price($totals['fac_ht'] ?? 0).' € HT</strong></td>';
        $html .= '</tr>';

        $html .= '</table>';
        $html .= '</div>';
        return $html;
    }
    public function getCoutHoraireMoyen(): float
    {
        return (getDolGlobalString('ANALYSECHANTIER_COUTHORAIREMOYEN') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_COUTHORAIREMOYEN') : 45.0;
    }

    public function getHeureJour(): float
    {
        $val = (getDolGlobalString('ANALYSECHANTIER_HEURE_JOUR') !== '') ? getDolGlobalFloat('ANALYSECHANTIER_HEURE_JOUR') : 7.0;
        return ($val > 0.0) ? $val : 7.0;
    }

    public function isCotraitanceAccount(string $account_number): bool
    {
        return $this->matchAccountPattern($account_number, getDolGlobalString('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF'));
    }

    public function getProjectTasksOptions(int $project_id, string $empty_label = '-- À ventiler --'): array { return $this->dispatch->getProjectTasksOptions($project_id, $empty_label); }
    public function saveExtrafieldLinks(string $line_type, array $links, bool $ignore_zero = false): int { return $this->dispatch->saveExtrafieldLinks($line_type, $links, $ignore_zero); }
    public function getPropalLinesByProject(int $project_id): array { return $this->dispatch->getPropalLinesByProject($project_id); }
    public function getUnassignedPropalCounts(int $project_id = 0): array { return $this->dispatch->getUnassignedPropalCounts($project_id); }
    public function getOrphanLines(): array { return $this->dispatch->getOrphanLines(); }
    public function getFafLinesByProject(int $project_id): array { return $this->dispatch->getFafLinesByProject($project_id); }
    public function getConsolidatedData(int $year, int $project_id = 0): array { return $this->controle->getConsolidatedData($year, $project_id); }
    public function getControleDetails(string $type, int $projet_id, string $mois, ?int $task_id = null): array { return $this->controle->getControleDetails($type, $projet_id, $mois, $task_id); }
    public function saveProjectToBeDone(int $project_id, array $raf_data): int { return $this->recap->saveProjectToBeDone($project_id, $raf_data); }
    public function getRollingMonthsReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array { return $this->recap->getRollingMonthsReport($end_ym, $nb_prev_months, $project_id); }
    public function getProjectRecapWithToBeDone(int $project_id, string $end_ym, int $nb_prev_months = 6): array { return $this->recap->getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months); }
}
