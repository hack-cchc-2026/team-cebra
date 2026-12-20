-- licitapp: esquema base (Etapa 2 del MVP).
-- utf8mb4_unicode_ci hace que búsquedas y FULLTEXT ignoren tildes y mayúsculas.

CREATE TABLE IF NOT EXISTS accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(190) NOT NULL,
    estado ENUM('activa','suspendida') NOT NULL DEFAULT 'activa',
    plan VARCHAR(30) NOT NULL DEFAULT 'piloto',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Solo se guarda el sha256 de la key; la key completa se muestra una vez al crearla.
CREATE TABLE IF NOT EXISTS api_keys (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    prefijo VARCHAR(16) NOT NULL,
    hash CHAR(64) NOT NULL,
    last_used_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_hash (hash),
    KEY idx_account (account_id),
    CONSTRAINT fk_api_keys_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Perfil comercial: listas guardadas como JSON (el perfil se lee completo, no se consulta por campo).
CREATE TABLE IF NOT EXISTS perfiles (
    account_id INT UNSIGNED PRIMARY KEY,
    servicios LONGTEXT NOT NULL,
    rubros_unspsc LONGTEXT NULL,
    sectores LONGTEXT NULL,
    regiones LONGTEXT NULL,
    capacidades LONGTEXT NULL,
    exclusiones LONGTEXT NULL,
    monto_min_clp DECIMAL(20,2) NULL,
    monto_max_clp DECIMAL(20,2) NULL,
    umbral TINYINT UNSIGNED NOT NULL DEFAULT 40,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_perfiles_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS licitaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo_externo VARCHAR(40) NOT NULL,
    nombre VARCHAR(500) NOT NULL,
    descripcion TEXT NULL,
    criterios_evaluacion TEXT NULL,
    codigo_estado SMALLINT NULL,
    estado VARCHAR(40) NULL,
    tipo VARCHAR(5) NULL,
    organismo_codigo VARCHAR(20) NULL,
    organismo_nombre VARCHAR(255) NULL,
    sector VARCHAR(100) NULL,
    unidad_nombre VARCHAR(255) NULL,
    region VARCHAR(100) NULL,
    comuna VARCHAR(100) NULL,
    moneda VARCHAR(5) NULL,
    monto_estimado DECIMAL(20,2) NULL,
    visibilidad_monto TINYINT NULL,
    fecha_publicacion DATETIME NULL,
    fecha_cierre DATETIME NULL,
    fecha_adjudicacion DATETIME NULL,
    numero_oferentes INT NULL,
    link VARCHAR(500) NULL,
    texto_busqueda MEDIUMTEXT NULL,
    huella CHAR(40) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    fuente_ultima ENUM('zip','api') NOT NULL,
    source_updated_at DATETIME NULL,
    ingested_at DATETIME NOT NULL,
    refreshed_at DATETIME NULL,
    UNIQUE KEY uq_codigo (codigo_externo),
    KEY idx_estado_cierre (codigo_estado, fecha_cierre),
    KEY idx_publicacion (fecha_publicacion),
    KEY idx_region (region),
    KEY idx_tipo (tipo),
    FULLTEXT KEY ft_texto (texto_busqueda)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS licitacion_items (
    licitacion_id INT UNSIGNED NOT NULL,
    correlativo INT NOT NULL,
    codigo_producto_onu VARCHAR(20) NULL,
    rubro1 VARCHAR(255) NULL,
    rubro2 VARCHAR(255) NULL,
    rubro3 VARCHAR(255) NULL,
    nombre_producto VARCHAR(500) NULL,
    descripcion TEXT NULL,
    unidad VARCHAR(100) NULL,
    cantidad DECIMAL(18,2) NULL,
    PRIMARY KEY (licitacion_id, correlativo),
    KEY idx_onu (codigo_producto_onu),
    CONSTRAINT fk_items_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Historial de cambios relevantes (cierre, estado, monto, textos). Invalida análisis previos.
CREATE TABLE IF NOT EXISTS licitacion_versiones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    licitacion_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    huella CHAR(40) NOT NULL,
    cambios LONGTEXT NULL,
    fuente ENUM('zip','api') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_version (licitacion_id, version),
    CONSTRAINT fk_versiones_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS oportunidades (
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    score TINYINT UNSIGNED NOT NULL,
    descartada TINYINT(1) NOT NULL DEFAULT 0,
    desglose LONGTEXT NOT NULL,
    cobertura TINYINT UNSIGNED NOT NULL,
    faltantes LONGTEXT NULL,
    licitacion_version INT UNSIGNED NOT NULL,
    perfil_version INT UNSIGNED NOT NULL,
    calculado_at DATETIME NOT NULL,
    PRIMARY KEY (account_id, licitacion_id),
    KEY idx_account_score (account_id, descartada, score),
    CONSTRAINT fk_oport_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_oport_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una fila por ejecución de ingesta de un archivo masivo (permite reanudar y medir desfase).
CREATE TABLE IF NOT EXISTS fuentes_cortes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fuente VARCHAR(40) NOT NULL,
    url VARCHAR(500) NOT NULL,
    last_modified_remoto VARCHAR(64) NULL,
    etag VARCHAR(128) NULL,
    bytes BIGINT NULL,
    sha256 CHAR(64) NULL,
    archivo VARCHAR(255) NULL,
    filas INT UNSIGNED NOT NULL DEFAULT 0,
    fila_progreso INT UNSIGNED NOT NULL DEFAULT 0,
    licitaciones_upsert INT UNSIGNED NOT NULL DEFAULT 0,
    nuevas INT UNSIGNED NOT NULL DEFAULT 0,
    cambiadas INT UNSIGNED NOT NULL DEFAULT 0,
    estado ENUM('descargando','procesando','completado','sin_cambios','error') NOT NULL,
    error TEXT NULL,
    inicio DATETIME NOT NULL,
    fin DATETIME NULL,
    KEY idx_fuente (fuente, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Contador diario del controlador único de cuota de la API oficial.
CREATE TABLE IF NOT EXISTS api_cuota (
    fecha DATE PRIMARY KEY,
    intentos INT UNSIGNED NOT NULL DEFAULT 0,
    reintentos INT UNSIGNED NOT NULL DEFAULT 0,
    exitos INT UNSIGNED NOT NULL DEFAULT 0,
    errores INT UNSIGNED NOT NULL DEFAULT 0,
    detenida_motivo VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_llamadas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    endpoint VARCHAR(40) NOT NULL,
    parametro VARCHAR(80) NULL,
    http_status SMALLINT NULL,
    ms INT UNSIGNED NULL,
    error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cola de trabajos (patrón correo_envios de la referencia + recuperación de reclamos colgados).
CREATE TABLE IF NOT EXISTS trabajos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo VARCHAR(30) NOT NULL,
    clave VARCHAR(80) NOT NULL,
    prioridad INT NOT NULL DEFAULT 100,
    estado ENUM('pendiente','procesando','hecho','fallido') NOT NULL DEFAULT 'pendiente',
    intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
    programado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reclamado_at DATETIME NULL,
    ultimo_error VARCHAR(500) NULL,
    origen VARCHAR(20) NOT NULL DEFAULT 'sync',
    account_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tipo_clave (tipo, clave),
    KEY idx_cola (estado, prioridad, programado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
    clave VARCHAR(120) PRIMARY KEY,
    ventana_inicio DATETIME NOT NULL,
    conteo INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
