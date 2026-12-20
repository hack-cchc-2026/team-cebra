<?php
/**
 * Aplica sql/NNN_*.sql en orden y registra cada archivo en schema_migrations.
 * A diferencia de los migrate*.php de la referencia, cada archivo se aplica una sola vez.
 *
 * Uso: php bin/migrate.php [--crear-db]
 */

require __DIR__ . '/../config/bootstrap.php';
soloCli();

$args = argumentos($argv);

if (isset($args['crear-db'])) {
    // Conexión sin base para poder crearla (solo en local; en cPanel la base se crea desde el panel).
    $nombre = env('DB_NAME', 'licitapp_mcp');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $nombre)) {
        fwrite(STDERR, "DB_NAME inválido\n");
        exit(1);
    }
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306')),
        env('DB_USER', 'root'),
        env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$nombre` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "Base $nombre lista\n";
}

$db = getDB();
$db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(100) PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$aplicadas = $db->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$archivos = glob(__DIR__ . '/../sql/[0-9][0-9][0-9]_*.sql');
sort($archivos);

$nuevas = 0;
foreach ($archivos as $archivo) {
    $version = basename($archivo, '.sql');
    if (in_array($version, $aplicadas, true)) {
        continue;
    }
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($archivo));
    // Las migraciones no llevan ';' dentro de textos, así que basta con separar por ';' al final de línea.
    foreach (preg_split('/;\s*$/m', $sql) as $sentencia) {
        if (trim($sentencia) !== '') {
            $db->exec($sentencia);
        }
    }
    $db->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
    echo "Aplicada $version\n";
    $nuevas++;
}

echo $nuevas ? "$nuevas migración(es) aplicada(s)\n" : "Sin migraciones pendientes\n";
