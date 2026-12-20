-- Claude conectado a las cuentas: keys por persona (quien escribe por la API queda atribuido), registro de llamadas
-- entrantes (sin cuerpos).

ALTER TABLE api_keys ADD COLUMN usuario_id INT UNSIGNED NULL AFTER account_id;

CREATE TABLE IF NOT EXISTS api_registro (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    api_key_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    endpoint VARCHAR(60) NOT NULL,
    metodo VARCHAR(6) NOT NULL,
    status SMALLINT UNSIGNED NOT NULL,
    ms INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, id),
    CONSTRAINT fk_api_registro_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
