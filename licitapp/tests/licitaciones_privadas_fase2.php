<?php
/**
 * Licitaciones privadas Fase 2: ciclo de publicación (borrador → publicada → cerrada), invitaciones a cuentas
 * ofertantes, y VISIBILIDAD/AISLAMIENTO (lo más importante): una privada publicada la ve su dueña y las cuentas
 * invitadas; nunca una no invitada; nunca un borrador ajeno. Permisos: solo el admin demandante publica/invita/cierra.
 */

putenv('LICITACIONES_PRIVADAS_DIR=' . sys_get_temp_dir() . '/licitapp_tests_f2_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/licitaciones_privadas.php';
require_once __DIR__ . '/../config/licitaciones_repo.php';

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

/** ¿La cuenta $accountId ve la licitación $licId según el filtro centralizado? */
function visiblePara(?int $accountId, int $licId): bool
{
    [$vis, $p] = sqlVisibleLicitaciones($accountId);
    $s = getDB()->prepare("SELECT COUNT(*) FROM licitaciones l WHERE l.id = ? AND $vis");
    $s->execute([$licId, ...$p]);
    return (int) $s->fetchColumn() > 0;
}
$cuentaTipo = static function (string $nombre, string $tipo): int {
    getDB()->prepare('INSERT INTO accounts (nombre, tipo) VALUES (?, ?)')->execute([$nombre, $tipo]);
    return (int) getDB()->lastInsertId();
};

// Cuenta demandante D con admin y miembro; dos ofertantes (invitado / no invitado); una pública de ChileCompra.
$D = $cuentaTipo('Demandante', 'demandante');
$dora = crearUsuario($D, 'dora@dem.test', 'Dora', 'admin');
$mia = crearUsuario($D, 'mia@dem.test', 'Mía'); // miembro
$O1 = $cuentaTipo('Ofertante Uno', 'ofertante');
$ozzy = crearUsuario($O1, 'ozzy@of1.test', 'Ozzy', 'admin');
$O2 = $cuentaTipo('Ofertante Dos', 'ofertante');
$D2 = $cuentaTipo('Otra Demandante', 'demandante');
$autorDora = ['usuario_id' => $dora['id'], 'api_key_id' => null, 'origen' => 'panel'];

$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_nombre, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, texto_busqueda, huella, origen, fuente_ultima, ingested_at)
    VALUES ('777-7-LE26', 'Pública de prueba', 5, 'Publicada', 'MUNI', 'CLP', 1000000, NOW(), NOW() + INTERVAL 10 DAY, 'publica prueba', 'h', 'chilecompra', 'zip', NOW())")->execute();
$publicaId = (int) $db->lastInsertId();

$priv = crearLicitacionPrivada($D, ['nombre' => 'Obra privada', 'descripcion' => 'Invitación directa', 'monto_estimado' => 5000000], $autorDora);
$privId = (int) $priv['id'];

seccion('Ciclo de publicación');
check($priv['estado_publicacion'] === 'borrador', 'una privada nueva nace en borrador');
$p = publicarLicitacionPrivada($D, $privId);
check($p['estado_publicacion'] === 'publicada' && $p['publicada_at'] !== null, 'publicar la pasa a publicada y sella publicada_at');
$err = null;
try { publicarLicitacionPrivada($D, $privId); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'no se puede publicar algo que ya no está en borrador');

seccion('Visibilidad / aislamiento (lo crítico)');
check(visiblePara($D, $privId), 'la cuenta dueña ve su privada');
check(!visiblePara($O1, $privId), 'un ofertante NO invitado no ve la publicada');
check(!visiblePara($O2, $privId), 'otro ofertante no invitado tampoco');
check(visiblePara(null, $publicaId) && visiblePara($O1, $publicaId), 'las públicas siguen visibles para todos');

invitarOfertante($D, $privId, $O1, $autorDora);
check(visiblePara($O1, $privId), 'tras invitar, el ofertante invitado SÍ ve la publicada');
check(!visiblePara($O2, $privId), 'el ofertante no invitado sigue sin verla');
$fichaO1 = licitacionPrivadaParaViewer($O1, $privId);
check($fichaO1 !== null && !$fichaO1['es_duena'] && $fichaO1['invitacion_estado'] === 'invitada', 'el invitado abre la ficha como lector (no dueño)');
check(licitacionPrivadaParaViewer($O2, $privId) === null, 'el no invitado no obtiene la ficha');

