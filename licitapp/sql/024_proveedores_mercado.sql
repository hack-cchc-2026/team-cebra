-- Resumen de cada proveedor en todo Mercado Público (ventana de análisis, 36 meses), total (region = '') y por región
-- de la licitación. Lo recalcula bin/calcular_mercado.php (resumenProveedoresMercado en config/proveedores.php) y
-- permite ordenar a ~95 mil proveedores sin recorrer 2 millones de ofertas en cada visita a Competidores.
CREATE TABLE IF NOT EXISTS proveedores_mercado (
    region VARCHAR(80) NOT NULL DEFAULT '',
    proveedor_id INT UNSIGNED NOT NULL,
    ofertas INT UNSIGNED NOT NULL,
    ganadas INT UNSIGNED NOT NULL,
    monto DECIMAL(20,0) NOT NULL DEFAULT 0,
    compradores INT UNSIGNED NOT NULL DEFAULT 0,
    ultima DATE NULL,
    PRIMARY KEY (region, proveedor_id),
    KEY idx_monto (region, monto),
    KEY idx_ganadas (region, ganadas),
    KEY idx_ofertas (region, ofertas),
    KEY idx_proveedor (proveedor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
