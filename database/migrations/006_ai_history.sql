-- La IA arranca de cero cuando una conversacion resuelta se reabre: solo lee los mensajes desde este id.
ALTER TABLE conversations ADD COLUMN ai_history_from BIGINT UNSIGNED NULL;
