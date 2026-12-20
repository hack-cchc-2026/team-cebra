-- Journey del oferente, paso 13 (incremento 4): VALIDACIÓN ECONÓMICA DEL PRESUPUESTO (XLSX) de la carpeta de oferta.
--
-- El presupuesto se sube por el flujo documental de la 044 (cuenta_documentos + seguridad + documento_validaciones).
-- Esta migración solo agrega el HISTORIAL de la revisión económica, que es APPEND-ONLY: una fila por resultado de las
-- reglas de presupuesto (config/presupuesto_oferta.php), con estado, totales leídos del libro (DECIMAL exacto, nunca
-- float), el contraste con el monto a ofertar, los hallazgos citados (hoja, celda, partida), la versión de la regla,
-- la huella del resultado y la foto de insumos. Solo se agrega una fila si el resultado cambia (huella distinta).
-- Los montos NULL significan DATO FALTANTE (no se pudo leer o no aplica), nunca cero.
--
-- Aditiva: tabla nueva y chica, sin tocar columnas existentes.
--
-- ROLLBACK (en este orden):
--   DROP TABLE IF EXISTS presupuesto_validaciones
--   DELETE FROM schema_migrations WHERE version = '045_validacion_presupuesto'
-- El código tolera la migración sin aplicar: valida igual al abrir la carpeta, pero no guarda historial.

CREATE TABLE IF NOT EXISTS presupuesto_validaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    documento_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NULL,
    estado ENUM('coherente','revisar','incoherente','no_legible') NOT NULL,
    moneda VARCHAR(5) NULL,
    costo_directo DECIMAL(24,6) NULL,
    total_neto DECIMAL(24,6) NULL,
    total_con_iva DECIMAL(24,6) NULL,
    monto_oferta DECIMAL(20,2) NULL,
    moneda_oferta VARCHAR(5) NULL,
    contraste ENUM('coincide','redondeo','no_coincide','sin_monto','no_contrastable') NOT NULL,
    diferencia DECIMAL(24,6) NULL,
    partidas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    bloquean SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    revisar SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    hallazgos JSON NOT NULL,
    huella CHAR(64) NOT NULL,
    regla_version VARCHAR(10) NOT NULL,
    inputs JSON NULL,
    validado_por INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'sistema',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_doc (account_id, documento_id, id),
    KEY idx_licitacion (account_id, licitacion_id, id),
    CONSTRAINT fk_presupuesto_validaciones_doc FOREIGN KEY (documento_id) REFERENCES cuenta_documentos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
