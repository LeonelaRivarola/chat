-- Cortes masivos: la IA lee el grupo interno de soporte y lleva el registro de cortes activos/resueltos.

-- Grupos de WhatsApp donde esta el numero (para elegir cual es el de cortes)
CREATE TABLE wa_groups (
  jid VARCHAR(80) NOT NULL,
  name VARCHAR(200) NULL,
  last_message_at DATETIME NULL,
  PRIMARY KEY (jid)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE outages (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  status ENUM('active','resolved') NOT NULL DEFAULT 'active',
  zone VARCHAR(255) NOT NULL COMMENT 'Zona normalizada (ej: calle 5 esquina 108, General Pico)',
  detail VARCHAR(500) NULL,
  source ENUM('group','manual') NOT NULL DEFAULT 'group',
  source_wa_id VARCHAR(80) NULL COMMENT 'Mensaje del grupo que abrio el corte',
  source_text VARCHAR(1000) NULL,
  reported_by VARCHAR(120) NULL,
  created_by INT UNSIGNED NULL,
  started_at DATETIME NOT NULL,
  resolved_at DATETIME NULL,
  resolved_by VARCHAR(120) NULL,
  resolved_text VARCHAR(1000) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_outages_status (status, started_at),
  KEY idx_outages_source (source_wa_id)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mensajes del grupo de cortes: cola para la IA y registro de como se interpreto cada uno
CREATE TABLE outage_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  wa_id VARCHAR(80) NOT NULL,
  group_jid VARCHAR(80) NOT NULL,
  sender_name VARCHAR(120) NULL,
  body TEXT NOT NULL,
  quoted_wa_id VARCHAR(80) NULL,
  quoted_body VARCHAR(1000) NULL,
  sent_at DATETIME NOT NULL,
  status ENUM('pending','processing','done','error') NOT NULL DEFAULT 'pending',
  action VARCHAR(16) NULL COMMENT 'nuevo / resuelto / actualizar / ignorar / ambiguo',
  outage_id INT UNSIGNED NULL,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_outage_msg_wa (wa_id),
  KEY idx_outage_msg_status (status, id)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
