-- Fase B, ABM: señales (negocio probable antes de que exista la licitación: un contrato por vencer de una cuenta
-- objetivo o algo que el equipo sabe), su conversión en oportunidad del seguimiento y la agenda diaria en las alertas.

CREATE TABLE IF NOT EXISTS senales (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    organismo_codigo VARCHAR(20) NOT NULL,
    organismo_nombre VARCHAR(255) NOT NULL,
    origen ENUM('contrato','manual') NOT NULL DEFAULT 'manual',
    licitacion_origen_id INT UNSIGNED NULL,
    titulo VARCHAR(255) NOT NULL,
    fecha_estimada DATE NULL,
    monto_referencia DECIMAL(20,0) NULL,
    estado ENUM('abierta','convertida','descartada') NOT NULL DEFAULT 'abierta',
    licitacion_id INT UNSIGNED NULL,
    responsable_id INT UNSIGNED NULL,
    nota VARCHAR(500) NULL,
    creado_por INT UNSIGNED NULL,
    cerrada_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_contrato (account_id, licitacion_origen_id),
    KEY idx_estado (account_id, estado, fecha_estimada),
    CONSTRAINT fk_senales_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una oportunidad que llegó al seguimiento desde una señal (métrica: negocios vistos antes de publicarse).
ALTER TABLE decisiones MODIFY origen ENUM('oportunidad','omision','busqueda','senal') NOT NULL DEFAULT 'oportunidad';

-- Agenda diaria de cuentas objetivo (jugadas atrasadas o para hoy y señales) en el correo y en Google Chat.
ALTER TABLE alertas_config
    ADD COLUMN avisar_agenda TINYINT(1) NOT NULL DEFAULT 1 AFTER avisar_cambios,
    ADD COLUMN agenda_chat_at DATETIME NULL AFTER ultimo_resumen_at;
