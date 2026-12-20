<?php
/**
 * Servicios de contactos históricos y registro conservados tras retirar las rutas del sitio.
 */

putenv('SITIO_URL=https://miapp.test');
putenv('MAIL_TRANSPORT=log');
$correos = sys_get_temp_dir() . '/licitapp_tests_correos_contacto';
putenv("MAIL_LOG_DIR=$correos");
array_map('unlink', glob("$correos/*.eml") ?: []);

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/contactos.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

$plataforma = crearCuentaConPerfil('Plataforma', perfilCebra());
$ana = crearUsuario($plataforma['id'], 'ana@plataforma.test', 'Ana Pérez', 'admin');
$db->prepare('UPDATE usuarios SET es_superadmin = 1 WHERE id = ?')->execute([$ana['id']]);
guardarAjustesPlataforma(['registro_aviso' => 'avisos@plataforma.test'], $ana['id']);
$datos = ['nombre' => 'Carla Soto', 'empresa' => 'Eventos del Sur SpA', 'email' => 'Carla@EventosSur.test', 'telefono' => '+56 9 1234 5678',
    'rubro' => 'Producción de eventos', 'mensaje' => "Queremos ver la demo.\nSomos 4 personas.", 'interes' => 'demo'];
seccion('Servicios de contactos históricos');
$id = registrarContacto($datos, '127.0.0.1');
$c = contactoPorId($id);
check($c['email'] === 'carla@eventossur.test' && $c['atendido_at'] === null, 'conserva los datos y normaliza el correo');
$actor = ['id' => $ana['id']];
atenderContacto($id, $actor, true, 'Atendido');
check(contactoPorId($id)['atendido_at'] !== null && contactoPorId($id)['nota'] === 'Atendido', 'conserva atención y notas');
atenderContacto($id, $actor, false, '');
check(contactoPorId($id)['atendido_at'] === null, 'conserva reapertura');
$creada = crearEmpresaDesdeContacto($id, $actor);
check((int) contactoPorId($id)['account_id'] === (int) $creada['id'], 'conserva la asociación con empresas');
foreach (['public/contacto.php', 'public/panel/contactos.php'] as $ruta) {
    check(!is_file(__DIR__ . '/../' . $ruta), "$ruta está retirada");
}

seccion('Registro y condiciones de la aplicación');
guardarAjustesPlataforma(['registro_abierto' => '1', 'registro_aprobacion' => '0', 'registro_plan' => 'prueba', 'registro_aviso' => ''], $ana['id']);
$registro = static fn (array $extra): array => pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => '10.1.0.1',
    'post' => $extra + ['empresa' => 'Termos SpA', 'nombre' => 'Teo', 'email' => 'teo@termos.test', 'clave' => 'una-clave-larga']]);
$r = $registro([]);
check(str_contains($r['cuerpo'], 'debes aceptar los términos') && !$db->query("SELECT COUNT(*) FROM usuarios WHERE email = 'teo@termos.test'")->fetchColumn(),
    'sin aceptar los términos no crea la cuenta');
$registro(['acepta' => '1']);
check($db->query("SELECT terminos_aceptados_at FROM usuarios WHERE email = 'teo@termos.test'")->fetchColumn() !== null, 'al aceptarlos guarda la fecha');
$g = pagina('registro.php', 0, ['publico' => true]);
check(str_contains($g['cuerpo'], '/terminos.php') && str_contains($g['cuerpo'], '/privacidad.php')
    && !str_contains(pagina('login.php', 0, ['publico' => true])['cuerpo'], 'https://miapp.test'), 'registro enlaza condiciones locales y login no enlaza el sitio retirado');

array_map('unlink', glob("$correos/*.eml") ?: []);
terminar();
