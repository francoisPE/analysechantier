<?php
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

class AnalyseChantierDebours extends CommonObject
{
    public $element = 'analysechantier_debours';
    public $table_element = 'an_debours';
    public $ismultientitymanaged = 1;

    public $fields = array(
        'rowid' => array('type' => 'integer', 'label' => 'TechnicalID', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 10),
        'entity'    => array('type' => 'integer', 'label' => 'Entity', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'default' => 1, 'position' => 15),
        'fk_projet' => array('type' => 'integer:Project:projet/class/project.class.php', 'label' => 'Project', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 20),
        'fk_task'   => array('type' => 'integer:Task:projet/class/task.class.php', 'label' => 'Task', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'default' => 0, 'position' => 25),
        'prod_key'  => array('type' => 'varchar(64)', 'label' => 'ProdKey', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 30),
        'amount_ht' => array('type' => 'double(24,8)', 'label' => 'AmountHT', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'default' => 0, 'position' => 35),
        'tms'       => array('type' => 'timestamp', 'label' => 'DateModification', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 40),
    );

    public $rowid;
    public $entity;
    public $fk_projet;
    public $fk_task;
    public $prod_key;
    public $amount_ht;
    public $tms;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function create(User $user, $notrigger = false)
    {
        return $this->createCommon($user, $notrigger);
    }

    public function update(User $user, $notrigger = false)
    {
        return $this->updateCommon($user, $notrigger);
    }

    public function fetch($id, $ref = null)
    {
        return $this->fetchCommon($id, $ref);
    }

    public function fetchAll($sortorder = '', $sortfield = '', $limit = 0, $offset = 0, $filter = '', $filtermode = 'AND')
    {
        global $conf;
        $records = array();
        $sql = "SELECT ".implode(', ', array_keys($this->fields))." FROM ".MAIN_DB_PREFIX.$this->table_element." WHERE entity = ".((int) $conf->entity);
        if (is_array($filter)) {
            foreach ($filter as $k => $v) {
                $sql .= " ".$filtermode." ".$k." = '".$this->db->escape((string) $v)."'";
            }
        }
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $item = new self($this->db);
                $item->setVarsFromFetchObj($obj);
                $records[(int) $item->rowid] = $item;
            }
        }
        return $records;
    }
    /**
     * Retourne les lignes de sous-détail llx_propaldetdet rattachées à une ligne de devis (fk_propaldet)
     * @return stdClass[]
     */
    public function fetchSubLinesByPropalDet(int $propaldet_id): array
    {
        $rows = array();
        if ($propaldet_id <= 0) {
            return $rows;
        }

        $sql = "SELECT rowid, fk_propaldet, fk_product, label, description, qty, fk_unit, subprice, vat_rate, ";
        $sql .= "total_wotax, total_vat, total_fulltax, totalqty, totaltotal_wotax, position, special_code, product_type, ratio ";
        $sql .= "FROM ".MAIN_DB_PREFIX."propaldetdet WHERE fk_propaldet = ".$propaldet_id." ORDER BY position ASC, rowid ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $rows[] = $obj;
            }
        }
        return $rows;
    }

    /**
     * Résout le libellé normalisé (Ref - Label) d'un produit avec mise en cache statique et traduction
     */
    public function resolveProductLabel(int $fk_product): string
    {
        global $langs;
        if ($fk_product <= 0) {
            $langs->load('analysechantier@analysechantier');
            return $langs->trans('PurchasesWithoutProduct');
        }
        static $cache = array();
        if (!isset($cache[$fk_product])) {
            $prod = new Product($this->db);
            $cache[$fk_product] = ($prod->fetch($fk_product) > 0) ? trim($prod->ref.' - '.$prod->label) : 'Produit #'.$fk_product;
        }
        return $cache[$fk_product];
    }

    /**
     * Extrait la somme des totaltotal_wotax par tâche et par fk_product depuis les devis signés/facturés du projet
     * @return array{by_task: array<int, array<string, float>>, catalog: array<string, string>}
     */
    public function getProjectBudgetFromPropalDetDet(int $project_id, int $nb_project_tasks = 0, ?int $unique_task_id = null): array
    {
        $by_task = array();
        $catalog = array();

        $proj = new Project($this->db);
        if ($proj->fetch($project_id) <= 0) {
            return array('by_task' => $by_task, 'catalog' => $catalog);
        }
        $proj_socid = (int) $proj->socid;

        $propal_ids = $proj->get_Element_List('propal', 'propal');
        if (!is_array($propal_ids)) {
            return array('by_task' => $by_task, 'catalog' => $catalog);
        }

        foreach ($propal_ids as $pid_prop) {
            $propal = new Propal($this->db);
            if ($propal->fetch((int) $pid_prop) <= 0) {
                continue;
            }
            if ($proj_socid > 0 && (int) $propal->socid !== $proj_socid) {
                continue;
            }
            if (!in_array((int) $propal->statut, array(Propal::STATUS_SIGNED, Propal::STATUS_BILLED), true)) {
                continue;
            }

            $propal->fetch_lines();
            if (!is_array($propal->lines)) {
                continue;
            }

            foreach ($propal->lines as $pl) {
                $ptype = (int) $pl->product_type;
                if (!in_array($ptype, array(0, 1), true)) {
                    continue;
                }

                $pl->fetch_optionals();
                $tid = (int) ($pl->array_options['options_linktask'] ?? 0);
                if ($tid === 0) {
                    $tid = ($nb_project_tasks === 1 && $unique_task_id !== null) ? $unique_task_id : -1;
                }

                $sublines = $this->fetchSubLinesByPropalDet((int) $pl->id);
                foreach ($sublines as $sub) {
                    $sub_ptype = (int) ($sub->product_type ?? 0);
                    if (!in_array($sub_ptype, array(0, 1), true)) {
                        continue;
                    }
                    $fk_prod = (int) ($sub->fk_product ?? 0);
                    $pkey    = ($fk_prod > 0) ? 'P_'.$fk_prod : 'P_LIBRE';
                    $plabel  = $this->resolveProductLabel($fk_prod);
                    $amount  = (float) ($sub->totaltotal_wotax ?? 0.0);

                    if (!isset($catalog[$pkey])) {
                        $catalog[$pkey] = $plabel;
                    }
                    if (!isset($by_task[$tid][$pkey])) {
                        $by_task[$tid][$pkey] = 0.0;
                    }
                    $by_task[$tid][$pkey] += $amount;
                }
            }
        }

        return array('by_task' => $by_task, 'catalog' => $catalog);
    }
}
