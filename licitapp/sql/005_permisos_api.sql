-- Las claves existentes conservan las consultas del MVP, sin permiso para modificar ni administrar.
-- Las inserciones que omitan permisos quedan sin acceso por defecto.
ALTER TABLE api_keys ADD COLUMN permisos VARCHAR(500) NOT NULL DEFAULT '[]' AFTER nombre;
UPDATE api_keys SET permisos = '["licitaciones:leer","oportunidades:leer","analisis:leer","estado:leer"]';
