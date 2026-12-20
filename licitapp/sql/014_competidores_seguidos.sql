-- Seguimiento de proveedores compartido por el equipo de cada cuenta.
CREATE TABLE IF NOT EXISTS competidores_seguidos (
    account_id INT UNSIGNED NOT NULL,
    proveedor_id INT UNSIGNED NOT NULL,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, proveedor_id),
    CONSTRAINT fk_competidor_seguido_cuenta FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_competidor_seguido_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores(id) ON DELETE CASCADE,
    CONSTRAINT fk_competidor_seguido_usuario FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
