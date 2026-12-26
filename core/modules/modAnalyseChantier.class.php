<?php
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modAnalyseChantier extends DolibarrModules
{
    public function __construct($db)
    {
        global $langs, $conf;

        $this->db              = $db;
        $this->numero          = 500100;
        $this->rights_class    = 'analysechantier';
        $this->family          = 'financial';
        $this->module_position = '90';
        $this->name            = preg_replace('/^mod/i', '', static::class);
        $this->description     = 'Analyse financière, contrôle comptable, ventilation des devis/achats et reste à faire par chantier';
        $this->descriptionlong = 'Suivi glissant par chantier et par tâche, isolation des comptes spéciaux (Cotraitance, Pénalités, CIE, Révision, RG), contrôle de cohérence comptable et suivi du reste à faire.';
        $this->editor_name     = 'Custom';
        $this->editor_url      = '';
        $this->version         = '2.0.0';
        $this->const_name      = 'MAIN_MODULE_'.strtoupper($this->name);
        $this->picto           = 'bill';

        $this->module_parts = array(
            'triggers'          => 0,
            'login'             => 0,
            'substitutions'     => 0,
            'menus'             => 0,
            'tpl'               => 0,
            'barcode'           => 0,
            'models'            => 0,
            'printing'          => 0,
            'theme'             => 0,
            'css'               => array(),
            'js'                => array(),
            'hooks'             => array(),
            'moduleforexternal' => 0,
        );

        $this->dirs            = array('/analysechantier/temp');
        $this->config_page_url = array('setup.php@analysechantier');

        $this->hidden                  = false;
        $this->depends                 = array('modFacture', 'modFournisseur', 'modProjet', 'modPropale');
        $this->requiredby              = array();
        $this->conflictwith            = array();
        $this->langfiles               = array('analysechantier@analysechantier');
        $this->phpmin                  = array(8, 2);
        $this->need_dolibarr_version   = array(21, 0);
        $this->warnings_activation     = array();
        $this->warnings_activation_ext = array();

        // Constantes par défaut (% en fin = inclut les sous-comptes)
        $this->const = array(
            0 => array('ANALYSECHANTIER_SEUIL_ECART', 'chaine', '0.01', 'Seuil de tolérance écart (€ HT)', 0, 'current', 1),
            1 => array('ANALYSECHANTIER_COMPTES_COTRAITANCE', 'chaine', '704001%', 'Comptes Cotraitance FAF (% = sous-comptes)', 0, 'current', 1),
            2 => array('ANALYSECHANTIER_COMPTES_PENALITE', 'chaine', '70473%', 'Comptes Pénalités FAC (% = sous-comptes)', 0, 'current', 1),
            3 => array('ANALYSECHANTIER_COMPTES_CIE', 'chaine', '70471%', 'Comptes CIE (% = sous-comptes)', 0, 'current', 1),
            4 => array('ANALYSECHANTIER_COMPTES_REVISION', 'chaine', '70472%', 'Comptes Révision de prix FAC (% = sous-comptes)', 0, 'current', 1),
            5 => array('ANALYSECHANTIER_COMPTES_RG', 'chaine', '4117%', 'Comptes Retenue de Garantie (% = sous-comptes)', 0, 'current', 1),
        );

        // Onglets ajoutés dans la Fiche Projet
        $this->tabs = array(
            'project:+projet_recap:Récap Achats & RAF:analysechantier@analysechantier:$user->rights->fournisseur->facture->lire:/analysechantier/tabs/projet_recap.php?id=__ID__',
            'project:+devis_taches:Devis & Tâches:analysechantier@analysechantier:$user->rights->propal->lire:/analysechantier/tabs/devis_taches.php?id=__ID__',
            'project:+faf_taches:Achats & Tâches:analysechantier@analysechantier:$user->rights->fournisseur->facture->lire:/analysechantier/tabs/faf_taches.php?id=__ID__',
        );

        $this->dictionaries = array();
        $this->boxes        = array();
        $this->cronjobs     = array();

        // Permissions
        $this->rights = array();
        $r = 0;
        $this->rights[$r][0] = $this->numero + 1;
        $this->rights[$r][1] = 'Lire les analyses de chantier';
        $this->rights[$r][3] = 1;
        $this->rights[$r][4] = 'lire';
        $r++;

        // Menus
        $this->menu = array();
        $r = 0;

        $this->menu[$r] = array(
            'fk_menu'   => '',
            'type'      => 'top',
            'titre'     => 'Analyse Chantier',
            'prefix'    => img_picto('', $this->picto, 'class="paddingright pictofixedwidth valignmiddle"'),
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => '',
            'url'       => '/analysechantier/tabs/index.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->rights->facture->lire',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'Suivi Mensuel',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_report',
            'url'       => '/analysechantier/tabs/index.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->rights->facture->lire',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'Orphelins (Hors devis)',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_orphelins',
            'url'       => '/analysechantier/tabs/orphelins.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->rights->facture->lire',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'Contrôle Compta',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_controle',
            'url'       => '/analysechantier/tabs/controle.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->rights->facture->lire',
            'target'    => '',
            'user'      => 2,
        );
        $r++;
    }

    public function init($options = '')
    {
        global $conf;

        $sql = array();

        require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
        $extrafields = new ExtraFields($this->db);

        foreach (array('propaldet', 'facturedet', 'facture_fourn_det') as $elementtype) {
            $extrafields->addExtraField(
                'linktask',
                'Tâche chantier liée',
                'int',
                100,
                11,
                $elementtype,
                0,
                0,
                '',
                '',
                0,
                '',
                0,
                '',
                '',
                $conf->entity,
                'analysechantier@analysechantier',
                '1'
            );
        }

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
