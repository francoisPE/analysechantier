CREATE OR REPLACE VIEW llx_x_facdet_task AS
WITH RECURSIVE lien_dev_fac AS (
    SELECT dev, fac FROM llx_x_devfac
    UNION
    SELECT devos.dev, osfac.fac
    FROM llx_x_devos devos
    INNER JOIN llx_x_osfac osfac ON devos.os = osfac.os
),
lignes_dev_taches AS (
    SELECT
        dev.rowid AS dev_id,
        dev.fk_projet AS projet_id,
        devdet.rowid AS devdet_id,
        devdet.fk_product AS dev_prod_id,
        devdet.description,
        devdet.qty,
        devdet.subprice,
        devdet.total_ht,
        devdet_ext.linktask AS task_id
    FROM llx_propal dev
    INNER JOIN llx_propaldet devdet ON devdet.fk_propal = dev.rowid
    INNER JOIN llx_propaldet_extrafields devdet_ext ON devdet_ext.fk_object = devdet.rowid
    WHERE devdet_ext.linktask > 0
),
stats_taches_projet AS (
    SELECT
        fk_projet AS projet_id,
        COUNT(rowid) AS nb_tasks,
        MIN(rowid) AS unique_task_id
    FROM llx_projet_task
    GROUP BY fk_projet
),
chaine_situations AS (
    SELECT
        facdet.rowid AS facdet_id,
        ldf.dev AS dev_id,
        ldt.devdet_id,
        ldt.dev_prod_id,
        COALESCE(fac.fk_projet, ldt.projet_id, dev_anc.fk_projet) AS projet_id,
        CASE
            WHEN facdet_ext.linktask = -1 THEN -1
            WHEN ldt.task_id IS NOT NULL THEN ldt.task_id
            WHEN facdet_ext.linktask > 0 THEN facdet_ext.linktask
            WHEN stp.nb_tasks = 1 THEN stp.unique_task_id
            ELSE NULL
        END AS task_id,
        CASE
            WHEN facdet_ext.linktask = -1 THEN 'PROJET_SEUL'
            WHEN ldt.task_id IS NOT NULL THEN 'AUTO_DEV'
            WHEN facdet_ext.linktask > 0 THEN 'MANUEL'
            WHEN stp.nb_tasks = 1 THEN 'AUTO_MONO_TACHE'
            ELSE NULL
        END AS statut_lien
    FROM llx_facture fac
    INNER JOIN llx_facturedet facdet ON facdet.fk_facture = fac.rowid
    LEFT JOIN lien_dev_fac ldf ON ldf.fac = fac.rowid
    LEFT JOIN llx_propal dev_anc ON dev_anc.rowid = ldf.dev
    LEFT JOIN lignes_dev_taches ldt ON ldt.dev_id = ldf.dev
        AND ldt.qty = facdet.qty
        AND (ldt.total_ht = facdet.total_ht OR ldt.subprice = facdet.subprice)
        AND ldt.description = facdet.description
    LEFT JOIN llx_facturedet_extrafields facdet_ext ON facdet_ext.fk_object = facdet.rowid
    LEFT JOIN stats_taches_projet stp ON stp.projet_id = COALESCE(fac.fk_projet, dev_anc.fk_projet)
    WHERE fac.fk_statut > 0
      AND fac.type != 3
      AND facdet.product_type IN (0, 1)
      AND (facdet.fk_prev_id IS NULL OR facdet.fk_prev_id = 0)
      AND facdet.fk_remise_except IS NULL
      AND (
          ldt.task_id IS NOT NULL
          OR facdet_ext.linktask > 0
          OR facdet_ext.linktask = -1
          OR stp.nb_tasks = 1
      )

    UNION ALL

    SELECT
        facdet_suiv.rowid AS facdet_id,
        cs.dev_id,
        cs.devdet_id,
        cs.dev_prod_id,
        cs.projet_id,
        cs.task_id,
        cs.statut_lien
    FROM llx_facturedet facdet_suiv
    INNER JOIN chaine_situations cs ON facdet_suiv.fk_prev_id = cs.facdet_id
    WHERE facdet_suiv.product_type IN (0, 1)
),
chaine_situations_unique AS (
    SELECT
        facdet_id,
        MIN(dev_id) AS dev_id,
        MIN(devdet_id) AS devdet_id,
        MIN(dev_prod_id) AS dev_prod_id,
        MAX(projet_id) AS projet_id,
        MAX(task_id) AS task_id,
        MIN(statut_lien) AS statut_lien
    FROM chaine_situations
    GROUP BY facdet_id
),
base_lignes AS (
    SELECT
        'FAC' AS source_doc,
        fac.rowid AS fac,
        fac.ref AS fac_ref,
        fac.ref_client AS fac_ref_client,
        fac.datef,
        DATE_FORMAT(fac.datef, '%Y-%m') AS mois,
        fac.type AS fac_type,
        fac.prorata_discount,
        fac.fk_statut,
        fac.entity,
        fac.fk_soc,
        facdet.rowid AS facdet,
        facdet.fk_prev_id,
        facdet.fk_remise_except,
        facdet.rang,
        facdet.description,
        facdet.qty,
        facdet.subprice,
        facdet.total_ht,
        COALESCE(facdet.fk_product, cs.dev_prod_id) AS resolved_prod_id,
        COALESCE(cs.dev_id, ldf_direct.dev) AS resolved_dev_id,
        cs.devdet_id,
        COALESCE(fac.fk_projet, cs.projet_id, dev_direct.fk_projet, 0) AS resolved_projet_id,
        cs.task_id AS cs_task_id,
        cs.statut_lien AS cs_statut_lien
    FROM llx_facture fac
    INNER JOIN llx_facturedet facdet ON facdet.fk_facture = fac.rowid
    LEFT JOIN llx_societe_remise_except rem_ac ON rem_ac.fk_facture_line = facdet.rowid
    LEFT JOIN llx_facture src_fac_ac ON src_fac_ac.rowid = rem_ac.fk_facture_source AND src_fac_ac.type = 3
    LEFT JOIN llx_accounting_account aa ON aa.rowid = facdet.fk_code_ventilation
    LEFT JOIN llx_product prod_line ON prod_line.rowid = facdet.fk_product
    LEFT JOIN chaine_situations_unique cs ON cs.facdet_id = facdet.rowid
    LEFT JOIN (
        SELECT fac, MIN(dev) AS dev FROM lien_dev_fac GROUP BY fac
    ) ldf_direct ON ldf_direct.fac = fac.rowid
    LEFT JOIN llx_propal dev_direct ON dev_direct.rowid = ldf_direct.dev
    WHERE fac.fk_statut > 0
      AND fac.type != 3
      AND src_fac_ac.rowid IS NULL
      AND facdet.product_type IN (0, 1)
      AND COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod_line.accountancy_code_sell, ''), '700000') LIKE '7%'
)
SELECT
    b.source_doc,
    b.fac,
    b.fac_ref,
    b.fac_ref_client,
    b.datef,
    b.mois,
    b.fac_type,
    b.prorata_discount,
    b.fk_statut,
    b.entity,
    soc.rowid AS soc_id,
    soc.nom AS client_nom,
    b.facdet,
    b.fk_prev_id,
    b.rang,
    b.description,
    b.qty,
    b.subprice,
    b.total_ht,
    prod.rowid AS prod_id,
    prod.ref AS prod_ref,
    prod.label AS prod_label,
    b.resolved_dev_id AS dev,
    b.devdet_id AS devdet,
    b.resolved_projet_id AS projet,
    proj.ref AS projet_ref,
    proj.title AS projet_titre,
    COALESCE(stp_final.nb_tasks, 0) AS nb_tasks_projet,
    COALESCE(
        b.cs_task_id,
        CASE WHEN b.resolved_projet_id > 0 AND COALESCE(stp_final.nb_tasks, 0) = 0 THEN -1 ELSE 0 END
    ) AS task,
    CASE
        WHEN b.cs_statut_lien IS NOT NULL THEN b.cs_statut_lien
        WHEN b.resolved_projet_id > 0 AND COALESCE(stp_final.nb_tasks, 0) = 0 THEN 'PROJET_SEUL'
        ELSE 'ORPHELIN'
    END AS statut_lien
