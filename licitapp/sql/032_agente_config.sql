-- Configuración del agente de WhatsApp por cuenta: contexto de la empresa y comportamiento (tono/instrucciones).
-- El agente inyecta ambos textos en su prompt de sistema. Una fila por cuenta (se crea al guardar en el panel).
CREATE TABLE IF NOT EXISTS agente_config (
    account_id INT UNSIGNED PRIMARY KEY,
    contexto_empresa TEXT NULL,
    comportamiento TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_agente_config_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
