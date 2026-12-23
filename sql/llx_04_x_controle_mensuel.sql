CREATE OR REPLACE VIEW llx_x_controle_mensuel AS
WITH natif_fac AS (
    SELECT
        f.entity,
        YEAR(f.datef) AS annee,
        DATE_FORMAT(f.datef, '%Y-%m') AS mois,
        COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id,
        ROUND(SUM(f.total_ht + COALESCE(ac_ded.tot_acompte_deduit_ht, 0)), 2) AS tab_fac,
        ROUND(SUM(COALESCE(f.prorata_discount, 0)), 2) AS prorata,
        0 AS tab_faf,
        0 AS cpt_fac,
        0 AS cpt_faf
    FROM llx_facture f
    LEFT JOIN (
        SELECT fd_ac.fk_facture, SUM(ABS(fd_ac.total_ht)) AS tot_acompte_deduit_ht
        FROM llx_facturedet fd_ac
        INNER JOIN llx_societe_remise_except rem ON rem.fk_facture_line = fd_ac.rowid
        INNER JOIN llx_facture src_fac ON src_fac.rowid = rem.fk_facture_source
        WHERE src_fac.type = 3
        GROUP BY fd_ac.fk_facture
    ) ac_ded ON ac_ded.fk_facture = f.rowid
    LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM llx_x_devfac GROUP BY fac) df ON df.fac = f.rowid
    LEFT JOIN llx_propal dev ON dev.rowid = df.dev
    WHERE f.fk_statut > 0
      AND f.type != 3
      AND EXISTS (
          SELECT 1 FROM llx_facturedet fd
          LEFT JOIN llx_accounting_account aa ON aa.rowid = fd.fk_code_ventilation
          LEFT JOIN llx_product prod ON prod.rowid = fd.fk_product
          WHERE fd.fk_facture = f.rowid AND fd.product_type IN (0, 1)
            AND COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_sell, ''), '700000') LIKE '7%'
      )
    GROUP BY f.entity, annee, mois, projet_id
),
natif_faf AS (
    SELECT
        ff.entity,
        YEAR(ff.datef) AS annee,
        DATE_FORMAT(ff.datef, '%Y-%m') AS mois,
        COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id,
        -ROUND(SUM(CASE WHEN COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') LIKE '7%' THEN ffd.total_ht ELSE 0 END), 2) AS tab_fac,
        0 AS prorata,
        ROUND(SUM(CASE WHEN COALESCE(NULLIF(aa.account_number, ''), NULLIF(prod.accountancy_code_buy, ''), '600000') LIKE '6%' THEN ffd.total_ht ELSE 0 END) + COALESCE(MAX(ac_ded_f.tot_acompte_deduit_ht), 0), 2) AS tab_faf,
        0 AS cpt_fac,
        0 AS cpt_faf
    FROM llx_facture_fourn ff
    INNER JOIN llx_facture_fourn_det ffd ON ffd.fk_facture_fourn = ff.rowid
    LEFT JOIN llx_accounting_account aa ON aa.rowid = ffd.fk_code_ventilation
    LEFT JOIN llx_product prod ON prod.rowid = ffd.fk_product
    LEFT JOIN (
        SELECT ffd_ac.fk_facture_fourn, SUM(ABS(ffd_ac.total_ht)) AS tot_acompte_deduit_ht
        FROM llx_facture_fourn_det ffd_ac
        INNER JOIN llx_societe_remise_except rem ON rem.fk_invoice_supplier_line = ffd_ac.rowid
        INNER JOIN llx_facture_fourn src_faf ON src_faf.rowid = rem.fk_invoice_supplier_source
        WHERE src_faf.type = 3
        GROUP BY ffd_ac.fk_facture_fourn
    ) ac_ded_f ON ac_ded_f.fk_facture_fourn = ff.rowid
    LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid
    LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
    WHERE ff.fk_statut > 0
      AND ff.type != 3
      AND ffd.product_type != 9
    GROUP BY ff.entity, annee, mois, projet_id
),
compta_fac AS (
    SELECT
        sub.entity,
        YEAR(sub.datef) AS annee,
        DATE_FORMAT(sub.datef, '%Y-%m') AS mois,
        sub.projet_id,
        0 AS tab_fac,
        0 AS prorata,
        0 AS tab_faf,
        ROUND(SUM(sub.credit - sub.debit), 2) AS cpt_fac,
        0 AS cpt_faf
    FROM (
        SELECT DISTINCT bk.rowid, bk.entity, f.datef, COALESCE(f.fk_projet, dev.fk_projet, 0) AS projet_id, bk.credit, bk.debit
        FROM llx_accounting_bookkeeping bk
        INNER JOIN llx_facture f ON f.rowid = bk.fk_doc
        LEFT JOIN (SELECT fac, MIN(dev) AS dev FROM llx_x_devfac GROUP BY fac) df ON df.fac = f.rowid
        LEFT JOIN llx_propal dev ON dev.rowid = df.dev
        WHERE bk.doc_type = 'customer_invoice' AND bk.numero_compte LIKE '7%'
        UNION ALL
        SELECT DISTINCT bk.rowid, bk.entity, ff.datef, COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, bk.credit, bk.debit
        FROM llx_accounting_bookkeeping bk
        INNER JOIN llx_facture_fourn ff ON ff.rowid = bk.fk_doc
        LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid
        LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
        WHERE bk.doc_type = 'supplier_invoice' AND bk.numero_compte LIKE '7%'
    ) sub
    GROUP BY sub.entity, annee, mois, sub.projet_id
),
compta_faf AS (
    SELECT
        sub.entity,
        YEAR(sub.datef) AS annee,
        DATE_FORMAT(sub.datef, '%Y-%m') AS mois,
        sub.projet_id,
        0 AS tab_fac,
        0 AS prorata,
        0 AS tab_faf,
        0 AS cpt_fac,
        ROUND(SUM(sub.debit - sub.credit), 2) AS cpt_faf
    FROM (
        SELECT DISTINCT bk.rowid, bk.entity, ff.datef, COALESCE(ff.fk_projet, cde.fk_projet, 0) AS projet_id, bk.debit, bk.credit
        FROM llx_accounting_bookkeeping bk
        INNER JOIN llx_facture_fourn ff ON ff.rowid = bk.fk_doc
        LEFT JOIN (SELECT faf, MIN(cde) AS cde FROM llx_x_cdefaf GROUP BY faf) cf ON cf.faf = ff.rowid
        LEFT JOIN llx_commande_fournisseur cde ON cde.rowid = cf.cde
        WHERE bk.doc_type = 'supplier_invoice' AND bk.numero_compte LIKE '6%'
    ) sub
    GROUP BY sub.entity, annee, mois, sub.projet_id
),
union_all_data AS (
    SELECT * FROM natif_fac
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
    ROUND(SUM(u.tab_fac), 2) AS tab_fac,
    ROUND(SUM(u.prorata), 2) AS prorata,
    ROUND(SUM(u.tab_faf), 2) AS tab_faf,
    ROUND(SUM(u.cpt_fac), 2) AS cpt_fac,
    ROUND(SUM(u.cpt_faf), 2) AS cpt_faf
FROM union_all_data u
LEFT JOIN llx_projet p ON p.rowid = u.projet_id
GROUP BY u.entity, u.annee, u.mois, u.projet_id, projet_ref, projet_titre;
