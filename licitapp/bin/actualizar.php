<?php
/**
 * Actualiza los datos de punta a punta: corre en orden los scripts de carga (PASOS_ACTUALIZACION en
 * config/actualizaciones.php) y deja la corrida registrada en la tabla actualizaciones. Seguro de repetir: cada
 * script tiene su propio lock y escribe con upsert por código (nunca duplica); si otro ya está corriendo, se salta.
 *
 * Uso:
 *   php bin/actualizar.php                      corrida completa (cron o a mano)
 *   php bin/actualizar.php --pedidos            solo si hay un pedido del panel esperando (cron cada 5 min)
 *   php bin/actualizar.php --pasos=zip,api      solo esos pasos (zip, api, afinidad, compra_agil, cot, mercado)
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/actualizaciones.php';
soloCli();

$args = argumentos($argv);
$db = getDB();

if (!tomarLock(LOCK_ACTUALIZAR)) {
    logMsg('info', 'Otra actualización está en curso; se omite esta ejecución');
    exit(0);
}

// Una corrida que quedó "en curso" sin lock es de un proceso que murió: se cierra para no bloquear los pedidos.
$db->exec("UPDATE actualizaciones SET estado = 'con_errores', fin_at = NOW() WHERE estado = 'en_curso'");

if (isset($args['pedidos'])) {
    $id = $db->query("SELECT id FROM actualizaciones WHERE estado = 'pendiente' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$id) {
        exit(0);
    }
    $id = (int) $id;
} else {
    $db->exec("INSERT INTO actualizaciones (origen, estado) VALUES ('cron', 'pendiente')");
    $id = (int) $db->lastInsertId();
}

$elegidos = isset($args['pasos']) ? array_intersect_key(PASOS_ACTUALIZACION, array_flip(explode(',', (string) $args['pasos']))) : PASOS_ACTUALIZACION;
$pasos = array_map(static fn (array $p): array => ['rotulo' => $p[0], 'estado' => 'pendiente', 'segundos' => null], $elegidos);
$guardar = static function (string $estado, bool $fin = false) use ($db, $id, &$pasos): void {
    $db->prepare('UPDATE actualizaciones SET estado = ?, pasos = ?, inicio_at = COALESCE(inicio_at, NOW())' . ($fin ? ', fin_at = NOW()' : '') . ' WHERE id = ?')
        ->execute([$estado, json_encode($pasos, JSON_UNESCAPED_UNICODE), $id]);
};
$guardar('en_curso');
logMsg('info', "Actualización #$id: inicio", ['pasos' => array_keys($elegidos)]);

$errores = 0;
foreach ($elegidos as $clave => [$rotulo, $script, $opciones]) {
    $pasos[$clave]['estado'] = 'en_curso';
    $guardar('en_curso');
    $inicio = microtime(true);
    $comando = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $script) . ' ' . implode(' ', array_map('escapeshellarg', $opciones));
    passthru($comando, $codigo);
    $pasos[$clave]['segundos'] = (int) round(microtime(true) - $inicio);
    $pasos[$clave]['estado'] = $codigo === 0 ? 'ok' : 'error';
    if ($codigo !== 0) {
        $errores++;
        logMsg('error', "Actualización #$id: el paso $clave terminó con código $codigo");
    }
}
$guardar($errores ? 'con_errores' : 'completada', true);
logMsg('info', "Actualización #$id: fin", ['errores' => $errores]);
exit($errores ? 1 : 0);
