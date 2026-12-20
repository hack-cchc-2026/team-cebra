-- Auditoría final de inadmisibilidad de una oferta (journey del oferente, paso 17).
--
-- Antes del cierre de la licitación, una REVISIÓN INTEGRAL determinista consolida el estado de admisibilidad de la
-- carpeta: requisitos EXCLUYENTES pendientes, documentos/anexos/declaraciones juradas obligatorias faltantes, garantía
-- de seriedad (exigida, registrada y vigente al cierre), coherencia entre el monto a ofertar y la garantía/propuesta
-- económica, propuestas sin aprobar y el plazo de cierre. El resultado es un estado (admisible / revisar / no_admisible),
-- el número de causales que BLOQUEAN, un resumen y la foto de los insumos (trazabilidad: versión de la regla + causales).
-- Lo calcula config/auditoria_inadmisibilidad.php a partir de oferta_items, oferta_datos y oferta_propuestas; NO inventa
-- nada: cada causal cita de dónde sale. El agente lo explica y lo manda como alerta final antes del cierre.
--
-- Aditiva y reversible: solo agrega columnas NULL a oferta_datos (tabla chica, ALTER normal). No cambia las columnas
-- existentes (incluidas las viab_* de la migración 041) ni el flujo de guardarDatosOferta. Reutiliza el patrón de
-- persistencia de la viabilidad. Rollback: ALTER TABLE oferta_datos DROP COLUMN ... (cada columna de abajo), p. ej.:
--   ALTER TABLE oferta_datos
--     DROP COLUMN audit_estado, DROP COLUMN audit_bloqueos, DROP COLUMN audit_causales_total,
--     DROP COLUMN audit_resumen, DROP COLUMN audit_regla_version, DROP COLUMN audit_inputs,
--     DROP COLUMN audit_actualizado_por, DROP COLUMN audit_actualizado_at;
ALTER TABLE oferta_datos
    ADD COLUMN audit_estado ENUM('admisible', 'revisar', 'no_admisible') NULL AFTER viab_actualizado_at,
    ADD COLUMN audit_bloqueos INT UNSIGNED NULL AFTER audit_estado,
    ADD COLUMN audit_causales_total INT UNSIGNED NULL AFTER audit_bloqueos,
    ADD COLUMN audit_resumen VARCHAR(500) NULL AFTER audit_causales_total,
    ADD COLUMN audit_regla_version VARCHAR(20) NULL AFTER audit_resumen,
    ADD COLUMN audit_inputs TEXT NULL AFTER audit_regla_version,
    ADD COLUMN audit_actualizado_por INT UNSIGNED NULL AFTER audit_inputs,
    ADD COLUMN audit_actualizado_at DATETIME NULL AFTER audit_actualizado_por;
