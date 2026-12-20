-- Licitaciones privadas (Fase A): reutiliza la tabla licitaciones. origen = 'privada' + account_id
-- NO NULO marca que la licitación es visible solo para esa cuenta; las públicas (origen = 'chilecompra',
-- account_id NULL) siguen abiertas a todos. fuente_ultima amplía su ENUM para poder registrar privadas.
-- Documentos: licitacion_documentos espeja a cuenta_documentos (sql/026) para la carpeta de la oferta.
--
-- Rendimiento: licitaciones tiene ~500K filas + FULLTEXT sobre un MEDIUMTEXT. MariaDB 10.4 rechaza
-- INSTANT y LOCK=NONE en tablas con FULLTEXT ("Fulltext index creation requires a lock"), pero
-- ALGORITHM=INPLACE, LOCK=SHARED termina en segundos (medido: 90 s el ADD COLUMN, 2 s el índice, 30 ms
-- el MODIFY ENUM sobre 495.050 filas). NO declaramos FK sobre licitaciones para no forzar una copia.
-- Idempotente: cada ADD usa IF NOT EXISTS; CREATE TABLE IF NOT EXISTS; MODIFY ENUM es no-op la segunda vez.

-- 1. Columnas nuevas al FINAL de la tabla (sin AFTER, para que INPLACE no mueva columnas).
ALTER TABLE licitaciones
    ADD COLUMN IF NOT EXISTS account_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS origen ENUM('chilecompra','privada') NOT NULL DEFAULT 'chilecompra',
    ALGORITHM=INPLACE, LOCK=SHARED;

-- 2. fuente_ultima acepta el nuevo valor "privada" (append al ENUM no cambia el storage de 1 byte).
ALTER TABLE licitaciones
    MODIFY COLUMN fuente_ultima ENUM('zip','api','privada') NOT NULL,
    ALGORITHM=INPLACE, LOCK=SHARED;

-- 3. Índice secundario para las consultas (origen, account_id).
ALTER TABLE licitaciones
    ADD KEY IF NOT EXISTS idx_lic_privada (account_id, origen),
    ALGORITHM=INPLACE, LOCK=SHARED;

-- 4. Documentos de la carpeta de oferta de una licitación privada.
CREATE TABLE IF NOT EXISTS licitacion_documentos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    nombre VARCHAR(200) NOT NULL,
    tipo ENUM('bases','anexo','eett','planos','formulario','propuesta','otro') NOT NULL DEFAULT 'otro',
    mime VARCHAR(100) NOT NULL,
    bytes INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    origen ENUM('panel','whatsapp','claude') NOT NULL DEFAULT 'panel',
    numero_whatsapp VARCHAR(40) NULL,
    subido_por INT UNSIGNED NULL,
    texto_extraido MEDIUMTEXT NULL,
    anulado_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta_licitacion (account_id, licitacion_id),
    KEY idx_sha (account_id, sha256),
    CONSTRAINT fk_licitacion_documentos_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_licitacion_documentos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
