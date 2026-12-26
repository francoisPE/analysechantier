CREATE OR REPLACE VIEW llx_an_controle_mensuel AS
WITH natif_fac AS (
    SELECT
        f.entity,
        YEAR(f.datef) AS annee,
        DATE_FORMAT(f.datef, '%Y-%m') AS mois,
        COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id,
        'NATIF_FAC' AS source_type,
        COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_sell, ''), '700000') AS account_number,
        ROUND(SUM(fd.total_ht), 2) AS montant_ht,
        0 AS prorata
    FROM llx_facture f
    INNER JOIN llx_facturedet fd ON fd.fk_facture = f.rowid
    LEFT JOIN llx_societe_remise_except rem_ac ON rem_ac.fk_facture_line = fd.rowid
    LEFT JOIN llx_facture src_fac_ac ON src_fac_ac.rowid = rem_ac.fk_facture_source AND src_fac_ac.type = 3
    LEFT JOIN llx_accounting_account aa ON aa.rowid = fd.fk_code_ventilation
    LEFT JOIN llx_product prod ON prod.rowid = fd.fk_product
    LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM llx_an_devfac GROUP BY fac) df ON df.fac = f.rowid
    LEFT JOIN llx_propal dev ON dev.rowid = df.dev
    WHERE f.fk_statut > 0
      AND f.type != 3
      AND src_fac_ac.rowid IS NULL
      AND fd.product_type IN (0, 1)
    GROUP BY f.entity, annee, mois, projet_id, account_number
),
natif_prorata AS (
    SELECT
        f.entity,
        YEAR(f.datef) AS annee,
        DATE_FORMAT(f.datef, '%Y-%m') AS mois,
        COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id,
        'NATIF_PRORATA' AS source_type,
        'PRORATA' AS account_number,
        0 AS montant_ht,
        ROUND(SUM(COALESCE(f.prorata_discount, 0)), 2) AS prorata
    FROM llx_facture f
    LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM llx_an_devfac GROUP BY fac) df ON df.fac = f.rowid
    LEFT JOIN llx_propal dev ON dev.rowid = df.dev
    WHERE f.fk_statut > 0
      AND f.type != 3
      AND COALESCE(f.prorata_discount, 0) != 0
    GROUP BY f.entity, annee, mois, projet_id
),
natif_faf AS (
    SELECT
        ff.entity,
        YEAR(ff.datef) AS annee,
        DATE_FORMAT(ff.datef, '%Y-%m') AS mois,
        COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id,
        'NATIF_FAF' AS source_type,
        COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') AS account_number,
        ROUND(SUM(ffd.total_ht), 2) AS montant_ht,
        0 AS prorata
    FROM llx_facture_fourn ff
    INNER JOIN llx_facture_fourn_det ffd ON ffd.fk_facture_fourn = ff.rowid
    LEFT JOIN llx_societe_remise_except rem_ac ON rem_ac.fk_invoice_supplier_line = ffd.rowid
    LEFT JOIN llx_facture_fourn src_faf_ac ON src_faf_ac.rowid = rem_ac.fk_invoice_supplier_source AND src_faf_ac.type = 3
    LEFT JOIN llx_accounting_account aa ON aa.rowid = ffd.fk_code_ventilation
    LEFT JOIN llx_product prod ON prod.rowid = ffd.fk_product
    LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_an_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid
    LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
    WHERE ff.fk_statut > 0
      AND ff.type != 3
      AND src_faf_ac.rowid IS NULL
      AND ffd.product_type != 9
    GROUP BY ff.entity, annee, mois, projet_id, account_number
),
compta_fac AS (
    SELECT
        sub.entity,
        YEAR(sub.datef) AS annee,
        DATE_FORMAT(sub.datef, '%Y-%m') AS mois,
        sub.projet_id,
        'COMPTA_FAC' AS source_type,
        sub.numero_compte AS account_number,
        ROUND(SUM(sub.credit - sub.debit), 2) AS montant_ht,
        0 AS prorata
    FROM (
        SELECT DISTINCT bk.rowid, bk.entity, f.datef, COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, bk.numero_compte, bk.credit, bk.debit
        FROM llx_accounting_bookkeeping bk
        INNER JOIN llx_facture f ON f.rowid = bk.fk_doc
        LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM llx_an_devfac GROUP BY fac) df ON df.fac = f.rowid
        LEFT JOIN llx_propal dev ON dev.rowid = df.dev
        WHERE bk.doc_type = 'customer_invoice'
    ) sub
    GROUP BY sub.entity, annee, mois, sub.projet_id, sub.numero_compte
),
compta_faf AS (
    SELECT
        sub.entity,
        YEAR(sub.datef) AS annee,
        DATE_FORMAT(sub.datef, '%Y-%m') AS mois,
        sub.projet_id,
        'COMPTA_FAF' AS source_type,
        sub.numero_compte AS account_number,
        ROUND(SUM(sub.debit - sub.credit), 2) AS montant_ht,
        0 AS prorata
    FROM (
        SELECT DISTINCT bk.rowid, bk.entity, ff.datef, COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, bk.numero_compte, bk.debit, bk.credit
        FROM llx_accounting_bookkeeping bk
        INNER JOIN llx_facture_fourn ff ON ff.rowid = bk.fk_doc
        LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_an_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid
        LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
        WHERE bk.doc_type = 'supplier_invoice'
    ) sub
    GROUP BY sub.entity, annee, mois, sub.projet_id, sub.numero_compte
),
union_all AS (
    SELECT * FROM natif_fac
    UNION ALL SELECT * FROM natif_prorata
    UNION ALL SELECT * FROM natif_faf
    UNION ALL SELECT * FROM compta_fac
    UNION ALL SELECT * FROM compta_faf
)
SELECT
    u.entity,
    u.annee,
    u.mois,
    u.projet_id,
    COALESCE(p.ref, 'SANS-PROJ') AS projet_ref,
    COALESCE(p.title, 'Sans projet rattaché') AS projet_titre,
    u.source_type,
    u.account_number,
    u.montant_ht,
    u.prorata
FROM union_all u
LEFT JOIN llx_projet p ON p.rowid = u.projet_id;
