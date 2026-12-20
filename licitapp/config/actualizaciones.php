<?php
/**
 * Actualización de los datos (licitaciones y Compra Ágil): una corrida ejecuta en orden los scripts de carga que ya
 * existen (bin/actualizar.php). Cada script tiene su lock de MySQL y escribe con upsert por código, así que correr
 * de más nunca duplica: a lo sumo no hace nada. Las corridas quedan en la tabla actualizaciones.
 *
 * Desde el panel, un administrador pide una corrida (pendiente) y se intenta lanzarla en segundo plano; si el
 * servidor no lo permite, la toma el cron "bin/actualizar.php --pedidos" en pocos minutos.
 */

/** Pasos de una corrida, en orden: [clave => [rótulo, script de bin/, argumentos]]. */
const PASOS_ACTUALIZACION = [
    'zip' => ['Licitaciones: descarga masiva del mes', 'ingesta_zip.php', []],
    'api' => ['Licitaciones abiertas: API oficial', 'refrescar_api.php', ['--max=300']],
    // La API recalcula la afinidad solo si cargó detalles; las que llegan por el ZIP también necesitan su puntaje
    // para aparecer en Oportunidades. Es local (sin red) e incremental.
    'afinidad' => ['Oportunidades: afinidad con cada perfil', 'calcular_afinidad.php', []],
    'compra_agil' => ['Compra Ágil: API oficial', 'sincronizar_compra_agil.php', []],
    'cot' => ['Compra Ágil: historial mensual', 'ingesta_cot.php', []],
    'mercado' => ['Mercado de cada cuenta', 'calcular_mercado.php', []],
];
/** Minutos mínimos entre pedidos manuales: la cuota diaria del ticket es compartida. */
const MINUTOS_ENTRE_PEDIDOS = 15;
const LOCK_ACTUALIZAR = 'licitapp_actualizar';

/** Última corrida (cualquier origen) y si hay una en curso o esperando. */
function estadoActualizacion(): array
{
    $db = getDB();
    $ultima = $db->query('SELECT * FROM actualizaciones ORDER BY id DESC LIMIT 1')->fetch() ?: null;
    $abierta = $db->query("SELECT * FROM actualizaciones WHERE estado IN ('pendiente', 'en_curso') ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $ultimaManual = $db->query("SELECT MAX(solicitada_at) FROM actualizaciones WHERE origen = 'manual'")->fetchColumn() ?: null;
    $espera = $ultimaManual ? MINUTOS_ENTRE_PEDIDOS * 60 - (time() - strtotime($ultimaManual)) : 0;
    foreach ([&$ultima, &$abierta] as &$fila) {
        if ($fila) {
            $fila['pasos'] = json_decode((string) $fila['pasos'], true) ?: [];
        }
    }
    unset($fila);
    return ['ultima' => $ultima, 'abierta' => $abierta, 'espera_segundos' => max(0, $espera),
        'puede_pedir' => $abierta === null && $espera <= 0];
}

/**
 * Cuándo se cargó por última vez cada fuente. Consultas baratas (se muestran en todas las páginas para los
 * administradores): cortes de los ZIP (tabla chica), refreshed_at (con índice) y compras_agiles.updated_at.
 */
function frescuraFuentes(): array
{
    $db = getDB();
    return [
        'zip' => $db->query("SELECT MAX(fin) FROM fuentes_cortes WHERE fuente LIKE 'zip:%' AND estado = 'completado'")->fetchColumn() ?: null,
        'api' => $db->query("SELECT MAX(refreshed_at) FROM licitaciones WHERE origen = 'chilecompra'")->fetchColumn() ?: null,
        'compra_agil' => $db->query('SELECT MAX(updated_at) FROM compras_agiles')->fetchColumn() ?: null,
    ];
}

/**
 * Pedido manual desde el panel. Devuelve el id, o lanza si ya hay una corrida abierta o si se pidió hace poco.
 */
function solicitarActualizacion(int $accountId, int $usuarioId): int
{
    $e = estadoActualizacion();
    if ($e['abierta'] !== null) {
        throw new InvalidArgumentException('Ya hay una actualización ' . ($e['abierta']['estado'] === 'en_curso' ? 'en curso' : 'en espera') . '.');
    }
    if ($e['espera_segundos'] > 0) {
        throw new InvalidArgumentException('Se pidió una actualización hace poco. Podrás pedir otra en ' . (int) ceil($e['espera_segundos'] / 60) . ' min.');
    }
    getDB()->prepare("INSERT INTO actualizaciones (origen, account_id, usuario_id, estado) VALUES ('manual', ?, ?, 'pendiente')")->execute([$accountId, $usuarioId]);
    return (int) getDB()->lastInsertId();
}

/**
 * Lanza "bin/actualizar.php --pedidos" en segundo plano, sin esperar. false si el servidor no permite ejecutar
 * procesos (exec deshabilitado) o si ACTUALIZAR_LANZAR=0: el pedido queda pendiente para el cron.
 */
function lanzarActualizacion(): bool
{
    return lanzarEnSegundoPlano('actualizar.php', ['--pedidos'], 'actualizar.log');
}

/**
 * Corre un script de bin/ en segundo plano, sin esperar, con su salida al log indicado. false si el servidor no
 * permite ejecutar procesos (exec deshabilitado), si no encuentra el PHP de consola o si ACTUALIZAR_LANZAR=0.
 */
function lanzarEnSegundoPlano(string $script, array $argumentos, string $log): bool
{
    if (env('ACTUALIZAR_LANZAR', '1') === '0') {
        return false;
    }
    $deshabilitadas = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (!function_exists('exec') || in_array('exec', $deshabilitadas, true)) {
        return false;
    }
    $php = env('PHP_CLI') ?: (PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php');
    if (!is_executable($php)) {
        return false;
    }
    $comando = escapeshellarg($php) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $argumentos));
    exec($comando . ' >> ' . escapeshellarg(dirname(__DIR__) . '/storage/logs/' . $log) . ' 2>&1 &', $salida, $codigo);
    return $codigo === 0;
}

