-- Adjudicación de licitaciones privadas (Fase 3). Cierra el loop demanda↔oferta: el demandante elige la cuenta
-- ofertante ganadora. Aditivas y retrocompatibles.
--
-- licitaciones tiene FULLTEXT + ~500K filas: MariaDB 10.4 rechaza INSTANT/LOCK=NONE, pero ALGORITHM=INPLACE,
-- LOCK=SHARED termina en segundos y NUNCA copia la tabla (mismo criterio que sql/035 y sql/038).
-- adjudicada_account_id apunta a la cuenta ofertante ganadora (su oferta vive en oferta_datos por
-- (account_id, licitacion_id)); no se declara FK sobre licitaciones para no forzar una copia.
ALTER TABLE licitaciones
    ADD COLUMN IF NOT EXISTS adjudicada_account_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS adjudicada_at DATETIME NULL,
    ALGORITHM=INPLACE, LOCK=SHARED;

-- Marca de cuándo el ofertante envió su oferta (invitacion estado = 'ofertada'). Tabla chica: ALTER normal.
ALTER TABLE licitacion_invitaciones
    ADD COLUMN IF NOT EXISTS ofertada_at DATETIME NULL;
