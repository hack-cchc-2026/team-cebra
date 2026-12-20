-- Las jugadas pasan a ser tareas: pendientes con fecha, responsable y recordatorio, de una cuenta, de una licitación o
-- generales, que crea y cierra el equipo o el agente (Claude). Se conserva todo lo que había. También se quita la
-- bandeja de propuestas (el agente ahora escribe directo, con bitácora y deshacer) y los documentos y registros pueden
-- ser de una licitación aunque su comprador no sea cuenta objetivo.

DROP TABLE IF EXISTS propuestas;

RENAME TABLE jugadas TO tareas;

ALTER TABLE tareas
    MODIFY cuenta_id INT UNSIGNED NULL,
    MODIFY tipo VARCHAR(20) NOT NULL DEFAULT 'tarea',
    ADD COLUMN licitacion_id INT UNSIGNED NULL AFTER cuenta_id,
    ADD COLUMN origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel' AFTER creado_por,
    ADD COLUMN api_key_id INT UNSIGNED NULL AFTER origen,
    ADD COLUMN cerrada_por INT UNSIGNED NULL AFTER cerrada_at,
    ADD COLUMN recordatorio_at DATETIME NULL AFTER cerrada_por,
    ADD COLUMN idempotencia VARCHAR(80) NULL,
    ADD KEY idx_licitacion (account_id, licitacion_id, estado),
    ADD KEY idx_responsable (account_id, responsable_id, estado, fecha),
    ADD UNIQUE KEY uq_tareas_idempotencia (account_id, idempotencia);

ALTER TABLE cuenta_documentos MODIFY cuenta_id INT UNSIGNED NULL, ADD KEY idx_licitacion (account_id, licitacion_id);

ALTER TABLE cuenta_registros MODIFY cuenta_id INT UNSIGNED NULL, ADD KEY idx_licitacion (account_id, licitacion_id);

ALTER TABLE actividad ADD COLUMN licitacion_id INT UNSIGNED NULL AFTER cuenta_id, ADD KEY idx_licitacion (account_id, licitacion_id, id);
