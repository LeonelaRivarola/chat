-- Indices para el "hay novedades?" de la pantalla de los operadores (api/sync): leer el ultimo cambio
-- es una sola fila del indice en lugar de recorrer toda la tabla (TiDB cobra por filas leidas).
ALTER TABLE conversations ADD INDEX idx_conv_updated (updated_at);
ALTER TABLE contacts ADD INDEX idx_contacts_updated (updated_at);
