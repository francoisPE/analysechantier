<?php

class AnalyseChantierInterim
{
    private DoliDB $db;

    public function __construct(private AnalyseChantier $parent)
    {
        $this->db = $parent->db;
    }

    public function saveUsersInterimExtrafield(array $user_flags): int
    {
        $updated = 0;
        $ext_tbl = MAIN_DB_PREFIX.'user_extrafields';
        foreach ($user_flags as $uid_raw => $flag_raw) {
            $uid  = (int) $uid_raw;
            $flag = ((int) $flag_raw === 1) ? 1 : 0;
            if ($uid <= 0) { continue; }
            $res = $this->db->query("SELECT rowid, COALESCE(interimaire, 0) AS cur FROM ".$ext_tbl." WHERE fk_object = ".$uid);
            if ($res && $this->db->num_rows($res) > 0) {
                if ((int) $this->db->fetch_object($res)->cur !== $flag && $this->db->query("UPDATE ".$ext_tbl." SET interimaire = ".$flag." WHERE fk_object = ".$uid)) {
                    $updated++;
                }
            } elseif ($flag === 1 && $this->db->query("INSERT INTO ".$ext_tbl." (fk_object, interimaire) VALUES (".$uid.", 1)")) {
                $updated++;
            }
        }
        return $updated;
    }

    /**
     * Fusionne un utilisateur doublon ($source_id) vers le compte conservé ($target_id) :
     * 1. Transfère tous les temps passés (llx_element_time.fk_user)
     * 2. Reporte l'extrafield interimaire si présent
     * 3. Supprime définitivement le doublon via User::delete() (ou le désactive si bloqué par Dolibarr)
     * @return string 'deleted'|'disabled'|''
     */
    public function mergeUsers(int $source_id, int $target_id): string
    {
        global $user;
        if ($source_id <= 0 || $target_id <= 0 || $source_id === $target_id || $source_id === (int) $user->id) {
            return '';
        }

        $this->db->begin();
        if (!$this->db->query("UPDATE ".MAIN_DB_PREFIX."element_time SET fk_user = ".$target_id." WHERE fk_user = ".$source_id)) {
            $this->db->rollback();
            return '';
        }

        $res_chk = $this->db->query(
            "SELECT u.job, COALESCE(ue.interimaire, 0) AS ef FROM ".MAIN_DB_PREFIX."user u "
            ."LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid WHERE u.rowid = ".$source_id
        );
        if ($res_chk && ($obj = $this->db->fetch_object($res_chk))) {
            if ((int) $obj->ef === 1 || strtoupper(trim((string) $obj->job)) === 'INTERIMAIRE') {
                $this->saveUsersInterimExtrafield(array($target_id => 1));
            }
        }
        $this->db->commit();

        $u_src = new User($this->db);
        if ($u_src->fetch($source_id) > 0) {
            if ($u_src->delete($user) > 0) {
                return 'deleted';
            }
            $u_src->setstatus(0);
            return 'disabled';
        }
        return 'disabled';
    }

