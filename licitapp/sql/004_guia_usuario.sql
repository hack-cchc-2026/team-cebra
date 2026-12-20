-- Guía de primeros pasos del panel: cada usuario puede ocultarla.
ALTER TABLE usuarios ADD COLUMN guia_oculta TINYINT(1) NOT NULL DEFAULT 0 AFTER activo;
