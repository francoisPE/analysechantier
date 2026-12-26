CREATE OR REPLACE VIEW llx_an_devfac AS
SELECT
    CASE WHEN sourcetype = 'propal' THEN fk_source ELSE fk_target END AS dev,
    CASE WHEN sourcetype = 'facture' THEN fk_source ELSE fk_target END AS fac
FROM llx_element_element
WHERE (sourcetype = 'propal' AND targettype = 'facture')
   OR (sourcetype = 'facture' AND targettype = 'propal');

CREATE OR REPLACE VIEW llx_an_devos AS
SELECT
    CASE WHEN sourcetype = 'propal' THEN fk_source ELSE fk_target END AS dev,
    CASE WHEN sourcetype = 'commande' THEN fk_source ELSE fk_target END AS os
FROM llx_element_element
WHERE (sourcetype = 'propal' AND targettype = 'commande')
   OR (sourcetype = 'commande' AND targettype = 'propal');

CREATE OR REPLACE VIEW llx_an_osfac AS
SELECT
    CASE WHEN sourcetype = 'commande' THEN fk_source ELSE fk_target END AS os,
    CASE WHEN sourcetype = 'facture' THEN fk_source ELSE fk_target END AS fac
FROM llx_element_element
WHERE (sourcetype = 'commande' AND targettype = 'facture')
   OR (sourcetype = 'facture' AND targettype = 'commande');

CREATE OR REPLACE VIEW llx_an_cdefaf AS
SELECT
    CASE WHEN sourcetype = 'order_supplier' THEN fk_source ELSE fk_target END AS cde,
    CASE WHEN sourcetype = 'invoice_supplier' THEN fk_source ELSE fk_target END AS faf
FROM llx_element_element
WHERE (sourcetype = 'order_supplier' AND targettype = 'invoice_supplier')
   OR (sourcetype = 'invoice_supplier' AND targettype = 'order_supplier');
