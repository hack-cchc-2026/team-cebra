-- Carpeta de oferta por licitación: lo que el equipo o el agente sacan de las bases (resumen, recomendación, montos y
-- garantía) y sus ítems: requisitos (con su estado y el documento que los acredita), criterios de evaluación (con su
-- ponderación y la autoevaluación), fechas clave y riesgos, cada uno con la cita de dónde sale (archivo, página, texto).
-- La bitácora guarda textos largos (para deshacer cambios del resumen) y marca lo que se deshizo.

-- Los datos de cada oferta (resumen, recomendación, montos) van en oferta_datos (030): "ofertas" ya existe y guarda
-- las ofertas de los proveedores que publica ChileCompra.

CREATE TABLE IF NOT EXISTS oferta_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    licitacion_id INT UNSIGNED NOT NULL,
    clase ENUM('requisito','criterio','fecha','riesgo') NOT NULL,
    titulo VARCHAR(300) NOT NULL,
    detalle TEXT NULL,
    tipo VARCHAR(30) NULL,
    excluyente TINYINT(1) NOT NULL DEFAULT 0,
    ponderacion DECIMAL(5,2) NULL,
    autoevaluacion DECIMAL(5,2) NULL,
    fecha DATETIME NULL,
    estado ENUM('pendiente','listo','no_aplica') NOT NULL DEFAULT 'pendiente',
    documento_id INT UNSIGNED NULL,
    fuente_archivo VARCHAR(200) NULL,
    fuente_pagina VARCHAR(20) NULL,
    fuente_cita VARCHAR(500) NULL,
    responsable_id INT UNSIGNED NULL,
    tarea_id INT UNSIGNED NULL,
    orden SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    origen ENUM('panel','claude','sistema') NOT NULL DEFAULT 'panel',
    creado_por INT UNSIGNED NULL,
    api_key_id INT UNSIGNED NULL,
    recordatorio_at DATETIME NULL,
    anulado_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_licitacion (account_id, licitacion_id, clase, orden),
    KEY idx_fechas (account_id, clase, fecha),
    CONSTRAINT fk_oferta_items_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE actividad
    MODIFY antes TEXT NULL,
    MODIFY despues TEXT NULL,
    ADD COLUMN deshecha_at DATETIME NULL,
    ADD COLUMN deshecha_por INT UNSIGNED NULL;
