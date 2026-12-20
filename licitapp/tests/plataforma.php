<?php
/**
 * Administración de la plataforma: solo el superadministrador; empresas (crear con su primer usuario, aprobar,
 * suspender, plan), ficha (usuarios y API keys de esa empresa y no de otra), ajustes y registro público
 * (cerrado, con aprobación, directo, campo trampa y límite de intentos).
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';

limpiarBase();
$db = getDB();
// intentarLogin() usa la sesión de este proceso: la salida va a un búfer (se imprime al final) para que PHP no la
// dé por enviada al regenerar el id de sesión, y sin cookies (es CLI).
ob_start();
ini_set('session.use_cookies', '0');
iniciarSesion();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => [], 'sesion' => []];
}
$post = static fn (string $script, int $usuario, array $datos, array $extra = []): array => pagina($script, $usuario, ['metodo' => 'POST', 'post' => $datos] + $extra);
$empresa = static fn (int $id): array => $db->query("SELECT * FROM accounts WHERE id = $id")->fetch();
$sinAvisos = static fn (string $html): bool => !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $html);

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$db->prepare('UPDATE usuarios SET es_superadmin = 1 WHERE id = ?')->execute([$ana['id']]);
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas', 'admin');

seccion('Acceso');
foreach (['empresas.php', 'ajustes_plataforma.php'] as $p) {
    check(pagina($p, $beto['id'])['status'] === 403, "el administrador de una empresa no entra a $p");
}
check(pagina('empresa.php', $beto['id'], ['get' => ['id' => $cebra['id']]])['status'] === 403, 'ni a la ficha de una empresa');
$e = pagina('empresas.php', $ana['id']);
check($e['status'] === 200 && $sinAvisos($e['cuerpo']) && str_contains($e['cuerpo'], 'Empresas de la <b>plataforma</b>'), 'la plataforma ve Empresas');
// La administración es un espacio aparte: su menú no se mezcla con el del panel y se entra con un botón.
$sAna = pagina('seguimiento.php', $ana['id'])['cuerpo'];
$sBeto = pagina('seguimiento.php', $beto['id'])['cuerpo'];
check(str_contains($e['cuerpo'], 'modo-plataforma') && str_contains($e['cuerpo'], 'nav-plataforma_clientes') && str_contains($e['cuerpo'], 'Volver al panel')
    && !str_contains($e['cuerpo'], 'nav-descubrir'), 'Empresas se dibuja en la administración, con su menú y la vuelta al panel');
check(!str_contains($sAna, 'nav-plataforma') && !str_contains($sAna, 'panel/empresas.php') && str_contains($sAna, 'class="btn-plataforma"')
    && str_contains($sAna, 'panel/plataforma.php'), 'en el panel, la plataforma no ve esas secciones en el menú sino el botón Administración');
check(!str_contains($sBeto, 'nav-plataforma') && !str_contains($sBeto, 'btn-plataforma') && !str_contains($sBeto, 'panel/plataforma.php'), 'el administrador de una empresa no ve el botón');
check(pagina('plataforma.php', $beto['id'])['status'] === 403, 'ni entra al resumen de la administración');
$r = pagina('plataforma.php', $ana['id']);
check($r['status'] === 200 && $sinAvisos($r['cuerpo']) && str_contains($r['cuerpo'], 'Para atender') && !str_contains($r['cuerpo'], 'aprobación</strong>')
    && !str_contains($r['cuerpo'], 'contactos.php') && !str_contains($r['cuerpo'], 'boletin.php') && str_contains($r['cuerpo'], 'Registro y ajustes'), 'el resumen carga con cada área y sin empresas por aprobar');

seccion('Empresas');
$r = $post('empresas.php', $ana['id'], ['accion' => 'crear', 'empresa' => 'Agencia Sur', 'plan' => 'prueba', 'nombre' => 'Sara Díaz', 'email' => 'sara@sur.test']);
$sur = (int) $db->query("SELECT id FROM accounts WHERE nombre = 'Agencia Sur'")->fetchColumn();
$sara = $db->query("SELECT * FROM usuarios WHERE email = 'sara@sur.test'")->fetch();
check($sur > 0 && $empresa($sur)['estado'] === 'activa' && $empresa($sur)['plan'] === 'prueba' && (int) $sara['account_id'] === $sur && $sara['rol'] === 'admin',
    'crea la empresa activa con su primer usuario como administrador');
check(password_verify($r['sesion']['clave_unica']['clave'] ?? '', $sara['password_hash']), 'la contraseña inicial se muestra una vez');
$antes = (int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
$r = $post('empresas.php', $ana['id'], ['accion' => 'crear', 'empresa' => 'Duplicada', 'plan' => 'piloto', 'nombre' => 'X', 'email' => 'sara@sur.test']);
check((int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === $antes && ($r['sesion']['nueva_empresa']['error'] ?? '') === 'Ya existe un usuario con ese correo'
    && $r['sesion']['nueva_empresa']['empresa'] === 'Duplicada', 'con un correo repetido no queda una empresa huérfana y el formulario vuelve con el error');
$post('empresas.php', $ana['id'], ['accion' => 'suspender', 'id' => $sur]);
check($empresa($sur)['estado'] === 'suspendida' && $empresa($sur)['estado_at'] !== null, 'suspende otra empresa');
check(intentarLogin('sara@sur.test', $r2 = 'cualquiera') === 'Correo o contraseña incorrectos.', 'con una contraseña errónea no revela que está suspendida');
$claveSara = $db->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?');
$claveSara->execute([password_hash('clave-de-sara-1', PASSWORD_DEFAULT), $sara['id']]);
check(str_contains((string) intentarLogin('sara@sur.test', 'clave-de-sara-1'), 'suspendido'), 'con la correcta, le dice que el acceso de su empresa está suspendido');
check(pagina('seguimiento.php', (int) $sara['id'])['status'] !== 200, 'y su sesión ya no entra al panel');
$post('empresas.php', $ana['id'], ['accion' => 'reactivar', 'id' => $sur]);
check($empresa($sur)['estado'] === 'activa' && intentarLogin('sara@sur.test', 'clave-de-sara-1') === null, 'reactivada, vuelve a entrar');
$r = $post('empresas.php', $ana['id'], ['accion' => 'suspender', 'id' => $cebra['id']]);
check($empresa($cebra['id'])['estado'] === 'activa' && ($r['flashes'][0]['tipo'] ?? '') === 'error', 'nadie suspende su propia empresa');
$post('empresa.php', $ana['id'], ['empresa_id' => $sur, 'accion' => 'plan', 'plan' => 'cliente', 'nota' => 'Contrato hasta marzo']);
check($empresa($sur)['plan'] === 'cliente' && $empresa($sur)['nota'] === 'Contrato hasta marzo', 'cambia el plan y guarda la nota interna');

seccion('Ficha de empresa');
$f = pagina('empresa.php', $ana['id'], ['get' => ['id' => $sur]]);
check($f['status'] === 200 && $sinAvisos($f['cuerpo']) && str_contains($f['cuerpo'], 'sara@sur.test') && !str_contains($f['cuerpo'], 'beto@cebra.test'), 'muestra el equipo de esa empresa');
$r = $post('empresa.php', $ana['id'], ['empresa_id' => $sur, 'accion' => 'restablecer', 'usuario_id' => $sara['id']]);
check(password_verify($r['sesion']['clave_unica']['clave'] ?? '', $db->query("SELECT password_hash FROM usuarios WHERE id = {$sara['id']}")->fetchColumn()),
    'genera una contraseña nueva para un usuario de la empresa (soporte)');
$r = $post('empresa.php', $ana['id'], ['empresa_id' => $sur, 'accion' => 'acceso', 'usuario_id' => $beto['id'], 'activo' => 0]);
check(($r['flashes'][0]['tipo'] ?? '') === 'error' && (int) $db->query("SELECT activo FROM usuarios WHERE id = {$beto['id']}")->fetchColumn() === 1,
    'no toca usuarios de otra empresa desde esta ficha');
$r = $post('empresa.php', $ana['id'], ['empresa_id' => $sur, 'accion' => 'usuario', 'nombre' => 'Tomás', 'email' => 'tomas@sur.test', 'rol' => 'miembro']);
check((int) $db->query("SELECT account_id FROM usuarios WHERE email = 'tomas@sur.test'")->fetchColumn() === $sur && isset($r['sesion']['clave_unica']), 'agrega un usuario a la empresa');
require_once __DIR__ . '/../config/api_auth.php';
emitirApiKey($sur, 'Claude');
$key = (int) $db->query("SELECT id FROM api_keys WHERE account_id = $sur")->fetchColumn();
$post('empresa.php', $ana['id'], ['empresa_id' => $cebra['id'], 'accion' => 'revocar_key', 'key_id' => $key]);
check($db->query("SELECT revoked_at FROM api_keys WHERE id = $key")->fetchColumn() === null, 'una API key no se revoca desde la ficha de otra empresa');
$post('empresa.php', $ana['id'], ['empresa_id' => $sur, 'accion' => 'revocar_key', 'key_id' => $key]);
check($db->query("SELECT revoked_at FROM api_keys WHERE id = $key")->fetchColumn() !== null, 'y sí desde la suya');

seccion('Registro público');
$registro = static fn (array $datos, string $ip = '10.0.0.1'): array => pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => $ip,
    'post' => $datos + ['empresa' => 'Nueva SpA', 'nombre' => 'Nora', 'email' => 'nora@nueva.test', 'clave' => 'una-clave-larga', 'acepta' => '1']]);
$g = pagina('registro.php', 0, ['publico' => true]);
check(str_contains($g['cuerpo'], 'cerrado') && !str_contains(pagina('login.php', 0, ['publico' => true])['cuerpo'], 'registro.php'), 'cerrado por defecto: sin enlace en la entrada');
$registro([]);
check(!$db->query("SELECT COUNT(*) FROM usuarios WHERE email = 'nora@nueva.test'")->fetchColumn(), 'cerrado, un envío no crea nada');
$post('ajustes_plataforma.php', $ana['id'], ['registro_abierto' => '1', 'registro_aprobacion' => '1', 'registro_plan' => 'prueba', 'registro_aviso' => '']);
check(ajustePlataformaFresco('registro_abierto') === '1' && str_contains(pagina('login.php', 0, ['publico' => true])['cuerpo'], 'registro.php'), 'al abrirlo aparece "Crear una cuenta" en la entrada');
$r = $registro([]);
$nueva = $db->query("SELECT a.* FROM accounts a JOIN usuarios u ON u.account_id = a.id WHERE u.email = 'nora@nueva.test'")->fetch();
check($nueva && $nueva['estado'] === 'pendiente' && $nueva['origen'] === 'registro' && $nueva['plan'] === 'prueba' && str_contains($r['cuerpo'], 'Recibimos tu')
    && !isset($r['sesion']['usuario_id']), 'con aprobación: queda pendiente y no entra');
check(str_contains((string) intentarLogin('nora@nueva.test', 'una-clave-larga'), 'en revisión'), 'al intentar entrar le dice que está en revisión');
$r = pagina('plataforma.php', $ana['id'])['cuerpo'];
check(str_contains($r, '1 empresa espera aprobación') && str_contains($r, 'empresas.php?estado=pendiente') && str_contains($r, 'Empresas, 1 pendientes')
    && str_contains($r, 'El registro está abierto y nadie recibe el aviso'), 'el resumen la pone en Para atender y el menú la cuenta');
$post('empresas.php', $ana['id'], ['accion' => 'aprobar', 'id' => (int) $nueva['id']]);
check(intentarLogin('nora@nueva.test', 'una-clave-larga') === null, 'aprobada, entra');
$post('ajustes_plataforma.php', $ana['id'], ['registro_abierto' => '1', 'registro_plan' => 'piloto', 'registro_aviso' => '']);
$r = $registro(['empresa' => 'Directa Ltda', 'email' => 'dani@directa.test'], '10.0.0.2');
$directa = $db->query("SELECT a.estado, u.id FROM accounts a JOIN usuarios u ON u.account_id = a.id WHERE u.email = 'dani@directa.test'")->fetch();
check($directa && $directa['estado'] === 'activa' && (int) ($r['sesion']['usuario_id'] ?? 0) === (int) $directa['id'], 'sin aprobación: entra de inmediato con su sesión');
$registro(['empresa' => 'Bot', 'email' => 'bot@bot.test', 'sitio_web' => 'http://spam'], '10.0.0.3');
check(!$db->query("SELECT COUNT(*) FROM usuarios WHERE email = 'bot@bot.test'")->fetchColumn(), 'el campo trampa frena a los bots');
$r = $registro(['email' => 'corta@x.test', 'clave' => 'corta'], '10.0.0.4');
check(str_contains($r['cuerpo'], '10 caracteres') && !$db->query("SELECT COUNT(*) FROM accounts WHERE nombre = 'Nueva SpA' AND id > {$nueva['id']}")->fetchColumn(),
    'valida la contraseña sin crear la empresa');
for ($i = 0; $i < 6; $i++) { // permite 5 por hora; el sexto se frena
    $r = $registro(['email' => "spam$i@x.test", 'clave' => 'corta'], '10.0.0.9');
}
check(str_contains($r['cuerpo'], 'Demasiados intentos'), 'limita los intentos por conexión');
check(str_contains($post('ajustes_plataforma.php', $ana['id'], ['registro_plan' => 'oro'])['flashes'][0]['mensaje'] ?? '', 'Plan desconocido'), 'los ajustes validan el plan');

terminar();

/** Lee el ajuste sin la caché de la petición (los cambios vienen de otro proceso). */
function ajustePlataformaFresco(string $clave): string
{
    $s = getDB()->prepare('SELECT valor FROM ajustes_plataforma WHERE clave = ?');
    $s->execute([$clave]);
    return (string) $s->fetchColumn();
}
