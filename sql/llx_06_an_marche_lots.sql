CREATE OR REPLACE VIEW llx_an_marche_lots AS
-- 1. Lots en Factures de Situation (regroupés par projet + situation_cycle_ref)
SELECT
    f.entity AS entity,
    COALESCE(f.fk_projet, 0) AS projet_id,
    COALESCE(NULLIF(f.situation_cycle_ref, ''), CONCAT('SIT-', f.rowid)) AS cycle_ref,
    CAST(SUBSTRING_INDEX(GROUP_CONCAT(f.rowid ORDER BY f.datef DESC, f.rowid DESC SEPARATOR ','), ',', 1) AS UNSIGNED) AS last_fac_id,
    CAST(SUBSTRING_INDEX(GROUP_CONCAT(f.rowid ORDER BY f.datef DESC, f.rowid DESC SEPARATOR ','), ',', 1) AS CHAR) AS fac_ids,
    MAX(f.datef) AS last_fac_date,
    GROUP_CONCAT(DISTINCT f.ref ORDER BY f.datef ASC, f.rowid ASC SEPARATOR ', ') AS fac_refs,
    GROUP_CONCAT(DISTINCT c.rowid ORDER BY c.rowid ASC SEPARATOR ',') AS os_ids,
    GROUP_CONCAT(DISTINCT c.ref ORDER BY c.ref ASC SEPARATOR ', ') AS os_refs,
    GROUP_CONCAT(DISTINCT p.rowid ORDER BY p.rowid ASC SEPARATOR ',') AS devis_ids,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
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
    COALESCE(f.fk_projet, 0) AS projet_id,
    CONCAT('FAC-', f.ref) AS cycle_ref,
    f.rowid AS last_fac_id,
    CAST(f.rowid AS CHAR) AS fac_ids,
    f.datef AS last_fac_date,
    f.ref AS fac_refs,
    GROUP_CONCAT(DISTINCT c.rowid ORDER BY c.rowid ASC SEPARATOR ',') AS os_ids,
    GROUP_CONCAT(DISTINCT c.ref ORDER BY c.ref ASC SEPARATOR ', ') AS os_refs,
    GROUP_CONCAT(DISTINCT p.rowid ORDER BY p.rowid ASC SEPARATOR ',') AS devis_ids,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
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
GROUP BY f.entity, COALESCE(f.fk_projet, 0), f.rowid, f.ref, f.datef

UNION ALL

-- 3. Commandes clients (OS) validées sans aucune facture (ni situation ni standard)
SELECT
    c.entity AS entity,
    COALESCE(c.fk_projet, 0) AS projet_id,
    CONCAT('OS-', c.ref) AS cycle_ref,
    0 AS last_fac_id,
    '' AS fac_ids,
    NULL AS last_fac_date,
    '' AS fac_refs,
    CAST(c.rowid AS CHAR) AS os_ids,
    c.ref AS os_refs,
    GROUP_CONCAT(DISTINCT p.rowid ORDER BY p.rowid ASC SEPARATOR ',') AS devis_ids,
    GROUP_CONCAT(DISTINCT p.ref ORDER BY p.ref ASC SEPARATOR ', ') AS devis_refs,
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
GROUP BY c.entity, COALESCE(c.fk_projet, 0), c.rowid, c.ref

UNION ALL

-- 4. Devis signés/facturés sans OS ni facture
SELECT
    p.entity AS entity,
    COALESCE(p.fk_projet, 0) AS projet_id,
    CONCAT('DEV-', p.ref) AS cycle_ref,
    0 AS last_fac_id,
    '' AS fac_ids,
    NULL AS last_fac_date,
    '' AS fac_refs,
    '' AS os_ids,
    '' AS os_refs,
    CAST(p.rowid AS CHAR) AS devis_ids,
    p.ref AS devis_refs,
    'DEVIS_SEUL' AS lot_type
FROM llx_propal p
WHERE p.fk_statut IN (2, 4)
  AND NOT EXISTS (
      SELECT 1
      FROM llx_element_element ee
      WHERE (ee.sourcetype = 'propal' AND ee.fk_source = p.rowid AND ee.targettype IN ('commande', 'facture'))
         OR (ee.targettype = 'propal' AND ee.fk_target = p.rowid AND ee.sourcetype IN ('commande', 'facture'))
  );
