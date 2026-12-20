-- Corridas de actualización de datos (bin/actualizar.php): las del cron y las pedidas desde el panel.
-- Una fila pendiente = pedido manual que espera; en_curso = corriendo; los pasos guardan estado y duración.
CREATE TABLE IF NOT EXISTS actualizaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    origen ENUM('cron','manual') NOT NULL,
    account_id INT UNSIGNED NULL,
    usuario_id INT UNSIGNED NULL,
    estado ENUM('pendiente','en_curso','completada','con_errores') NOT NULL DEFAULT 'pendiente',
    pasos TEXT NULL,
    solicitada_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    inicio_at DATETIME NULL,
    fin_at DATETIME NULL,
    KEY idx_estado (estado, solicitada_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
