<?php
/**
 * Licitaciones privadas Fase 3 (cierra el loop demanda↔oferta): un ofertante invitado oferta sobre una privada
 * publicada (reutiliza oferta_datos), el demandante ve las ofertas de SUS privadas y adjudica a una. Lo crítico es el
 * AISLAMIENTO: un ofertante ve solo su oferta; el demandante solo las de sus privadas; nadie más ve nada.
 */

putenv('LICITACIONES_PRIVADAS_DIR=' . sys_get_temp_dir() . '/licitapp_tests_f3_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/licitaciones_privadas.php';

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
$post = static fn (string $script, int $usuario, array $datos): array => pagina($script, $usuario, ['metodo' => 'POST', 'post' => $datos]);
$cuentaTipo = static function (string $nombre, string $tipo): int {
    getDB()->prepare('INSERT INTO accounts (nombre, tipo) VALUES (?, ?)')->execute([$nombre, $tipo]);
    return (int) getDB()->lastInsertId();
};
$estadoInv = static fn (int $lic, int $of): ?string => valor('SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?', [$lic, $of]) ?: null;

// Demandante D (admin + miembro), tres ofertantes, y otra demandante D2 para el aislamiento.
$D = $cuentaTipo('Demandante', 'demandante');
$dora = crearUsuario($D, 'dora@dem.test', 'Dora', 'admin');
$mia = crearUsuario($D, 'mia@dem.test', 'Mía'); // miembro demandante
$D2 = $cuentaTipo('Otra Demandante', 'demandante');
$O1 = $cuentaTipo('Ofertante Uno', 'ofertante');
$ozzy = crearUsuario($O1, 'ozzy@of1.test', 'Ozzy', 'admin');
$omar = crearUsuario($O1, 'omar@of1.test', 'Omar'); // miembro ofertante
$O2 = $cuentaTipo('Ofertante Dos', 'ofertante');
$oscar = crearUsuario($O2, 'oscar@of2.test', 'Oscar', 'admin');
$O3 = $cuentaTipo('Ofertante Tres', 'ofertante'); // nunca invitado
$otto = crearUsuario($O3, 'otto@of3.test', 'Otto', 'admin');
$autorD = ['usuario_id' => $dora['id'], 'api_key_id' => null, 'origen' => 'panel'];
$autorO1 = ['usuario_id' => $ozzy['id'], 'api_key_id' => null, 'origen' => 'panel'];
$autorO2 = ['usuario_id' => $oscar['id'], 'api_key_id' => null, 'origen' => 'panel'];

// privA publicada con O1 y O2 invitados.
$privA = (int) crearLicitacionPrivada($D, ['nombre' => 'Obra A', 'moneda' => 'CLP'], $autorD)['id'];
publicarLicitacionPrivada($D, $privA);
invitarOfertante($D, $privA, $O1, $autorD);
invitarOfertante($D, $privA, $O2, $autorD);

seccion('Ofertar (lado ofertante)');
$o = ofertarPrivada($O1, $privA, ['monto_oferta' => 8000000, 'resumen' => 'Propuesta O1'], $autorO1);
check($o !== null && $o['monto_oferta'] === 8000000.0 && $estadoInv($privA, $O1) === 'ofertada', 'un invitado oferta y la invitación pasa a ofertada');
ofertarPrivada($O2, $privA, ['monto_oferta' => 7500000], $autorO2);
check($estadoInv($privA, $O2) === 'ofertada', 'un segundo invitado también oferta');
$err = null;
try { ofertarPrivada($O3, $privA, ['monto_oferta' => 1], $autorO2); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null && $estadoInv($privA, $O3) === null, 'un ofertante NO invitado no puede ofertar');
$err = null;
try { ofertarPrivada($O1, $privA, ['monto_oferta' => 'abc'], $autorO1); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null && str_contains($err, 'monto'), 'el monto es obligatorio y numérico');

seccion('No se puede ofertar en borrador ni cerrada');
$privB = (int) crearLicitacionPrivada($D, ['nombre' => 'Borrador B'], $autorD)['id'];
invitarOfertante($D, $privB, $O1, $autorD); // invitado antes de publicar
$err = null;
try { ofertarPrivada($O1, $privB, ['monto_oferta' => 100], $autorO1); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'no se puede ofertar en una privada en borrador');
$privC = (int) crearLicitacionPrivada($D, ['nombre' => 'Cerrada C'], $autorD)['id'];
publicarLicitacionPrivada($D, $privC);
invitarOfertante($D, $privC, $O1, $autorD);
cerrarLicitacionPrivada($D, $privC);
$err = null;
try { ofertarPrivada($O1, $privC, ['monto_oferta' => 100], $autorO1); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null && str_contains($err, 'publicada'), 'no se puede ofertar en una privada cerrada');

seccion('Aislamiento de ofertas (lo crítico)');
$recibidas = ofertasRecibidas($D, $privA);
$cuentasConOferta = array_column($recibidas, 'ofertante_account_id');
check(count($recibidas) === 2 && in_array($O1, $cuentasConOferta, true) && in_array($O2, $cuentasConOferta, true),
    'el demandante ve las dos ofertas de SU privada');
check(ofertasRecibidas($D2, $privA) === [], 'otra demandante NO ve las ofertas de una privada ajena');
check(ofertasRecibidas($O1, $privA) === [], 'un ofertante no puede leer las ofertas recibidas (no es dueño)');
$miO1 = ofertaDeLaCuenta($O1, $privA);
$miO2 = ofertaDeLaCuenta($O2, $privA);
check($miO1['monto_oferta'] === 8000000.0 && $miO2['monto_oferta'] === 7500000.0, 'cada ofertante lee SU propia oferta');
check($miO1['ofertante_account_id'] === $O1 && $miO2['ofertante_account_id'] === $O2 && $miO1 !== $miO2,
    'el ofertante A nunca obtiene la oferta del ofertante B');
check(ofertaDeLaCuenta($O3, $privA) === null, 'un ofertante sin oferta no ve ninguna');

seccion('Adjudicar (lado demandante)');
$err = null;
try { adjudicarLicitacionPrivada($D, $privA, $O3); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'no se puede adjudicar a quien no ofertó');
$p = adjudicarLicitacionPrivada($D, $privA, $O1);
check($p['estado_publicacion'] === 'adjudicada' && $p['adjudicada_account_id'] === $O1 && $p['adjudicada_at'] !== null, 'adjudicar fija estado adjudicada y la cuenta ganadora');
$err = null;
try { adjudicarLicitacionPrivada($D, $privA, $O2); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'ya adjudicada no se vuelve a adjudicar');

seccion('Estados de invitación y descarte');
check($estadoInv($privA, $O1) === 'ofertada', 'la invitación de la ganadora sigue en ofertada');
// Abrir la ficha de una invitación aún no vista la marca vista (O2 en otra privada publicada).
$privD = (int) crearLicitacionPrivada($D, ['nombre' => 'Obra D'], $autorD)['id'];
publicarLicitacionPrivada($D, $privD);
invitarOfertante($D, $privD, $O2, $autorD);
check($estadoInv($privD, $O2) === 'invitada', 'recién invitada está en invitada');
pagina('invitaciones_privadas.php', $oscar['id'], ['get' => ['id' => $privD]]);
check($estadoInv($privD, $O2) === 'vista', 'abrir la ficha marca vista');
descartarInvitacionOfertante($D, $privD, $O2);
check($estadoInv($privD, $O2) === 'descartada', 'el demandante descarta la invitación');
$err = null;
try { ofertarPrivada($O2, $privD, ['monto_oferta' => 100], $autorO2); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'una invitación descartada no puede ofertar');

seccion('Permisos por rol (desde el panel)');
$privE = (int) crearLicitacionPrivada($D, ['nombre' => 'Obra E'], $autorD)['id'];
publicarLicitacionPrivada($D, $privE);
invitarOfertante($D, $privE, $O1, $autorD);
$r = $post('invitaciones_privadas.php', $omar['id'], ['accion' => 'ofertar', 'licitacion_id' => $privE, 'monto_oferta' => 500]);
check(($r['flashes'][0]['tipo'] ?? '') === 'error' && $estadoInv($privE, $O1) !== 'ofertada', 'un miembro ofertante no puede enviar la oferta');
$r = $post('invitaciones_privadas.php', $ozzy['id'], ['accion' => 'ofertar', 'licitacion_id' => $privE, 'monto_oferta' => 500]);
check($estadoInv($privE, $O1) === 'ofertada', 'el admin ofertante sí envía la oferta desde el panel');
$r = $post('licitaciones_privadas.php', $mia['id'], ['accion' => 'adjudicar', 'licitacion_id' => $privE, 'ofertante_account_id' => $O1]);
check(($r['flashes'][0]['tipo'] ?? '') === 'error' && valor('SELECT estado_publicacion FROM licitaciones WHERE id = ?', [$privE]) === 'publicada',
    'un miembro demandante no puede adjudicar');
$r = $post('licitaciones_privadas.php', $dora['id'], ['accion' => 'adjudicar', 'licitacion_id' => $privE, 'ofertante_account_id' => $O1]);
check(valor('SELECT estado_publicacion FROM licitaciones WHERE id = ?', [$privE]) === 'adjudicada'
    && (int) valor('SELECT adjudicada_account_id FROM licitaciones WHERE id = ?', [$privE]) === $O1, 'el admin demandante adjudica desde el panel');

terminar();
