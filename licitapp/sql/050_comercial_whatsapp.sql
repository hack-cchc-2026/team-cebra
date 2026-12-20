-- Journey del oferente, incremento 9: flujo comercial por WhatsApp (voz y texto) compartido con el panel.
--
-- ADITIVA: solo crea tablas nuevas; no modifica ni borra nada existente.
--
-- 1. agente_wa_acciones: cada OFERTA que el agente hace en una conversación («¿preparo el borrador y te envío el enlace?»,
--    «¿le aviso a Ana y le comparto el enlace?») y su ejecución. Liga la acción a la cuenta, la persona que debe
--    confirmarla, la conversación (número) y la licitación. El «sí» lo interpreta el código (no el LLM) y solo vale para
--    la oferta vigente de ESA conversación. Guarda el enlace creado (token cifrado con APP_ENCRYPTION_KEY) para que un
--    reintento reuse el mismo enlace y el mismo client_message_id del puente: sin duplicar borradores, enlaces ni
--    mensajes. El estado de la licitación solo cambia cuando el puente confirma el envío (mensaje_id).
-- 2. seguimiento_comercial: próxima acción registrada por licitación (prioridad, motivo, fecha, tarea asociada).
-- 3. agente_wa_seguimiento_pref / agente_wa_seguimiento_avisos: preferencias de seguimiento proactivo por persona
--    (on/off, horario) y huellas de lo ya avisado (para no repetir avisos ni avisar retroactivamente).
--
-- ROLLBACK (si hiciera falta; borra solo lo de esta migración):
--   DROP TABLE agente_wa_seguimiento_avisos; DROP TABLE agente_wa_seguimiento_pref;
--   DROP TABLE seguimiento_comercial; DROP TABLE agente_wa_acciones;

CREATE TABLE IF NOT EXISTS agente_wa_acciones (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NOT NULL,
    numero VARCHAR(20) NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    tipo VARCHAR(30) NOT NULL,
    estado ENUM('ofrecida','en_curso','fallida','completada','rechazada','expirada') NOT NULL DEFAULT 'ofrecida',
    destinatario_id INT UNSIGNED NULL,
    destino_numero VARCHAR(20) NULL,
    datos TEXT NULL,
    propuesta_id INT UNSIGNED NULL,
    version INT UNSIGNED NULL,
    enlace_id INT UNSIGNED NULL,
    enlace_token TEXT NULL,
    mensaje_id VARCHAR(120) NULL,
    enviado_at DATETIME NULL,
    intentos INT UNSIGNED NOT NULL DEFAULT 0,
    error VARCHAR(500) NULL,
    expira_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_conversacion (account_id, numero, estado),
    KEY idx_licitacion (account_id, licitacion_id, tipo, estado),
    CONSTRAINT fk_wa_acciones_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
    CONSTRAINT fk_wa_acciones_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seguimiento_comercial (
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    prioridad SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    motivo VARCHAR(500) NULL,
    proxima_clave VARCHAR(40) NULL,
    proxima_accion VARCHAR(200) NULL,
    proxima_fecha DATE NULL,
    tarea_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, licitacion_id),
    CONSTRAINT fk_seg_com_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE,
    CONSTRAINT fk_seg_com_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agente_wa_seguimiento_pref (
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NOT NULL,
    proactivo TINYINT(1) NOT NULL DEFAULT 1,
    hora_desde TINYINT UNSIGNED NOT NULL DEFAULT 9,
    hora_hasta TINYINT UNSIGNED NOT NULL DEFAULT 19,
    base_at DATETIME NULL,
    ultimo_resumen_at DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, usuario_id),
    CONSTRAINT fk_seg_pref_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS agente_wa_seguimiento_avisos (
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NOT NULL,
    huella VARCHAR(120) NOT NULL,
    licitacion_id INT UNSIGNED NULL,
    origen ENUM('base','aviso') NOT NULL DEFAULT 'aviso',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, usuario_id, huella),
    CONSTRAINT fk_seg_avisos_account FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
