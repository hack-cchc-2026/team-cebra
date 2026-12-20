-- Contactos del sitio comercial ("Cotiza / agenda una demo"): los recibe contacto.php y los atiende el administrador
-- de la plataforma en Plataforma > Contactos.
CREATE TABLE IF NOT EXISTS contactos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(120) NOT NULL,
    empresa VARCHAR(190) NOT NULL,
    email VARCHAR(190) NOT NULL,
    telefono VARCHAR(40) NULL,
    rubro VARCHAR(190) NULL,
    mensaje TEXT NULL,
    interes VARCHAR(20) NOT NULL DEFAULT 'demo',
    pagina VARCHAR(255) NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atendido_at DATETIME NULL,
    atendido_por INT UNSIGNED NULL,
    nota TEXT NULL,
    account_id INT UNSIGNED NULL,
    KEY idx_estado (atendido_at, created_at),
    KEY idx_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aceptación de los términos y la política de privacidad al registrarse (Ley 21.719).
ALTER TABLE usuarios ADD COLUMN terminos_aceptados_at DATETIME NULL;
