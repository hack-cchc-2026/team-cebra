-- Compra Ágil: oportunidades de hasta 100 UTM desde la API v2 (api2.mercadopublico.cl) y su historial desde el ZIP
-- mensual de cotizaciones. Afinidad por cuenta, decisiones propias (cotizar, cotizada, ganada…), alertas y silencio.

-- Nombre del organismo → código. La API de Compra Ágil no trae el código del organismo, solo su nombre y RUT.
CREATE TABLE IF NOT EXISTS organismos_nombres (
    nombre_norm VARCHAR(191) NOT NULL PRIMARY KEY,
    organismo_codigo VARCHAR(20) NOT NULL,
    organismo_nombre VARCHAR(255) NOT NULL,
    sector VARCHAR(100) NULL,
    licitaciones INT UNSIGNED NOT NULL DEFAULT 0,
    actualizado_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_codigo (organismo_codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS compras_agiles (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(40) NOT NULL,
    nombre VARCHAR(500) NOT NULL,
    descripcion TEXT NULL,
    estado VARCHAR(30) NOT NULL DEFAULT 'publicada',
    convocatoria TINYINT UNSIGNED NOT NULL DEFAULT 1,
    organismo_nombre VARCHAR(255) NOT NULL,
    organismo_rut VARCHAR(15) NULL,
    organismo_codigo VARCHAR(20) NULL,
    unidad_compra VARCHAR(255) NULL,
    region_codigo TINYINT UNSIGNED NULL,
    region VARCHAR(80) NULL,
    fecha_publicacion DATETIME NULL,
    fecha_cierre DATETIME NULL,
    fecha_cierre_segundo DATETIME NULL,
    fecha_ultimo_cambio DATETIME NULL,
    moneda VARCHAR(5) NULL,
    monto_disponible DECIMAL(20,2) NULL,
    monto_clp DECIMAL(20,0) NULL,
    total_ofertas SMALLINT UNSIGNED NULL,
    plazo_entrega_dias SMALLINT UNSIGNED NULL,
    direccion_entrega VARCHAR(255) NULL,
    documentos VARCHAR(2000) NULL,
    id_orden_compra BIGINT UNSIGNED NULL,
    codigo_oc VARCHAR(40) NULL,
    motivo VARCHAR(500) NULL,
    fuente ENUM('api','zip') NOT NULL DEFAULT 'api',
    detalle_at DATETIME NULL,
    estado_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_codigo (codigo),
    KEY idx_estado_cierre (estado, fecha_cierre),
    KEY idx_organismo (organismo_codigo, fecha_publicacion),
    KEY idx_publicacion (fecha_publicacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS compra_agil_productos (
    compra_agil_id INT UNSIGNED NOT NULL,
    linea SMALLINT UNSIGNED NOT NULL,
    codigo_producto VARCHAR(12) NULL,
    nombre VARCHAR(255) NULL,
    descripcion VARCHAR(1000) NULL,
    cantidad DECIMAL(16,2) NULL,
    unidad VARCHAR(30) NULL,
    PRIMARY KEY (compra_agil_id, linea),
    KEY idx_producto (codigo_producto),
    CONSTRAINT fk_ca_productos FOREIGN KEY (compra_agil_id) REFERENCES compras_agiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cotizaciones de cada Compra Ágil (del ZIP mensual): precio de cada proveedor y quién fue seleccionado.
CREATE TABLE IF NOT EXISTS compra_agil_cotizaciones (
    compra_agil_id INT UNSIGNED NOT NULL,
    proveedor_rut VARCHAR(15) NOT NULL,
    proveedor_nombre VARCHAR(255) NULL,
    tamano VARCHAR(20) NULL,
    moneda VARCHAR(5) NULL,
    monto_total DECIMAL(20,2) NULL,
    monto_clp DECIMAL(20,0) NULL,
    seleccionada TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (compra_agil_id, proveedor_rut),
    KEY idx_proveedor (proveedor_rut),
    CONSTRAINT fk_ca_cotizaciones FOREIGN KEY (compra_agil_id) REFERENCES compras_agiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Afinidad de cada Compra Ágil para cada empresa (solo las que coinciden con algún servicio del perfil).
CREATE TABLE IF NOT EXISTS oportunidades_ca (
    account_id INT UNSIGNED NOT NULL,
    compra_agil_id INT UNSIGNED NOT NULL,
    score TINYINT UNSIGNED NOT NULL,
    descartada TINYINT(1) NOT NULL DEFAULT 0,
    solo_nombre TINYINT(1) NOT NULL DEFAULT 1,
    desglose LONGTEXT NULL,
    perfil_version INT UNSIGNED NOT NULL,
    calculado_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, compra_agil_id),
    KEY idx_score (account_id, score),
    CONSTRAINT fk_opca_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_opca_ca FOREIGN KEY (compra_agil_id) REFERENCES compras_agiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS decisiones_ca (
    account_id INT UNSIGNED NOT NULL,
    compra_agil_id INT UNSIGNED NOT NULL,
    estado ENUM('interesa','cotizada','ganada','perdida','descartada') NOT NULL,
    nota VARCHAR(1000) NULL,
    usuario_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, compra_agil_id),
    KEY idx_estado (account_id, estado),
    CONSTRAINT fk_decca_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_decca_ca FOREIGN KEY (compra_agil_id) REFERENCES compras_agiles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Marcas de las sincronizaciones (hasta dónde se leyó, detenciones del día, última purga).
CREATE TABLE IF NOT EXISTS estado_sync (
    clave VARCHAR(60) NOT NULL PRIMARY KEY,
    valor VARCHAR(255) NULL,
    actualizado_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alertas de Compra Ágil: el evento apunta a una licitación o a una Compra Ágil.
ALTER TABLE alertas_eventos
    MODIFY licitacion_id INT UNSIGNED NULL,
    ADD COLUMN compra_agil_id INT UNSIGNED NULL AFTER licitacion_id,
    MODIFY tipo ENUM('nueva','cierre_proximo','cambio','ca_nueva','ca_cierre') NOT NULL,
    ADD CONSTRAINT fk_eventos_ca FOREIGN KEY (compra_agil_id) REFERENCES compras_agiles(id) ON DELETE CASCADE;

ALTER TABLE alertas_config
    ADD COLUMN avisar_compra_agil TINYINT(1) NOT NULL DEFAULT 1 AFTER avisar_agenda,
    ADD COLUMN ca_linea_base_at DATETIME NULL AFTER linea_base_at;
