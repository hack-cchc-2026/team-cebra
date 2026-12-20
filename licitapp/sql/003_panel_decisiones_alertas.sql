-- Etapa 3: panel web, decisiones/feedback y alertas.

-- Términos genéricos ("curso", "taller"…): solo suman si aparece un tema del perfil.
ALTER TABLE perfiles ADD COLUMN terminos_genericos LONGTEXT NULL AFTER servicios;

CREATE TABLE IF NOT EXISTS usuarios (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    email VARCHAR(190) NOT NULL,
    nombre VARCHAR(120) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    rol ENUM('admin','miembro') NOT NULL DEFAULT 'miembro',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    ultimo_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_email (email),
    KEY idx_account (account_id),
    CONSTRAINT fk_usuarios_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Decisión de cada empresa sobre cada licitación: feedback de relevancia (calibra la afinidad)
-- y seguimiento comercial. Separados: algo puede ser relevante y aun así no postularse.
CREATE TABLE IF NOT EXISTS decisiones (
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    relevancia ENUM('relevante','no_relevante') NULL,
    motivo VARCHAR(30) NULL,
    motivo_detalle VARCHAR(255) NULL,
    seguimiento ENUM('nueva','interesa','preparando','postulada','ganada','perdida','descartada') NOT NULL DEFAULT 'nueva',
    nota TEXT NULL,
    origen ENUM('oportunidad','omision','busqueda') NOT NULL DEFAULT 'oportunidad',
    score_al_decidir TINYINT UNSIGNED NULL,
    usuario_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, licitacion_id),
    KEY idx_seguimiento (account_id, seguimiento),
    CONSTRAINT fk_decisiones_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_decisiones_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS decisiones_historial (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    campo VARCHAR(30) NOT NULL,
    antes VARCHAR(255) NULL,
    despues VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_licitacion (account_id, licitacion_id),
    CONSTRAINT fk_historial_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alertas_config (
    account_id INT UNSIGNED PRIMARY KEY,
    email_activo TINYINT(1) NOT NULL DEFAULT 0,
    emails LONGTEXT NULL,
    chat_activo TINYINT(1) NOT NULL DEFAULT 0,
    chat_webhook TEXT NULL,
    umbral TINYINT UNSIGNED NULL,
    avisar_nuevas TINYINT(1) NOT NULL DEFAULT 1,
    avisar_cierre_dias TINYINT UNSIGNED NOT NULL DEFAULT 3,
    avisar_cambios TINYINT(1) NOT NULL DEFAULT 1,
    resumen_hora TINYINT UNSIGNED NOT NULL DEFAULT 8,
    linea_base_at DATETIME NULL,
    ultimo_resumen_at DATETIME NULL,
    chat_ultimo_ok_at DATETIME NULL,
    chat_ultimo_error VARCHAR(400) NULL,
    email_ultimo_ok_at DATETIME NULL,
    email_ultimo_error VARCHAR(400) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_alertas_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Un evento por empresa + licitación + suceso (la clave deduplica); cada canal lleva su estado.
CREATE TABLE IF NOT EXISTS alertas_eventos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    tipo ENUM('nueva','cierre_proximo','cambio') NOT NULL,
    clave VARCHAR(120) NOT NULL,
    detalle LONGTEXT NULL,
    chat_estado ENUM('pendiente','enviado','omitido','error') NOT NULL DEFAULT 'pendiente',
    email_estado ENUM('pendiente','enviado','omitido','error') NOT NULL DEFAULT 'pendiente',
    chat_enviado_at DATETIME NULL,
    email_enviado_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_clave (account_id, clave),
    KEY idx_account_fecha (account_id, created_at),
    CONSTRAINT fk_eventos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_eventos_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
