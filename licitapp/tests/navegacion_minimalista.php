<?php
/** Contrato visible del panel y permisos de las funciones conservadas. Base aislada *_test. */
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
limpiarBase();
$cuenta = crearCuentaConPerfil('Interfaz mínima', perfilCebra());
$admin = crearUsuario($cuenta['id'], 'admin@minimal.test', 'Admin', 'admin');
$miembro = crearUsuario($cuenta['id'], 'miembro@minimal.test', 'Miembro');
getDB()->prepare('UPDATE usuarios SET es_superadmin = 1 WHERE id = ?')->execute([$admin['id']]);
function paginaMinimal(string $script, int $usuario): array
{
    return json_decode(shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' '
        . escapeshellarg($script) . ' ' . escapeshellarg(json_encode(['usuario' => $usuario]))), true);
}
foreach ([$admin, $miembro] as $persona) {
    $r = paginaMinimal('seguimiento.php', $persona['id']);
    check($r['status'] === 200 && !preg_match('/Warning|Fatal error|Deprecated/', $r['cuerpo']), 'Seguimiento carga para ' . $persona['email']);
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $r['cuerpo']);
    $xpath = new DOMXPath($dom);
    $gestionar = $xpath->query('//*[@data-grupo-nav="gestionar"]//a');
    check($gestionar->length === 1 && str_ends_with($gestionar->item(0)->getAttribute('href'), '/seguimiento.php'), 'Gestionar tiene un único enlace a Seguimiento');
    check($xpath->query('//*[@data-grupo-nav="analizar"]')->length === 0, 'Mercado no se renderiza');
    foreach (['mercado.php', 'compradores.php', 'competidores.php', 'tareas.php', 'cuentas_objetivo.php', 'vencimientos.php', 'contactos.php', 'boletin.php'] as $ruta) {
        check(!preg_match('~href="[^"]*' . preg_quote($ruta, '~') . '~', $r['cuerpo']), 'sin acceso redundante a ' . $ruta);
    }
    check($xpath->query('//a[contains(@class,"btn-plataforma")]')->length === ($persona === $admin ? 1 : 0), 'Administración aparece una vez y solo para superadmin');
}
$r = paginaMinimal('plataforma.php', $admin['id']);
check($r['status'] === 200 && str_contains($r['cuerpo'], 'Registro y ajustes') && !str_contains($r['cuerpo'], 'contactos.php') && !str_contains($r['cuerpo'], 'boletin.php'), 'Administración conserva empresas, registro y operación sin módulos del sitio');
check(paginaMinimal('plataforma.php', $miembro['id'])['status'] === 403, 'miembros no acceden a Administración por URL');
check(paginaMinimal('seguimiento.php', 0)['status'] === 302, 'Seguimiento sigue exigiendo sesión');
check(paginaMinimal('conexion.php', $admin['id'])['status'] === 200, 'configuración de IA sigue disponible con autorización');
check(paginaMinimal('tareas.php', $miembro['id'])['status'] === 200, 'la función oculta conserva su lógica y acceso autorizado');
terminar();
