<?php
/**
 * Base de los tests: base de datos aparte (licitapp_mcp_test), sin red y sin esperas.
 * Las variables se fijan antes de cargar bootstrap, que nunca pisa lo ya definido.
 */

putenv('DB_NAME=' . (getenv('DB_NAME_TEST') ?: 'licitapp_mcp_test'));
putenv('LOG_SILENCIOSO=1');
putenv('LOG_DIR=' . sys_get_temp_dir() . '/licitapp_tests_logs');
putenv('CHILECOMPRA_TICKET=ticket-de-prueba');
putenv('CHILECOMPRA_ESPERAS_REINTENTO=0,0');
putenv('CHILECOMPRA_PAUSA_MS=0');
putenv('ACTUALIZAR_LANZAR=0');
putenv('CHILECOMPRA_ESPERAS_429=0,0');
// Enlaces públicos: nunca consultar al agente real ni el archivo del túnel desde los tests.
putenv('URL_PUBLICA_SERVICIO=' . (getenv('URL_PUBLICA_SERVICIO') ?: '0'));
putenv('URL_PUBLICA_ARCHIVO=' . (getenv('URL_PUBLICA_ARCHIVO') ?: '/nonexistent/licitapp-url-publica.txt'));
if (getenv('URL_PUBLICA') === false) {
    putenv('URL_PUBLICA=https://licitapp-pruebas.example.test');
}

require_once __DIR__ . '/../config/bootstrap.php';

if (!str_ends_with((string) env('DB_NAME'), '_test')) {
    fwrite(STDERR, "Los tests solo corren sobre una base *_test\n");
    exit(1);
}

$salida = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/migrate.php') . ' --crear-db 2>&1', $salida, $codigo);
if ($codigo !== 0) {
    fwrite(STDERR, "No se pudo preparar la base de tests:\n" . implode("\n", $salida) . "\n");
    exit(1);
}

$GLOBALS['fallos'] = 0;
$GLOBALS['checks'] = 0;

function check(bool $condicion, string $descripcion): void
{
    $GLOBALS['checks']++;
    echo ($condicion ? '  ✓ ' : '  ✗ ') . $descripcion . "\n";
    if (!$condicion) {
        $GLOBALS['fallos']++;
    }
}

function seccion(string $titulo): void
{
    echo "\n$titulo\n";
}

function terminar(): void
{
    $f = $GLOBALS['fallos'];
    echo "\n" . ($f ? "FALLARON $f de {$GLOBALS['checks']}" : "OK ({$GLOBALS['checks']} verificaciones)") . "\n";
    exit($f ? 1 : 0);
}

function limpiarBase(): void
{
    $db = getDB();
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabla) {
        if ($tabla !== 'schema_migrations') {
            $db->exec("TRUNCATE `$tabla`");
        }
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
}

function valor(string $sql, array $params = []): mixed
{
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function crearCuentaConPerfil(string $nombre, array $perfil): array
{
    require_once __DIR__ . '/../config/afinidad.php';
    require_once __DIR__ . '/../config/api_auth.php';
    getDB()->prepare('INSERT INTO accounts (nombre) VALUES (?)')->execute([$nombre]);
    $id = (int) getDB()->lastInsertId();
    guardarPerfil($id, $perfil);
    return ['id' => $id, 'key' => emitirApiKey($id, 'test')];
}

function perfilCebra(): array
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/perfil_cebra.json'), true);
}

/** Respuesta de detalle con la forma de licitaciones.json?codigo=… */
function detalleApi(string $codigo, string $nombre, string $cierreIso, array $extra = []): array
{
    return ['Cantidad' => 1, 'Version' => 'v1', 'Listado' => [array_replace_recursive([
        'CodigoExterno' => $codigo,
        'Nombre' => $nombre,
        'CodigoEstado' => 5,
        'Estado' => 'Publicada',
        'Descripcion' => "Descripción de $nombre",
        'Tipo' => 'LE',
        'Moneda' => 'CLP',
        'MontoEstimado' => 20000000,
        'VisibilidadMonto' => 1,
        'Comprador' => [
            'CodigoOrganismo' => '7000',
            'NombreOrganismo' => 'MUNICIPALIDAD DE PRUEBA',
            'NombreUnidad' => 'Adquisiciones',
            'RegionUnidad' => 'Región de Valparaíso',
            'ComunaUnidad' => 'Valparaíso',
        ],
        'Fechas' => ['FechaPublicacion' => date('Y-m-d') . 'T09:00:00', 'FechaCierre' => $cierreIso],
        'Items' => ['Cantidad' => 1, 'Listado' => [[
            'Correlativo' => 1,
            'CodigoProducto' => 80141600,
            'Categoria' => 'Servicios de gestión / Marketing y distribución / Promoción',
            'NombreProducto' => 'Servicios de promoción',
            'Descripcion' => 'Servicio requerido',
            'UnidadMedida' => 'Unidad',
            'Cantidad' => 1,
        ]]],
    ], $extra)]];
}