/**
 * Diagnóstico de la plataforma (bin/estado_sistema.php y la página Sistema del superadministrador): índice de
 * licitaciones, descargas masivas, Compra Ágil, cuota del ticket, errores recientes de la API y cola de detalles.
 * Cuenta las licitaciones activas sobre todo el índice (~1 s): no usar en páginas de todos los usuarios.
 */
function diagnosticoSistema(): array
{
    require_once __DIR__ . '/licitaciones_repo.php';
    require_once __DIR__ . '/cuota.php';
    require_once __DIR__ . '/cola.php';
    $db = getDB();
    $indice = $db->query("SELECT COUNT(*) AS licitaciones, SUM(" . SQL_ACTIVA . ") AS activas, MAX(l.ingested_at) AS ultima_escritura,
        MAX(l.refreshed_at) AS ultimo_refresco_api FROM licitaciones l WHERE l.origen = 'chilecompra'")->fetch();
    $ca = $db->query('SELECT COUNT(*) AS total, MAX(fecha_publicacion) AS ultima_publicada, MAX(updated_at) AS ultima_escritura FROM compras_agiles')->fetch();
    return [
        'indice' => [
            'licitaciones' => (int) $indice['licitaciones'],
            'activas' => (int) $indice['activas'],
            'ultima_escritura' => $indice['ultima_escritura'],
            'ultimo_refresco_api' => $indice['ultimo_refresco_api'],
            'antiguedad_horas' => antiguedadHoras($indice['ultima_escritura']),
        ],
        'descargas_masivas' => [
            'cortes_recientes' => $db->query('SELECT fuente, estado, last_modified_remoto, licitaciones_upsert, nuevas, cambiadas, inicio, fin, error
                FROM fuentes_cortes ORDER BY id DESC LIMIT 8')->fetchAll(),
            'nota' => 'Archivos mensuales regenerados a diario por ChileCompra; incluyen solo licitaciones con ofertas abiertas.',
        ],
        'compra_agil' => ['total' => (int) $ca['total'], 'ultima_publicada' => $ca['ultima_publicada'], 'ultima_escritura' => $ca['ultima_escritura']],
        'api_oficial' => [
            'ticket_configurado' => (bool) env('CHILECOMPRA_TICKET'),
            'cuota_hoy' => estadoCuota(),
            'errores_recientes' => $db->query('SELECT endpoint, parametro, http_status, error, created_at FROM api_llamadas
                WHERE error IS NOT NULL ORDER BY id DESC LIMIT 5')->fetchAll(),
        ],
        'cola_detalles' => resumenCola()['detalle'] ?? [],
        'actualizaciones' => array_map(static fn (array $a): array => ['pasos' => json_decode((string) $a['pasos'], true) ?: []] + $a,
            $db->query('SELECT a.*, u.nombre AS usuario FROM actualizaciones a LEFT JOIN usuarios u ON u.id = a.usuario_id ORDER BY a.id DESC LIMIT 15')->fetchAll()),
    ];
}
