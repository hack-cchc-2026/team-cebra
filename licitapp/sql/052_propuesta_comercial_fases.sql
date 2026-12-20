-- Journey del oferente, incremento 10: la propuesta comercial en 3 fases (borrador e iteración con IA → maqueta y
-- validación → pieza final con KV oficial). Ver docs/journey-oferente-incremento-10-propuesta-fases.md.
-- (La 051 está reservada para «montos trazables»; por eso esta es la 052.)
--
-- ADITIVA: crea 5 tablas y agrega UNA columna con valor por defecto a propuesta_enlaces. No borra ni cambia datos.
--
-- 1. propuesta_comercial_flujo: fase actual de cada propuesta comercial (1, 2 o 3), la versión y el hash del texto que
--    se mandó a validar, la validación vigente y la pieza final vigente. Una fila por propuesta (se crea al primer uso;
--    sin fila, la fase se deduce del estado: borrador/descartada = 1, en_revision/aprobada = 2).
-- 2. propuesta_fase_eventos: cada cambio de fase (avanzar o volver), con quién, cuándo, por qué y si ya se avisó por
--    WhatsApp (con el enlace creado para el aviso, token cifrado con APP_ENCRYPTION_KEY, para reintentar sin duplicar).
--    Append-only: volver a una fase anterior siempre queda registrado.
-- 3. propuesta_rondas: control de cambios simple de la Fase 1. Una fila por versión: qué pidió la persona a la IA
--    (instrucción), nota breve de qué cambió y por qué, y desde qué versión partió (para «volver a la ronda N»).
-- 4. propuesta_validaciones: decisiones de validación (aprobada u observaciones) sobre UNA versión y el SHA-256 de su
--    texto: interna (usuario administrador) o del cliente por enlace (nombre que declaró, IP como HMAC).
-- 5. propuesta_finales: piezas finales producidas con el KV oficial: versión, validación en que se apoya, hash del texto
--    aprobado y del texto final (deben ser idénticos) y resultado de la verificación.
-- 6. propuesta_enlaces.proposito: 'lectura' (lo que ya existía) o 'validacion' (enlace de la maqueta con formulario de
--    validación para el cliente).
--
-- ROLLBACK (borra solo lo de esta migración):
--   ALTER TABLE propuesta_enlaces DROP COLUMN proposito;
--   DROP TABLE propuesta_finales; DROP TABLE propuesta_validaciones; DROP TABLE propuesta_rondas;
--   DROP TABLE propuesta_fase_eventos; DROP TABLE propuesta_comercial_flujo;

CREATE TABLE IF NOT EXISTS propuesta_comercial_flujo (
    propuesta_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    fase TINYINT UNSIGNED NOT NULL DEFAULT 1,
    fase_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    version_en_validacion INT UNSIGNED NULL,
    hash_en_validacion CHAR(64) NULL,
    validacion_id INT UNSIGNED NULL,
    final_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (propuesta_id),
    KEY idx_flujo_cuenta (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS propuesta_fase_eventos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    desde TINYINT UNSIGNED NOT NULL,
    hacia TINYINT UNSIGNED NOT NULL,
    tipo VARCHAR(30) NOT NULL,
    version INT UNSIGNED NULL,
    motivo VARCHAR(1000) NULL,
    autor_usuario_id INT UNSIGNED NULL,
    autor_nombre VARCHAR(190) NULL,
    origen VARCHAR(20) NOT NULL DEFAULT 'panel',
    avisar_usuario_id INT UNSIGNED NULL,
    avisado_at DATETIME NULL,
    aviso_intentos INT UNSIGNED NOT NULL DEFAULT 0,
    enlace_id INT UNSIGNED NULL,
    enlace_token TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_fase_eventos_prop (account_id, propuesta_id),
    KEY idx_fase_eventos_aviso (avisado_at, avisar_usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS propuesta_rondas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    instruccion VARCHAR(600) NULL,
    nota VARCHAR(800) NOT NULL,
    desde_version INT UNSIGNED NULL,
    autor_usuario_id INT UNSIGNED NULL,
    origen VARCHAR(20) NOT NULL DEFAULT 'panel',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ronda_version (propuesta_id, version),
    KEY idx_rondas_cuenta (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS propuesta_validaciones (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    texto_sha256 CHAR(64) NOT NULL,
    decision ENUM('aprobada','observaciones') NOT NULL,
    observaciones TEXT NULL,
    validador_tipo ENUM('interno','cliente') NOT NULL,
    usuario_id INT UNSIGNED NULL,
    validador_nombre VARCHAR(190) NOT NULL,
    validador_correo VARCHAR(190) NULL,
    enlace_id INT UNSIGNED NULL,
    ip_sha256 CHAR(64) NULL,
    origen VARCHAR(20) NOT NULL DEFAULT 'panel',
    vigente TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_validaciones_prop (account_id, propuesta_id),
    KEY idx_validaciones_enlace (enlace_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS propuesta_finales (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    validacion_id INT UNSIGNED NOT NULL,
    hash_aprobado CHAR(64) NOT NULL,
    hash_final CHAR(64) NOT NULL,
    kv VARCHAR(60) NOT NULL,
    verificacion TEXT NULL,
    vigente TINYINT(1) NOT NULL DEFAULT 1,
    creado_por INT UNSIGNED NULL,
    origen VARCHAR(20) NOT NULL DEFAULT 'panel',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_finales_prop (account_id, propuesta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE propuesta_enlaces ADD COLUMN IF NOT EXISTS proposito VARCHAR(20) NOT NULL DEFAULT 'lectura' AFTER version;
