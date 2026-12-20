-- Propuestas de oferta versionadas y aprobadas (journey del oferente, paso 15).
--
-- Hasta ahora la carpeta de oferta tenía requisitos/criterios (oferta_items), datos (oferta_datos) y documentos
-- subidos (cuenta_documentos tipo='propuesta'), pero NO un borrador de propuesta con versiones sucesivas, estados y
-- aprobación explícita. Esto modela las tres propuestas del expediente —técnica, económica y administrativa— cada una
-- como un objeto con su estado (borrador / en_revision / aprobada / descartada), su versión actual y un HISTORIAL que
-- NO se sobrescribe: cada edición deja una versión nueva (append-only), con autor, fecha, número de versión y los
-- insumos de los que sale el borrador (trazabilidad). La aprobación es explícita del oferente y queda fijada a la
-- versión aprobada. Se integra con la carpeta del panel (public/panel/oferta.php) y con el agente de WhatsApp
-- (validaciones sucesivas: revisar → corregir → aprobar), reutilizando la bitácora (actividad) y el deshacer.
--
-- Aditiva y reversible: dos tablas nuevas, nada se altera de lo existente. Rollback (en este orden, por la FK):
--   DROP TABLE IF EXISTS oferta_propuesta_versiones;
--   DROP TABLE IF EXISTS oferta_propuestas;
-- Idempotente: CREATE TABLE IF NOT EXISTS (volver a correr la migración es no-op).

-- 1. El objeto propuesta: una por (cuenta, licitación, tipo). Guarda el estado del ciclo, la versión vigente y, cuando
--    se aprueba, quién la aprobó, cuándo y qué número de versión quedó aprobado. El contenido vive en las versiones.
CREATE TABLE IF NOT EXISTS oferta_propuestas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    tipo ENUM('tecnica','economica','administrativa') NOT NULL,
    estado ENUM('borrador','en_revision','aprobada','descartada') NOT NULL DEFAULT 'borrador',
    version_actual INT UNSIGNED NOT NULL DEFAULT 0,
    version_aprobada INT UNSIGNED NULL,
    aprobada_por INT UNSIGNED NULL,
    aprobada_at DATETIME NULL,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_propuesta (account_id, licitacion_id, tipo),
    KEY idx_licitacion (account_id, licitacion_id),
    CONSTRAINT fk_oferta_propuestas_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_oferta_propuestas_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. El HISTORIAL append-only: cada versión es una fila que NO se edita ni se borra. Guarda el contenido de ese
--    momento, el estado con que se creó, los insumos (JSON: de qué sale el borrador) y la autoría (persona, key, canal).
CREATE TABLE IF NOT EXISTS oferta_propuesta_versiones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    propuesta_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    titulo VARCHAR(300) NULL,
    contenido MEDIUMTEXT NULL,
    estado_al_crear ENUM('borrador','en_revision','aprobada','descartada') NOT NULL DEFAULT 'borrador',
    insumos TEXT NULL,
    autor_usuario_id INT UNSIGNED NULL,
    autor_api_key_id INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_version (propuesta_id, version),
    KEY idx_propuesta (account_id, propuesta_id, version),
    CONSTRAINT fk_prop_versiones_propuesta FOREIGN KEY (propuesta_id) REFERENCES oferta_propuestas(id) ON DELETE CASCADE,
    CONSTRAINT fk_prop_versiones_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
