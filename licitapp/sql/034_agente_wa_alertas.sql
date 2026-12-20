-- Agente de WhatsApp (Fase 2): alertas proactivas por chat.
-- El usuario pide "avísame si la licitación <código> cambia de estado" (o si se acerca su cierre). Cada
-- suscripción ata un número de WhatsApp (ya resuelto a su usuario/cuenta en Fase 1) a una licitación del
-- índice y a un tipo de evento. Un poller del agente Node las revisa cada N minutos y, cuando detecta un
-- cambio, envía un WhatsApp proactivo y actualiza la referencia para no repetir el aviso.
--
--   tipo = 'estado'  -> avisa cuando el seguimiento de la licitación cambia (interesa/descartada/etc.).
--                       estado_referencia guarda el último estado conocido.
--   tipo = 'cierre'  -> avisa cuando se acerca el cierre (ventana configurable) o cuando la fecha de cierre
--                       cambia en el índice. fecha_referencia guarda la fecha de cierre conocida y
--                       aviso_cierre_enviado marca que ya se avisó la proximidad (para no repetir).
--
-- usuario_id puede ser null si el número dejara de resolver; en condiciones normales siempre viene.
CREATE TABLE IF NOT EXISTS agente_wa_alertas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NULL,
    numero VARCHAR(20) NOT NULL,
    licitacion_codigo VARCHAR(40) NOT NULL,
    tipo ENUM('estado','cierre') NOT NULL,
    estado_referencia VARCHAR(40) NULL,
    fecha_referencia DATETIME NULL,
    aviso_cierre_enviado TINYINT(1) NOT NULL DEFAULT 0,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- Una sola suscripción activa por número + licitación + tipo (re-suscribirse reactiva/actualiza la fila).
    UNIQUE KEY uq_sub (account_id, numero, licitacion_codigo, tipo),
    KEY idx_activo (activo),
    KEY idx_numero (numero),
    CONSTRAINT fk_wa_alertas_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
