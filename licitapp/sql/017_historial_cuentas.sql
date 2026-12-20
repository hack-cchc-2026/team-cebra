-- Historial de cambios de cada cuenta objetivo (etapa, por ahora): quién, cuándo, de qué a qué.
-- Alimenta la línea de tiempo del plan de la cuenta y, más adelante, las métricas de ciclo por etapa.
CREATE TABLE IF NOT EXISTS cuentas_historial (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    campo VARCHAR(30) NOT NULL,
    antes VARCHAR(255) NULL,
    despues VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, cuenta_id, created_at),
    CONSTRAINT fk_cuentas_historial_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuentas_objetivo(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
