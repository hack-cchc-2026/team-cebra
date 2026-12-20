-- Fase B, ABM: compradores (organismos) trabajados como cuentas objetivo, con nivel, responsable y objetivo,
-- y su plan de jugadas. Una jugada hecha queda como interacción en la línea de tiempo de la cuenta.

CREATE TABLE IF NOT EXISTS cuentas_objetivo (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    organismo_codigo VARCHAR(20) NOT NULL,
    organismo_nombre VARCHAR(255) NOT NULL,
    nivel TINYINT UNSIGNED NOT NULL DEFAULT 2,
    responsable_id INT UNSIGNED NULL,
    objetivo VARCHAR(500) NULL,
    meta_monto DECIMAL(20,0) NULL,
    archivada_at DATETIME NULL,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_organismo (account_id, organismo_codigo),
    KEY idx_nivel (account_id, archivada_at, nivel),
    CONSTRAINT fk_cuentas_objetivo_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jugadas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    titulo VARCHAR(200) NOT NULL,
    detalle VARCHAR(1000) NULL,
    contacto TINYINT(1) NOT NULL DEFAULT 0,
    fecha DATE NULL,
    estado ENUM('pendiente','hecha','cancelada') NOT NULL DEFAULT 'pendiente',
    resultado VARCHAR(500) NULL,
    responsable_id INT UNSIGNED NULL,
    creado_por INT UNSIGNED NULL,
    cerrada_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cuenta (cuenta_id, estado, fecha),
    KEY idx_agenda (account_id, estado, fecha),
    CONSTRAINT fk_jugadas_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuentas_objetivo(id) ON DELETE CASCADE,
    CONSTRAINT fk_jugadas_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
