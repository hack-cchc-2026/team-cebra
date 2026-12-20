-- Intake de licitaciones privadas por WhatsApp (Fase B). Una fila por conversación en curso: estado del FSM,
-- metadata parcial (nombre, organismo, montos, fechas) y descriptores de los documentos que llegan antes de
-- confirmar. Expira a los 60 min por defecto; el endpoint y el agente descartan las expiradas. Al confirmar
-- se crea la licitación privada y los documentos se "materializan" en licitacion_documentos (Fase A).
--
-- Un solo intake "vivo" por (account_id, numero) a la vez: los estados terminales (creada, cancelada,
-- expirada) no bloquean a uno nuevo. El UNIQUE parcial lo impone la aplicación (no todas las versiones de
-- MariaDB soportan índices filtrados): antes de insertar un intake nuevo, se cierran los anteriores.

CREATE TABLE IF NOT EXISTS agente_wa_intake (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    numero VARCHAR(20) NOT NULL,
    estado ENUM('recolectando_datos','recolectando_archivos','confirmando','creada','cancelada','expirada')
        NOT NULL DEFAULT 'recolectando_datos',
    licitacion_id INT UNSIGNED NULL,
    metadata_parcial LONGTEXT NULL,
    documentos_recibidos LONGTEXT NULL,
    iniciado_por INT UNSIGNED NULL,
    expira_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_intake_activo (account_id, numero, estado, expira_at),
    KEY idx_intake_expira (expira_at),
    CONSTRAINT fk_intake_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_intake_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