FROM base_lignes b
INNER JOIN llx_societe soc ON soc.rowid = b.fk_soc
LEFT JOIN llx_projet proj ON proj.rowid = b.resolved_projet_id
LEFT JOIN stats_taches_projet stp_final ON stp_final.projet_id = b.resolved_projet_id
LEFT JOIN llx_product prod ON prod.rowid = b.resolved_prod_id

UNION ALL

SELECT
    'COTRAITANCE' AS source_doc,
    faf.rowid AS fac,
    faf.ref AS fac_ref,
    faf.ref_supplier AS fac_ref_client,
    faf.datef,
    DATE_FORMAT(faf.datef, '%Y-%m') AS mois,
    faf.type AS fac_type,
    0 AS prorata_discount,
    faf.fk_statut,
    faf.entity,
    soc.rowid AS soc_id,
    soc.nom AS client_nom,
    fafdet.rowid AS facdet,
    0 AS fk_prev_id,
    fafdet.rang,
    fafdet.description,
    fafdet.qty,
    fafdet.pu_ht AS subprice,
    -fafdet.total_ht AS total_ht,
    prod.rowid AS prod_id,
    prod.ref AS prod_ref,
    prod.label AS prod_label,
    0 AS dev,
    0 AS devdet,
    COALESCE(faf.fk_projet, cde.fk_projet, 0) AS projet,
    proj.ref AS projet_ref,
    proj.title AS projet_titre,
    COALESCE(stp.nb_tasks, 0) AS nb_tasks_projet,
    CASE
        WHEN COALESCE(fafdet_ext.linktask, 0) = -1 THEN -1
        WHEN COALESCE(fafdet_ext.linktask, 0) > 0 THEN fafdet_ext.linktask
        WHEN COALESCE(faf.fk_projet, cde.fk_projet, 0) > 0 AND stp.nb_tasks = 1 THEN stp.unique_task_id
        WHEN COALESCE(faf.fk_projet, cde.fk_projet, 0) > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN -1
        ELSE 0
    END AS task,
    CASE
        WHEN COALESCE(fafdet_ext.linktask, 0) = -1 THEN 'PROJET_SEUL'
        WHEN COALESCE(fafdet_ext.linktask, 0) > 0 THEN 'MANUEL'
        WHEN COALESCE(faf.fk_projet, cde.fk_projet, 0) > 0 AND stp.nb_tasks = 1 THEN 'AUTO_MONO_TACHE'
        WHEN COALESCE(faf.fk_projet, cde.fk_projet, 0) > 0 AND COALESCE(stp.nb_tasks, 0) = 0 THEN 'PROJET_SEUL'
        ELSE 'ORPHELIN'
    END AS statut_lien
FROM llx_facture_fourn faf
INNER JOIN llx_facture_fourn_det fafdet ON fafdet.fk_facture_fourn = faf.rowid
INNER JOIN llx_societe soc ON soc.rowid = faf.fk_soc
LEFT JOIN llx_facture_fourn_det_extrafields fafdet_ext ON fafdet_ext.fk_object = fafdet.rowid
LEFT JOIN llx_accounting_account aa ON aa.rowid = fafdet.fk_code_ventilation
LEFT JOIN llx_product prod ON prod.rowid = fafdet.fk_product
LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_x_cdefaf GROUP BY faf) cf ON cf.faf = faf.rowid
LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
LEFT JOIN llx_projet proj ON proj.rowid = COALESCE(faf.fk_projet, cde.fk_projet)
LEFT JOIN stats_taches_projet stp ON stp.projet_id = COALESCE(faf.fk_projet, cde.fk_projet)
WHERE faf.fk_statut > 0
  AND faf.type != 3
  AND fafdet.product_type != 9
  AND COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') LIKE '7%';
