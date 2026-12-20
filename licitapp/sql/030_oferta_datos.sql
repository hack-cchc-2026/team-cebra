-- Datos de la carpeta de oferta de cada licitación (resumen de las bases, recomendación, monto a ofertar y garantía de
-- seriedad). Se llama oferta_datos porque la tabla ofertas guarda las ofertas de los proveedores de ChileCompra.

CREATE TABLE IF NOT EXISTS oferta_datos (
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    resumen TEXT NULL,
    recomendacion ENUM('postular','revisar','no_postular') NULL,
    recomendacion_motivo VARCHAR(1000) NULL,
    monto_oferta DECIMAL(20,2) NULL,
    garantia_seriedad_monto DECIMAL(20,2) NULL,
    garantia_seriedad_vence DATE NULL,
    actualizado_por INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, licitacion_id),
    CONSTRAINT fk_oferta_datos_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
