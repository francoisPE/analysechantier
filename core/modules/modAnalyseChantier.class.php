<?php
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modAnalyseChantier extends DolibarrModules
{
    public function __construct($db)
    {
        global $langs, $conf;
        $this->db = $db;

        $this->numero = 500100;
        $this->rights_class = 'analysechantier';
        $this->family = "financial";
        $this->module_position = '90';
        $this->name = preg_replace('/^mod/i', '', get_class($this));
        $this->description = "Analyse mensuelle des factures clients (fac) et fournisseurs (faf) par chantier et tâche";
        $this->version = '1.0.0';
        $this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
        $this->picto = 'bill';

        $this->module_parts = array(
            'hooks' => array('projectcard', 'propalcard', 'invoicecard', 'invoicesuppliercard'),
            'js' => array('/analysechantier/js/analysechantier.js.php')
        );

        $this->dirs = array("/analysechantier/temp");
        $this->config_page_url = array("setup.php@analysechantier");
        $this->depends = array('modFacture', 'modFournisseur', 'modProjet', 'modPropale');
        $this->langfiles = array("analysechantier@analysechantier");
        $this->const = array();

        // 1. ONGLETS DANS LA FICHE PROJET
        $this->tabs = array(
            'project:+analysechantier:Analyse Chantier:analysechantier@analysechantier:$user->rights->facture->lire:/analysechantier/tabs/index.php?id=__ID__',
            'project:+devistaches:Devis & Tâches:analysechantier@analysechantier:$user->rights->propal->creer:/analysechantier/tabs/devis_taches.php?id=__ID__',
            'project:+faftaches:Achats & Tâches:analysechantier@analysechantier:$user->rights->fournisseur->facture->creer:/analysechantier/tabs/faf_taches.php?id=__ID__'
            'project:+projet_recap:Récap Achats & RAF:analysechantier@analysechantier:$user->rights->fournisseur->facture->lire:/analysechantier/tabs/projet_recap.php?id=__ID__'
        );

        // 2. MENUS DANS LA SECTION FACTURATION
        $this->menu = array();
        $r = 0;

        $this->menu[$r] = array(
            'fk_menu'  => 'fk_mainmenu=billing',
            'type'     => 'left',
            'titre'    => 'Analyse Chantier',
            'mainmenu' => 'billing',
            'leftmenu' => 'analysechantier_main',
            'url'      => '/analysechantier/tabs/index.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 100,
            'enabled'  => '$conf->analysechantier->enabled',
            'perms'    => '$user->rights->facture->lire',
            'target'   => '',
            'user'     => 2
        );
        $r++;

        $this->menu[$r] = array(
            'fk_menu'  => 'fk_mainmenu=billing,fk_leftmenu=analysechantier_main',
            'type'     => 'left',
            'titre'    => 'Suivi Mensuel',
            'mainmenu' => 'billing',
            'leftmenu' => 'analysechantier_report',
            'url'      => '/analysechantier/tabs/index.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 101,
            'enabled'  => '$conf->analysechantier->enabled',
            'perms'    => '$user->rights->facture->lire',
            'target'   => '',
            'user'     => 2
        );
        $r++;

        $this->menu[$r] = array(
            'fk_menu'  => 'fk_mainmenu=billing,fk_leftmenu=analysechantier_main',
            'type'     => 'left',
            'titre'    => 'Orphelins (Hors devis)',
            'mainmenu' => 'billing',
            'leftmenu' => 'analysechantier_orphelins',
            'url'      => '/analysechantier/tabs/orphelins.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 102,
            'enabled'  => '$conf->analysechantier->enabled',
            'perms'    => '$user->rights->facture->creer',
            'target'   => '',
            'user'     => 2
        );
        $r++;
        $this->menu[$r] = array(
            'fk_menu'  => 'fk_mainmenu=billing,fk_leftmenu=analysechantier_main',
            'type'     => 'left',
            'titre'    => 'Contrôle Compta',
            'mainmenu' => 'billing',
            'leftmenu' => 'analysechantier_controle',
            'url'      => '/analysechantier/tabs/controle.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 103,
            'enabled'  => '$conf->analysechantier->enabled',
            'perms'    => '$user->rights->facture->lire',
            'target'   => '',
            'user'     => 2
        );
        $r++;
    }

    public function init($options = '')
    {
        global $conf;
        $sql = array();

        // Creation des constantes uniquement si absentes (preserve les reglages lors d'une reactivation)
        if (getDolGlobalString('MAIN_TASK_COUTHORAIREMOYEN') === '') {
            dolibarr_set_const($this->db, 'MAIN_TASK_COUTHORAIREMOYEN', '30', 'chaine', 0, 'Coût horaire moyen main-d\'œuvre (€ HT/h)', $conf->entity);
        }
        if (getDolGlobalString('MAIN_TASK_HEURE_JOUR') === '') {
            dolibarr_set_const($this->db, 'MAIN_TASK_HEURE_JOUR', '7', 'chaine', 0, 'Nombre d\'heures par journée travaillée', $conf->entity);
        }

        require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
        $extrafields = new ExtraFields($this->db);

        // 1. Extrafield linktask sur propaldet
        $param_propal = array(
            'options' => array(
                'projet_task:label:rowid::(fk_projet:IN:$SEL$ DISTINCT p.fk_projet FROM '.MAIN_DB_PREFIX.'propal as p INNER JOIN '.MAIN_DB_PREFIX.'propaldet as pd ON pd.fk_propal = p.rowid WHERE pd.rowid=$ID$)::::label' => null
            )
        );
        $extrafields->addExtraField(
            'linktask', 'Tache liée', 'sellist', 100, '', 'propaldet',
            0, 0, '', $param_propal, 1, '', 1, '', '', '',
            'analysechantier@analysechantier', '$conf->analysechantier->enabled'
        );

        // 2. Extrafield linktask sur facturedet
        $param_facture = array(
            'options' => array(
                'projet_task:label:rowid::(fk_projet:IN:$SEL$ DISTINCT f.fk_projet FROM '.MAIN_DB_PREFIX.'facture as f INNER JOIN '.MAIN_DB_PREFIX.'facturedet as fd ON fd.fk_facture = f.rowid WHERE fd.rowid=$ID$)::::label' => null
            )
        );
        $extrafields->addExtraField(
            'linktask', 'Tache liée', 'sellist', 100, '', 'facturedet',
            0, 0, '', $param_facture, 1, '', 1, '', '', '',
            'analysechantier@analysechantier', '$conf->analysechantier->enabled'
        );

        // 3. Extrafield linktask sur facture_fourn_det
        $param_faf = array(
            'options' => array(
                'projet_task:label:rowid::(fk_projet:IN:$SEL$ DISTINCT ff.fk_projet FROM '.MAIN_DB_PREFIX.'facture_fourn as ff INNER JOIN '.MAIN_DB_PREFIX.'facture_fourn_det as ffd ON ffd.fk_facture_fourn = ff.rowid WHERE ffd.rowid=$ID$)::::label' => null
            )
        );
        $extrafields->addExtraField(
            'linktask', 'Tache liée', 'sellist', 100, '', 'facture_fourn_det',
            0, 0, '', $param_faf, 1, '', 1, '', '', '',
            'analysechantier@analysechantier', '$conf->analysechantier->enabled'
        );

        // 4. Chargement des index et vues SQL
        $result = $this->_load_tables('/analysechantier/sql/');
        if ($result < 0) {
            return -1;
        }

        return $this->_init($sql, $options);
    }

    public function remove($options = '')
    {
        $sql = array();
        return $this->_remove($sql, $options);
    }
}
