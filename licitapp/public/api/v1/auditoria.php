<?php
/**
 * GET /api/v1/auditoria.php?codigo=… — auditoría final de inadmisibilidad (journey del oferente, paso 17) de la carpeta
 * de oferta de una licitación: estado (admisible / revisar / no_admisible), las causales con su severidad (bloquea /
 * revisar), de dónde sale cada una y un resumen. DETERMINISTA y de solo lectura (GET no persiste; el panel la guarda al
 * abrir la carpeta). La ve el agente de WhatsApp y el MCP para explicarla y avisar antes del cierre; NO inventa nada.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/auditoria_inadmisibilidad.php';

$l = licitacionApi($cuenta, parametro('codigo'));
$audit = auditarInadmisibilidad($cuenta['account_id'], $l['codigo_externo']);
if ($audit === null) {
    jsonError(404, 'no_indexada', solicitarDetalleNoIndexado($cuenta['account_id'], $l['codigo_externo']));
}
jsonOk(
    ['licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']]] + auditoriaParaApi($audit),
    ['nota' => 'Auditoría determinista previa al cierre; cada causal cita su fuente. El panel la persiste al abrir la carpeta.'],
);
