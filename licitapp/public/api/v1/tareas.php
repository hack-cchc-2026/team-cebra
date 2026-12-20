<?php
/**
 * GET /api/v1/tareas.php — tareas de la empresa: vista (atrasadas, hoy, semana, despues, sin_fecha, hechas; sin vista,
 * todas las pendientes), mias=1 (de la persona dueña de la key), licitacion (código), cuenta (código del comprador), q.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$vista = parametro('vista');
if ($vista !== null && !isset(VISTAS_TAREAS[$vista])) {
    jsonError(400, 'vista_invalida', 'Vistas: ' . implode(', ', array_keys(VISTAS_TAREAS)));
}
if (parametro('mias') === '1' && empty($cuenta['usuario_id'])) {
    jsonError(400, 'key_sin_usuario', 'Esta conexión no es personal: no hay "mis" tareas. Quita mias=1.');
}
$f = ['vista' => $vista, 'q' => parametro('q'), 'responsable_id' => parametro('mias') === '1' ? (int) $cuenta['usuario_id'] : null];
if (($lic = parametro('licitacion')) !== null) {
    $f['licitacion_id'] = licitacionApi($cuenta, $lic)['id'];
}
if (($org = parametro('cuenta')) !== null) {
    $f['cuenta_id'] = cuentaApiPorCodigo($cuenta, $org)['id'];
}
$tareas = listarTareas($cuenta['account_id'], $f, 100);
jsonOk(['resumen' => resumenTareas($cuenta['account_id'], $f['responsable_id']), 'tareas' => array_map('tareaParaApi', $tareas),
    'equipo' => array_values(usuariosDeCuenta($cuenta['account_id']))], ['nota' => NOTA_ESCRITURA_API]);
