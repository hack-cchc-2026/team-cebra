-- Alertas: momento de la última revisión, para mostrar si el cron está corriendo.
ALTER TABLE alertas_config ADD COLUMN ultima_revision_at DATETIME NULL AFTER linea_base_at;