    private function detectUserDuplicates(array &$users): void
    {
        $norm = static function (string $fn, string $ln): string {
            $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', trim($fn.' '.$ln)) ?: trim($fn.' '.$ln);
            $parts = array_values(array_filter(explode(' ', trim((string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower($s))))));
            sort($parts);
            return implode(' ', $parts);
        };
        foreach ($users as &$u) { $u['norm'] = $norm($u['firstname'], $u['lastname']); $u['duplicates'] = array(); $u['dup_interim'] = false; }
        unset($u);
        $ids = array_keys($users);
        for ($i = 0, $n = count($ids); $i < $n; $i++) {
            $u1 = &$users[$ids[$i]];
            if (strlen($u1['norm']) < 4) { continue; }
            for ($j = $i + 1; $j < $n; $j++) {
                $u2 = &$users[$ids[$j]];
                if (strlen($u2['norm']) >= 4 && ($u1['norm'] === $u2['norm'] || (abs(strlen($u1['norm']) - strlen($u2['norm'])) <= 2 && levenshtein($u1['norm'], $u2['norm']) <= 2))) {
                    $u1['duplicates'][] = $u2['fullname'].' (#'.$u2['id'].')';
                    $u2['duplicates'][] = $u1['fullname'].' (#'.$u1['id'].')';
                    if ($u2['is_interim']) { $u1['dup_interim'] = true; }
                    if ($u1['is_interim']) { $u2['dup_interim'] = true; }
                }
            }
        }
    }
    /** @return array<string, mixed> */
    public function getInterimVerificationReport(string $end_ym, int $nb_prev_months = 6, int $project_id = 0): array
    {
        global $conf;
        $months     = $this->parent->calcul->buildMonthsWindow($end_ym, $nb_prev_months, true);
        $months_set = array_flip($months);
        $in_months  = "'".implode("','", array_map(fn(string $m): string => $this->db->escape($m), $months))."'";
        $ent        = (int) $conf->entity;
        $cout_h     = $this->parent->getCoutHoraireMoyen();

        $audit_users = array();
        $sql_u  = "SELECT u.rowid, u.login, u.lastname, u.firstname, u.job, u.statut, COALESCE(ue.interimaire, 0) AS ef_interim, ";
        $sql_u .= "COALESCE((SELECT SUM(element_duration)/3600 FROM ".MAIN_DB_PREFIX."element_time WHERE elementtype='task' AND fk_user=u.rowid), 0) AS h_tot ";
        $sql_u .= "FROM ".MAIN_DB_PREFIX."user u LEFT JOIN ".MAIN_DB_PREFIX."user_extrafields ue ON ue.fk_object = u.rowid ";
        $sql_u .= "WHERE u.entity IN (0, ".$ent.") ORDER BY u.lastname ASC, u.firstname ASC";
        if (($res_u = $this->db->query($sql_u))) {
            while ($ou = $this->db->fetch_object($res_u)) {
                $is_job = (strtoupper(trim((string) $ou->job)) === 'INTERIMAIRE');
                $is_ef  = ((int) $ou->ef_interim === 1);
                if (!$is_job && !$is_ef && (float) $ou->h_tot <= 0.0) { continue; }
                $audit_users[(int) $ou->rowid] = array(
                    'id' => (int) $ou->rowid, 'login' => (string) $ou->login, 'firstname' => (string) $ou->firstname, 'lastname' => (string) $ou->lastname,
                    'fullname' => dolGetFirstLastname($ou->firstname, $ou->lastname), 'job' => (string) $ou->job, 'ef_interim' => (int) $ou->ef_interim,
                    'is_interim' => ($is_job || $is_ef), 'statut' => (int) $ou->statut, 'hours' => 0.0, 'hours_total' => (float) $ou->h_tot,
                );
            }
        }
        $this->detectUserDuplicates($audit_users);
        uasort($audit_users, static fn($a, $b) => (($b['is_interim'] || $b['dup_interim']) <=> ($a['is_interim'] || $a['dup_interim'])) ?: strcmp($a['fullname'], $b['fullname']));

        $global_hours_chantier = array_fill_keys($months, 0.0);
        $global_hours_fg       = array_fill_keys($months, 0.0);
        $global_hours          = array_fill_keys($months, 0.0);
        $global_hours_valor    = array_fill_keys($months, 0.0);
        $global_faf_ht         = array_fill_keys($months, 0.0);
        $global_faf_items      = array();
        $by_project            = array();

        $sql_t = "SELECT et.fk_user, et.element_date, et.element_duration, COALESCE(p.rowid, 0) AS pid, COALESCE(p.ref, 'SANS-PROJ') AS pref, COALESCE(p.title, 'Sans projet') AS ptitle FROM ".MAIN_DB_PREFIX."element_time et LEFT JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid = et.fk_element LEFT JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid = t.fk_projet WHERE et.elementtype = 'task' AND (p.entity = ".$ent." OR p.rowid IS NULL)".($project_id > 0 ? " AND p.rowid = ".$project_id : "");
        if (($res_t = $this->db->query($sql_t))) {
            while ($ot = $this->db->fetch_object($res_t)) {
                $uid = (int) $ot->fk_user;
                $h   = ((float) $ot->element_duration) / 3600.0;
                $ym  = dol_print_date($this->db->jdate($ot->element_date), '%Y-%m');
                if (isset($audit_users[$uid]) && isset($months_set[$ym])) {
                    $audit_users[$uid]['hours'] += $h;
                    if ($audit_users[$uid]['is_interim']) {
                        $pid   = (int) $ot->pid;
                        $pref  = (string) $ot->pref;
                        $is_fg = $this->parent->isStockFgProjectRef($pref);

                        $global_hours[$ym]       += $h;
                        $global_hours_valor[$ym] += $h * $cout_h;
                        if ($is_fg) {
                            $global_hours_fg[$ym] += $h;
                        } else {
                            $global_hours_chantier[$ym] += $h;
                        }

                        if (!isset($by_project[$pid])) {
                            $by_project[$pid] = array('id' => $pid, 'ref' => $pref, 'titre' => (string) $ot->ptitle, 'is_stock_fg' => $is_fg, 'hours' => array_fill_keys($months, 0.0));
                        }
                        $by_project[$pid]['hours'][$ym] += $h;
                    }
                }
            }
        }

        // 2. Toutes les factures fournisseurs en compte intérimaire (621%) du mois (y compris sans projet)
        $sql_f = "SELECT faf, faf_ref, mois, account_number, total_ht FROM ".MAIN_DB_PREFIX."an_cache_fafdet_task WHERE mois IN (".$in_months.") AND entity = ".$ent;
        if (($res_f = $this->db->query($sql_f))) {
            while ($of = $this->db->fetch_object($res_f)) {
                if (!$this->parent->isInterimAccount((string) $of->account_number)) { continue; }
                $ym = (string) $of->mois; $amt = (float) $of->total_ht; $fid = (int) $of->faf;
                $global_faf_ht[$ym] += $amt;
                if (!isset($global_faf_items[$ym][$fid])) {
                    $global_faf_items[$ym][$fid] = array('id' => $fid, 'ref' => (string) $of->faf_ref, 'ht' => 0.0);
                }
                $global_faf_items[$ym][$fid]['ht'] += $amt;
            }
        }

        uasort($by_project, static fn(array $a, array $b): int => strcmp($a['ref'], $b['ref']));
        return array(
            'months'             => $months,
            'audit_users'        => $audit_users,
            'global_hours'       => $global_hours,
            'global_hours_valor' => $global_hours_valor,
            'global_hours_chantier' => $global_hours_chantier,
            'global_hours_fg'    => $global_hours_fg,
            'global_faf_ht'      => $global_faf_ht,
            'global_faf_items'   => $global_faf_items,
            'by_project'         => $by_project,
            'cout_horaire'       => $cout_h,
            'heures_jour'        => $this->parent->getHeuresParJour(),
            'account_pat'        => getDolGlobalString('ANALYSECHANTIER_COMPTES_INTERIM', '621%'),
        );
    }

}
