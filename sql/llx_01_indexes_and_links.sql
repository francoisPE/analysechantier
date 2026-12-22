-- =========================================================================
-- 1. INDEX DE PERFORMANCE SUR LES TABLES DOLIBARR & EXTRAFIELDS
-- =========================================================================
CREATE INDEX idx_ee_types_ids ON llx_element_element (sourcetype, targettype, fk_source, fk_target);
CREATE INDEX idx_facturedet_fk_prev_id ON llx_facturedet (fk_prev_id);
CREATE INDEX idx_propaldet_ext_linktask ON llx_propaldet_extrafields (linktask);
CREATE INDEX idx_facturedet_ext_linktask ON llx_facturedet_extrafields (linktask);
CREATE INDEX idx_fafdet_ext_linktask ON llx_facture_fourn_det_extrafields (linktask);

-- =========================================================================
-- 2. VUES DE LIAISON ELEMENT_ELEMENT
-- =========================================================================
CREATE OR REPLACE VIEW llx_x_devfac AS
SELECT
    CASE WHEN ee.sourcetype = 'propal' THEN ee.fk_source ELSE ee.fk_target END AS dev,
    CASE WHEN ee.sourcetype = 'facture' THEN ee.fk_source ELSE ee.fk_target END AS fac
FROM llx_element_element ee
WHERE (ee.sourcetype = 'propal' AND ee.targettype = 'facture')
   OR (ee.sourcetype = 'facture' AND ee.targettype = 'propal');

CREATE OR REPLACE VIEW llx_x_devos AS
SELECT
    CASE WHEN ee.sourcetype = 'propal' THEN ee.fk_source ELSE ee.fk_target END AS dev,
    CASE WHEN ee.sourcetype = 'commande' THEN ee.fk_source ELSE ee.fk_target END AS os
FROM llx_element_element ee
WHERE (ee.sourcetype = 'propal' AND ee.targettype = 'commande')
   OR (ee.sourcetype = 'commande' AND ee.targettype = 'propal');

CREATE OR REPLACE VIEW llx_x_osfac AS
SELECT
    CASE WHEN ee.sourcetype = 'commande' THEN ee.fk_source ELSE ee.fk_target END AS os,
    CASE WHEN ee.sourcetype = 'facture' THEN ee.fk_source ELSE ee.fk_target END AS fac
FROM llx_element_element ee
WHERE (ee.sourcetype = 'commande' AND ee.targettype = 'facture')
   OR (ee.sourcetype = 'facture' AND ee.targettype = 'commande');

CREATE OR REPLACE VIEW llx_x_cdefaf AS
SELECT
    CASE WHEN ee.sourcetype = 'order_supplier' THEN ee.fk_source ELSE ee.fk_target END AS cde,
    CASE WHEN ee.sourcetype = 'invoice_supplier' THEN ee.fk_source ELSE ee.fk_target END AS faf
FROM llx_element_element ee
WHERE (ee.sourcetype = 'order_supplier' AND ee.targettype = 'invoice_supplier')
   OR (ee.sourcetype = 'invoice_supplier' AND ee.targettype = 'order_supplier');
