-- Chat WhatsApp - esquema inicial
-- Compatible con MySQL 8 / MariaDB 10.5+ (utf8mb4).
-- Todas las fechas se guardan en UTC (la conexion fuerza time_zone = '+00:00').
-- No duplica datos comerciales/tecnicos de ningun sistema externo:
-- solo guarda referencias (contacts.customer_ref) para consultarlos por adaptadores.

CREATE TABLE departments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE operators (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','supervisor','operator') NOT NULL DEFAULT 'operator',
  department_id INT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_operators_email (email),
  KEY idx_operators_department (department_id),
  CONSTRAINT fk_operators_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contacts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone VARCHAR(40) NOT NULL COMMENT 'Solo digitos tal como llegan en el JID de WhatsApp',
  phone_key VARCHAR(16) NOT NULL COMMENT 'Ultimos 10 digitos: clave de busqueda tolerante a formatos (549/15/0)',
  wa_jid VARCHAR(100) NULL,
  name VARCHAR(150) NULL COMMENT 'Nombre cargado por un operador',
  push_name VARCHAR(150) NULL COMMENT 'Nombre de perfil de WhatsApp',
  customer_ref VARCHAR(64) NULL COMMENT 'Referencia al abonado en el sistema de gestion (se carga a mano por ahora)',
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_contacts_phone (phone),
  KEY idx_contacts_phone_key (phone_key),
  KEY idx_contacts_customer_ref (customer_ref),
  KEY idx_contacts_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversations (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  contact_id INT UNSIGNED NOT NULL,
  status ENUM('open','pending','resolved') NOT NULL DEFAULT 'open',
  assigned_to INT UNSIGNED NULL,
  department_id INT UNSIGNED NULL,
  last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_message_preview VARCHAR(255) NULL,
  last_direction ENUM('in','out') NULL,
  unread_count INT UNSIGNED NOT NULL DEFAULT 0,
  first_response_at DATETIME NULL COMMENT 'NULL = todavia sin respuesta de un operador (conversacion nueva)',
  viewing_by INT UNSIGNED NULL,
  viewing_at DATETIME NULL,
  resolved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_conversations_contact (contact_id),
  KEY idx_conv_status_last (status, last_message_at, id),
  KEY idx_conv_assigned_status_last (assigned_to, status, last_message_at),
  KEY idx_conv_department (department_id),
  KEY idx_conv_last (last_message_at, id),
  CONSTRAINT fk_conv_contact FOREIGN KEY (contact_id) REFERENCES contacts (id) ON DELETE CASCADE,
  CONSTRAINT fk_conv_assigned FOREIGN KEY (assigned_to) REFERENCES operators (id) ON DELETE SET NULL,
  CONSTRAINT fk_conv_department FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE SET NULL,
  CONSTRAINT fk_conv_viewing FOREIGN KEY (viewing_by) REFERENCES operators (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id INT UNSIGNED NOT NULL,
  direction ENUM('in','out') NOT NULL,
  type ENUM('text','image','video','audio','document','sticker','other') NOT NULL DEFAULT 'text',
  body TEXT NULL,
  wa_message_id VARCHAR(128) NULL COMMENT 'key.id de WhatsApp (unico, evita duplicados)',
  quoted_message_id BIGINT UNSIGNED NULL,
  quoted_wa_id VARCHAR(128) NULL,
  quoted_preview VARCHAR(255) NULL,
  media_path VARCHAR(255) NULL COMMENT 'Ruta relativa dentro de storage/media (nunca publica)',
  media_mime VARCHAR(120) NULL,
  media_name VARCHAR(255) NULL,
  media_size INT UNSIGNED NULL,
  status ENUM('pending','sent','delivered','read','failed') NOT NULL DEFAULT 'sent',
  error VARCHAR(500) NULL,
  operator_id INT UNSIGNED NULL COMMENT 'Operador que envio el mensaje (NULL = entrante o enviado desde el telefono)',
  sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_messages_wa_id (wa_message_id),
  KEY idx_messages_conv_id (conversation_id, id),
  KEY idx_messages_conv_updated (conversation_id, updated_at),
  CONSTRAINT fk_messages_conv FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
  CONSTRAINT fk_messages_operator FOREIGN KEY (operator_id) REFERENCES operators (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Las notas internas viven en su propia tabla: nunca se mezclan con messages,
-- por lo que ningun codigo de envio a WhatsApp puede tomarlas por error.
CREATE TABLE internal_notes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id INT UNSIGNED NOT NULL,
  operator_id INT UNSIGNED NULL,
  kind ENUM('note','system') NOT NULL DEFAULT 'note',
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notes_conv (conversation_id, created_at),
  CONSTRAINT fk_notes_conv FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
  CONSTRAINT fk_notes_operator FOREIGN KEY (operator_id) REFERENCES operators (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE tags (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(60) NOT NULL,
  color VARCHAR(9) NOT NULL DEFAULT '#6b7280',
  PRIMARY KEY (id),
  UNIQUE KEY uq_tags_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversation_tags (
  conversation_id INT UNSIGNED NOT NULL,
  tag_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (conversation_id, tag_id),
  KEY idx_ct_tag (tag_id),
  CONSTRAINT fk_ct_conv FOREIGN KEY (conversation_id) REFERENCES conversations (id) ON DELETE CASCADE,
  CONSTRAINT fk_ct_tag FOREIGN KEY (tag_id) REFERENCES tags (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Respuestas rapidas y plantillas (se invocan escribiendo "/atajo" en el chat).
CREATE TABLE quick_replies (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  shortcut VARCHAR(40) NOT NULL,
  title VARCHAR(120) NOT NULL,
  body TEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_quick_shortcut (shortcut),
  CONSTRAINT fk_quick_operator FOREIGN KEY (created_by) REFERENCES operators (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eventos crudos de webhook: permiten idempotencia, reintentos y diagnostico.
CREATE TABLE webhook_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_key CHAR(40) NOT NULL,
  event VARCHAR(60) NOT NULL,
  instance VARCHAR(100) NULL,
  payload MEDIUMTEXT NOT NULL,
  status ENUM('received','processed','failed','ignored') NOT NULL DEFAULT 'received',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_webhook_event_key (event_key),
  KEY idx_webhook_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  operator_id INT UNSIGNED NULL,
  action VARCHAR(60) NOT NULL,
  entity VARCHAR(40) NULL,
  entity_id BIGINT UNSIGNED NULL,
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_entity (entity, entity_id),
  KEY idx_audit_operator (operator_id, created_at),
  KEY idx_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE error_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source VARCHAR(60) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  context TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_error_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ip VARCHAR(45) NOT NULL,
  email VARCHAR(190) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_ip (ip, created_at),
  KEY idx_login_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Estado liviano de la aplicacion (ultimo evento recibido, estado de conexion informado por webhook, etc.)
CREATE TABLE app_state (
  k VARCHAR(60) NOT NULL,
  v VARCHAR(500) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
