CREATE OR REPLACE VIEW llx_an_facdet_task AS
WITH RECURSIVE lien_dev_fac AS (
    SELECT dev, fac FROM llx_an_devfac
    UNION
    SELECT devos.dev, osfac.fac
    FROM llx_an_devos devos
    INNER JOIN llx_an_osfac osfac ON devos.os = osfac.os
),
lignes_dev AS (
    SELECT
        dev.rowid AS dev_id,
        dev.fk_projet AS projet_id,
        dev.fk_soc AS dev_soc_id,
        devdet.rowid AS devdet_id,
        devdet.fk_product AS dev_prod_id,
        devdet.rang AS rang,
        devdet.description,
        devdet.qty,
        devdet.subprice,
        devdet.total_ht,
        CAST(COALESCE(NULLIF(TRIM(CAST(devdet_ext.linktask AS CHAR)), ''), '0') AS SIGNED) AS task_id
    FROM llx_propal dev
    INNER JOIN llx_projet proj_d ON proj_d.rowid = dev.fk_projet
    INNER JOIN llx_propaldet devdet ON devdet.fk_propal = dev.rowid
    LEFT JOIN llx_propaldet_extrafields devdet_ext ON devdet_ext.fk_object = devdet.rowid
    WHERE devdet.product_type IN (0, 1)
      AND COALESCE(proj_d.fk_soc, 0) > 0
      AND dev.fk_soc = proj_d.fk_soc
),
stats_taches_projet AS (
    SELECT
        fk_projet AS projet_id,
        COUNT(rowid) AS nb_tasks,
        MIN(rowid) AS unique_task_id
    FROM llx_projet_task
    GROUP BY fk_projet
),
ancrage_situations AS (
    SELECT
        facdet.rowid AS facdet_id,
        COALESCE(
            ldf.dev,
            (
                SELECT ldf_cyc.dev
                FROM llx_facture f_cyc
                INNER JOIN lien_dev_fac ldf_cyc ON ldf_cyc.fac = f_cyc.rowid
                WHERE f_cyc.fk_projet = fac.fk_projet
                  AND f_cyc.fk_soc = fac.fk_soc
                  AND f_cyc.situation_cycle_ref IS NOT NULL
                  AND TRIM(f_cyc.situation_cycle_ref) <> ''
                  AND f_cyc.situation_cycle_ref = fac.situation_cycle_ref
                LIMIT 1
            )
        ) AS resolved_dev_id,
        (
            SELECT ld.devdet_id
            FROM lignes_dev ld
            WHERE (
                ld.dev_id = COALESCE(
                    ldf.dev,
                    (
                        SELECT ldf_cyc.dev
                        FROM llx_facture f_cyc
                        INNER JOIN lien_dev_fac ldf_cyc ON ldf_cyc.fac = f_cyc.rowid
                        WHERE f_cyc.fk_projet = fac.fk_projet
                          AND f_cyc.fk_soc = fac.fk_soc
                          AND f_cyc.situation_cycle_ref IS NOT NULL
                          AND TRIM(f_cyc.situation_cycle_ref) <> ''
                          AND f_cyc.situation_cycle_ref = fac.situation_cycle_ref
                        LIMIT 1
                    )
                )
                OR (
                    ldf.dev IS NULL
                    AND ld.projet_id = fac.fk_projet
                    AND ld.dev_soc_id = fac.fk_soc
                )
            )
              AND (
                  (ROUND(ld.qty, 4) = ROUND(facdet.qty, 4) AND ROUND(ld.subprice, 4) = ROUND(facdet.subprice, 4))
                  OR TRIM(ld.description) = TRIM(facdet.description)
              )
            ORDER BY
                (CASE WHEN ROUND(ld.qty, 4) = ROUND(facdet.qty, 4) AND ROUND(ld.subprice, 4) = ROUND(facdet.subprice, 4) THEN 0 ELSE 1 END) ASC,
                (CASE WHEN TRIM(ld.description) = TRIM(facdet.description) THEN 0 ELSE 1 END) ASC,
                ABS(COALESCE(ld.rang, 0) - COALESCE(facdet.rang, 0)) ASC,
                ld.devdet_id ASC
            LIMIT 1
        ) AS matched_devdet_id,
        COALESCE(fac.fk_projet, dev_anc.fk_projet) AS base_projet_id,
        CAST(COALESCE(NULLIF(TRIM(CAST(facdet_ext.linktask AS CHAR)), ''), '0') AS SIGNED) AS manuel_linktask,
        stp.nb_tasks,
        stp.unique_task_id
    FROM llx_facture fac
    INNER JOIN llx_facturedet facdet ON facdet.fk_facture = fac.rowid
    LEFT JOIN lien_dev_fac ldf ON ldf.fac = fac.rowid
    LEFT JOIN llx_propal dev_anc ON dev_anc.rowid = ldf.dev
    LEFT JOIN llx_projet proj_anc ON proj_anc.rowid = COALESCE(fac.fk_projet, dev_anc.fk_projet)
    LEFT JOIN llx_facturedet_extrafields facdet_ext ON facdet_ext.fk_object = facdet.rowid
    LEFT JOIN stats_taches_projet stp ON stp.projet_id = proj_anc.rowid
    WHERE fac.fk_statut > 0
      AND fac.type != 3
      AND facdet.product_type IN (0, 1)
      AND COALESCE(facdet.fk_prev_id, 0) = 0
      AND COALESCE(facdet.fk_remise_except, 0) = 0
      AND (COALESCE(proj_anc.fk_soc, 0) = 0 OR fac.fk_soc = proj_anc.fk_soc)
),
chaine_situations AS (
    SELECT
        anc.facdet_id,
        COALESCE(ld.dev_id, anc.resolved_dev_id) AS dev_id,
        ld.devdet_id,
        ld.dev_prod_id,
        COALESCE(anc.base_projet_id, ld.projet_id) AS projet_id,
        CASE
            WHEN anc.manuel_linktask = -1 THEN -1
            WHEN anc.manuel_linktask > 0 THEN anc.manuel_linktask
            WHEN COALESCE(ld.task_id, 0) > 0 THEN ld.task_id
            WHEN anc.nb_tasks = 1 THEN anc.unique_task_id
            ELSE NULL
        END AS task_id,
        CASE
            WHEN anc.manuel_linktask = -1 THEN '1_PROJET_SEUL'
            WHEN anc.manuel_linktask > 0 THEN '2_MANUEL'
            WHEN COALESCE(ld.task_id, 0) > 0 THEN '3_AUTO_DEV'
            WHEN anc.nb_tasks = 1 THEN '4_AUTO_MONO_TACHE'
            ELSE NULL
        END AS statut_lien
    FROM ancrage_situations anc
    LEFT JOIN lignes_dev ld ON ld.devdet_id = anc.matched_devdet_id
    WHERE anc.resolved_dev_id IS NOT NULL
       OR ld.devdet_id IS NOT NULL
       OR anc.manuel_linktask > 0
       OR anc.manuel_linktask = -1
       OR anc.nb_tasks = 1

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
      AND COALESCE(facdet_suiv.fk_remise_except, 0) = 0
),
chaine_situations_unique AS (
    SELECT
        facdet_id,
        MIN(dev_id) AS dev_id,
        MIN(devdet_id) AS devdet_id,
        MIN(dev_prod_id) AS dev_prod_id,
        MAX(projet_id) AS projet_id,
        MAX(task_id) AS task_id,
        SUBSTRING(MIN(statut_lien), 3) AS statut_lien
    FROM chaine_situations
    GROUP BY facdet_id
),
special_prefixes AS (
    SELECT
        c.entity,
        TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(c.value, ',', n.n), ',', -1)) AS pattern
    FROM llx_const c
    INNER JOIN (
        SELECT 1 AS n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
        UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9 UNION ALL SELECT 10
    ) n ON CHAR_LENGTH(c.value) - CHAR_LENGTH(REPLACE(c.value, ',', '')) >= n.n - 1
    WHERE c.name IN (
        'ANALYSECHANTIER_COMPTES_COTRAITANCE_FAC',
        'ANALYSECHANTIER_COMPTES_PENALITE',
        'ANALYSECHANTIER_COMPTES_CIE',
        'ANALYSECHANTIER_COMPTES_REVISION',
        'ANALYSECHANTIER_COMPTES_RG'
    )
      AND c.value IS NOT NULL
      AND TRIM(c.value) <> ''
),
base_lignes AS (
    SELECT
        fac.rowid AS fac,
        fac.ref AS fac_ref,
        fac.ref_client AS fac_ref_client,
        fac.datef,
        DATE_FORMAT(fac.datef, '%Y-%m') AS mois,
        fac.type AS fac_type,
        CAST(COALESCE(NULLIF(TRIM(CAST(fac.prorata_discount AS CHAR)), ''), '0') AS DECIMAL(10,4)) AS prorata_discount,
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
        facdet.remise_percent,
        CAST(COALESCE(NULLIF(TRIM(CAST(facdet.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4)) AS situation_percent,
        facdet.total_ht,
        ROUND(
            (CASE WHEN fac.type = 5
                   AND CAST(COALESCE(NULLIF(TRIM(CAST(facdet.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4)) >= 95
                   AND CAST(COALESCE(NULLIF(TRIM(CAST(facdet.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4)) < 100
                  THEN (facdet.qty * facdet.subprice * (1 - COALESCE(facdet.remise_percent, 0) / 100) * (100 - CAST(COALESCE(NULLIF(TRIM(CAST(facdet.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4))) / 100)
                  ELSE 0 END)
            -
            (CASE WHEN fac.type = 5 AND prev_det.rowid IS NOT NULL
                   AND CAST(COALESCE(NULLIF(TRIM(CAST(prev_det.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4)) >= 95
                   AND CAST(COALESCE(NULLIF(TRIM(CAST(prev_det.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4)) < 100
                  THEN (prev_det.qty * prev_det.subprice * (1 - COALESCE(prev_det.remise_percent, 0) / 100) * (100 - CAST(COALESCE(NULLIF(TRIM(CAST(prev_det.situation_percent AS CHAR)), ''), '100') AS DECIMAL(10,4))) / 100)
                  ELSE 0 END),
            2
        ) AS wec_fae,
        COALESCE(NULLIF(TRIM(aa.account_number), ''), NULLIF(TRIM(prod_line.accountancy_code_sell), ''), '700000') AS account_number,
        COALESCE(facdet.fk_product, cs.dev_prod_id) AS resolved_prod_id,
        COALESCE(cs.dev_id, ldf_direct.dev) AS resolved_dev_id,
        cs.devdet_id,
        COALESCE(fac.fk_projet, cs.projet_id, dev_direct.fk_projet, 0) AS resolved_projet_id,
        cs.task_id AS cs_task_id,
        cs.statut_lien AS cs_statut_lien
    FROM llx_facture fac
    INNER JOIN llx_facturedet facdet ON facdet.fk_facture = fac.rowid
    LEFT JOIN llx_facturedet prev_det ON prev_det.rowid = facdet.fk_prev_id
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
)
SELECT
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
    COALESCE(proj.fk_soc, 0) AS proj_soc_id,
    CASE WHEN b.resolved_projet_id > 0 AND COALESCE(proj.fk_soc, 0) > 0 AND b.fk_soc = proj.fk_soc THEN 1 ELSE 0 END AS is_same_tier,
    b.facdet,
    b.fk_prev_id,
    b.rang,
    b.description,
    b.qty,
    b.subprice,
    b.remise_percent,
    b.situation_percent,
    b.wec_fae,
    b.total_ht,
    b.account_number,
    prod.rowid AS prod_id,
    prod.ref AS prod_ref,
    prod.label AS prod_label,
    b.resolved_dev_id AS dev,
    b.devdet_id AS devdet,
    b.resolved_projet_id AS projet,
    proj.ref AS projet_ref,
    proj.title AS projet_titre,
    COALESCE(stp_final.nb_tasks, 0) AS nb_tasks_projet,
    CASE
        WHEN b.resolved_projet_id > 0 AND COALESCE(proj.fk_soc, 0) > 0 AND b.fk_soc <> proj.fk_soc THEN 0
        WHEN b.cs_task_id IS NOT NULL THEN b.cs_task_id
        WHEN EXISTS (
            SELECT 1 FROM special_prefixes sp
            WHERE sp.entity IN (0, b.entity)
              AND sp.pattern <> ''
              AND b.account_number LIKE sp.pattern
        ) THEN -1
        WHEN b.resolved_projet_id > 0 AND COALESCE(stp_final.nb_tasks, 0) = 0 THEN -1
        ELSE 0
    END AS task,
    CASE
        WHEN b.resolved_projet_id > 0 AND COALESCE(proj.fk_soc, 0) > 0 AND b.fk_soc <> proj.fk_soc THEN 'AUTRE_TIERS'
        WHEN b.cs_statut_lien IS NOT NULL THEN b.cs_statut_lien
        WHEN EXISTS (
            SELECT 1 FROM special_prefixes sp
            WHERE sp.entity IN (0, b.entity)
              AND sp.pattern <> ''
              AND b.account_number LIKE sp.pattern
        ) THEN 'COMPTE_SPECIAL'
        WHEN b.resolved_projet_id > 0 AND COALESCE(stp_final.nb_tasks, 0) = 0 THEN 'PROJET_SEUL'
        ELSE 'ORPHELIN'
    END AS statut_lien
FROM base_lignes b
INNER JOIN llx_societe soc ON soc.rowid = b.fk_soc
LEFT JOIN llx_projet proj ON proj.rowid = b.resolved_projet_id
LEFT JOIN stats_taches_projet stp_final ON stp_final.projet_id = b.resolved_projet_id
LEFT JOIN llx_product prod ON prod.rowid = b.resolved_prod_id;
