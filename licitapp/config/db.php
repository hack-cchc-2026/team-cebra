<?php
/**
 * Conexión PDO única (patrón getDB() del SaaS de referencia).
 *
 * La zona horaria se fija con un offset numérico porque los hosting compartidos
 * no suelen cargar las tablas de zonas de MySQL; se recalcula en cada conexión,
 * así que el cambio de horario de Chile queda cubierto.
 */

function getDB(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', '127.0.0.1'),
        env('DB_PORT', '3306'),
        env('DB_NAME', 'licitapp_mcp')
    );
    $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASS', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $offset = (new DateTime('now', new DateTimeZone('America/Santiago')))->format('P');
    $pdo->prepare('SET time_zone = ?')->execute([$offset]);
    return $pdo;
}

/**
 * Lock de MySQL para que dos ejecuciones del mismo cron no se pisen
 * (GET_LOCK con espera 0, como bin/enviar_correos.php de la referencia).
 * Se libera solo al terminar el proceso. GET_LOCK es de todo el servidor MySQL: el nombre lleva la base para que
 * la de tests y la real (o dos instalaciones en el mismo servidor) no se bloqueen entre sí.
 */
function nombreLock(string $nombre): string
{
    return mb_substr($nombre . ':' . env('DB_NAME', 'licitapp'), 0, 64);
}

function tomarLock(string $nombre): bool
{
    $nombre = nombreLock($nombre);
    $ok = (int) getDB()->query('SELECT GET_LOCK(' . getDB()->quote($nombre) . ', 0)')->fetchColumn() === 1;
    if ($ok) {
        register_shutdown_function(static function () use ($nombre): void {
            try {
                getDB()->query('SELECT RELEASE_LOCK(' . getDB()->quote($nombre) . ')');
            } catch (Throwable) {
            }
        });
    }
    return $ok;
}

function decodificarJson(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $valor = json_decode($json, true);
    return is_array($valor) ? $valor : [];
}

function codificarJson(mixed $valor): string
{
    return json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
