-- Palabras del nombre que anticipan el rubro de cada empresa en Compra Ágil, aprendidas del ZIP mensual de cotizaciones.
-- Por mes: de las Compras Ágiles cuyo nombre trae la palabra, cuántas compraban productos del rubro de la empresa
-- (en_rubro) y cuántas había en total. La sincronización pide el detalle de las nuevas que traen palabras de buen
-- historial, aunque no tengan ningún servicio del perfil en el nombre ("pendón", "letrero", "radial").
CREATE TABLE IF NOT EXISTS vocabulario_ca (
    account_id INT UNSIGNED NOT NULL,
    mes CHAR(7) NOT NULL,
    palabra VARCHAR(60) NOT NULL,
    en_rubro INT UNSIGNED NOT NULL,
    total INT UNSIGNED NOT NULL,
    PRIMARY KEY (account_id, mes, palabra),
    CONSTRAINT fk_vocca_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
