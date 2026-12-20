-- Expediente de cuenta: contactos del organismo, registros (notas, reuniones, llamadas, correos, debriefs) con sus
-- versiones, documentos y una bitácora unificada de actividad (quién hizo qué, desde el panel o desde Claude).
-- Nada se borra: los registros anulados guardan anulado_at y el motivo, y los contactos se desactivan.

CREATE TABLE IF NOT EXISTS cuenta_contactos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NOT NULL,
    nombre VARCHAR(120) NOT NULL,
    cargo VARCHAR(150) NULL,
    unidad VARCHAR(190) NULL,
    rol ENUM('requirente','compras','decisor','tecnico','otro') NOT NULL DEFAULT 'otro',
    email VARCHAR(190) NULL,
    telefono VARCHAR(40) NULL,
    nota VARCHAR(500) NULL,
    origen ENUM('panel','claude') NOT NULL DEFAULT 'panel',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, cuenta_id, activo),
    CONSTRAINT fk_cuenta_contactos_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuentas_objetivo(id) ON DELETE CASCADE,
    CONSTRAINT fk_cuenta_contactos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cuenta_registros (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NULL,
    tipo ENUM('nota','reunion','llamada','correo','debrief') NOT NULL DEFAULT 'nota',
    titulo VARCHAR(200) NOT NULL,
    cuerpo TEXT NULL,
    ocurrido_at DATETIME NOT NULL,
    asistentes JSON NULL,
    es_lobby TINYINT(1) NOT NULL DEFAULT 0,
    referencia_lobby VARCHAR(100) NULL,
    autor_usuario_id INT UNSIGNED NULL,
    autor_api_key_id INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel',
    idempotencia VARCHAR(80) NULL,
    anulado_at DATETIME NULL,
    anulado_motivo VARCHAR(300) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, cuenta_id, ocurrido_at),
    UNIQUE KEY uq_idempotencia (account_id, idempotencia),
    CONSTRAINT fk_cuenta_registros_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuentas_objetivo(id) ON DELETE CASCADE,
    CONSTRAINT fk_cuenta_registros_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada edición de un registro guarda la versión anterior completa.
CREATE TABLE IF NOT EXISTS cuenta_registros_versiones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    registro_id INT UNSIGNED NOT NULL,
    titulo VARCHAR(200) NOT NULL,
    cuerpo TEXT NULL,
    ocurrido_at DATETIME NOT NULL,
    asistentes JSON NULL,
    usuario_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_registro (registro_id, id),
    CONSTRAINT fk_registros_versiones FOREIGN KEY (registro_id) REFERENCES cuenta_registros(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cuenta_documentos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NULL,
    registro_id INT UNSIGNED NULL,
    nombre VARCHAR(200) NOT NULL,
    tipo ENUM('presentacion','propuesta','acta','bases','anexo','otro') NOT NULL DEFAULT 'otro',
    mime VARCHAR(100) NOT NULL,
    bytes INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    subido_por INT UNSIGNED NULL,
    anulado_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, cuenta_id, created_at),
    CONSTRAINT fk_cuenta_documentos_cuenta FOREIGN KEY (cuenta_id) REFERENCES cuentas_objetivo(id) ON DELETE CASCADE,
    CONSTRAINT fk_cuenta_documentos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bitácora de solo anexar: toda acción sobre cuentas, jugadas, señales, contactos, registros, documentos y propuestas.
CREATE TABLE IF NOT EXISTS actividad (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    cuenta_id INT UNSIGNED NULL,
    entidad VARCHAR(20) NOT NULL,
    entidad_id INT UNSIGNED NULL,
    accion VARCHAR(30) NOT NULL,
    campo VARCHAR(30) NULL,
    antes VARCHAR(500) NULL,
    despues VARCHAR(500) NULL,
    usuario_id INT UNSIGNED NULL,
    api_key_id INT UNSIGNED NULL,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cuenta (account_id, cuenta_id, id),
    KEY idx_entidad (account_id, entidad, entidad_id),
    CONSTRAINT fk_actividad_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
