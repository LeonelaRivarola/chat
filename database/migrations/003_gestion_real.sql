-- Integracion con Gestion Real: el telefono se asocia a un cliente por DNI/CUIT.
-- customer_ref (ya existente) pasa a guardar el idcustomer de Gestion Real.
-- No se copian datos comerciales: solo la referencia. La ficha se consulta a la API y se cachea unos minutos en gr_cache.
-- Una columna por sentencia y sin AFTER: compatible con MySQL 5.7/8, MariaDB y TiDB, y se puede reintentar si quedo a medias.

ALTER TABLE contacts ADD COLUMN customer_doc VARCHAR(11) NULL COMMENT 'DNI o CUIT normalizado (solo digitos) con el que se asocio';
ALTER TABLE contacts ADD COLUMN customer_number VARCHAR(32) NULL COMMENT 'customer_number de Gestion Real (se usa para consultar conexiones)';
ALTER TABLE contacts ADD COLUMN customer_name VARCHAR(150) NULL COMMENT 'Nombre en Gestion Real al momento de asociar';
ALTER TABLE contacts ADD COLUMN customer_linked_at DATETIME NULL;
ALTER TABLE contacts ADD COLUMN customer_linked_by INT UNSIGNED NULL COMMENT 'Operador que asocio (NULL = automatico)';
ALTER TABLE contacts ADD COLUMN customer_link_source ENUM('operator','whatsapp','ai') NULL COMMENT 'operator = verificado, whatsapp/ai = informado por el cliente';
ALTER TABLE contacts ADD INDEX idx_contacts_customer_doc (customer_doc);

CREATE TABLE IF NOT EXISTS gr_cache (
  cache_key VARCHAR(120) NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  PRIMARY KEY (cache_key),
  KEY idx_gr_cache_fetched (fetched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
