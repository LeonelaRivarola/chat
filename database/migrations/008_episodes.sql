-- Atenciones: cada vez que un cliente escribe y no hay una atencion abierta empieza una nueva (aunque sea el mismo numero).
-- Sirven para los reportes (cuantas resolvio la IA, cuantas se derivaron, etc.). No cambian el estado visible de la conversacion.
CREATE TABLE conversation_episodes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  conversation_id INT UNSIGNED NOT NULL,
  opened_at DATETIME NOT NULL,
  last_activity_at DATETIME NOT NULL,
  first_response_at DATETIME NULL,
  closed_at DATETIME NULL,
  close_reason VARCHAR(12) NULL COMMENT 'resolved (la cerro un operador) / idle (sin mensajes por X horas)',
  closed_by INT UNSIGNED NULL,
  in_count INT UNSIGNED NOT NULL DEFAULT 0,
  ai_count INT UNSIGNED NOT NULL DEFAULT 0,
  op_count INT UNSIGNED NOT NULL DEFAULT 0,
  handoff_area VARCHAR(20) NULL,
  estimated TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = reconstruida a partir del historial anterior',
  PRIMARY KEY (id),
  KEY idx_ep_conv_open (conversation_id, closed_at),
  KEY idx_ep_opened (opened_at),
  KEY idx_ep_idle (closed_at, last_activity_at)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
