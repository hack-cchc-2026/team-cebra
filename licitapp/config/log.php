<?php
/**
 * Log a archivo diario en storage/logs, apto para cron (no depende de sesión).
 * Nunca recibe el ticket: chilecompra_api.php lo redacta antes de registrar URLs.
 */

function logMsg(string $nivel, string $mensaje, array $contexto = []): void
{
    $linea = sprintf(
        "[%s] %s %s%s\n",
        date('Y-m-d H:i:s'),
        strtoupper($nivel),
        $mensaje,
        $contexto ? ' ' . codificarJson($contexto) : ''
    );
    $dir = env('LOG_DIR') ?? dirname(__DIR__) . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . '/licitapp-' . date('Y-m-d') . '.log', $linea, FILE_APPEND | LOCK_EX);
    if (PHP_SAPI === 'cli' && env('LOG_SILENCIOSO') !== '1') {
        fwrite(STDERR, $linea);
    }
}
