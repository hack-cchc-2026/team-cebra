-- Suscriptores del boletín del sitio comercial (inbound): cualquier correo, con doble confirmación (Ley 21.719: el
-- consentimiento se prueba con la fecha de confirmación) y baja con un clic. Los recibe public/boletin.php desde
-- SITIO_URL y se ven en Plataforma > Boletín.
CREATE TABLE IF NOT EXISTS suscriptores (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    rubro VARCHAR(60) NULL,
    estado ENUM('pendiente', 'confirmado', 'baja') NOT NULL DEFAULT 'pendiente',
    token CHAR(64) NOT NULL,
    pagina VARCHAR(255) NULL,
    utm_source VARCHAR(100) NULL,
    utm_medium VARCHAR(100) NULL,
    utm_campaign VARCHAR(100) NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    confirmacion_enviada_at DATETIME NULL,
    confirmado_at DATETIME NULL,
    baja_at DATETIME NULL,
    UNIQUE KEY uq_email (email),
    UNIQUE KEY uq_token (token),
    KEY idx_estado (estado, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
