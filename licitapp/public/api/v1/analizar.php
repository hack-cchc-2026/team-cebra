<?php
/**
 * GET /api/v1/analizar.php?codigo=… — afinidad de una licitación con el perfil de la cuenta + checklist.
 * En el MVP la decisión es REVISAR (o DESCARTADA / SIN AFINIDAD / NO DISPONIBLE); GO/NO GO requiere
 * el análisis de bases de la Etapa 4. Incluye el precio para ganar (rango histórico del precio ganador) cuando hay casos.
 */

require __DIR__ . '/../../../config/api.php';

$codigo = validarCodigo(parametro('codigo'));

$analisis = analizarLicitacionParaCuenta($cuenta['account_id'], $codigo);
if ($analisis === null) {
    jsonError(404, 'no_indexada', solicitarDetalleNoIndexado($cuenta['account_id'], $codigo));
}
// Precio para ganar (de este comprador, su tipo o el rubro): referencia histórica para la decisión de ofertar.
require_once __DIR__ . '/../../../config/inteligencia.php';
require_once __DIR__ . '/../../../config/precios.php';
$l = $analisis['licitacion'];
$analisis['precio_para_ganar'] = rangoPrecioPara($cuenta['account_id'], 'licitaciones', $l['organismo_codigo'], $l['organismo'], $l['monto']['clp_aprox'], $l['sector']);
// Viabilidad en 4 ejes (journey, paso 9): diagnóstico determinista Go/No-Go. Solo lectura aquí (GET no persiste);
// el panel y el endpoint viabilidad.php lo guardan. El agente lo explica, no inventa números.
require_once __DIR__ . '/../../../config/viabilidad.php';
$diag = diagnosticarViabilidad($cuenta['account_id'], $codigo);
if ($diag !== null) {
    $analisis['viabilidad'] = ['ejes' => $diag['ejes'], 'go' => $diag['go'], 'regla_version' => $diag['regla_version'], 'aviso' => $diag['aviso']];
}
jsonOk($analisis);
