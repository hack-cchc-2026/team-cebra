-- Ciclo de publicación e invitaciones de licitaciones privadas (Fase 2).
-- Las columnas nuevas solo tienen sentido para privadas (origen = 'privada'); las públicas de ChileCompra
-- las ignoran. Aditivas y retrocompatibles: las privadas existentes quedan en 'borrador' por el DEFAULT.
--
-- licitaciones tiene FULLTEXT sobre un MEDIUMTEXT y ~500K filas. MariaDB 10.4 rechaza INSTANT y LOCK=NONE
-- en tablas con FULLTEXT, pero ALGORITHM=INPLACE, LOCK=SHARED termina en segundos y NUNCA copia la tabla
-- (mismo criterio que sql/035). Idempotente: ADD COLUMN IF NOT EXISTS es no-op la segunda vez.
ALTER TABLE licitaciones
    ADD COLUMN IF NOT EXISTS estado_publicacion ENUM('borrador','publicada','cerrada','adjudicada','anulada') NOT NULL DEFAULT 'borrador',
    ADD COLUMN IF NOT EXISTS publicada_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS cerrada_at DATETIME NULL,
    ALGORITHM=INPLACE, LOCK=SHARED;

-- Invitaciones: qué cuentas ofertantes pueden ver una privada publicada. Una fila por (licitación, ofertante).
-- account_id es la cuenta demandante dueña; ofertante_account_id es la cuenta ofertante invitada (ambas en
-- accounts). FK a licitaciones(id) con ON DELETE CASCADE, igual que licitacion_documentos (sql/035): la FK va
-- en esta tabla hija, no sobre licitaciones, así que no fuerza una copia de la tabla grande.
CREATE TABLE IF NOT EXISTS licitacion_invitaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    ofertante_account_id INT UNSIGNED NOT NULL,
    estado ENUM('invitada','vista','ofertada','descartada') NOT NULL DEFAULT 'invitada',
    invitada_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_invitacion (licitacion_id, ofertante_account_id),
    KEY idx_ofertante (ofertante_account_id, estado),
    KEY idx_cuenta_licitacion (account_id, licitacion_id),
    CONSTRAINT fk_invitacion_licitacion FOREIGN KEY (licitacion_id) REFERENCES licitaciones(id) ON DELETE CASCADE,
    CONSTRAINT fk_invitacion_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
    CONSTRAINT fk_invitacion_ofertante FOREIGN KEY (ofertante_account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
