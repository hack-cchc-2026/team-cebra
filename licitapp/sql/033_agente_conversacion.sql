-- Conversación del agente de WhatsApp (memoria/auditoría mínima): un registro por mensaje.
-- direccion = 'in' (entrante del usuario) u 'out' (respuesta del agente). usuario_id puede ser null si el
-- número dejó de resolver (no debería ocurrir en condiciones normales; el agente solo responde a números atados).
CREATE TABLE IF NOT EXISTS agente_conversacion (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    numero VARCHAR(20) NOT NULL,
    direccion ENUM('in','out') NOT NULL,
    texto TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta_fecha (account_id, created_at),
    KEY idx_numero (numero),
    CONSTRAINT fk_agente_conv_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
