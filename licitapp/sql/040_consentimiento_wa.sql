-- Consentimiento explícito de WhatsApp (journey del oferente, paso 2). Hoy el consentimiento era IMPLÍCITO:
-- dejar el número y encender el agente bastaba. La Ley 21.719 pide probar el consentimiento con una fecha; este
-- registro deja un rastro append-only de cada opt-in/opt-out por número y cuenta (fecha, origen, estado y versión
-- del texto). El consentimiento VIGENTE de un número es el último evento registrado para (account_id, numero).
-- El agente solo envía notificaciones proactivas a números con opt-in vigente (config/agente_wa.php, revisarAlertasWa).
--
-- Aditiva y reversible: tabla nueva, no toca usuarios ni el flujo existente. Rollback: DROP TABLE whatsapp_consentimiento.
CREATE TABLE IF NOT EXISTS whatsapp_consentimiento (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    numero VARCHAR(20) NOT NULL,
    estado ENUM('opt_in', 'opt_out') NOT NULL,
    origen VARCHAR(40) NOT NULL DEFAULT 'panel',
    texto_version VARCHAR(40) NULL,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_vigente (account_id, numero, id),
    KEY idx_usuario (account_id, usuario_id, id),
    CONSTRAINT fk_wa_consent_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
