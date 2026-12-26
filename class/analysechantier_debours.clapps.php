 array('type' => 'integer', 'label' => 'TechnicalID', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 10),
        'entity'    => array('type' => 'integer', 'label' => 'Entity', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'default' => 1, 'position' => 15),
        'fk_projet' => array('type' => 'integer:Project:projet/class/project.class.php', 'label' => 'Project', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 20),
        'fk_task'   => array('type' => 'integer:Task:projet/class/task.class.php', 'label' => 'Task', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'default' => 0, 'position' => 25),
        'prod_key'  => array('type' => 'varchar(64)', 'label' => 'ProdKey', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'position' => 30),
        'amount_ht' => array('type' => 'double(24,8)', 'label' => 'AmountHT', 'enabled' => 1, 'visible' => 1, 'notnull' => 1, 'default' => 0, 'position' => 35),
        'tms'       => array('type' => 'timestamp', 'label' => 'DateModification', 'enabled' => 1, 'visible' => -1, 'notnull' => 1, 'position' => 40),
    );

    public $rowid; public $entity; public $fk_projet; public $fk_task; public $prod_key; public $amount_ht; public $tms;

    public function __construct($db) { $this->db = $db; }
    public function create(User $user, $notrigger = false) { return $this->createCommon($user, $notrigger); }
    public function update(User $user, $notrigger = false) { return $this->updateCommon($user, $notrigger); }
    public function fetch($id, $ref = null) { return $this->fetchCommon($id, $ref); }

    public function fetchAll($sortorder = '', $sortfield = '', $limit = 0, $offset = 0, $filter = '', $filtermode = 'AND')
    {
        global $conf;
        $records = array();
        $sql = "SELECT ".implode(', ', array_keys($this->fields))." FROM ".MAIN_DB_PREFIX.$this->table_element." WHERE entity = ".((int) $conf->entity);
        if (is_array($filter)) { foreach ($filter as $k => $v) { $sql .= " ".$filtermode." ".$k." = '".$this->db->escape($v)."'"; } }
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $item = new self($this->db); $item->setVarsFromFetchObj($obj); $records[(int) $item->rowid] = $item;
            }
        }
        return $records;
    }
}
