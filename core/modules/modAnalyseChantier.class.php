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
            array('ANALYSECHANTIER_COMPTES_INTERIM', 'chaine', '621%', 'Préfixes des comptes intérimaires', 0),
            array('ANALYSECHANTIER_SEUIL_ECART', 'chaine', '0.10', 'Seuil de tolérance d\'écart en euros HT', 0),
            array('ANALYSECHANTIER_COUTHORAIREMOYEN', 'chaine', '30', 'Coût horaire moyen de main-d\'œuvre (€ HT/h)', 0),
            array('ANALYSECHANTIER_HEURE_JOUR', 'chaine', '7.8', 'Nombre d\'heures travaillées par jour', 0),
            array('ANALYSECHANTIER_REF_STOCK_FG', 'chaine', '0 %', 'Chaîne de référence des projets Stock / Dépôt', 0)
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
            'project:+devis_tache_st:TabDevisTachesSt:analysechantier@analysechantier:$user->hasRight("analysechantier", "project", "read"):/analysechantier/tabs/devis_tache_st.php?id=__ID__',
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

        //sstraitance
        $this->menu[$r++] = array(
            'fk_menu'  => 'fk_mainmenu=analysechantier',
            'type'     => 'left',
            'titre'    => 'MenuServicesSt',
            'mainmenu' => 'analysechantier',
            'leftmenu' => 'analysechantier_services_st',
            'url'      => '/analysechantier/tabs/services_st.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 150,
            'enabled'  => 'isModEnabled("analysechantier") && isModEnabled("service")',
            'perms'    => '$user->hasRight("analysechantier", "menu", "read")',
            'target'   => '',
            'user'     => 2,
        );
        $r++;
        // Frais généraux (Produits et Services)
        $this->menu[$r++] = array(
            'fk_menu'  => 'fk_mainmenu=analysechantier',
            'type'     => 'left',
            'titre'    => 'MenuFraisGeneraux',
            'mainmenu' => 'analysechantier',
            'leftmenu' => 'analysechantier_frais_generaux',
            'url'      => '/analysechantier/tabs/frais_generaux.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 155,
            'enabled'  => 'isModEnabled("analysechantier") && (isModEnabled("product") || isModEnabled("service"))',
            'perms'    => '$user->hasRight("analysechantier", "menu", "read")',
            'target'   => '',
            'user'     => 2,
        );
        $r++;
        // Vérification Intérimaires
        $this->menu[$r++] = array(
            'fk_menu'  => 'fk_mainmenu=analysechantier',
            'type'     => 'left',
            'titre'    => 'Vérif. Intérimaires',
            'mainmenu' => 'analysechantier',
            'leftmenu' => 'analysechantier_verif_interimaire',
            'url'      => '/analysechantier/tabs/verif_interimaire.php',
            'langs'    => 'analysechantier@analysechantier',
            'position' => 160,
            'enabled'  => 'isModEnabled("analysechantier")',
            'perms'    => '$user->hasRight("analysechantier", "menu", "read")',
            'target'   => '',
            'user'     => 2,
        );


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

        // 1. Extrafield booléen "soustraitance" sur les produits (product)
        $extrafields->addExtraField(
            'soustraitance',
            'Produit de sous-traitance',
            'boolean',
            100,
            '',
            'product',
            0,
            0,
            '',
            '',
            1,
            '',
            1,
            '',
            '',
            $conf->entity,
            'analysechantier@analysechantier',
            '1'
        );

        $sellist_params = array(
            'options' => array(
                'product as prod LEFT JOIN '.MAIN_DB_PREFIX.'product_extrafields as pe ON pe.fk_object = prod.rowid:ref|label:prod.rowid::(pe.soustraitance:=:1)' => null,
            ),
        );

        foreach (array('propaldet', 'facturedet') as $elementtype) {
            $extrafields->addExtraField(
                'linksoustraitance',
                'Sous Traitance =',
                'sellist',
                105,
                '',
                $elementtype,
                0,
                0,
                '',
                $sellist_params,
                1,
                '',
                1,
                '',
                '',
                $conf->entity,
                'analysechantier@analysechantier',
                '1'
            );
        }
        // Extrafield booléen "fraisgeneraux" sur les produits et services (product)
        $extrafields->addExtraField(
            'fraisgeneraux',
            'Frais généraux',
            'boolean',
            101,
            '',
            'product',
            0,
            0,
            '',
            '',
            1,
            '',
            1,
            '',
            '',
            $conf->entity,
            'analysechantier@analysechantier',
            '1'
        );

        $extrafields->addExtraField(
            'interimaire',                  // Code attribut (llx_user_extrafields.interimaire)
            'Intérimaire',                  // Libellé affiché sur la fiche utilisateur
            'boolean',                      // Type case à cocher
            100,                            // Position
            '',                             // Taille
            'user',                         // Élément cible : Utilisateur (llx_user)
            0,                              // Unique
            0,                              // Obligatoire
            '0',                            // Valeur par défaut
            '',                             // Paramètres
            1,                              // Toujours modifiable
            '',                             // Droits lecture
            '1',                            // Visibilité (liste + fiche)
            'Cochez si ce salarié est intérimaire (ses heures seront exclues de la MO interne au profit des factures 621).'
        );

        $result = $this->_load_tables('/analysechantier/sql/');
        if ($result < 0) {
            return -1;
        }
        $cache_errors = $this->installCacheAndTriggers();
        if (!empty($cache_errors)) {
            $this->error = implode(' | ', $cache_errors);
            return -1;
        }
        return $this->_init($sql, $options);
    }

    public function remove($options = '')
    {
        $sql = array();
        $this->removeCacheAndTriggers();

        return $this->_remove($sql, $options);
    }
    /**
     * Crée les tables de cache matérialisées, leurs index, les triggers MariaDB d'invalidation
     * (INSERT / UPDATE / DELETE / element_element) et peuple le cache initial.
     *
     * @return array<int, string> Liste des erreurs éventuelles (vide si succès)
     */
    public function installCacheAndTriggers(): array
    {
        $p = MAIN_DB_PREFIX;
        $errors = array();

        // 0. Recharge les définitions des vues SQL (y compris lors d'un clic sur le bouton de maintenance)
        $res_views = $this->_load_tables('/analysechantier/sql/');
        if ($res_views < 0) {
            $errors[] = "Erreur lors du chargement des fichiers SQL/vues : ".$this->db->lasterror();
        }

        // 1. Table de suivi des projets modifiés
        if (!$this->db->query(
            "CREATE TABLE IF NOT EXISTS ".$p."an_cache_dirty ("
            ."projet_id INT NOT NULL PRIMARY KEY, "
            ."updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP"
            .") ENGINE=InnoDB",
            0
        )) {
            $errors[] = "Erreur création an_cache_dirty : ".$this->db->lasterror();
        }

        // 2. Recréation propre des tables matérialisées depuis les vues
        $this->db->query("DROP TABLE IF EXISTS ".$p."an_cache_facdet_task", 1);
        if (!$this->db->query("CREATE TABLE ".$p."an_cache_facdet_task AS SELECT * FROM ".$p."an_facdet_task", 0)) {
            $errors[] = "Erreur création an_cache_facdet_task : ".$this->db->lasterror();
        } else {
            $this->db->query(
                "ALTER TABLE ".$p."an_cache_facdet_task "
                ."ADD INDEX idx_an_cfac_proj_mois (entity, projet, mois), "
                ."ADD INDEX idx_an_cfac_statut (entity, statut_lien, projet), "
                ."ADD INDEX idx_an_cfac_facdet (facdet)",
                1
            );
        }

        $this->db->query("DROP TABLE IF EXISTS ".$p."an_cache_fafdet_task", 1);
        if (!$this->db->query("CREATE TABLE ".$p."an_cache_fafdet_task AS SELECT * FROM ".$p."an_fafdet_task", 0)) {
            $errors[] = "Erreur création an_cache_fafdet_task : ".$this->db->lasterror();
        } else {
            $this->db->query(
                "ALTER TABLE ".$p."an_cache_fafdet_task "
                ."ADD INDEX idx_an_cfaf_proj_mois (entity, projet, mois), "
                ."ADD INDEX idx_an_cfaf_statut (entity, statut_lien, projet), "
                ."ADD INDEX idx_an_cfaf_fafdet (fafdet)",
                1
            );
        }

        $dirty = $p."an_cache_dirty";
        $markFacDirty = static function (string $facIdExpr) use ($p, $dirty): string {
            return "INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture WHERE rowid = ".$facIdExpr."; "
                ."INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(pr.fk_projet, 0) FROM ".$p."element_element ee INNER JOIN ".$p."propal pr ON pr.rowid = ee.fk_source WHERE ee.sourcetype = 'propal' AND ee.targettype = 'facture' AND ee.fk_target = ".$facIdExpr."; "
                ."INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(co.fk_projet, 0) FROM ".$p."element_element ee INNER JOIN ".$p."commande co ON co.rowid = ee.fk_source WHERE ee.sourcetype = 'commande' AND ee.targettype = 'facture' AND ee.fk_target = ".$facIdExpr."; ";
        };

        $markFafDirty = static function (string $fafIdExpr) use ($p, $dirty): string {
            return "INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture_fourn WHERE rowid = ".$fafIdExpr."; "
                ."INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(cf.fk_projet, 0) FROM ".$p."element_element ee INNER JOIN ".$p."commande_fournisseur cf ON cf.rowid = ee.fk_source WHERE ee.sourcetype = 'order_supplier' AND ee.targettype = 'invoice_supplier' AND ee.fk_target = ".$fafIdExpr."; ";
        };
        $triggers = array(
            // Factures clients
            'trg_an_fac_ai' => "CREATE TRIGGER trg_an_fac_ai AFTER INSERT ON ".$p."facture FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(NEW.fk_projet, 0)); ".$markFacDirty("NEW.rowid")."END",
            'trg_an_fac_au' => "CREATE TRIGGER trg_an_fac_au AFTER UPDATE ON ".$p."facture FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(OLD.fk_projet, 0)); INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(NEW.fk_projet, 0)); ".$markFacDirty("NEW.rowid")."END",
            'trg_an_fac_ad' => "CREATE TRIGGER trg_an_fac_ad AFTER DELETE ON ".$p."facture FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(OLD.fk_projet, 0)); INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (0); END",

            // Lignes et extrafields factures clients
            'trg_an_facdet_ai' => "CREATE TRIGGER trg_an_facdet_ai AFTER INSERT ON ".$p."facturedet FOR EACH ROW BEGIN ".$markFacDirty("NEW.fk_facture")."END",
            'trg_an_facdet_au' => "CREATE TRIGGER trg_an_facdet_au AFTER UPDATE ON ".$p."facturedet FOR EACH ROW BEGIN ".$markFacDirty("NEW.fk_facture")."END",
            'trg_an_facdet_ad' => "CREATE TRIGGER trg_an_facdet_ad AFTER DELETE ON ".$p."facturedet FOR EACH ROW BEGIN ".$markFacDirty("OLD.fk_facture")."END",
            'trg_an_facdet_ext_ai' => "CREATE TRIGGER trg_an_facdet_ext_ai AFTER INSERT ON ".$p."facturedet_extrafields FOR EACH ROW BEGIN ".$markFacDirty("(SELECT fk_facture FROM ".$p."facturedet WHERE rowid = NEW.fk_object LIMIT 1)")."END",
            'trg_an_facdet_ext_au' => "CREATE TRIGGER trg_an_facdet_ext_au AFTER UPDATE ON ".$p."facturedet_extrafields FOR EACH ROW BEGIN ".$markFacDirty("(SELECT fk_facture FROM ".$p."facturedet WHERE rowid = NEW.fk_object LIMIT 1)")."END",
            'trg_an_facdet_ext_ad' => "CREATE TRIGGER trg_an_facdet_ext_ad AFTER DELETE ON ".$p."facturedet_extrafields FOR EACH ROW BEGIN ".$markFacDirty("(SELECT fk_facture FROM ".$p."facturedet WHERE rowid = OLD.fk_object LIMIT 1)")."END",

            // Factures fournisseurs
            'trg_an_faf_ai' => "CREATE TRIGGER trg_an_faf_ai AFTER INSERT ON ".$p."facture_fourn FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(NEW.fk_projet, 0)); ".$markFafDirty("NEW.rowid")."END",
            'trg_an_faf_au' => "CREATE TRIGGER trg_an_faf_au AFTER UPDATE ON ".$p."facture_fourn FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(OLD.fk_projet, 0)); INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(NEW.fk_projet, 0)); ".$markFafDirty("NEW.rowid")."END",
            'trg_an_faf_ad' => "CREATE TRIGGER trg_an_faf_ad AFTER DELETE ON ".$p."facture_fourn FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (COALESCE(OLD.fk_projet, 0)); INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (0); END",

            // Lignes et extrafields factures fournisseurs
            'trg_an_fafdet_ai' => "CREATE TRIGGER trg_an_fafdet_ai AFTER INSERT ON ".$p."facture_fourn_det FOR EACH ROW BEGIN ".$markFafDirty("NEW.fk_facture_fourn")."END",
            'trg_an_fafdet_au' => "CREATE TRIGGER trg_an_fafdet_au AFTER UPDATE ON ".$p."facture_fourn_det FOR EACH ROW BEGIN ".$markFafDirty("NEW.fk_facture_fourn")."END",
            'trg_an_fafdet_ad' => "CREATE TRIGGER trg_an_fafdet_ad AFTER DELETE ON ".$p."facture_fourn_det FOR EACH ROW BEGIN ".$markFafDirty("OLD.fk_facture_fourn")."END",
            'trg_an_fafdet_ext_ai' => "CREATE TRIGGER trg_an_fafdet_ext_ai AFTER INSERT ON ".$p."facture_fourn_det_extrafields FOR EACH ROW BEGIN ".$markFafDirty("(SELECT fk_facture_fourn FROM ".$p."facture_fourn_det WHERE rowid = NEW.fk_object LIMIT 1)")."END",
            'trg_an_fafdet_ext_au' => "CREATE TRIGGER trg_an_fafdet_ext_au AFTER UPDATE ON ".$p."facture_fourn_det_extrafields FOR EACH ROW BEGIN ".$markFafDirty("(SELECT fk_facture_fourn FROM ".$p."facture_fourn_det WHERE rowid = NEW.fk_object LIMIT 1)")."END",
            'trg_an_fafdet_ext_ad' => "CREATE TRIGGER trg_an_fafdet_ext_ad AFTER DELETE ON ".$p."facture_fourn_det_extrafields FOR EACH ROW BEGIN ".$markFafDirty("(SELECT fk_facture_fourn FROM ".$p."facture_fourn_det WHERE rowid = OLD.fk_object LIMIT 1)")."END",

            // Extrafields devis & Tâches projet
            'trg_an_propdet_ext_ai' => "CREATE TRIGGER trg_an_propdet_ext_ai AFTER INSERT ON ".$p."propaldet_extrafields FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(pr.fk_projet, 0) FROM ".$p."propaldet pd INNER JOIN ".$p."propal pr ON pr.rowid = pd.fk_propal WHERE pd.rowid = NEW.fk_object; END",
            'trg_an_propdet_ext_au' => "CREATE TRIGGER trg_an_propdet_ext_au AFTER UPDATE ON ".$p."propaldet_extrafields FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(pr.fk_projet, 0) FROM ".$p."propaldet pd INNER JOIN ".$p."propal pr ON pr.rowid = pd.fk_propal WHERE pd.rowid = NEW.fk_object; END",
            'trg_an_propdet_ext_ad' => "CREATE TRIGGER trg_an_propdet_ext_ad AFTER DELETE ON ".$p."propaldet_extrafields FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(pr.fk_projet, 0) FROM ".$p."propaldet pd INNER JOIN ".$p."propal pr ON pr.rowid = pd.fk_propal WHERE pd.rowid = OLD.fk_object; END",
            'trg_an_task_ai' => "CREATE TRIGGER trg_an_task_ai AFTER INSERT ON ".$p."projet_task FOR EACH ROW BEGIN IF COALESCE(NEW.fk_projet, 0) > 0 THEN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (NEW.fk_projet); END IF; END",
            'trg_an_task_ad' => "CREATE TRIGGER trg_an_task_ad AFTER DELETE ON ".$p."projet_task FOR EACH ROW BEGIN IF COALESCE(OLD.fk_projet, 0) > 0 THEN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (OLD.fk_projet); END IF; END",

            // Liaisons entre objets Dolibarr
            'trg_an_el_ai' => "CREATE TRIGGER trg_an_el_ai AFTER INSERT ON ".$p."element_element FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (0); "
                ."IF NEW.sourcetype = 'propal' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."propal WHERE rowid = NEW.fk_source; END IF; "
                ."IF NEW.targettype = 'propal' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."propal WHERE rowid = NEW.fk_target; END IF; "
                ."IF NEW.sourcetype = 'commande' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande WHERE rowid = NEW.fk_source; END IF; "
                ."IF NEW.targettype = 'commande' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande WHERE rowid = NEW.fk_target; END IF; "
                ."IF NEW.sourcetype = 'facture' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture WHERE rowid = NEW.fk_source; END IF; "
                ."IF NEW.targettype = 'facture' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture WHERE rowid = NEW.fk_target; END IF; "
                ."IF NEW.sourcetype = 'order_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande_fournisseur WHERE rowid = NEW.fk_source; END IF; "
                ."IF NEW.targettype = 'order_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande_fournisseur WHERE rowid = NEW.fk_target; END IF; "
                ."IF NEW.sourcetype = 'invoice_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture_fourn WHERE rowid = NEW.fk_source; END IF; "
                ."IF NEW.targettype = 'invoice_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture_fourn WHERE rowid = NEW.fk_target; END IF; END",
            'trg_an_el_ad' => "CREATE TRIGGER trg_an_el_ad AFTER DELETE ON ".$p."element_element FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) VALUES (0); "
                ."IF OLD.sourcetype = 'propal' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."propal WHERE rowid = OLD.fk_source; END IF; "
                ."IF OLD.targettype = 'propal' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."propal WHERE rowid = OLD.fk_target; END IF; "
                ."IF OLD.sourcetype = 'commande' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande WHERE rowid = OLD.fk_source; END IF; "
                ."IF OLD.targettype = 'commande' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande WHERE rowid = OLD.fk_target; END IF; "
                ."IF OLD.sourcetype = 'facture' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture WHERE rowid = OLD.fk_source; END IF; "
                ."IF OLD.targettype = 'facture' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture WHERE rowid = OLD.fk_target; END IF; "
                ."IF OLD.sourcetype = 'order_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande_fournisseur WHERE rowid = OLD.fk_source; END IF; "
                ."IF OLD.targettype = 'order_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."commande_fournisseur WHERE rowid = OLD.fk_target; END IF; "
                ."IF OLD.sourcetype = 'invoice_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT COALESCE(fk_projet, 0) FROM ".$p."facture_fourn WHERE rowid = OLD.fk_source; END IF; "
                ."IF OLD.targettype = 'invoice_supplier' THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT fk_projet FROM ".$p."facture_fourn WHERE rowid = OLD.fk_target AND COALESCE(fk_projet, 0) > 0; END IF; "
                ."END",
            // Extrafields produits (Frais généraux)
            'trg_an_prod_ext_ai' => "CREATE TRIGGER trg_an_prod_ext_ai AFTER INSERT ON ".$p."product_extrafields FOR EACH ROW BEGIN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT DISTINCT projet FROM ".$p."an_cache_fafdet_task WHERE prod_id = NEW.fk_object; END",
            'trg_an_prod_ext_au' => "CREATE TRIGGER trg_an_prod_ext_au AFTER UPDATE ON ".$p."product_extrafields FOR EACH ROW BEGIN IF COALESCE(OLD.fraisgeneraux, 0) <> COALESCE(NEW.fraisgeneraux, 0) THEN INSERT IGNORE INTO ".$dirty." (projet_id) SELECT DISTINCT projet FROM ".$p."an_cache_fafdet_task WHERE prod_id = NEW.fk_object; END IF; END",
        );

        foreach ($triggers as $trg_name => $sql_trg) {
            $this->db->query("DROP TRIGGER IF EXISTS ".$trg_name, 1);
            if (!$this->db->query($sql_trg, 0)) {
                $errors[] = "Erreur trigger ".$trg_name." : ".$this->db->lasterror();
            }
        }

        return $errors;
    }

    /** Supprime proprement les triggers MariaDB lors de la désactivation du module */
    private function removeCacheAndTriggers(): void
    {
        $names = array(
            'trg_an_fac_ai', 'trg_an_fac_au', 'trg_an_fac_ad',
            'trg_an_facdet_ai', 'trg_an_facdet_au', 'trg_an_facdet_ad',
            'trg_an_facdet_ext_ai', 'trg_an_facdet_ext_au', 'trg_an_facdet_ext_ad',
            'trg_an_faf_ai', 'trg_an_faf_au', 'trg_an_faf_ad',
            'trg_an_fafdet_ai', 'trg_an_fafdet_au', 'trg_an_fafdet_ad',
            'trg_an_fafdet_ext_ai', 'trg_an_fafdet_ext_au', 'trg_an_fafdet_ext_ad',
            'trg_an_propdet_ext_ai', 'trg_an_propdet_ext_au', 'trg_an_propdet_ext_ad',
            'trg_an_task_ai', 'trg_an_task_ad',
            'trg_an_el_ai', 'trg_an_el_ad',
            'trg_an_prod_ext_ai', 'trg_an_prod_ext_au',
        );
        foreach ($names as $trg_name) {
            $this->db->query("DROP TRIGGER IF EXISTS ".$trg_name, 1);
        }
    }
}
