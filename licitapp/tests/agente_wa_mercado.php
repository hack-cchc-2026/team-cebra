<?php
/**
 * Mercado privado por WhatsApp (Fase 4): endpoint de servicio agente_wa_mercado.php. Verifica el enrutado por
 * TIPO de cuenta, el rol admin para escrituras, el aislamiento (número↔cuenta, demandante solo sus privadas,
 * ofertante solo sus invitaciones/oferta) y el loop publicar→invitar→ofertar→ver ofertas→adjudicar.
 */

const MERCADO_TOKEN = 'token-mercado-prueba';
putenv('AGENTE_WA_TOKEN=' . MERCADO_TOKEN);
putenv('LICITACIONES_PRIVADAS_DIR=' . sys_get_temp_dir() . '/licitapp_tests_mercado_' . getmypid());

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/agente_wa.php';
require_once __DIR__ . '/../config/licitaciones_privadas.php';

limpiarBase();
$db = getDB();

function api(string $ruta, array $opciones = []): array
{
    $peticion = $opciones + ['env_token' => MERCADO_TOKEN, 'token' => MERCADO_TOKEN];
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_agente_servicio.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode($peticion)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
}
$get = static fn (array $query): array => api('agente_wa_mercado.php', ['metodo' => 'GET', 'get' => $query]);
$post = static fn (array $cuerpo): array => api('agente_wa_mercado.php', ['metodo' => 'POST', 'cuerpo' => $cuerpo]);
$cuentaTipo = static function (string $nombre, string $tipo): int {
    getDB()->prepare('INSERT INTO accounts (nombre, tipo) VALUES (?, ?)')->execute([$nombre, $tipo]);
    return (int) getDB()->lastInsertId();
};
$wa = static function (int $uid, string $num): void {
    getDB()->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute([$num, $uid]);
};

// Demandante D (admin dora + miembro mia); ofertantes O1 (admin ozzy + miembro omar) y O2 (admin oscar).
$D = $cuentaTipo('Demandante', 'demandante');
$dora = crearUsuario($D, 'dora@dem.test', 'Dora', 'admin');  $wa($dora['id'], '56910000001');
$mia = crearUsuario($D, 'mia@dem.test', 'Mia');              $wa($mia['id'], '56910000002');
$O1 = $cuentaTipo('Ofertante Uno', 'ofertante');
$ozzy = crearUsuario($O1, 'ozzy@of1.test', 'Ozzy', 'admin'); $wa($ozzy['id'], '56920000001');
$omar = crearUsuario($O1, 'omar@of1.test', 'Omar');          $wa($omar['id'], '56920000002');
$O2 = $cuentaTipo('Ofertante Dos', 'ofertante');
$oscar = crearUsuario($O2, 'oscar@of2.test', 'Oscar', 'admin'); $wa($oscar['id'], '56930000001');
$nDora = '56910000001'; $nMia = '56910000002'; $nOzzy = '56920000001'; $nOmar = '56920000002'; $nOscar = '56930000001';
$autorD = ['usuario_id' => $dora['id'], 'api_key_id' => null, 'origen' => 'panel'];

$priv = (int) crearLicitacionPrivada($D, ['nombre' => 'Obra privada', 'moneda' => 'CLP'], $autorD)['id'];

seccion('Autenticación y aislamiento número↔cuenta');
$r = api('agente_wa_mercado.php', ['metodo' => 'GET', 'get' => ['accion' => 'mis_privadas', 'account_id' => $D, 'numero' => $nDora], 'token' => 'otro']);
check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', 'token distinto -> credenciales_invalidas');
$r = $get(['accion' => 'mis_privadas', 'account_id' => $O1, 'numero' => $nDora]);
check(($r['error']['codigo'] ?? '') === 'usuario_no_coincide', 'número de D con account_id de O1 -> usuario_no_coincide');

