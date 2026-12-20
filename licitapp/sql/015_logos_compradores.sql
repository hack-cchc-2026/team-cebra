-- Solo referencias y créditos públicos. Nunca se almacenan imágenes.
CREATE TABLE IF NOT EXISTS logos_compradores (
    organismo_codigo VARCHAR(20) PRIMARY KEY,
    nombre_hash CHAR(64) NOT NULL,
    estado VARCHAR(20) NOT NULL,
    datos_json MEDIUMTEXT NULL,
    consultado_at DATETIME NOT NULL,
    reintentar_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wikimedia_control (
    id TINYINT PRIMARY KEY,
    pausa_hasta DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO wikimedia_control (id) VALUES (1);
