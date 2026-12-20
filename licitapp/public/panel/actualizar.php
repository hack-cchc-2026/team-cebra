<?php
/**
 * Actualización de los datos de Mercado Público, comunes a todas las empresas: solo el administrador de la
 * plataforma (usuarios.es_superadmin), desde la página Sistema o el menú lateral.
 *   POST              pide una corrida y la lanza en segundo plano (o la deja para el cron); vuelve con un mensaje.
 *   GET ?estado=1     JSON con la corrida abierta o la última, para mostrar el avance sin recargar.
 */

require __DIR__ . '/../../config/web.php';
require __DIR__ . '/../../config/vistas.php';
require __DIR__ . '/../../config/http.php';

$u = requerirSuperadmin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verificarCsrf();
    // destinoSeguro devuelve una ruta ya completa (con la base): se usa tal cual, como en el login.
    $volver = destinoSeguro((string) ($_POST['volver'] ?? url('panel/sistema.php')));
    try {
        solicitarActualizacion((int) $u['account_id'], (int) $u['id']);
        flash('ok', lanzarActualizacion()
            ? 'Actualización en marcha: licitaciones, Compra Ágil y el mercado de cada cuenta. Toma unos minutos; puedes seguir trabajando.'
            : 'Actualización pedida: el servidor la empezará en unos minutos (la toma la tarea programada).');
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    header('Location: ' . $volver);
    exit;
}

$e = estadoActualizacion();
$corrida = $e['abierta'] ?? $e['ultima'];
responderJson(200, ['ok' => true, 'abierta' => $e['abierta'] !== null, 'puede_pedir' => $e['puede_pedir'],
    'texto' => textoActualizacion($e), 'estado' => $corrida['estado'] ?? null]);
