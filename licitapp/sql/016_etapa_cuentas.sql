-- Etapa de relación de cada cuenta objetivo (pipeline ABM): identificada → contacto → relacion → cliente.
ALTER TABLE cuentas_objetivo
    ADD COLUMN etapa VARCHAR(20) NOT NULL DEFAULT 'identificada' AFTER nivel,
    ADD COLUMN etapa_desde DATETIME NULL AFTER etapa,
    ADD KEY idx_etapa (account_id, archivada_at, etapa);

-- Las cuentas que ya registran una interacción hecha parten en "Primer contacto".
UPDATE cuentas_objetivo c SET c.etapa = 'contacto', c.etapa_desde = NOW()
WHERE EXISTS (SELECT 1 FROM jugadas j WHERE j.account_id = c.account_id AND j.cuenta_id = c.id AND j.estado = 'hecha');
