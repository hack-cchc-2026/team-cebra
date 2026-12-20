<?php
/**
 * Actualización de datos: pedidos desde el panel (uno a la vez y con espera entre pedidos), bin/actualizar.php
 * (corrida registrada paso a paso, --pedidos solo cuando hay uno) y el texto de estado que ve el administrador.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';

limpiarBase();
$db = getDB();
$actualizar = static fn (string $opciones): int => (static function () use ($opciones): int {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/actualizar.php') . ' ' . $opciones . ' 2>&1', $salida, $codigo);
    return $codigo;
})();
$lanza = static function (callable $f): string {
    try {
        $f();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
};
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');

seccion('Corrida por línea de comandos');
check(textoActualizacion(estadoActualizacion()) === 'Aún no hay actualizaciones registradas.', 'sin corridas, lo dice');
check($actualizar('--pedidos') === 0 && (int) $db->query('SELECT COUNT(*) FROM actualizaciones')->fetchColumn() === 0, '--pedidos sin pedidos no hace nada');
check($actualizar('--pasos=mercado') === 0, 'una corrida de un paso termina bien');
$fila = $db->query('SELECT * FROM actualizaciones ORDER BY id DESC LIMIT 1')->fetch();
$pasos = json_decode($fila['pasos'], true);
check($fila['estado'] === 'completada' && $fila['origen'] === 'cron' && array_keys($pasos) === ['mercado'] && $pasos['mercado']['estado'] === 'ok'
    && $fila['fin_at'] !== null, 'queda registrada con el estado y la duración de cada paso');
check(str_starts_with(textoActualizacion(estadoActualizacion()), 'Última actualización recién'), 'el panel muestra cuándo fue la última');

seccion('Pedidos desde el panel');
$id = solicitarActualizacion($cebra['id'], $ana['id']);
check(str_contains($lanza(fn () => solicitarActualizacion($cebra['id'], $ana['id'])), 'en espera') && !estadoActualizacion()['puede_pedir'],
    'mientras hay un pedido esperando, no se puede pedir otro');
check(textoActualizacion(estadoActualizacion()) === 'Actualización pedida: empieza en unos minutos.', 'el pedido en espera se ve como tal');
check($actualizar('--pedidos --pasos=mercado') === 0, 'el cron toma el pedido');
$fila = $db->query("SELECT * FROM actualizaciones WHERE id = $id")->fetch();
check($fila['estado'] === 'completada' && (int) $fila['usuario_id'] === $ana['id'] && $fila['origen'] === 'manual', 'y lo completa, conservando quién lo pidió');
check(str_contains($lanza(fn () => solicitarActualizacion($cebra['id'], $ana['id'])), 'hace poco'), 'después de un pedido, hay que esperar ' . MINUTOS_ENTRE_PEDIDOS . ' minutos');
$db->exec('UPDATE actualizaciones SET solicitada_at = NOW() - INTERVAL ' . (MINUTOS_ENTRE_PEDIDOS + 1) . ' MINUTE');
check(estadoActualizacion()['puede_pedir'], 'pasada la espera, se puede pedir de nuevo');

seccion('Botón del panel');
function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}
// Los datos son comunes a todas las empresas: los actualiza el administrador de la plataforma, no el de cada empresa.
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas', 'admin');
$db->prepare('UPDATE usuarios SET es_superadmin = 1 WHERE id = ?')->execute([$ana['id']]);
check(pagina('actualizar.php', $beto['id'], ['metodo' => 'POST', 'post' => ['volver' => '/panel/seguimiento.php']])['status'] === 403
    && pagina('sistema.php', $beto['id'])['status'] === 403, 'el administrador de una empresa no actualiza ni ve Sistema');
$s = pagina('seguimiento.php', $ana['id']);
$b = pagina('seguimiento.php', $beto['id']);
// La operación queda en Administración, sin accesos repetidos en el panel de la empresa.
check(!str_contains($s['cuerpo'], 'Actualizar ahora') && !str_contains($s['cuerpo'], 'panel/sistema.php') && !str_contains($b['cuerpo'], 'Actualizar ahora')
    && !str_contains($b['cuerpo'], 'panel/sistema.php'), 'el panel no duplica los controles de operación');
check(str_contains(pagina('plataforma.php', $ana['id'])['cuerpo'], 'Actualizar datos'), 'la administración conserva la actualización de datos');
$p = pagina('sistema.php', $ana['id']);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'Estado del <b>sistema</b>') && str_contains($p['cuerpo'], 'Cuota del ticket hoy')
    && !preg_match('/(Warning|Notice|Fatal error)\b/', $p['cuerpo']), 'la página Sistema carga con el diagnóstico');
$r = pagina('actualizar.php', $ana['id'], ['metodo' => 'POST', 'post' => ['volver' => '/panel/seguimiento.php']]);
check(str_contains($r['flashes'][0]['mensaje'] ?? '', 'Actualización pedida') && $db->query("SELECT COUNT(*) FROM actualizaciones WHERE estado = 'pendiente'")->fetchColumn() == 1,
    'sin lanzar procesos, el pedido queda para el cron y se avisa');
$r = pagina('actualizar.php', $ana['id'], ['metodo' => 'POST', 'post' => ['volver' => '/panel/seguimiento.php']]);
check(($r['flashes'][0]['tipo'] ?? '') === 'error', 'un segundo pedido seguido se rechaza con un mensaje');
$j = json_decode(pagina('actualizar.php', $ana['id'], ['get' => ['estado' => '1']])['cuerpo'], true);
check(($j['abierta'] ?? null) === true && !$j['puede_pedir'], 'el estado en JSON (para el avance sin recargar) refleja el pedido');
$db->exec("UPDATE actualizaciones SET estado = 'completada', fin_at = NOW(), solicitada_at = NOW() - INTERVAL 1 HOUR WHERE estado = 'pendiente'");

seccion('Corridas interrumpidas');
$db->exec("INSERT INTO actualizaciones (origen, estado, inicio_at) VALUES ('cron', 'en_curso', NOW() - INTERVAL 2 HOUR)");
$colgada = (int) $db->lastInsertId();
check(!estadoActualizacion()['puede_pedir'], 'una corrida "en curso" bloquea los pedidos');
$actualizar('--pedidos');
check($db->query("SELECT estado FROM actualizaciones WHERE id = $colgada")->fetchColumn() === 'con_errores', 'la siguiente ejecución cierra la que quedó colgada (su proceso murió)');
check(estadoActualizacion()['puede_pedir'], 'y se puede volver a pedir');

seccion('Locks por base de datos');
check(nombreLock('licitapp_mercado') === 'licitapp_mercado:' . env('DB_NAME'), 'el lock lleva el nombre de la base (tests y producción no se bloquean)');

terminar();
