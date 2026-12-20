-- Viabilidad en 4 ejes de una oportunidad (journey del oferente, paso 9): técnica, económica, operativa y documental.
-- Hasta ahora existían piezas sueltas (recomendación global, autoevaluación por criterio, precio de referencia); esto
-- consolida un diagnóstico determinista con semáforo por eje, su motivo, el Go/No-Go resultante, la versión de la regla
-- que lo calculó y una foto de los insumos (trazabilidad). El agente lo explica; NO inventa los números: los calcula
-- config/viabilidad.php a partir del perfil de la cuenta y de la licitación.
--
-- Aditiva y reversible: solo agrega columnas NULL a oferta_datos (tabla chica, ALTER normal). No cambia las columnas
-- existentes ni el flujo de guardarDatosOferta. Rollback: ALTER TABLE oferta_datos DROP COLUMN ... (cada columna de abajo).
ALTER TABLE oferta_datos
    ADD COLUMN viab_tecnica ENUM('verde', 'amarillo', 'rojo') NULL AFTER garantia_seriedad_vence,
    ADD COLUMN viab_tecnica_motivo VARCHAR(500) NULL AFTER viab_tecnica,
    ADD COLUMN viab_economica ENUM('verde', 'amarillo', 'rojo') NULL AFTER viab_tecnica_motivo,
    ADD COLUMN viab_economica_motivo VARCHAR(500) NULL AFTER viab_economica,
    ADD COLUMN viab_operativa ENUM('verde', 'amarillo', 'rojo') NULL AFTER viab_economica_motivo,
    ADD COLUMN viab_operativa_motivo VARCHAR(500) NULL AFTER viab_operativa,
    ADD COLUMN viab_documental ENUM('verde', 'amarillo', 'rojo') NULL AFTER viab_operativa_motivo,
    ADD COLUMN viab_documental_motivo VARCHAR(500) NULL AFTER viab_documental,
    ADD COLUMN viab_go ENUM('go', 'revisar', 'no_go') NULL AFTER viab_documental_motivo,
    ADD COLUMN viab_regla_version VARCHAR(20) NULL AFTER viab_go,
    ADD COLUMN viab_inputs TEXT NULL AFTER viab_regla_version,
    ADD COLUMN viab_actualizado_por INT UNSIGNED NULL AFTER viab_inputs,
    ADD COLUMN viab_actualizado_at DATETIME NULL AFTER viab_actualizado_por;