seccion('Nadie ve borradores ajenos');
$borrador = crearLicitacionPrivada($D, ['nombre' => 'Borrador secreto'], $autorDora);
$borrId = (int) $borrador['id'];
invitarOfertante($D, $borrId, $O1, $autorDora); // invitado ANTES de publicar
check(visiblePara($D, $borrId), 'la dueña ve su propio borrador');
check(!visiblePara($O1, $borrId), 'un invitado NO ve un borrador (aún no publicado)');
check(licitacionPrivadaParaViewer($O1, $borrId) === null, 'ni obtiene su ficha mientras es borrador');
publicarLicitacionPrivada($D, $borrId);
check(visiblePara($O1, $borrId), 'al publicar, el invitado ya lo ve');

seccion('Invitaciones: reglas');
$err = null;
try { invitarOfertante($D, $privId, $O1, $autorDora); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null && str_contains($err, 'ya fue invitada'), 'no se puede invitar dos veces a la misma cuenta');
$err = null;
try { invitarOfertante($D, $privId, $D2, $autorDora); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null && str_contains($err, 'ofertantes'), 'solo se puede invitar a cuentas ofertantes (no a otra demandante)');
$err = null;
try { invitarOfertante($D, $privId, $D, $autorDora); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
check($err !== null, 'no se puede invitar a la propia cuenta');
$invitables = array_column(cuentasOfertantesInvitables($D, $privId), 'id');
check(!in_array($O1, $invitables, true) && in_array($O2, $invitables, true),
    'el ya invitado (O1) desaparece del selector; el ofertante libre (O2) sigue invitable');

seccion('Lista del lado ofertante');
$listaO1 = invitacionesParaOfertante($O1);
$codigos = array_column($listaO1, 'codigo');
check(in_array($priv['codigo'], $codigos, true) && in_array($borrador['codigo'], $codigos, true), 'el ofertante ve en su lista las dos privadas publicadas a las que fue invitado');
check(invitacionesParaOfertante($O2) === [], 'un ofertante sin invitaciones tiene la lista vacía');
// Abrir la ficha marca "vista".
pagina('invitaciones_privadas.php', $ozzy['id'], ['get' => ['id' => $privId]]);
check(valor('SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?', [$privId, $O1]) === 'vista',
    'abrir la ficha marca la invitación como vista');

seccion('Permisos: solo el admin demandante publica/invita/cierra');
$priv2 = crearLicitacionPrivada($D, ['nombre' => 'Para permisos'], $autorDora);
$priv2Id = (int) $priv2['id'];
$r = $post('licitaciones_privadas.php', $mia['id'], ['accion' => 'publicar', 'licitacion_id' => $priv2Id]);
check(($r['flashes'][0]['tipo'] ?? '') === 'error' && valor('SELECT estado_publicacion FROM licitaciones WHERE id = ?', [$priv2Id]) === 'borrador',
    'un miembro no puede publicar');
$r = $post('licitaciones_privadas.php', $dora['id'], ['accion' => 'publicar', 'licitacion_id' => $priv2Id]);
check(valor('SELECT estado_publicacion FROM licitaciones WHERE id = ?', [$priv2Id]) === 'publicada', 'el admin sí publica desde el panel');
$r = $post('licitaciones_privadas.php', $dora['id'], ['accion' => 'invitar', 'licitacion_id' => $priv2Id, 'ofertante_account_id' => $O2]);
check((int) valor('SELECT COUNT(*) FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?', [$priv2Id, $O2]) === 1,
    'el admin invita desde el panel');
$r = $post('licitaciones_privadas.php', $dora['id'], ['accion' => 'cerrar', 'licitacion_id' => $priv2Id]);
check(valor('SELECT estado_publicacion FROM licitaciones WHERE id = ?', [$priv2Id]) === 'cerrada'
    && (int) valor('SELECT codigo_estado FROM licitaciones WHERE id = ?', [$priv2Id]) === 6, 'el admin cierra y la licitación deja de estar activa');
check(visiblePara($O2, $priv2Id), 'la invitada sigue viendo la privada cerrada (solo lectura)');

terminar();
