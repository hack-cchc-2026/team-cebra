<?php
/**
 * GET /api/v1/propuestas.php?codigo=…[&contenido=1] — propuestas (técnica/económica/administrativa) de la carpeta de
 * oferta de una licitación: estado, versión actual, versión aprobada y quién la aprobó. Con contenido=1 incluye el
 * texto de la versión actual, sus insumos y el historial de versiones. Solo lectura (lo ve el agente WA y el MCP).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/propuestas.php';

$l = licitacionApi($cuenta, parametro('codigo'));
$conContenido = in_array((string) parametro('contenido'), ['1', 'true', 'si'], true);
jsonOk([
    'licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']],
    'propuestas' => propuestasParaApi($cuenta['account_id'], $l['id'], $conContenido),
], ['nota' => 'Cada propuesta tiene versiones (el historial no se sobrescribe) y una aprobación explícita. Aprobar exige confirmación de la persona.']);
