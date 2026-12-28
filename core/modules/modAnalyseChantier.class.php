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

        $this->const = array(
            array('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF', 'chaine', '704002%', 'Préfixes des comptes de cotraitance FAF', 0),
            array('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC', 'chaine', '704001%', 'Préfixes des comptes de cotraitance FAC', 0),
            array('ANALYSECHANTIER_COMPTES_PENALITE', 'chaine', '70473%', 'Préfixes des comptes de pénalités', 0),
            array('ANALYSECHANTIER_COMPTES_CIE', 'chaine', '70471%', 'Préfixes des comptes CIE', 0),
            array('ANALYSECHANTIER_COMPTES_REVISION', 'chaine', '70472%', 'Préfixes des comptes de révision de prix', 0),
            array('ANALYSECHANTIER_COMPTES_RG', 'chaine', '4117%', 'Préfixes des comptes de retenue de garantie', 0),
            array('ANALYSECHANTIER_SEUIL_ECART', 'chaine', '0.01', 'Seuil de tolérance d\'écart en euros HT', 0),
            array('ANALYSECHANTIER_COUTHORAIREMOYEN', 'chaine', '45', 'Coût horaire moyen de main-d\'œuvre (€ HT/h)', 0),
            array('ANALYSECHANTIER_HEURE_JOUR', 'chaine', '7', 'Nombre d\'heures travaillées par jour', 0),
        );

        // Permissions du module Analyse Chantier
        $this->rights = array();
        $r = 0;

        $this->rights[$r][0] = 500101;
        $this->rights[$r][1] = 'PermissionMenuRead';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'menu';
        $this->rights[$r][5] = 'read';
        $r++;

        $this->rights[$r][0] = 500102;
        $this->rights[$r][1] = 'PermissionProjectRead';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'project';
        $this->rights[$r][5] = 'read';
        $r++;

        $this->rights[$r][0] = 500103;
        $this->rights[$r][1] = 'PermissionProjectWrite';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'project';
        $this->rights[$r][5] = 'write';
        $r++;

        // Onglets ajoutés dans la Fiche Projet
        $this->tabs = array(
            'project:+chantier_recap:RecapChantier:analysechantier@analysechantier:$user->hasRight("analysechantier", "project", "read"):/analysechantier/tabs/chantier_recap.php?id=__ID__',
            'project:+liens_marche:LiensDevisOsFac:analysechantier@analysechantier:$user->hasRight("analysechantier", "project", "read"):/analysechantier/tabs/liens_marche.php?id=__ID__',
            'project:+devis_taches:DevisEtTaches:analysechantier@analysechantier:$user->hasRight("analysechantier", "project", "read"):/analysechantier/tabs/devis_taches.php?id=__ID__',
            'project:+faf_taches:AchatsEtTaches:analysechantier@analysechantier:$user->hasRight("analysechantier", "project", "read"):/analysechantier/tabs/faf_taches.php?id=__ID__',
        );

        $this->dictionaries = array();
        $this->boxes        = array();
        $this->cronjobs     = array();

        // Menus du module Analyse Chantier
        $this->menu = array();
        $r = 0;

        // Menu principal (Top menu)
        $this->menu[$r] = array(
            'fk_menu'   => '',
            'type'      => 'top',
            'titre'     => 'AnalyseChantier',
            'prefix'    => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => '',
            'url'       => '/analysechantier/tabs/index.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->hasRight("analysechantier", "menu", "read")',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        // Sous-menu gauche 1 : Suivi Mensuel Glissant
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'SuiviMensuel',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_index',
            'url'       => '/analysechantier/tabs/index.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->hasRight("analysechantier", "menu", "read")',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        // Sous-menu gauche 2 : Orphelins (Hors devis / Sans tâche)
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'OrphelinsHorsDevis',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_orphelins',
            'url'       => '/analysechantier/tabs/orphelins.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->hasRight("analysechantier", "menu", "read")',
            'target'    => '',
            'user'      => 2,
        );
        $r++;

        // Sous-menu gauche 3 : Contrôle Compta
        $this->menu[$r] = array(
            'fk_menu'   => 'fk_mainmenu=analysechantier',
            'type'      => 'left',
            'titre'     => 'ControleCompta',
            'mainmenu'  => 'analysechantier',
            'leftmenu'  => 'analysechantier_controle',
            'url'       => '/analysechantier/tabs/controle.php',
            'langs'     => 'analysechantier@analysechantier',
            'position'  => 1000 + $r,
            'enabled'   => 'isModEnabled("analysechantier")',
            'perms'     => '$user->hasRight("analysechantier", "menu", "read")',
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
