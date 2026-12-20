-- Journey del oferente, paso 13: CARGA Y VALIDACIÓN DOCUMENTAL de la carpeta de oferta.
--
-- Extiende (no duplica) cuenta_documentos (026/028), que ya guarda nombre, MIME, bytes, SHA-256, cuenta, licitación,
-- quién subió y fecha, con el archivo fuera del webroot (storage/expedientes/{empresa}/{sha256}). Agrega:
--   · cuenta_documentos: el nombre ORIGINAL saneado y lo DECLARADO por el oferente al subir (vencimiento y emisión),
--     que la validación contrasta con lo que dice el documento.
--   · documento_textos: el texto extraído (PDF/DOCX/XLSX) para revisar contenido; una fila por documento.
--   · documento_validaciones: APPEND-ONLY, una fila por resultado de validación (por documento y requisito), con
--     estado, vigencia, cobertura, coherencia, motivos citados, versión de la regla y foto de insumos (trazabilidad).
--     Solo se agrega una fila nueva si el resultado cambia.
--
-- Aditiva: no cambia columnas existentes. Tablas nuevas y chicas; el ALTER de cuenta_documentos es de una tabla chica.
--
-- ROLLBACK (en este orden):
--   DROP TABLE IF EXISTS documento_validaciones
--   DROP TABLE IF EXISTS documento_textos
--   ALTER TABLE cuenta_documentos DROP COLUMN nombre_original, DROP COLUMN vence_declarado, DROP COLUMN emitido_declarado
--   DELETE FROM schema_migrations WHERE version = '044_validacion_documental'
-- El código tolera la migración sin aplicar: si las tablas no existen, la carpeta funciona como antes (sin validación).

ALTER TABLE cuenta_documentos
    ADD COLUMN nombre_original VARCHAR(255) NULL AFTER nombre,
    ADD COLUMN vence_declarado DATE NULL AFTER sha256,
    ADD COLUMN emitido_declarado DATE NULL AFTER vence_declarado;

CREATE TABLE IF NOT EXISTS documento_textos (
    documento_id INT UNSIGNED NOT NULL PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    estado ENUM('ok','vacio','no_soportado','error') NOT NULL,
    metodo VARCHAR(40) NOT NULL,
    texto MEDIUMTEXT NULL,
    caracteres INT UNSIGNED NOT NULL DEFAULT 0,
    paginas SMALLINT UNSIGNED NULL,
    detalle VARCHAR(300) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_account (account_id),
    CONSTRAINT fk_documento_textos_doc FOREIGN KEY (documento_id) REFERENCES cuenta_documentos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documento_validaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    documento_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NULL,
    item_id INT UNSIGNED NULL,
    estado ENUM('valido','por_vencer','revisar','vencido','no_cubre') NOT NULL,
    vigencia ENUM('vigente','por_vencer','vencido','antiguo','sin_fecha') NOT NULL,
    vence DATE NULL,
    vence_fuente ENUM('declarada','extraida') NULL,
    emitido DATE NULL,
    cobertura ENUM('cubre','parcial','no_cubre','sin_requisito','no_verificable') NOT NULL,
    cobertura_puntaje DECIMAL(4,2) NULL,
    coherencia ENUM('ok','alerta','no_verificable') NOT NULL,
    motivos JSON NOT NULL,
    huella CHAR(64) NOT NULL,
    regla_version VARCHAR(10) NOT NULL,
    inputs JSON NULL,
    validado_por INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'sistema',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_doc (account_id, documento_id, item_id, id),
    KEY idx_licitacion (account_id, licitacion_id, id),
    CONSTRAINT fk_documento_validaciones_doc FOREIGN KEY (documento_id) REFERENCES cuenta_documentos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
