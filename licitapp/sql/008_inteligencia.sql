-- Fase A, inteligencia de mercado: ofertas de cada licitación (del ZIP), proveedores, datos del contrato
-- y licitaciones históricas del rubro de cada cuenta.

ALTER TABLE licitaciones
    ADD COLUMN monto_adjudicado DECIMAL(20,2) NULL AFTER monto_estimado,
    ADD COLUMN monto_adjudicado_clp DECIMAL(20,0) NULL AFTER monto_adjudicado,
    ADD COLUMN duracion_meses DECIMAL(7,2) NULL AFTER fecha_adjudicacion,
    ADD COLUMN reclamos_organismo INT NULL AFTER numero_oferentes,
    ADD COLUMN ofertas_huella CHAR(40) NULL AFTER huella,
    ADD KEY idx_organismo (organismo_codigo, fecha_publicacion),
    ADD KEY idx_adjudicacion (codigo_estado, fecha_adjudicacion);

CREATE TABLE IF NOT EXISTS proveedores (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rut VARCHAR(15) NOT NULL,
    nombre VARCHAR(255) NULL,
    razon_social VARCHAR(255) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rut (rut),
    FULLTEXT KEY ft_nombre (nombre, razon_social)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una fila por licitación y proveedor (las líneas se suman): participación, lo ofertado y lo ganado.
CREATE TABLE IF NOT EXISTS ofertas (
    licitacion_id INT UNSIGNED NOT NULL,
    proveedor_id INT UNSIGNED NOT NULL,
    lineas_ofertadas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    lineas_ganadas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    moneda VARCHAR(5) NULL,
    total_ofertado DECIMAL(20,2) NULL,
    total_adjudicado DECIMAL(20,2) NULL,
    total_ofertado_clp DECIMAL(20,0) NULL,
    total_adjudicado_clp DECIMAL(20,0) NULL,
    rechazada TINYINT(1) NOT NULL DEFAULT 0,
    fecha_envio DATE NULL,
    PRIMARY KEY (licitacion_id, proveedor_id),
    KEY idx_proveedor (proveedor_id, lineas_ganadas),
    CONSTRAINT fk_ofertas_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_ofertas_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Licitaciones (de cualquier estado y fecha) que son del rubro de la cuenta: el tema aparece en el nombre o las líneas.
CREATE TABLE IF NOT EXISTS mercado_cuenta (
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    coincidencia TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (account_id, licitacion_id),
    KEY idx_licitacion (licitacion_id),
    CONSTRAINT fk_mercado_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_mercado_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mercado_calculos (
    account_id INT UNSIGNED PRIMARY KEY,
    perfil_version INT UNSIGNED NOT NULL,
    hasta_licitacion_id INT UNSIGNED NOT NULL DEFAULT 0,
    licitaciones INT UNSIGNED NOT NULL DEFAULT 0,
    calculado_at DATETIME NOT NULL,
    CONSTRAINT fk_calculos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- RUT de la empresa (opcional): con él, el historial real de ofertas y adjudicaciones sale de los datos públicos.
ALTER TABLE perfiles ADD COLUMN rut_empresa VARCHAR(15) NULL;
