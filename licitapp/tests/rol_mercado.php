<?php
/**
 * Rol de mercado (Fase 1): tipo de cuenta ofertante/demandante (sql/037).
 *   - Las cuentas existentes quedan ofertante por el DEFAULT.
 *   - El registro público guarda accounts.tipo y, si llega un WhatsApp, lo ata al primer admin y enciende el
 *     agente (whatsapp_activo = 1), resoluble por resolverUsuarioPorWhatsapp(). WhatsApp es opcional.
 *   - La navegación del panel enruta por tipo: la demandante prioriza "Mis licitaciones privadas" y no ve las
 *     secciones de búsqueda/oferta de públicas; la ofertante queda igual que siempre.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/agente_wa.php';

limpiarBase();
$db = getDB();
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

// Superadministrador para abrir el registro público.
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$db->prepare('UPDATE usuarios SET es_superadmin = 1 WHERE id = ?')->execute([$ana['id']]);

seccion('tipo por defecto en cuentas existentes');
check(valor('SELECT tipo FROM accounts WHERE id = ?', [$cebra['id']]) === 'ofertante',
    'una cuenta creada sin indicar tipo queda ofertante (retrocompatible)');

seccion('Registro público: tipo y WhatsApp');
// Abierto, sin aprobación y sin aviso: entra de inmediato para poder resolver el número.
$post('ajustes_plataforma.php', $ana['id'], ['registro_abierto' => '1', 'registro_plan' => 'prueba', 'registro_aviso' => '']);
$registro = static fn (array $datos, string $ip): array => pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => $ip,
    'post' => $datos + ['empresa' => 'Demanda SpA', 'nombre' => 'Dora', 'email' => 'dora@demanda.test', 'clave' => 'una-clave-larga', 'acepta' => '1']]);

$r = $registro(['tipo' => 'demandante', 'whatsapp' => '+56 9 1111 1111'], '10.1.0.1');
$cuenta = $db->query("SELECT a.id, a.tipo, a.estado FROM accounts a JOIN usuarios u ON u.account_id = a.id WHERE u.email = 'dora@demanda.test'")->fetch();
check($cuenta && $cuenta['tipo'] === 'demandante' && $cuenta['estado'] === 'activa', 'registro con tipo=demandante crea una cuenta demandante');
$admin = $db->query("SELECT id, rol, whatsapp_phone, whatsapp_activo FROM usuarios WHERE email = 'dora@demanda.test'")->fetch();
check($admin && $admin['rol'] === 'admin' && $admin['whatsapp_phone'] === '56911111111' && (int) $admin['whatsapp_activo'] === 1,
    'el primer usuario es admin y queda con el WhatsApp normalizado y el agente encendido');
$res = resolverUsuarioPorWhatsapp('56911111111');
check($res !== null && $res['account_id'] === (int) $cuenta['id'] && $res['usuario']['id'] === (int) $admin['id'],
    'el agente resuelve ese número a su usuario y cuenta');

seccion('Registro público: WhatsApp es opcional');
$r = pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => '10.1.0.3',
    'post' => ['empresa' => 'Oferta Ltda', 'nombre' => 'Omar', 'email' => 'omar@oferta.test', 'clave' => 'otra-clave-larga', 'acepta' => '1', 'tipo' => 'ofertante']]);
$omar = $db->query("SELECT a.tipo, u.whatsapp_phone, u.whatsapp_activo FROM accounts a JOIN usuarios u ON u.account_id = a.id WHERE u.email = 'omar@oferta.test'")->fetch();
check($omar && $omar['tipo'] === 'ofertante' && $omar['whatsapp_phone'] === null && (int) $omar['whatsapp_activo'] === 0,
    'sin WhatsApp el registro funciona y el admin queda sin número ni agente');

seccion('Registro público: WhatsApp repetido e inválido');
$r = pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => '10.1.0.4',
    'post' => ['empresa' => 'Choca SpA', 'nombre' => 'Caro', 'email' => 'caro@choca.test', 'clave' => 'clave-larguita', 'acepta' => '1', 'tipo' => 'demandante', 'whatsapp' => '56911111111']]);
check(str_contains($r['cuerpo'], 'ya está registrado') && !$db->query("SELECT COUNT(*) FROM accounts WHERE nombre = 'Choca SpA'")->fetchColumn(),
    'un WhatsApp ya usado da error claro y no deja una cuenta huérfana');
$r = pagina('registro.php', 0, ['publico' => true, 'metodo' => 'POST', 'ip' => '10.1.0.5',
    'post' => ['empresa' => 'Mala SpA', 'nombre' => 'Mia', 'email' => 'mia@mala.test', 'clave' => 'clave-larguita', 'acepta' => '1', 'tipo' => 'demandante', 'whatsapp' => '123']]);
check(str_contains($r['cuerpo'], 'no parece válido') && !$db->query("SELECT COUNT(*) FROM accounts WHERE nombre = 'Mala SpA'")->fetchColumn(),
    'un WhatsApp inválido da error claro y no crea la cuenta');

seccion('Enrutado del panel por tipo');
// Admin demandante y admin ofertante en cuentas propias.
$db->prepare("INSERT INTO accounts (nombre, tipo) VALUES ('Demandante Panel', 'demandante')")->execute();
$dem = (int) $db->lastInsertId();
$dora2 = crearUsuario($dem, 'd@panel.test', 'Demandante', 'admin');
$db->prepare("INSERT INTO accounts (nombre, tipo) VALUES ('Ofertante Panel', 'ofertante')")->execute();
$ofeId = (int) $db->lastInsertId();
$omar2 = crearUsuario($ofeId, 'o@panel.test', 'Ofertante', 'admin');

$navDem = pagina('licitaciones_privadas.php', $dora2['id'])['cuerpo'];
check(str_contains($navDem, 'panel/licitaciones_privadas.php') && str_contains($navDem, 'nav-publicar'),
    'la demandante ve "Mis licitaciones privadas" como su sección principal');
check(!str_contains($navDem, 'panel/oportunidades.php') && !str_contains($navDem, 'panel/buscar.php') && !str_contains($navDem, 'nav-descubrir'),
    'la demandante no ve las secciones de búsqueda/oferta de públicas');
check(!str_contains($navDem, 'Buscar licitaciones en Mercado Público'), 'la demandante no ve el buscador global de públicas');

$navOfe = pagina('oportunidades.php', $omar2['id'])['cuerpo'];
check(str_contains($navOfe, 'panel/oportunidades.php') && str_contains($navOfe, 'panel/buscar.php') && str_contains($navOfe, 'nav-descubrir'),
    'la ofertante mantiene el panel actual (Oportunidades, Buscar, Descubrir)');

terminar();