seccion('Enrutado por tipo');
$r = $post(['accion' => 'ofertar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv, 'monto_oferta' => 100]);
check(($r['error']['codigo'] ?? '') === 'tipo_incorrecto', 'un demandante NO puede ofertar (tipo_incorrecto)');
$r = $post(['accion' => 'publicar', 'account_id' => $O1, 'numero' => $nOzzy, 'licitacion_id' => $priv]);
check(($r['error']['codigo'] ?? '') === 'tipo_incorrecto', 'un ofertante NO puede publicar (tipo_incorrecto)');
$r = $get(['accion' => 'mis_invitaciones', 'account_id' => $D, 'numero' => $nDora]);
check(($r['error']['codigo'] ?? '') === 'tipo_incorrecto', 'un demandante NO tiene lista de invitaciones (tipo_incorrecto)');

seccion('Demandante: publicar e invitar (solo admin)');
$r = $post(['accion' => 'publicar', 'account_id' => $D, 'numero' => $nMia, 'licitacion_id' => $priv]);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'un miembro demandante no puede publicar');
$r = $post(['accion' => 'publicar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv]);
check($r['ok'] && $r['data']['licitacion']['estado_publicacion'] === 'publicada', 'el admin demandante publica');
$r = $get(['accion' => 'mis_privadas', 'account_id' => $D, 'numero' => $nDora]);
check($r['ok'] && count($r['data']['privadas']) === 1 && $r['data']['privadas'][0]['estado_publicacion'] === 'publicada', 'mis_privadas lista la privada publicada');
$r = $post(['accion' => 'invitar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv, 'ofertante_account_id' => $O1]);
check($r['ok'], 'el admin demandante invita a O1');
$r = $post(['accion' => 'invitar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv, 'ofertante_account_id' => $D]);
check(!$r['ok'] && $r['error']['codigo'] === 'datos_invalidos', 'no puede invitar a una cuenta no ofertante');

seccion('Ofertante: ver invitación y ofertar (solo admin)');
$r = $get(['accion' => 'mis_invitaciones', 'account_id' => $O1, 'numero' => $nOzzy]);
check($r['ok'] && count($r['data']['invitaciones']) === 1, 'O1 ve su invitación');
$r = $get(['accion' => 'ver_invitacion', 'account_id' => $O2, 'numero' => $nOscar, 'licitacion_id' => $priv]);
check(($r['error']['codigo'] ?? '') === 'no_disponible', 'O2 (no invitado) no puede abrir la ficha');
$r = $get(['accion' => 'ver_invitacion', 'account_id' => $O1, 'numero' => $nOzzy, 'licitacion_id' => $priv]);
check($r['ok'] && $r['data']['licitacion']['codigo'] !== null, 'O1 abre la ficha de su invitación');
check(valor('SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?', [$priv, $O1]) === 'vista', 'ver_invitacion marcó la invitación como vista');
$r = $post(['accion' => 'ofertar', 'account_id' => $O1, 'numero' => $nOmar, 'licitacion_id' => $priv, 'monto_oferta' => 5000000]);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'un miembro ofertante no puede ofertar');
$r = $post(['accion' => 'ofertar', 'account_id' => $O1, 'numero' => $nOzzy, 'licitacion_id' => $priv, 'monto_oferta' => 5000000, 'resumen' => 'Propuesta O1']);
check($r['ok'] && (float) $r['data']['oferta']['monto_oferta'] === 5000000.0, 'el admin ofertante envía su oferta');
check(valor('SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?', [$priv, $O1]) === 'ofertada', 'ofertar marcó la invitación como ofertada');

seccion('Aislamiento de ofertas recibidas y adjudicación');
$r = $get(['accion' => 'ofertas_recibidas', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv]);
check($r['ok'] && count($r['data']['ofertas']) === 1 && (int) $r['data']['ofertas'][0]['ofertante_account_id'] === $O1, 'el demandante ve la oferta de O1 en SU privada');
// Otra demandante no ve esa privada: su número con su propio account_id, pidiendo ofertas de una privada ajena.
$D2 = $cuentaTipo('Otra Demandante', 'demandante');
$duo = crearUsuario($D2, 'duo@d2.test', 'Duo', 'admin'); $wa($duo['id'], '56940000001');
$r = $get(['accion' => 'ofertas_recibidas', 'account_id' => $D2, 'numero' => '56940000001', 'licitacion_id' => $priv]);
check($r['ok'] && $r['data']['licitacion'] === null && $r['data']['ofertas'] === [], 'otra demandante NO ve las ofertas de una privada ajena');
$r = $post(['accion' => 'adjudicar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv, 'ofertante_account_id' => $O2]);
check(!$r['ok'] && $r['error']['codigo'] === 'datos_invalidos', 'no se puede adjudicar a quien no ofertó (O2)');
$r = $post(['accion' => 'adjudicar', 'account_id' => $D, 'numero' => $nDora, 'licitacion_id' => $priv, 'ofertante_account_id' => $O1]);
check($r['ok'] && $r['data']['licitacion']['estado_publicacion'] === 'adjudicada' && (int) $r['data']['licitacion']['adjudicada_account_id'] === $O1, 'el admin demandante adjudica a O1');

terminar();
