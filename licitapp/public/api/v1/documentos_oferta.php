<?php
/**
 * GET /api/v1/documentos_oferta.php?codigo=… — estado documental de la carpeta de oferta (journey del oferente, paso 13):
 * qué documentos FALTAN, cuáles están VENCIDOS o por vencer respecto del cierre y qué requisito queda CUBIERTO, con el
 * motivo citado de cada validación (vigencia, coherencia con lo declarado, cobertura del requisito). DETERMINISTA y de
 * solo lectura (no persiste: el panel guarda las validaciones al abrir la carpeta). No devuelve el texto extraído ni
 * el archivo. Lo usa el agente de WhatsApp (revisar_documentos) y el MCP. Recibir archivos por WhatsApp: pendiente.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/documentos_oferta.php';

$l = licitacionApi($cuenta, parametro('codigo'));
$estado = estadoDocumentalCarpeta($cuenta['account_id'], (int) $l['id']);
jsonOk(
    ['licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre']]] + estadoDocumentalParaApi($estado),
    ['nota' => $estado['disponible']
        ? 'Validación determinista (regla ' . DOCUMENTOS_REGLA_VERSION . '): vigencia respecto del cierre, coherencia con lo declarado y cobertura del requisito. Subir archivos: en el panel (carpeta de oferta).'
        : 'La validación documental aún no está activada (migración 044 sin aplicar): solo se informa el checklist.'],
);
