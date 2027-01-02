CREATE OR REPLACE VIEW llx_an_fafdet_task AS
WITH RECURSIVE stats_taches_projet AS (
    SELECT fk_projet AS projet_id, COUNT(rowid) AS nb_tasks, MIN(rowid) AS unique_task_id
    FROM llx_projet_task
    GROUP BY fk_projet
),
lignes_cdefourn AS (
    SELECT
        cde.rowid AS cde_id,
        cde.ref AS cde_ref,
        cde.fk_projet AS projet_id,
        cfdet.rowid AS cfdet_id,
        COALESCE(cfdet.fk_product, 0) AS cde_prod_id,
        cfdet.rang,
        cfdet.description,
        cfdet.qty,
        cfdet.subprice,
        cfdet.total_ht AS cde_line_ht,
        CAST(COALESCE(NULLIF(TRIM(CAST(cfdet_ext.linktask AS CHAR)), ''), '0') AS SIGNED) AS task_id
    FROM llx_commande_fournisseur cde
    INNER JOIN llx_commande_fournisseurdet cfdet ON cfdet.fk_commande = cde.rowid
    LEFT JOIN llx_commande_fournisseurdet_extrafields cfdet_ext ON cfdet_ext.fk_object = cfdet.rowid
    WHERE cfdet.product_type != 9
),
cde_par_faf_prod AS (
    SELECT
        cf.faf AS faf_id,
        lc.cde_prod_id,
        GROUP_CONCAT(DISTINCT lc.cde_id ORDER BY lc.cde_id SEPARATOR ',') AS cde_ids,
        GROUP_CONCAT(DISTINCT lc.cde_ref ORDER BY lc.cde_ref SEPARATOR ', ') AS cde_refs,
        ROUND(SUM(lc.cde_line_ht), 2) AS cde_total_ht
    FROM llx_an_cdefaf cf
    INNER JOIN lignes_cdefourn lc ON lc.cde_id = cf.cde
    GROUP BY cf.faf, lc.cde_prod_id
),
ancrage_faf AS (
    SELECT
        fafdet.rowid AS fafdet_id,
        MIN(cdefaf.cde) AS cde_id,
        MIN(cde_anc.fk_projet) AS cde_projet_id,
        (
            SELECT lct.cfdet_id
            FROM llx_an_cdefaf cf2
            INNER JOIN lignes_cdefourn lct ON lct.cde_id = cf2.cde
            WHERE cf2.faf = faf.rowid
              AND lct.task_id > 0
              AND ROUND(lct.qty, 4) = ROUND(fafdet.qty, 4)
              AND ROUND(lct.subprice, 4) = ROUND(fafdet.pu_ht, 4)
              AND lct.cde_prod_id = COALESCE(fafdet.fk_product, 0)
            ORDER BY (CASE WHEN TRIM(lct.description) = TRIM(fafdet.description) THEN 0 ELSE 1 END) ASC,
                     ABS(COALESCE(lct.rang, 0) - COALESCE(fafdet.rang, 0)) ASC, lct.cfdet_id ASC
            LIMIT 1
        ) AS matched_cfdet_id,
        COALESCE(faf.fk_projet, MIN(cde_anc.fk_projet)) AS base_projet_id,
        CAST(COALESCE(NULLIF(TRIM(CAST(fafdet_ext.linktask AS CHAR)), ''), '0') AS SIGNED) AS manual_task_id,
        COALESCE(prod_ext.fraisgeneraux, 0) AS is_frais_generaux,
        stp.nb_tasks,
        stp.unique_task_id
    FROM llx_facture_fourn faf
    INNER JOIN llx_facture_fourn_det fafdet ON fafdet.fk_facture_fourn = faf.rowid
    LEFT JOIN llx_an_cdefaf cdefaf ON cdefaf.faf = faf.rowid
    LEFT JOIN llx_commande_fournisseur cde_anc ON cde_anc.rowid = cdefaf.cde
    LEFT JOIN llx_facture_fourn_det_extrafields fafdet_ext ON fafdet_ext.fk_object = fafdet.rowid
    LEFT JOIN llx_product_extrafields prod_ext ON prod_ext.fk_object = fafdet.fk_product
    LEFT JOIN stats_taches_projet stp ON stp.projet_id = COALESCE(faf.fk_projet, cde_anc.fk_projet)
    WHERE faf.fk_statut > 0
      AND faf.type != 3
      AND fafdet.product_type != 9
      AND COALESCE(fafdet.fk_remise_except, 0) = 0
    GROUP BY fafdet.rowid, faf.rowid, faf.fk_projet, fafdet.qty, fafdet.pu_ht, fafdet.fk_product, fafdet.description, fafdet.rang, fafdet_ext.linktask, prod_ext.fraisgeneraux, stp.nb_tasks, stp.unique_task_id
),
chaine_faf AS (
    SELECT
        anc.fafdet_id, anc.cde_id, lct.cde_prod_id,
        COALESCE(anc.base_projet_id, lct.projet_id) AS projet_id,
        CASE
            WHEN anc.manual_task_id = -1 THEN -1
            WHEN anc.manual_task_id > 0 THEN anc.manual_task_id
            WHEN anc.is_frais_generaux = 1 THEN -1
            WHEN lct.task_id > 0 THEN lct.task_id
            WHEN anc.nb_tasks = 1 THEN anc.unique_task_id
            ELSE NULL
        END AS task_id,
        CASE
            WHEN anc.manual_task_id = -1 THEN '1_PROJET_SEUL'
            WHEN anc.manual_task_id > 0 THEN '2_MANUEL'
            WHEN anc.is_frais_generaux = 1 THEN '2_FRAIS_GENERAUX'
            WHEN lct.task_id > 0 THEN '3_AUTO_CDE'
            WHEN anc.nb_tasks = 1 THEN '4_AUTO_MONO_TACHE'
            ELSE NULL
        END AS statut_lien
    FROM ancrage_faf anc
    LEFT JOIN lignes_cdefourn lct ON lct.cfdet_id = anc.matched_cfdet_id
    WHERE lct.task_id > 0 OR anc.manual_task_id > 0 OR anc.manual_task_id = -1 OR anc.is_frais_generaux = 1 OR anc.nb_tasks = 1
    UNION ALL
    SELECT
        fafdet_avoir.rowid, cf.cde_id, cf.cde_prod_id, cf.projet_id, cf.task_id, cf.statut_lien
    FROM llx_facture_fourn faf_avoir
    INNER JOIN llx_facture_fourn_det fafdet_avoir ON fafdet_avoir.fk_facture_fourn = faf_avoir.rowid
    INNER JOIN llx_facture_fourn_det fafdet_src ON fafdet_src.fk_facture_fourn = faf_avoir.fk_facture_source
    INNER JOIN chaine_faf cf ON cf.fafdet_id = fafdet_src.rowid
    WHERE faf_avoir.fk_statut > 0 AND faf_avoir.type != 3 AND fafdet_avoir.product_type != 9 AND COALESCE(fafdet_avoir.fk_remise_except, 0) = 0
      AND ((COALESCE(fafdet_avoir.fk_product, 0) > 0 AND fafdet_avoir.fk_product = fafdet_src.fk_product) OR (COALESCE(fafdet_avoir.fk_product, 0) = 0 AND fafdet_avoir.rang = fafdet_src.rang))
),
chaine_faf_unique AS (
    SELECT fafdet_id, MIN(cde_id) AS cde_id, MIN(cde_prod_id) AS cde_prod_id, MAX(projet_id) AS projet_id, MAX(task_id) AS task_id, SUBSTRING(MIN(statut_lien), 3) AS statut_lien
    FROM chaine_faf GROUP BY fafdet_id
),
special_prefixes_faf AS (
    SELECT c.entity, TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(c.value, ',', n.n), ',', -1)) AS pattern
    FROM llx_const c
    INNER JOIN (SELECT 1 n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9 UNION ALL SELECT 10) n
      ON CHAR_LENGTH(c.value) - CHAR_LENGTH(REPLACE(c.value, ',', '')) >= n.n - 1
    WHERE c.name IN ('ANALYSECHANTIER_COMPTES_COTRAITANCE_FAF', 'ANALYSECHANTIER_COMPTES_CIE') AND c.value IS NOT NULL AND TRIM(c.value) <> ''
),
base_faf AS (
    SELECT
        faf.rowid AS faf, faf.ref AS faf_ref, faf.ref_supplier AS faf_ref_supplier, faf.datef, DATE_FORMAT(faf.datef, '%Y-%m') AS mois,
        faf.type AS faf_type, faf.fk_statut, faf.entity, faf.fk_soc, fafdet.rowid AS fafdet, fafdet.rang, fafdet.description,
        fafdet.qty, fafdet.pu_ht AS subprice, fafdet.total_ht,
        COALESCE(fafdet.fk_product, cf.cde_prod_id, 0) AS resolved_prod_id,
        anc.is_frais_generaux,
        COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod_line.accountancy_code_buy, ''), '600000') AS account_number,
        COALESCE(faf.fk_projet, cf.projet_id, anc.cde_projet_id, 0) AS resolved_projet_id,
        cf.task_id AS cf_task_id, cf.statut_lien AS cf_statut_lien,
        cp.cde_ids, cp.cde_refs, COALESCE(cp.cde_total_ht, 0) AS cde_total_ht
    FROM llx_facture_fourn faf
    INNER JOIN llx_facture_fourn_det fafdet ON fafdet.fk_facture_fourn = faf.rowid
    INNER JOIN ancrage_faf anc ON anc.fafdet_id = fafdet.rowid
    LEFT JOIN llx_societe_remise_except rem_ac ON rem_ac.fk_invoice_supplier_line = fafdet.rowid
    LEFT JOIN llx_facture_fourn src_faf_ac ON src_faf_ac.rowid = rem_ac.fk_invoice_supplier_source AND src_faf_ac.type = 3
    LEFT JOIN llx_accounting_account aa ON aa.rowid = fafdet.fk_code_ventilation
    LEFT JOIN llx_product prod_line ON prod_line.rowid = fafdet.fk_product
    LEFT JOIN chaine_faf_unique cf ON cf.fafdet_id = fafdet.rowid
    LEFT JOIN cde_par_faf_prod cp ON cp.faf_id = faf.rowid AND cp.cde_prod_id = COALESCE(fafdet.fk_product, cf.cde_prod_id, 0)
    WHERE src_faf_ac.rowid IS NULL
)
SELECT
    b.faf, b.faf_ref, b.faf_ref_supplier, b.datef, b.mois, b.faf_type, b.fk_statut, b.entity,
    soc.rowid AS soc_id, soc.nom AS fourn_nom, b.fafdet, b.rang, b.description, b.qty, b.subprice, b.total_ht,
    b.account_number, prod.rowid AS prod_id, prod.ref AS prod_ref, prod.label AS prod_label,
    b.is_frais_generaux,
    b.cde_ids, b.cde_refs, b.cde_total_ht,
    b.resolved_projet_id AS projet, proj.ref AS projet_ref, proj.title AS projet_titre,
    COALESCE(stp.nb_tasks, 0) AS nb_tasks_projet,
    COALESCE(b.cf_task_id, CASE WHEN EXISTS (SELECT 1 FROM special_prefixes_faf sp WHERE sp.entity IN (0, b.entity) AND sp.pattern <> '' AND b.account_number LIKE sp.pattern) THEN -1 WHEN b.resolved_projet_id > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN -1 ELSE 0 END) AS task,
    CASE WHEN b.cf_statut_lien IS NOT NULL THEN b.cf_statut_lien WHEN EXISTS (SELECT 1 FROM special_prefixes_faf sp WHERE sp.entity IN (0, b.entity) AND sp.pattern <> '' AND b.account_number LIKE sp.pattern) THEN 'COMPTE_SPECIAL' WHEN b.resolved_projet_id > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN 'PROJET_SEUL' ELSE 'ORPHELIN' END AS statut_lien
FROM base_faf b
INNER JOIN llx_societe soc ON soc.rowid = b.fk_soc
LEFT JOIN llx_projet proj ON proj.rowid = b.resolved_projet_id
LEFT JOIN stats_taches_projet stp ON stp.projet_id = b.resolved_projet_id
LEFT JOIN llx_product prod ON prod.rowid = b.resolved_prod_id;
