-- 047: índices para el filtro por ubicación de la búsqueda (journey del oferente, incremento 6). Solo índices: aditiva.
--
-- Por qué hacen falta (medido en la base real, ~495 mil licitaciones):
--   * Lista de regiones del buscador (SELECT DISTINCT region ... WHERE origen = 'chilecompra'): ~5,5 s en cada carga
--     de Buscar con el índice actual idx_region (recorre ~200 mil filas). Con (origen, region, comuna) es un recorrido
--     del índice sin tocar filas.
--   * Comunas de una región (SELECT DISTINCT comuna ... WHERE region = ?): ~1,5 s para la Metropolitana; con el mismo
--     índice queda cubierta.
--   * Filtro comuna = ? (conteos y página): idx_comuna_region acota a las filas de la comuna, y la región (LIKE) se
--     evalúa sobre el índice.
-- El código funciona igual sin esta migración (solo más lento).
--
-- Aplicar a mano (040-044 no están en schema_migrations, no usar bin/migrate.php contra la base real):
--   mysql -u root licitapp_mcp < sql/047_indice_ubicacion.sql
--
-- ROLLBACK:
--   ALTER TABLE licitaciones DROP INDEX idx_origen_region_comuna, DROP INDEX idx_comuna_region;
--   DELETE FROM schema_migrations WHERE version = '047_indice_ubicacion';

ALTER TABLE licitaciones
    ADD INDEX idx_origen_region_comuna (origen, region, comuna),
    ADD INDEX idx_comuna_region (comuna, region);
