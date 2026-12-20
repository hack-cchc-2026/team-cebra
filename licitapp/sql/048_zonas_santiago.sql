-- 048: zonas geográficas del Gran Santiago (journey del oferente, incremento 7). Aditiva: solo tablas nuevas con datos.
--
-- Agrupación práctica urbana pedida por el dueño (NO es la división administrativa oficial). Es opinable, por eso vive
-- como DATO y se corrige con UPDATE/INSERT/DELETE sobre estas tablas, sin tocar el programa:
--   zonas_geo           una fila por zona (slug, nombre, región a la que pertenece, subzona de otra o no)
--   zonas_geo_comunas   qué comunas (nombre canónico) forman cada zona
--   zonas_geo_variantes cómo puede venir escrita cada comuna (normalizada: minúsculas, sin tildes, espacios simples)
--                       y a qué comuna canónica corresponde. Incluye el propio nombre canónico normalizado.
--   zonas_geo_alias     cómo se puede pedir una zona en lenguaje hablado ("sector oriente", "barrio alto", "oeste")
--
-- Decisiones (detalle en docs/journey-oferente-incremento-7-zonas-santiago.md):
--   * Siete zonas del Gran Santiago: Centro, Norte, Oriente, Nororiente, Suroriente, Sur y Poniente. Nororiente es
--     subzona de Oriente (contenida_en = 'oriente'): pedir "oriente" trae las 6 comunas del bloque "Oriente y
--     Nororiente" del dueño y "nororiente" solo Las Condes, Vitacura y Lo Barnechea. Norponiente queda como sinónimo
--     de Poniente.
--   * Zona Sur completada con las 7 comunas de la provincia de Santiago que el dueño no nombró: 10 comunas.
--   * Las 18 comunas de la RM fuera del Gran Santiago van en una zona aparte, 'rm-resto', que NO es una de las siete.
--   * Todas las zonas son de la Región Metropolitana: al filtrar por zona se exige además esa región, porque
--     ChileCompra informa la comuna de la unidad compradora y "Santiago" aparece en registros de las 16 regiones.
--
-- Aplicar a mano (no usar bin/migrate.php contra la base real):
--   /Applications/XAMPP/xamppfiles/bin/mysql -u root licitapp_mcp < sql/048_zonas_santiago.sql
--
-- ROLLBACK:
--   DROP TABLE IF EXISTS zonas_geo_alias, zonas_geo_variantes, zonas_geo_comunas, zonas_geo;
--   DELETE FROM schema_migrations WHERE version = '048_zonas_santiago';

