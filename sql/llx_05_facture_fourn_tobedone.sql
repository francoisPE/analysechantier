CREATE TABLE IF NOT EXISTS llx_facture_fourn_tobedone (
    rowid integer AUTO_INCREMENT PRIMARY KEY,
    entity integer DEFAULT 1 NOT NULL,
    fk_projet integer NOT NULL,
    fk_task integer NOT NULL DEFAULT 0,
    prod_key varchar(64) NOT NULL,
    amount_ht double(24,8) DEFAULT 0 NOT NULL,
    tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_faf_tobedone (entity, fk_projet, fk_task, prod_key)
) ENGINE=innodb;
