CREATE OR REPLACE VIEW llx_an_marche_lots AS
-- 1. Lots en Factures de Situation (regroupés par projet + situation_cycle_ref)
SELECT
    f.entity AS entity,
    COALESCE(f.fk_projet, 0) AS projet,
    COALESCE(NULLIF(f.situation_cycle_ref, ''), CONCAT('SIT-', f.rowid)) AS cycle_ref,
    CAST(SUBSTRING_INDEX(GROUP_CONCAT(f.rowid ORDER BY f.datef DESC, f.rowid DESC SEPARATOR ','), ',', 1) AS UNSIGNED) AS last_fac_id,
    MAX(f.datef) AS last_fac_date,
    GROUP_CONCAT(DISTINCT f.ref ORDER BY f.datef ASC, f.rowid ASC SEPARATOR ', ') AS fac_refs,
    GROUP_CONCAT(DISTINCT c.ref ORDER BY c.ref ASC SEPARATOR ', ') AS os_refs,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
    COALESCE((SELECT SUM(p2.total_ht) FROM llx_propal p2 WHERE FIND_IN_SET(p2.rowid, GROUP_CONCAT(DISTINCT p.rowid))), 0) AS devis_ht,
    COALESCE((SELECT SUM(c2.total_ht) FROM llx_commande c2 WHERE FIND_IN_SET(c2.rowid, GROUP_CONCAT(DISTINCT c.rowid))), 0) AS os_ht,
    COALESCE((
        SELECT SUM(fd.qty * fd.subprice * (1 - COALESCE(fd.remise_percent, 0) / 100))
        FROM llx_facturedet fd
        WHERE fd.fk_facture = CAST(SUBSTRING_INDEX(GROUP_CONCAT(f.rowid ORDER BY f.datef DESC, f.rowid DESC SEPARATOR ','), ',', 1) AS UNSIGNED)
          AND fd.product_type IN (0, 1)
          AND COALESCE(fd.fk_remise_except, 0) = 0
    ), 0) AS fac_ht,
    COALESCE((
        SELECT SUM(fd.qty * fd.subprice * (1 - COALESCE(fd.remise_percent, 0) / 100))
        FROM llx_facturedet fd
        WHERE fd.fk_facture = CAST(SUBSTRING_INDEX(GROUP_CONCAT(f.rowid ORDER BY f.datef DESC, f.rowid DESC SEPARATOR ','), ',', 1) AS UNSIGNED)
          AND fd.product_type IN (0, 1)
          AND COALESCE(fd.fk_remise_except, 0) = 0
    ), 0) AS retained_ht,
    'SITUATION' AS lot_type
FROM llx_facture f
LEFT JOIN llx_element_element ee_fc ON (
    (ee_fc.sourcetype = 'commande' AND ee_fc.targettype = 'facture' AND ee_fc.fk_target = f.rowid)
    OR (ee_fc.sourcetype = 'facture' AND ee_fc.fk_source = f.rowid AND ee_fc.targettype = 'commande')
)
LEFT JOIN llx_commande c ON (
    c.rowid = CASE WHEN ee_fc.sourcetype = 'commande' THEN ee_fc.fk_source ELSE ee_fc.fk_target END
    AND c.fk_statut >= 1
)
LEFT JOIN llx_element_element ee_cp ON (
    (ee_cp.sourcetype = 'propal' AND ee_cp.targettype = 'commande' AND ee_cp.fk_target = c.rowid)
    OR (ee_cp.sourcetype = 'commande' AND ee_cp.fk_source = c.rowid AND ee_cp.targettype = 'propal')
    OR (ee_cp.sourcetype = 'propal' AND ee_cp.targettype = 'facture' AND ee_cp.fk_target = f.rowid)
    OR (ee_cp.sourcetype = 'facture' AND ee_cp.fk_source = f.rowid AND ee_cp.targettype = 'propal')
)
LEFT JOIN llx_propal p ON (
    p.rowid = CASE WHEN ee_cp.sourcetype = 'propal' THEN ee_cp.fk_source ELSE ee_cp.fk_target END
    AND p.fk_statut IN (2, 4)
)
WHERE f.type = 5
  AND f.fk_statut > 0
GROUP BY f.entity, COALESCE(f.fk_projet, 0), COALESCE(NULLIF(f.situation_cycle_ref, ''), CONCAT('SIT-', f.rowid))

UNION ALL

-- 2. Factures clients standard et avoirs validés (hors situations et hors acomptes)
SELECT
    f.entity AS entity,
    COALESCE(f.fk_projet, 0) AS projet,
    CONCAT('FAC-', f.ref) AS cycle_ref,
    f.rowid AS last_fac_id,
    f.datef AS last_fac_date,
    f.ref AS fac_refs,
    GROUP_CONCAT(DISTINCT c.ref ORDER BY c.ref ASC SEPARATOR ', ') AS os_refs,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
    COALESCE((SELECT SUM(p2.total_ht) FROM llx_propal p2 WHERE FIND_IN_SET(p2.rowid, GROUP_CONCAT(DISTINCT p.rowid))), 0) AS devis_ht,
    COALESCE((SELECT SUM(c2.total_ht) FROM llx_commande c2 WHERE FIND_IN_SET(c2.rowid, GROUP_CONCAT(DISTINCT c.rowid))), 0) AS os_ht,
    f.total_ht AS fac_ht,
    f.total_ht AS retained_ht,
    'FACTURE_STANDARD' AS lot_type