CREATE TABLE IF NOT EXISTS zonas_geo (
    slug VARCHAR(40) NOT NULL PRIMARY KEY,
    nombre VARCHAR(80) NOT NULL,
    ambito ENUM('gran_santiago', 'rm_resto') NOT NULL DEFAULT 'gran_santiago',
    region VARCHAR(100) NOT NULL DEFAULT 'Región Metropolitana de Santiago',
    contenida_en VARCHAR(40) NULL,
    orden SMALLINT NOT NULL DEFAULT 0,
    descripcion VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS zonas_geo_comunas (
    zona VARCHAR(40) NOT NULL,
    comuna VARCHAR(100) NOT NULL,
    PRIMARY KEY (zona, comuna),
    KEY idx_zonas_geo_comunas_comuna (comuna)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS zonas_geo_variantes (
    variante VARCHAR(100) NOT NULL PRIMARY KEY,
    comuna VARCHAR(100) NOT NULL,
    KEY idx_zonas_geo_variantes_comuna (comuna)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS zonas_geo_alias (
    alias VARCHAR(80) NOT NULL PRIMARY KEY,
    zona VARCHAR(40) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO zonas_geo (slug, nombre, ambito, contenida_en, orden, descripcion) VALUES
    ('centro', 'Centro', 'gran_santiago', NULL, 1, 'Comuna de Santiago'),
    ('norte', 'Norte', 'gran_santiago', NULL, 2, 'Al norte del Mapocho'),
    ('oriente', 'Oriente', 'gran_santiago', NULL, 3, 'Oriente y nororiente (incluye la subzona Nororiente)'),
    ('nororiente', 'Nororiente', 'gran_santiago', 'oriente', 4, 'Subzona de Oriente: Las Condes, Vitacura y Lo Barnechea'),
    ('suroriente', 'Suroriente', 'gran_santiago', NULL, 5, NULL),
    ('sur', 'Sur', 'gran_santiago', NULL, 6, NULL),
    ('poniente', 'Poniente', 'gran_santiago', NULL, 7, 'Poniente y norponiente'),
    ('rm-resto', 'Resto de la RM (fuera del Gran Santiago)', 'rm_resto', NULL, 8, 'Comunas de la Región Metropolitana que no son parte del Gran Santiago');

INSERT INTO zonas_geo_comunas (zona, comuna) VALUES
    ('centro', 'Santiago'),
    ('norte', 'Quilicura'), ('norte', 'Recoleta'), ('norte', 'Huechuraba'), ('norte', 'Conchalí'), ('norte', 'Independencia'),
    ('oriente', 'Las Condes'), ('oriente', 'Providencia'), ('oriente', 'Vitacura'), ('oriente', 'Lo Barnechea'), ('oriente', 'La Reina'), ('oriente', 'Ñuñoa'),
    ('nororiente', 'Las Condes'), ('nororiente', 'Vitacura'), ('nororiente', 'Lo Barnechea'),
    ('suroriente', 'Puente Alto'), ('suroriente', 'La Florida'), ('suroriente', 'Peñalolén'), ('suroriente', 'Macul'),
    ('sur', 'San Bernardo'), ('sur', 'La Pintana'), ('sur', 'El Bosque'), ('sur', 'La Cisterna'), ('sur', 'La Granja'),
    ('sur', 'Lo Espejo'), ('sur', 'Pedro Aguirre Cerda'), ('sur', 'San Joaquín'), ('sur', 'San Miguel'), ('sur', 'San Ramón'),
    ('poniente', 'Maipú'), ('poniente', 'Pudahuel'), ('poniente', 'Quinta Normal'), ('poniente', 'Cerrillos'),
    ('poniente', 'Cerro Navia'), ('poniente', 'Estación Central'), ('poniente', 'Lo Prado'), ('poniente', 'Renca'),
    ('rm-resto', 'Colina'), ('rm-resto', 'Lampa'), ('rm-resto', 'Tiltil'),
    ('rm-resto', 'Pirque'), ('rm-resto', 'San José de Maipo'),
    ('rm-resto', 'Buin'), ('rm-resto', 'Calera de Tango'), ('rm-resto', 'Paine'),
    ('rm-resto', 'Melipilla'), ('rm-resto', 'Alhué'), ('rm-resto', 'Curacaví'), ('rm-resto', 'María Pinto'), ('rm-resto', 'San Pedro'),
    ('rm-resto', 'Talagante'), ('rm-resto', 'El Monte'), ('rm-resto', 'Isla de Maipo'), ('rm-resto', 'Padre Hurtado'), ('rm-resto', 'Peñaflor');

-- Nombre canónico normalizado de cada una de las 52 comunas de la RM, más variantes vistas en la base o habituales.
INSERT INTO zonas_geo_variantes (variante, comuna) VALUES
    ('santiago', 'Santiago'), ('santiago centro', 'Santiago'), ('stgo', 'Santiago'), ('stgo centro', 'Santiago'),
    ('quilicura', 'Quilicura'), ('recoleta', 'Recoleta'), ('huechuraba', 'Huechuraba'), ('conchali', 'Conchalí'), ('independencia', 'Independencia'),
    ('las condes', 'Las Condes'), ('providencia', 'Providencia'), ('vitacura', 'Vitacura'), ('lo barnechea', 'Lo Barnechea'), ('barnechea', 'Lo Barnechea'),
    ('la reina', 'La Reina'), ('nunoa', 'Ñuñoa'),
    ('puente alto', 'Puente Alto'), ('la florida', 'La Florida'), ('penalolen', 'Peñalolén'), ('macul', 'Macul'),
    ('san bernardo', 'San Bernardo'), ('la pintana', 'La Pintana'), ('el bosque', 'El Bosque'), ('la cisterna', 'La Cisterna'), ('la granja', 'La Granja'),
    ('lo espejo', 'Lo Espejo'), ('pedro aguirre cerda', 'Pedro Aguirre Cerda'), ('p aguirre cerda', 'Pedro Aguirre Cerda'), ('pac', 'Pedro Aguirre Cerda'),
    ('san joaquin', 'San Joaquín'), ('san miguel', 'San Miguel'), ('san ramon', 'San Ramón'),
    ('maipu', 'Maipú'), ('pudahuel', 'Pudahuel'), ('quinta normal', 'Quinta Normal'), ('cerrillos', 'Cerrillos'), ('cerro navia', 'Cerro Navia'),
    ('estacion central', 'Estación Central'), ('lo prado', 'Lo Prado'), ('renca', 'Renca'),
    ('colina', 'Colina'), ('lampa', 'Lampa'), ('tiltil', 'Tiltil'), ('til til', 'Tiltil'),
    ('pirque', 'Pirque'), ('san jose de maipo', 'San José de Maipo'),
    ('buin', 'Buin'), ('calera de tango', 'Calera de Tango'), ('paine', 'Paine'),
    ('melipilla', 'Melipilla'), ('alhue', 'Alhué'), ('curacavi', 'Curacaví'), ('maria pinto', 'María Pinto'), ('san pedro', 'San Pedro'),
    ('talagante', 'Talagante'), ('el monte', 'El Monte'), ('isla de maipo', 'Isla de Maipo'), ('padre hurtado', 'Padre Hurtado'), ('penaflor', 'Peñaflor');

-- Alias normalizados (minúsculas, sin tildes). Antes de buscar aquí, el programa también prueba quitando palabras de
-- relleno ("zona", "sector", "de", "santiago"...), así que basta con el núcleo de cada expresión.
INSERT INTO zonas_geo_alias (alias, zona) VALUES
    ('centro', 'centro'), ('santiago centro', 'centro'), ('centro de santiago', 'centro'), ('centro historico', 'centro'), ('casco historico', 'centro'), ('comuna de santiago', 'centro'),
    ('norte', 'norte'), ('al norte del mapocho', 'norte'),
    ('oriente', 'oriente'), ('este', 'oriente'), ('oriente y nororiente', 'oriente'), ('barrio alto', 'oriente'), ('sector alto', 'oriente'), ('cota mil', 'oriente'),
    ('nororiente', 'nororiente'), ('nor oriente', 'nororiente'), ('noreste', 'nororiente'), ('nor este', 'nororiente'),
    ('suroriente', 'suroriente'), ('sur oriente', 'suroriente'), ('sureste', 'suroriente'), ('sur este', 'suroriente'),
    ('sur', 'sur'),
    ('poniente', 'poniente'), ('oeste', 'poniente'), ('poniente y norponiente', 'poniente'), ('norponiente', 'poniente'), ('nor poniente', 'poniente'),
    ('noroeste', 'poniente'), ('surponiente', 'poniente'), ('sur poniente', 'poniente'), ('suroeste', 'poniente'),
    ('rm resto', 'rm-resto'), ('resto rm', 'rm-resto'), ('resto', 'rm-resto'), ('rural', 'rm-resto'), ('rm rural', 'rm-resto'), ('rurales', 'rm-resto'),
    ('periferia', 'rm-resto'), ('fuera', 'rm-resto'), ('provincias', 'rm-resto');
