<?php
/**
 * Servicios internos y datos históricos del boletín tras retirar sus rutas públicas.
 */

putenv('SITIO_URL=https://miapp.test');
putenv('MAIL_TRANSPORT=log');
$correos = sys_get_temp_dir() . '/licitapp_tests_correos_boletin';
putenv("MAIL_LOG_DIR=$correos");
array_map('unlink', glob("$correos/*.eml") ?: []);

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/boletin.php';

limpiarBase();
$db = getDB();

seccion('Datos históricos del boletín');
// El servicio permanece disponible internamente; no queda expuesto por rutas públicas o admin.
suscribirBoletin(['email' => 'Lucia@correo-demo.test', 'rubro' => 'eventos'], '127.0.0.1');
$s = $db->query("SELECT * FROM suscriptores WHERE email = 'lucia@correo-demo.test'")->fetch();
check($s && $s['estado'] === 'pendiente' && $s['rubro'] === 'eventos', 'conserva suscriptores y preferencias');
check(confirmarBoletin($s['token']), 'conserva confirmación del consentimiento');
check(resumenBoletin()['confirmado'] === 1 && str_contains(csvBoletin(), 'lucia@correo-demo.test'), 'conserva consulta y exportación de datos históricos');
check(bajaBoletin($s['token']), 'conserva la baja interna');
check(!confirmarBoletin($s['token']), 'una baja no se reactiva con el enlace anterior');
foreach (['public/boletin.php', 'public/panel/boletin.php'] as $ruta) {
    check(!is_file(__DIR__ . '/../' . $ruta), "$ruta está retirada");
}
array_map('unlink', glob("$correos/*.eml") ?: []);
terminar();
