-- Seguimiento: pasos de preparación de la oferta (lista JSON de claves) y responsable de cada licitación.
ALTER TABLE decisiones ADD COLUMN preparacion VARCHAR(500) NULL AFTER nota,
    ADD COLUMN responsable_id INT UNSIGNED NULL AFTER preparacion;
