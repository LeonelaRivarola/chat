-- Asistente con IA (Cerebras gpt-oss-120b u otro modelo compatible con la API de OpenAI)
-- Una sentencia por columna: compatible con MySQL, MariaDB y TiDB, y reejecutable con bin/migrate.php.

CREATE TABLE settings (
  k VARCHAR(64) NOT NULL,
  v MEDIUMTEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (k)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Base de conocimiento: documentos que la IA usa para responder
CREATE TABLE ai_documents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(200) NOT NULL,
  content MEDIUMTEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  source_name VARCHAR(255) NULL COMMENT 'Archivo original, si se subio uno',
  created_by INT UNSIGNED NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ai_docs_active (is_active)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registro de cada llamada a la IA (consumo y errores)
CREATE TABLE ai_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id INT UNSIGNED NULL,
  kind VARCHAR(16) NOT NULL DEFAULT 'reply' COMMENT 'reply / test',
  model VARCHAR(80) NULL,
  prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  tools VARCHAR(500) NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ai_log_created (created_at)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE conversations ADD COLUMN ai_paused TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = la atiende una persona (la IA no responde)';
ALTER TABLE conversations ADD COLUMN ai_pending_at DATETIME NULL COMMENT 'Mensaje del cliente pendiente de respuesta de la IA';
ALTER TABLE conversations ADD COLUMN ai_lock_until DATETIME NULL;
ALTER TABLE conversations ADD COLUMN ai_verify_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE conversations ADD KEY idx_conv_ai_pending (ai_pending_at);
ALTER TABLE messages ADD COLUMN is_ai TINYINT(1) NOT NULL DEFAULT 0;
