-- Administración de la plataforma: empresas pendientes de aprobación (registro público), de dónde vino cada empresa
-- y ajustes globales (registro abierto, aprobación, plan por defecto). Lo que no es 'activa' no entra al panel, a la
-- API ni a los crons (todo filtra por estado = 'activa').
ALTER TABLE accounts
    MODIFY estado ENUM('activa','pendiente','suspendida') NOT NULL DEFAULT 'activa',
    ADD COLUMN origen ENUM('plataforma','registro') NOT NULL DEFAULT 'plataforma' AFTER plan,
    ADD COLUMN estado_at DATETIME NULL AFTER origen,
    ADD COLUMN nota VARCHAR(500) NULL AFTER estado_at;

CREATE TABLE IF NOT EXISTS ajustes_plataforma (
    clave VARCHAR(60) PRIMARY KEY,
    valor VARCHAR(500) NOT NULL,
    usuario_id INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
