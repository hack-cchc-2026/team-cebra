<?php
/**
 * POST /api/v1/tarea.php — crea una tarea (sin id) o cambia una (con id): titulo, detalle, fecha (AAAA-MM-DD),
 * responsable (nombre o correo de alguien del equipo), licitacion (código) o cuenta (código del comprador), estado
 * (pendiente, hecha, cancelada) y resultado. Crear acepta la cabecera Idempotency-Key. Queda en la bitácora.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$texto = static fn (string $k): ?string => array_key_exists($k, $d) && is_scalar($d[$k]) ? (string) $d[$k] : null;
try {
    $datos = array_filter(['titulo' => $texto('titulo'), 'detalle' => $texto('detalle'), 'fecha' => $texto('fecha'), 'estado' => $texto('estado'),
        'resultado' => $texto('resultado')], static fn ($v): bool => $v !== null);
    if (array_key_exists('responsable', $d)) {
        $datos['responsable_id'] = responsableApi($cuenta['account_id'], $d['responsable']);
    }
    if (!empty($d['id'])) {
        $t = tareaPorId($cuenta['account_id'], (int) $d['id']);
        if ($t === null) {
            jsonError(404, 'tarea_no_encontrada', 'Esa tarea no existe. Usa ver_tareas para ver los ids.');
        }
        $t = actualizarTarea($cuenta['account_id'], $t['id'], $datos, $autor);
        $creada = false;
    } else {
        if (($lic = $texto('licitacion')) !== null && $lic !== '') {
            $datos['licitacion_id'] = licitacionApi($cuenta, $lic)['id'];
        }
        if (($org = $texto('cuenta')) !== null && $org !== '') {
            $datos['cuenta_id'] = cuentaApiPorCodigo($cuenta, $org)['id'];
        }
        $estado = $datos['estado'] ?? 'pendiente';
        unset($datos['estado']);
        $t = crearTarea($cuenta['account_id'], $datos + ['hecha' => $estado === 'hecha', 'idempotencia' => idempotenciaApi($cuenta)], $autor);
        $creada = !$t['repetida'];
    }
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
jsonOk(['tarea' => tareaParaApi($t), 'creada' => $creada], ['nota' => NOTA_ESCRITURA_API]);
