-- Soporte para varios servidores web simultaneos sobre la misma base:
-- sesiones y archivos viven en la base (no en el disco de cada servidor) y los eventos de webhook se reclaman de forma atomica.

CREATE TABLE sessions (
  id VARCHAR(128) NOT NULL,
  data MEDIUMBLOB NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_sessions_updated (updated_at)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_chunks (
  media_key VARCHAR(80) NOT NULL,
  seq INT UNSIGNED NOT NULL,
  data MEDIUMBLOB NOT NULL,
  PRIMARY KEY (media_key, seq)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE webhook_events ADD COLUMN locked_until DATETIME NULL;
