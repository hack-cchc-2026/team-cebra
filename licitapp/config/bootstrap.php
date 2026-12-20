<?php
/**
 * Punto de entrada común para scripts de bin/, endpoints y tests.
 */

declare(strict_types=1);

require_once __DIR__ . '/env_loader.php';

date_default_timezone_set('America/Santiago');
mb_internal_encoding('UTF-8');
ini_set('serialize_precision', '-1');
// No anunciar el lenguaje ni su versión (X-Powered-By: PHP/8.x); en producción además expose_php = Off.
header_remove('X-Powered-By');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/log.php';

const FUENTE_ATRIBUCION = 'Dirección ChileCompra – Mercado Público (datos oficiales). Análisis de afinidad: licitapp.';

/** Solo para scripts de bin/: aborta si se llama desde la web. */
function soloCli(): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
}

/** Lee --clave=valor y --bandera de argv. */
function argumentos(array $argv): array
{
    $args = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([a-z0-9_-]+)(?:=(.*))?$/i', $arg, $m)) {
            $args[$m[1]] = $m[2] ?? true;
        }
    }
    return $args;
}
