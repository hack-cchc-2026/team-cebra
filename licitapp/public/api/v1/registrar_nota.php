<?php
/**
 * POST /api/v1/registrar_nota.php — Claude registra en el expediente una nota interna, o una reunión, llamada o correo
 * con el organismo. Se aplica directo (no requiere aprobación) a nombre de la persona dueña de la key y queda en la
 * bitácora como "Claude (persona)". Un contacto ocurrido durante la ventana de silencio se rechaza con 409.
 * Cuerpo JSON: codigo (del comprador; si falta, sale de la licitación), tipo (nota|reunion|llamada|correo|debrief), titulo,
 * cuerpo, ocurrido_at, asistentes[], es_lobby, referencia_lobby, licitacion. Cabecera opcional Idempotency-Key.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$texto = static fn (string $k): string => is_scalar($d[$k] ?? null) ? (string) $d[$k] : '';
// Sin código de comprador, la cuenta sale de la licitación (su comprador debe ser cuenta objetivo).
if ($texto('codigo') === '' && $texto('licitacion') !== '') {
    $c = cuentaDeLicitacion($cuenta['account_id'], licitacionApi($cuenta, $texto('licitacion'))['id']);
    if ($c === null) {
        jsonError(404, 'cuenta_no_encontrada', 'El comprador de esa licitación no es cuenta objetivo: las notas van al expediente de una cuenta. '
            . 'Para la licitación, usa su carpeta (completar_oferta) o una tarea.');
    }
} else {
    $c = cuentaApiPorCodigo($cuenta, $texto('codigo') ?: null);
}
try {
    $r = crearRegistro($cuenta['account_id'], $c['id'], [
        'tipo' => $texto('tipo') ?: 'nota', 'titulo' => $texto('titulo'), 'cuerpo' => $texto('cuerpo'), 'ocurrido_at' => $texto('ocurrido_at'),
        'asistentes' => array_values(array_filter((array) ($d['asistentes'] ?? []), 'is_scalar')), 'es_lobby' => !empty($d['es_lobby']),
        'referencia_lobby' => $texto('referencia_lobby'), 'licitacion' => $texto('licitacion'), 'idempotencia' => idempotenciaApi($cuenta),
    ], $autor);
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
jsonOk(['registro' => registroParaApi($r), 'repetido' => $r['repetido'], 'cuenta_paso_a_primer_contacto' => $r['paso_a_contacto']], [
    'nota' => 'Quedó en el expediente de ' . nombrePropio($c['organismo_nombre']) . ' a nombre de ' . $cuenta['usuario'] . ' (vía Claude).',
]);
