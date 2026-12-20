-- Permiso de lectura de la inteligencia de mercado (panorama, competencia y precios) para la API y el MCP.
-- Se concede a las claves que ya podían analizar oportunidades: son datos de la misma empresa, solo de lectura.
UPDATE api_keys SET permisos = JSON_ARRAY_APPEND(permisos, '$', 'mercado:leer')
WHERE JSON_VALID(permisos) AND JSON_CONTAINS(permisos, '"analisis:leer"') AND NOT JSON_CONTAINS(permisos, '"mercado:leer"');
