<?php
/**
 * POST /api/v1/estado_licitacion.php — mueve una licitación en Seguimiento: interesa, preparando, postulada, ganada,
 * perdida o descartada. Postulada, ganada y perdida exigen confirmado: true (preguntarle antes a la persona); sin él,
 * responde 409 confirmacion_requerida. Cuerpo: codigo, estado, confirmado.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$l = licitacionApi($cuenta, is_string($d['codigo'] ?? null) ? $d['codigo'] : null);
$estado = is_string($d['estado'] ?? null) ? $d['estado'] : '';
try {
    $dec = cambiarEstadoLicitacion($cuenta['account_id'], $l['id'], $estado, $autor, ($d['confirmado'] ?? false) === true);
} catch (InvalidArgumentException $e) {
    if (str_contains($e->getMessage(), 'confirmación explícita')) {
        jsonError(409, 'confirmacion_requerida', $e->getMessage());
    }
    errorEscrituraApi($e);
}
// Decisión Go: pasar a «preparando» genera el BORRADOR de propuesta comercial si no existía (nunca se envía solo).
jsonOk(['codigo' => $l['codigo_externo'], 'antes' => $l['seguimiento'], 'estado' => $estado, 'estado_nombre' => SEGUIMIENTO[$estado],
    'borrador_comercial' => $dec['borrador_comercial'] ?? null],
    ['nota' => 'Se puede deshacer desde la bitácora de la carpeta en el panel.' . (isset($dec['borrador_comercial'])
        ? ' Se generó un BORRADOR de propuesta comercial y costos (sin aprobar): revísalo con ver_borrador_comercial.' : '')]);
