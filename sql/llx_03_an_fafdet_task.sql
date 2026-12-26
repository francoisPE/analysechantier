CREATE OR REPLACE VIEW llx_an_fafdet_task AS
WITH stats_taches_projet AS (
    SELECT
        fk_projet AS projet_id,
        COUNT(rowid) AS nb_tasks,
        MIN(rowid) AS unique_task_id
    FROM llx_projet_task
    GROUP BY fk_projet
),
base_faf AS (
    SELECT
        faf.rowid AS faf,
        faf.ref AS faf_ref,
        faf.ref_supplier AS faf_ref_supplier,
        faf.datef,
        DATE_FORMAT(faf.datef, '%Y-%m') AS mois,
        faf.type AS faf_type,
        faf.fk_statut,
        faf.entity,
        faf.fk_soc,
        fafdet.rowid AS fafdet,
        fafdet.rang,
        fafdet.description,
        fafdet.qty,
        fafdet.pu_ht AS subprice,
        fafdet.total_ht,
        fafdet.fk_product AS prod_id,
        COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod_line.accountancy_code_buy, ''), '600000') AS account_number,
        COALESCE(faf.fk_projet, cde.fk_projet, 0) AS resolved_projet_id,
        COALESCE(fafdet_ext.linktask, 0) AS manual_task_id
    FROM llx_facture_fourn faf
    INNER JOIN llx_facture_fourn_det fafdet ON fafdet.fk_facture_fourn = faf.rowid
    LEFT JOIN llx_societe_remise_except rem_ac ON rem_ac.fk_invoice_supplier_line = fafdet.rowid
    LEFT JOIN llx_facture_fourn src_faf_ac ON src_faf_ac.rowid = rem_ac.fk_invoice_supplier_source AND src_faf_ac.type = 3
    LEFT JOIN llx_facture_fourn_det_extrafields fafdet_ext ON fafdet_ext.fk_object = fafdet.rowid
    LEFT JOIN llx_accounting_account aa ON aa.rowid = fafdet.fk_code_ventilation
    LEFT JOIN llx_product prod_line ON prod_line.rowid = fafdet.fk_product
    LEFT JOIN (
        SELECT faf, MIN(cde) AS cde FROM llx_an_cdefaf GROUP BY faf
    ) cdefaf ON cdefaf.faf = faf.rowid
    LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cdefaf.cde
    WHERE faf.fk_statut > 0
      AND faf.type != 3
      AND src_faf_ac.rowid IS NULL
      AND fafdet.product_type != 9
)
SELECT
    b.faf,
    b.faf_ref,
    b.faf_ref_supplier,
    b.datef,
    b.mois,
    b.faf_type,
    b.fk_statut,
    b.entity,
    soc.rowid AS soc_id,
    soc.nom AS fourn_nom,
    b.fafdet,
    b.rang,
    b.description,
    b.qty,
    b.subprice,
    b.total_ht,
    b.account_number,
    prod.rowid AS prod_id,
    prod.ref AS prod_ref,
    prod.label AS prod_label,
    b.resolved_projet_id AS projet,
    proj.ref AS projet_ref,
    proj.title AS projet_titre,
    COALESCE(stp.nb_tasks, 0) AS nb_tasks_projet,
    CASE
        WHEN b.manual_task_id = -1 THEN -1
        WHEN b.manual_task_id > 0 THEN b.manual_task_id
        WHEN b.resolved_projet_id > 0 AND stp.nb_tasks = 1 THEN stp.unique_task_id
        WHEN b.resolved_projet_id > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN -1
        ELSE 0
    END AS task,
    CASE
        WHEN b.manual_task_id = -1 THEN 'PROJET_SEUL'
        WHEN b.manual_task_id > 0 THEN 'MANUEL'
        WHEN b.resolved_projet_id > 0 AND stp.nb_tasks = 1 THEN 'AUTO_MONO_TACHE'
        WHEN b.resolved_projet_id > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN 'PROJET_SEUL'
        ELSE 'ORPHELIN'
    END AS statut_lien
FROM base_faf b
INNER JOIN llx_societe soc ON soc.rowid = b.fk_soc
LEFT JOIN llx_projet proj ON proj.rowid = b.resolved_projet_id
LEFT JOIN stats_taches_projet stp ON stp.projet_id = b.resolved_projet_id
LEFT JOIN llx_product prod ON prod.rowid = b.prod_id;
