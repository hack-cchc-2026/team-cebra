-- Pausa temporal de la API (429 repetidos): bloquea llamadas hasta esa hora sin detener todo el día.
ALTER TABLE api_cuota ADD COLUMN pausada_hasta DATETIME NULL AFTER detenida_motivo;
ALTER TABLE api_cuota ADD COLUMN pausa_motivo VARCHAR(255) NULL AFTER pausada_hasta;
