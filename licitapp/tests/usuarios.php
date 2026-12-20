<?php
/**
 * Usuarios del panel: solo administradores; crear (contraseña de una sola vez, correo repetido con reintento),
 * nueva contraseña, cambio de rol y quitar/devolver acceso, sin tocarse a sí mismo ni a usuarios de otra empresa.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';

limpiarBase();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => [], 'sesion' => []];
}
$post = static fn (int $usuario, array $datos): array => pagina('usuarios.php', $usuario, ['metodo' => 'POST', 'post' => $datos]);
$fila = static fn (int $id): array => getDB()->query('SELECT rol, activo, password_hash FROM usuarios WHERE id = ' . $id)->fetch();

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');

seccion('Acceso');
check(pagina('usuarios.php', $beto['id'])['status'] === 403, 'un miembro no entra a Usuarios');
$p = pagina('usuarios.php', $ana['id']);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'data-abrir-modal="#modal-nuevo-usuario"') && !str_contains($p['cuerpo'], 'zoe@otra.test'),
    'el administrador ve su equipo (no el de otra empresa) y el botón Nuevo usuario');

seccion('Crear');
$r = $post($ana['id'], ['accion' => 'crear', 'nombre' => 'Diego Soto', 'email' => 'Diego@Cebra.test', 'rol' => 'admin']);
$diego = getDB()->query("SELECT id, account_id, rol FROM usuarios WHERE email = 'diego@cebra.test'")->fetch();
check($diego && (int) $diego['account_id'] === $cebra['id'] && $diego['rol'] === 'admin', 'crea el usuario en la misma empresa, con su rol y el correo normalizado');
check(password_verify($r['sesion']['clave_unica']['clave'] ?? '', $fila((int) $diego['id'])['password_hash']), 'la contraseña inicial se entrega una vez por la sesión y es la guardada');
$r = $post($ana['id'], ['accion' => 'crear', 'nombre' => 'Otro', 'email' => 'diego@cebra.test', 'rol' => 'miembro']);
check(($r['sesion']['nuevo_usuario']['error'] ?? '') === 'Ya existe un usuario con ese correo' && $r['sesion']['nuevo_usuario']['nombre'] === 'Otro'
    && !isset($r['sesion']['clave_unica']), 'un correo repetido vuelve al formulario con el error y lo escrito');
$r = $post($ana['id'], ['accion' => 'crear', 'nombre' => 'X', 'email' => 'no-es-correo']);
check(($r['sesion']['nuevo_usuario']['error'] ?? '') === 'Correo inválido', 'valida el correo');
$p = pagina('usuarios.php', $ana['id'], ['metodo' => 'POST', 'csrf' => false, 'post' => ['accion' => 'crear', 'nombre' => 'Sin token', 'email' => 'sin@cebra.test']]);
check($p['status'] === 419 && !getDB()->query("SELECT COUNT(*) FROM usuarios WHERE email = 'sin@cebra.test'")->fetchColumn(), 'sin token CSRF no crea nada');

seccion('Rol, contraseña y acceso');
$antes = $fila($beto['id'])['password_hash'];
$r = $post($ana['id'], ['accion' => 'restablecer', 'id' => $beto['id']]);
check(password_verify($r['sesion']['clave_unica']['clave'] ?? '', $fila($beto['id'])['password_hash']) && $fila($beto['id'])['password_hash'] !== $antes,
    'nueva contraseña: reemplaza la anterior y se muestra una vez');
$post($ana['id'], ['accion' => 'rol', 'id' => $beto['id'], 'rol' => 'admin']);
check($fila($beto['id'])['rol'] === 'admin', 'hace administrador a otro miembro');
$post($ana['id'], ['accion' => 'rol', 'id' => $beto['id'], 'rol' => 'miembro']);
check($fila($beto['id'])['rol'] === 'miembro', 'y lo vuelve a miembro');
$post($ana['id'], ['accion' => 'desactivar', 'id' => $beto['id']]);
check((int) $fila($beto['id'])['activo'] === 0 && pagina('seguimiento.php', $beto['id'])['status'] !== 200, 'quitar acceso lo saca del panel de inmediato');
$post($ana['id'], ['accion' => 'activar', 'id' => $beto['id']]);
check((int) $fila($beto['id'])['activo'] === 1, 'devolver acceso');

seccion('Límites');
$r = $post($ana['id'], ['accion' => 'rol', 'id' => $ana['id'], 'rol' => 'miembro']);
check($fila($ana['id'])['rol'] === 'admin' && ($r['flashes'][0]['tipo'] ?? '') === 'error', 'nadie se quita a sí mismo el rol de administrador');
$post($ana['id'], ['accion' => 'desactivar', 'id' => $ana['id']]);
check((int) $fila($ana['id'])['activo'] === 1, 'ni se desactiva a sí mismo');
$post($ana['id'], ['accion' => 'desactivar', 'id' => $zoe['id']]);
$post($ana['id'], ['accion' => 'rol', 'id' => $zoe['id'], 'rol' => 'miembro']);
$r = $post($ana['id'], ['accion' => 'restablecer', 'id' => $zoe['id']]);
check((int) $fila($zoe['id'])['activo'] === 1 && $fila($zoe['id'])['rol'] === 'admin' && !isset($r['sesion']['clave_unica']), 'no puede tocar usuarios de otra empresa');

seccion('Configuración');
// Perfil, Alertas, Integración con Claude, Usuarios y Mi cuenta son pestañas de Configuración: un solo ítem al pie del menú.
$sinAvisos = static fn (array $p): bool => $p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']);
$menu = pagina('seguimiento.php', $ana['id'])['cuerpo'];
check(str_contains($menu, 'data-grupo-fijo="configurar"') && !str_contains($menu, 'nav-configurar') && !str_contains($menu, 'Tu espacio')
    && !str_contains($menu, '<span class="sidebar-rotulo">Alertas</span>'), 'el menú tiene un solo ítem, Configuración, en vez del grupo Tu espacio');
foreach (['perfil.php', 'alertas.php', 'conexion.php', 'usuarios.php', 'cuenta.php'] as $p) {
    $r = pagina($p, $ana['id']);
    check($sinAvisos($r) && str_contains($r['cuerpo'], '<nav class="pestanas pestanas-config" aria-label="Configuración">')
        && preg_match('#aria-label="Configuración" class="activo" aria-current="page"#', $r['cuerpo']) === 1, "$p es una pestaña de Configuración y marca el ítem del menú");
}
$r = pagina('perfil.php', $ana['id']);
check(str_contains($r['cuerpo'], 'href="/panel/usuarios.php"') && str_contains($r['cuerpo'], 'href="/panel/cuenta.php"') && str_contains($r['cuerpo'], 'pestanas-separador'),
    'el administrador ve todas las pestañas, con Mi cuenta aparte');
$r = pagina('perfil.php', $beto['id']);
check($sinAvisos($r) && !str_contains($r['cuerpo'], 'href="/panel/usuarios.php"') && str_contains($r['cuerpo'], 'href="/panel/cuenta.php"'), 'un miembro no ve la pestaña Usuarios');
check(!str_contains(pagina('cuenta.php', $beto['id'])['cuerpo'], 'Configuración de Cebra'), 'el menú personal no duplica el acceso lateral a Configuración');

terminar();
