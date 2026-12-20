<?php
/**
 * GET /api/v1/agenda.php — tareas pendientes con fecha (de cuentas, de licitaciones o generales): atrasadas, esta semana
 * y próximas (hasta 30 días). mias=1 acota a las de la persona dueña de la key. Las de contacto en silencio vienen en pausa.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/tareas.php';

$mias = parametro('mias') === '1';
if ($mias && empty($cuenta['usuario_id'])) {
    jsonError(400, 'key_sin_usuario', 'Esta conexión no es personal: no hay "mis" tareas. Quita mias=1.');
}
$agenda = agendaTareas($cuenta['account_id'], $mias ? (int) $cuenta['usuario_id'] : null);
$fila = static fn (array $j): array => ['id' => $j['id'], 'titulo' => $j['titulo'], 'detalle' => $j['detalle'], 'fecha' => $j['fecha'], 'responsable' => $j['responsable'],
    'cuenta' => $j['organismo_nombre'] !== null ? nombrePropio($j['organismo_nombre']) : null, 'codigo_cuenta' => $j['organismo_codigo'],
    'licitacion' => $j['licitacion_codigo'], 'en_pausa_por_silencio' => $j['en_pausa']];
jsonOk(array_map(static fn (array $grupo): array => array_map($fila, $grupo), $agenda), ['nota' => NOTA_PROBIDAD_API]);
