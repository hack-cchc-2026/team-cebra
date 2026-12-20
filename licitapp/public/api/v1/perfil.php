<?php
/**
 * GET /api/v1/perfil.php — el perfil comercial de la empresa y las señales para calibrarlo: precisión por tramo de
 * puntaje según lo que marcó el equipo, motivos de "no aplica", omisiones y ejemplos de lo que sirve y lo que no.
 * Solo lectura: el perfil se edita en el panel.
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/inteligencia.php';
require_once __DIR__ . '/../../../config/decisiones.php';
require_once __DIR__ . '/../../../config/calibracion.php';

$estado = estadoCalibracion($cuenta['account_id']);
if ($estado['perfil'] === null) {
    jsonError(409, 'sin_perfil', 'La cuenta aún no tiene perfil comercial configurado');
}
jsonOk(['cuenta' => $cuenta['cuenta']] + $estado, [
    'nota' => 'precision = % de las revisadas que el equipo marcó como "me sirve". Úsalo para proponer cambios y probarlos con simular_perfil.php.',
]);
