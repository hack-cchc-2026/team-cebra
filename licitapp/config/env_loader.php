<?php
/**
 * Carga licitapp/.env sin Composer.
 *
 * Nunca pisa una variable ya definida: en cPanel las variables del entorno real
 * (o las que fija un test antes de incluir este archivo) tienen prioridad.
 */

function cargarEnv(string $ruta): void
{
    if (!is_file($ruta)) {
        return;
    }
    foreach (file($ruta, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
        $linea = trim($linea);
        if ($linea === '' || $linea[0] === '#' || !str_contains($linea, '=')) {
            continue;
        }
        [$clave, $valor] = array_map('trim', explode('=', $linea, 2));
        $largo = strlen($valor);
        if ($largo >= 2 && ($valor[0] === '"' || $valor[0] === "'") && $valor[$largo - 1] === $valor[0]) {
            $valor = substr($valor, 1, -1);
        }
        if (getenv($clave) !== false) {
            continue;
        }
        putenv("$clave=$valor");
        $_ENV[$clave] = $valor;
    }
}

function env(string $clave, ?string $porDefecto = null): ?string
{
    $valor = getenv($clave);
    return ($valor === false || $valor === '') ? $porDefecto : $valor;
}

cargarEnv(dirname(__DIR__) . '/.env');