FROM llx_facture f
LEFT JOIN llx_element_element ee_fc ON (
    (ee_fc.sourcetype = 'commande' AND ee_fc.targettype = 'facture' AND ee_fc.fk_target = f.rowid)
    OR (ee_fc.sourcetype = 'facture' AND ee_fc.fk_source = f.rowid AND ee_fc.targettype = 'commande')
)
LEFT JOIN llx_commande c ON (
    c.rowid = CASE WHEN ee_fc.sourcetype = 'commande' THEN ee_fc.fk_source ELSE ee_fc.fk_target END
    AND c.fk_statut >= 1
)
LEFT JOIN llx_element_element ee_cp ON (
    (ee_cp.sourcetype = 'propal' AND ee_cp.targettype = 'commande' AND ee_cp.fk_target = c.rowid)
    OR (ee_cp.sourcetype = 'commande' AND ee_cp.fk_source = c.rowid AND ee_cp.targettype = 'propal')
    OR (ee_cp.sourcetype = 'propal' AND ee_cp.targettype = 'facture' AND ee_cp.fk_target = f.rowid)
    OR (ee_cp.sourcetype = 'facture' AND ee_cp.fk_source = f.rowid AND ee_cp.targettype = 'propal')
)
LEFT JOIN llx_propal p ON (
    p.rowid = CASE WHEN ee_cp.sourcetype = 'propal' THEN ee_cp.fk_source ELSE ee_cp.fk_target END
    AND p.fk_statut IN (2, 4)
)
WHERE f.type IN (0, 2)
  AND f.fk_statut > 0
GROUP BY f.entity, COALESCE(f.fk_projet, 0), f.rowid, f.ref, f.datef, f.total_ht

UNION ALL

-- 3. Commandes clients (OS) validées sans aucune facture
SELECT
    c.entity AS entity,
    COALESCE(c.fk_projet, 0) AS projet,
    CONCAT('OS-', c.ref) AS cycle_ref,
    0 AS last_fac_id,
    NULL AS last_fac_date,
    '' AS fac_refs,
    c.ref AS os_refs,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
    COALESCE((SELECT SUM(p2.total_ht) FROM llx_propal p2 WHERE FIND_IN_SET(p2.rowid, GROUP_CONCAT(DISTINCT p.rowid))), 0) AS devis_ht,
    c.total_ht AS os_ht,
    0 AS fac_ht,
    c.total_ht AS retained_ht,
    'OS_SANS_FACTURE' AS lot_type
FROM llx_commande c
LEFT JOIN llx_element_element ee_cp ON (
    (ee_cp.sourcetype = 'propal' AND ee_cp.targettype = 'commande' AND ee_cp.fk_target = c.rowid)
    OR (ee_cp.sourcetype = 'commande' AND ee_cp.fk_source = c.rowid AND ee_cp.targettype = 'propal')
)
LEFT JOIN llx_propal p ON (
    p.rowid = CASE WHEN ee_cp.sourcetype = 'propal' THEN ee_cp.fk_source ELSE ee_cp.fk_target END
    AND p.fk_statut IN (2, 4)
)
WHERE c.fk_statut >= 1
  AND NOT EXISTS (
      SELECT 1
      FROM llx_element_element ee_fc
      INNER JOIN llx_facture f ON (
          f.rowid = CASE WHEN ee_fc.sourcetype = 'facture' THEN ee_fc.fk_source ELSE ee_fc.fk_target END
          AND f.type IN (0, 2, 5)
          AND f.fk_statut > 0
      )
      WHERE (ee_fc.sourcetype = 'commande' AND ee_fc.fk_source = c.rowid AND ee_fc.targettype = 'facture')
         OR (ee_fc.sourcetype = 'facture' AND ee_fc.targettype = 'commande' AND ee_fc.fk_target = c.rowid)
  )
GROUP BY c.entity, COALESCE(c.fk_projet, 0), c.rowid, c.ref, c.total_ht

UNION ALL

-- 4. Devis signés/facturés sans OS ni facture
SELECT
    p.entity AS entity,
    COALESCE(p.fk_projet, 0) AS projet,
    CONCAT('DEV-', p.ref) AS cycle_ref,
    0 AS last_fac_id,
    NULL AS last_fac_date,
    '' AS fac_refs,
    '' AS os_refs,
    p.ref AS devis_refs,
    p.total_ht AS devis_ht,
    0 AS os_ht,
    0 AS fac_ht,
    p.total_ht AS retained_ht,
    'DEVIS_SEUL' AS lot_type
FROM llx_propal p
WHERE p.fk_statut IN (2, 4)
  AND NOT EXISTS (
      SELECT 1
      FROM llx_element_element ee
      WHERE (ee.sourcetype = 'propal' AND ee.fk_source = p.rowid AND ee.targettype IN ('commande', 'facture'))
         OR (ee.targettype = 'propal' AND ee.fk_target = p.rowid AND ee.sourcetype IN ('commande', 'facture'))
  );
