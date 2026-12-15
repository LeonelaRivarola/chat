-- Vista del panel de cliente segun el departamento del operador.
-- full = completa, billing = administracion, support = soporte.

ALTER TABLE departments ADD COLUMN panel_view VARCHAR(16) NOT NULL DEFAULT 'full' COMMENT 'full / billing / support';

UPDATE departments SET panel_view = 'support' WHERE panel_view = 'full' AND (name LIKE '%soporte%' OR name LIKE '%tecnic%');
UPDATE departments SET panel_view = 'billing' WHERE panel_view = 'full' AND (name LIKE '%administra%' OR name LIKE '%cobranza%' OR name LIKE '%factura%');
