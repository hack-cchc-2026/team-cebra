<?php
/**
 * GET /api/v1/simular_perfil.php — simula cambios al perfil SIN GUARDARLOS: agregar_servicios, quitar_servicios,
 * agregar_exclusiones, quitar_exclusiones, agregar_rubros, quitar_rubros, agregar_genericos, quitar_genericos
 * (términos separados por ";") y umbral. Devuelve el efecto sobre las licitaciones abiertas y sobre el mercado de 36
 * meses, con ejemplos de lo que entra y sale, el aporte de cada término y los competidores resultantes.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/inteligencia.php';
require_once __DIR__ . '/../../../config/decisiones.php';
require_once __DIR__ . '/../../../config/calibracion.php';

$perfil = cargarPerfil($cuenta['account_id']);
if ($perfil === null) {
    jsonError(409, 'sin_perfil', 'La cuenta aún no tiene perfil comercial configurado');
}
$parametros = [];
foreach ([...array_keys(CAMBIOS_PERFIL), 'umbral'] as $clave) {
    // Listas de hasta 30 términos: parametro() corta en 200 caracteres.
    $parametros[$clave] = is_string($_GET[$clave] ?? null) ? mb_substr(trim($_GET[$clave]), 0, 3000) : '';
}
try {
    [$borrador, $aplicados] = borradorDesdeCambios($perfil, $parametros);
} catch (InvalidArgumentException $e) {
    jsonError(400, 'cambios_invalidos', $e->getMessage());
}
jsonOk(['cuenta' => $cuenta['cuenta'], 'perfil_actual' => perfilParaCalibrar($perfil)] + simularPerfil($cuenta['account_id'], $perfil, $borrador, $aplicados), [
    'aviso' => 'Simulación: no se guardó nada. El perfil se cambia en el panel de licitapp (Perfil de empresa); al guardarlo, el mercado se recalcula solo.',
]);
