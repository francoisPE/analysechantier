<?php
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
if (file_exists(DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php')) {
    require_once DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php';
}

require_once __DIR__.'/analysechantier_dispatch.class.php';
require_once __DIR__.'/analysechantier_controle.class.php';
require_once __DIR__.'/analysechantier_recap.class.php';

class AnalyseChantier
{
    public $db;
    public $dispatch;
    public $controle;
    public $recap;

    public function __construct($db)
    {
        $this->db       = $db;
        $this->dispatch = new AnalyseChantierDispatch($this);
        $this->controle = new AnalyseChantierControle($this);
        $this->recap    = new AnalyseChantierRecap($this);
    }

    // =========================================================================
    // CONFIGURATION & HELPERS PARTAGES
    // =========================================================================

    public function getSeuilEcart()
    {
        return (getDolGlobalString('ANALYSECHANTIER_SEUIL_ECART') !== '')
            ? getDolGlobalFloat('ANALYSECHANTIER_SEUIL_ECART')
            : 0.01;
    }

    public function getAccountPrefixes($const_name, $default = '')
    {
        $raw = (getDolGlobalString($const_name) !== '') ? getDolGlobalString($const_name) : $default;
        if (empty($raw)) return array();

        $prefixes = array();
        foreach (explode(',', $raw) as $p) {
            $p = trim($p);
            if ($p !== '') {
                $prefixes[] = $p;
            }
        }
        return $prefixes;
    }

    public function matchAccount($account_number, $prefixes)
    {
        if (empty($prefixes) || empty($account_number)) return false;
        foreach ($prefixes as $pref) {
            if (strpos((string) $account_number, (string) $pref) === 0) {
                return true;
            }
        }
        return false;
    }

    public function getFacSpecialType($account_number)
    {
        static $map = null;
        if ($map === null) {
            $map = array(
                'penalite' => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_PENALITE', '70473'),
                'rg'       => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_RG', '4117'),
                'cie'      => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_CIE', '70471'),
                'revision' => $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_REVISION', '70472')
            );
        }
        foreach ($map as $type => $prefixes) {
            if ($this->matchAccount($account_number, $prefixes)) {
                return $type;
            }
        }
        return null;
    }

    public function isCotraitanceAccount($account_number)
    {
        static $prefixes = null;
        if ($prefixes === null) {
            $prefixes = $this->getAccountPrefixes('ANALYSECHANTIER_COMPTES_COTRAITANCE', '704001');
        }
        return $this->matchAccount($account_number, $prefixes);
    }

    public function resolveLineAccountNumber($line, $side = 'sell')
    {
        static $acc_cache  = array();
        static $prod_cache = array();

        if (!empty($line->fk_code_ventilation) && (int) $line->fk_code_ventilation > 0) {
            $aid = (int) $line->fk_code_ventilation;
            if (!isset($acc_cache[$aid])) {
                $accObj = new AccountingAccount($this->db);
                $acc_cache[$aid] = ($accObj->fetch($aid) > 0) ? $accObj->account_number : '';
            }
            if (!empty($acc_cache[$aid])) {
                return $acc_cache[$aid];
            }
        }

        if (!empty($line->fk_product) && (int) $line->fk_product > 0) {
            $pid = (int) $line->fk_product;
            if (!isset($prod_cache[$pid])) {
                $prod = new Product($this->db);
                $prod_cache[$pid] = ($prod->fetch($pid) > 0) ? $prod : null;
            }
            if ($prod_cache[$pid]) {
                $code = ($side === 'sell') ? $prod_cache[$pid]->accountancy_code_sell : $prod_cache[$pid]->accountancy_code_buy;
                if (!empty($code)) {
                    return $code;
                }
            }
        }

        return ($side === 'sell') ? '700000' : '600000';
    }

    public function getEntityProjects($project_id = 0)
    {
        global $user;
        $list = array();
        if ((int) $project_id > 0) {
            $p = new Project($this->db);
            if ($p->fetch((int) $project_id) > 0) {
                $list[(int) $p->id] = $p;
            }
            return $list;
        }

        $p_static = new Project($this->db);
        $ids = $p_static->getProjectsAuthorizedForUser($user, 0, 1);
        if (is_array($ids)) {
            foreach ($ids as $pid) {
                $p = new Project($this->db);
                if ($p->fetch((int) $pid) > 0) {
                    $list[(int) $p->id] = $p;
                }
            }
        }
        return $list;
    }

    public function getNetLineTotalHT($facdet_id, $fac_type, $raw_total_ht)
    {
        if ((int) $fac_type !== Facture::TYPE_SITUATION) {
            return (float) $raw_total_ht;
        }

        static $cache_net = array();
        $facdet_id = (int) $facdet_id;
        if (isset($cache_net[$facdet_id])) {
            return $cache_net[$facdet_id];
        }

        $line = new FactureLigne($this->db);
        if ($line->fetch($facdet_id) > 0) {
            if (method_exists($line, 'get_prev_progress') && $line->situation_percent > 0) {
                $prev_percent = (float) $line->get_prev_progress($line->fk_facture);
                $net_ht = ((float) $line->total_ht) * (($line->situation_percent - $prev_percent) / $line->situation_percent);
                $cache_net[$facdet_id] = round($net_ht, 2);
                return $cache_net[$facdet_id];
            }
        }

        $cache_net[$facdet_id] = (float) $raw_total_ht;
        return $cache_net[$facdet_id];
    }

    /**
     * Génère la liste des mois glissants ('asc' : mois n-X..mois n | 'desc' : mois n..mois n-X)
     */
    public function buildMonthsRange($end_ym, $nb_prev_months = 6, $order = 'asc')
    {
        $nb_prev_months = max(0, min(24, (int) $nb_prev_months));
        if (!preg_match('/^\d{4}-\d{2}$/', $end_ym)) {
            $end_ym = dol_print_date(dol_now(), '%Y-%m');
        }

        $months = array();
        list($y_end, $m_end) = explode('-', $end_ym);
        $base_ts = dol_mktime(12, 0, 0, (int) $m_end, 1, (int) $y_end);

        if ($order === 'desc') {
            for ($i = 0; $i <= $nb_prev_months; $i++) {
                $months[] = date('Y-m', strtotime('-'.$i.' months', $base_ts));
            }
        } else {
            for ($i = $nb_prev_months; $i >= 0; $i--) {
                $months[] = date('Y-m', strtotime('-'.$i.' months', $base_ts));
            }
        }
        return $months;
    }

    // =========================================================================
    // FAÇADE PUBLIQUE (Délégation aux sous-classes spécialisées)
    // =========================================================================

    public function getProjectTasksOptions($project_id, $empty_label = '-- À ventiler --')
    {
        return $this->dispatch->getProjectTasksOptions($project_id, $empty_label);
    }

    public function saveExtrafieldLinks($line_type, $links, $ignore_zero = false)
    {
        return $this->dispatch->saveExtrafieldLinks($line_type, $links, $ignore_zero);
    }

    public function getPropalLinesByProject($project_id)
    {
        return $this->dispatch->getPropalLinesByProject($project_id);
    }

    public function getUnassignedPropalCounts($project_id = 0)
    {
        return $this->dispatch->getUnassignedPropalCounts($project_id);
    }

    public function getOrphanLines()
    {
        return $this->dispatch->getOrphanLines();
    }

    public function getFafLinesByProject($project_id)
    {
        return $this->dispatch->getFafLinesByProject($project_id);
    }

    public function getConsolidatedData($year, $project_id = 0)
    {
        return $this->controle->getConsolidatedData($year, $project_id);
    }

    public function getControleDetails($type, $projet_id, $mois, $task_id = null)
    {
        return $this->controle->getControleDetails($type, $projet_id, $mois, $task_id);
    }

    public function saveProjectToBeDone($project_id, $raf_data)
    {
        return $this->recap->saveProjectToBeDone($project_id, $raf_data);
    }

    public function getRollingMonthsReport($end_ym, $nb_prev_months = 6, $project_id = 0)
    {
        return $this->recap->getRollingMonthsReport($end_ym, $nb_prev_months, $project_id);
    }

    public function getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months = 6)
    {
        return $this->recap->getProjectRecapWithToBeDone($project_id, $end_ym, $nb_prev_months);
    }
}
