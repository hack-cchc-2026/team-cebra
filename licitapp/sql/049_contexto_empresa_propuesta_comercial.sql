-- Journey del oferente, incremento 8: CONTEXTO DE LA EMPRESA, BORRADOR DE PROPUESTA COMERCIAL Y COSTOS, y ENLACE EN VIVO.
--
-- 1. empresa_contexto: el paso 2 del journey (contextualización de la empresa) solo tenía el perfil de afinidad
--    (servicios, rubros, regiones, capacidades). Para que la propuesta comercial argumente con hechos, cada cuenta
--    guarda aquí su historia, hitos, líneas de negocio, obras de referencia, certificaciones, cobertura, tamaño,
--    experiencia por tipo de obra y reconocimientos. CADA DATO lleva su FUENTE (título, URL, página y cita textual).
--    es_demo/lote_demo marcan los datos de demostración (p. ej. el perfil de una constructora FICTICIA cargado en la
--    cuenta 2 con bin/demo_contexto_empresa.php; no describe a ninguna empresa real) para identificarlos y borrarlos en bloque:
--        DELETE FROM empresa_contexto WHERE es_demo = 1 AND lote_demo = 'demo-ficticia-quillay-2026-12';
--    (o: php bin/demo_contexto_empresa.php --borrar).
-- 2. oferta_propuestas.tipo suma 'comercial': el BORRADOR de propuesta comercial que se genera al decidir Go
--    (seguimiento → «Preparando oferta»). Se versiona con lo que ya existe (oferta_propuesta_versiones, append-only).
-- 3. oferta_propuesta_versiones.estructura: el borrador estructurado (secciones, argumentos por criterio, costos con su
--    fuente y supuestos) del que salen la carpeta, el PPT y el enlace en vivo. NULL en las versiones de texto libre.
-- 4. propuesta_enlaces + propuesta_enlace_accesos: enlace para ver UNA versión de UNA propuesta de UNA cuenta sin
--    sesión. Se guarda solo el SHA-256 del token (el token no se puede recuperar de la base), con caducidad,
--    revocación manual y registro de accesos (cuándo y cuántas veces se abrió; IP solo como hash).
--
-- Aditiva: dos tablas nuevas de contexto/enlaces, una columna NULL y un valor de ENUM agregado al final.
--
-- ROLLBACK (en este orden; el paso c borra los borradores comerciales, respáldalos antes si sirven):
--   a) DROP TABLE IF EXISTS propuesta_enlace_accesos
--   b) DROP TABLE IF EXISTS propuesta_enlaces
--   c) DELETE FROM oferta_propuestas WHERE tipo = 'comercial'
--   d) ALTER TABLE oferta_propuestas MODIFY tipo ENUM('tecnica','economica','administrativa') NOT NULL
--   e) ALTER TABLE oferta_propuesta_versiones DROP COLUMN estructura
--   f) DROP TABLE IF EXISTS empresa_contexto
--   g) DELETE FROM schema_migrations WHERE version = '049_contexto_empresa_propuesta_comercial'
-- El código tolera la migración sin aplicar: la carpeta muestra que falta aplicarla y no genera el borrador.

CREATE TABLE IF NOT EXISTS empresa_contexto (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    seccion ENUM('historia','hito','linea_negocio','obra','certificacion','cobertura','tamano','experiencia','reconocimiento') NOT NULL,
    titulo VARCHAR(300) NOT NULL,
    detalle TEXT NULL,
    anio SMALLINT UNSIGNED NULL,
    entidad VARCHAR(200) NULL,
    etiquetas JSON NULL,
    fuente_titulo VARCHAR(300) NULL,
    fuente_url VARCHAR(500) NULL,
    fuente_pagina VARCHAR(40) NULL,
    fuente_cita TEXT NULL,
    fuente_fecha DATE NULL,
    es_demo TINYINT(1) NOT NULL DEFAULT 0,
    lote_demo VARCHAR(60) NULL,
    orden SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, seccion, orden),
    KEY idx_demo (es_demo, lote_demo),
    CONSTRAINT fk_empresa_contexto_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE oferta_propuestas MODIFY tipo ENUM('tecnica','economica','administrativa','comercial') NOT NULL;

ALTER TABLE oferta_propuesta_versiones ADD COLUMN estructura MEDIUMTEXT NULL AFTER insumos;

CREATE TABLE IF NOT EXISTS propuesta_enlaces (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    token_sha256 CHAR(64) NOT NULL,
    token_pista CHAR(6) NOT NULL,
    expira_at DATETIME NOT NULL,
    revocado_at DATETIME NULL,
    revocado_por INT UNSIGNED NULL,
    accesos INT UNSIGNED NOT NULL DEFAULT 0,
    primer_acceso_at DATETIME NULL,
    ultimo_acceso_at DATETIME NULL,
    creado_por INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_token (token_sha256),
    KEY idx_propuesta (account_id, propuesta_id, id),
    CONSTRAINT fk_propuesta_enlaces_propuesta FOREIGN KEY (propuesta_id) REFERENCES oferta_propuestas(id) ON DELETE CASCADE,
    CONSTRAINT fk_propuesta_enlaces_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS propuesta_enlace_accesos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    enlace_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    ip_sha256 CHAR(64) NULL,
    agente VARCHAR(200) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_enlace (enlace_id, id),
    CONSTRAINT fk_enlace_accesos_enlace FOREIGN KEY (enlace_id) REFERENCES propuesta_enlaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
