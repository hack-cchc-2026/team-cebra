<?php
/** Persistencia, aislamiento entre cuentas y protección del seguimiento desde la ficha. */
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/inteligencia.php';
require_once __DIR__ . '/../config/competidores.php';
limpiarBase();

$a = crearCuentaConPerfil('Equipo A', perfilCebra())['id'];
$b = crearCuentaConPerfil('Equipo B', perfilCebra())['id'];
$u = crearUsuario($a, 'ana@example.test', 'Ana')['id'];
$equipo = crearUsuario($a, 'bea@example.test', 'Bea')['id'];
$ajeno = crearUsuario($b, 'cam@example.test', 'Cam')['id'];
$db = getDB();
$db->exec("INSERT INTO proveedores (rut, nombre) VALUES ('11111111-1', 'Agencia Alfa'), ('22222222-2', 'Agencia Beta'), ('33333333-3', 'Fuera del rubro')");
$ids = array_map('intval', $db->query('SELECT id FROM proveedores ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
[$alfa, $beta, $fuera] = $ids;
$db->beginTransaction();
guardarRegistro(registroDesdeApi(detalleApi('900-1-LE26', 'Campaña de publicidad', date('Y-m-d', strtotime('+7 days')) . 'T15:00:00')['Listado'][0]), 'api', date('Y-m-d H:i:s'));
$db->commit();
$licitacion = licitacionIdPorCodigo('900-1-LE26');
$db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 40)')->execute([$a, $licitacion]);
foreach ([$alfa, $beta] as $id) {
    $db->prepare('INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, total_adjudicado_clp) VALUES (?, ?, 1, 1, 1000000)')->execute([$licitacion, $id]);
}

seccion('Seguimiento por cuenta');
check(competidoresSeguidos($a) === [], 'cuenta nueva sin seguidos');
cambiarSeguimientoCompetidor($a, $alfa, true, $u);
$fecha = competidoresSeguidos($a)[$alfa] ?? null;
check($fecha !== null, 'seguir guarda proveedor y fecha');
cambiarSeguimientoCompetidor($a, $alfa, true, $equipo);
check(count(competidoresSeguidos($a)) === 1 && competidoresSeguidos($a)[$alfa] === $fecha, 'repetir seguir no duplica ni reinicia la fecha');
check((int) valor('SELECT creado_por FROM competidores_seguidos WHERE account_id = ?', [$a]) === $u, 'conserva autor original');
check(competidoresSeguidos($b) === [], 'otra cuenta no ve el seguimiento');
cambiarSeguimientoCompetidor($b, $alfa, true, $ajeno);
cambiarSeguimientoCompetidor($a, $alfa, false, $equipo);
check(competidoresSeguidos($a) === [] && isset(competidoresSeguidos($b)[$alfa]), 'un miembro puede quitar el seguimiento de su equipo sin afectar otro');
cambiarSeguimientoCompetidor($a, $alfa, false, $u);
check(competidoresSeguidos($a) === [], 'repetir dejar de seguir es seguro');
foreach ([[$a, $alfa, $ajeno], [$a, 999999, $u]] as [$cuenta, $proveedor, $usuario]) {
    $rechazada = false;
    try { cambiarSeguimientoCompetidor($cuenta, $proveedor, true, $usuario); } catch (InvalidArgumentException) { $rechazada = true; }
    check($rechazada, 'rechaza usuario ajeno o proveedor inexistente');
}
$db->prepare('UPDATE usuarios SET activo = 0 WHERE id = ?')->execute([$equipo]);
$rechazada = false;
try { cambiarSeguimientoCompetidor($a, $alfa, true, $equipo); } catch (InvalidArgumentException) { $rechazada = true; }
check($rechazada, 'rechaza usuario desactivado');

seccion('Lista de seguidos y filtros');
foreach ($ids as $id) { cambiarSeguimientoCompetidor($a, $id, true, $u); }
$f = ['seguidos' => '1'];
$lista = competidoresRubro($a, $f, 25, 0);
check($lista['total'] === 3 && count($lista['filas']) === 3, 'lista incluye todos los proveedores seguidos');
$porId = array_column($lista['filas'], null, 'id');
check($porId[$alfa]['ofertas'] === 1 && $porId[$alfa]['monto'] === 1000000.0, 'mantiene estadísticas del rubro');
check($porId[$fuera]['ofertas'] === 0 && $porId[$fuera]['monto'] === 0.0, 'seguido fuera del rubro permanece con actividad cero');
check(competidoresRubro($a, [], 25, 0)['total'] === 2, 'vista del rubro conserva sus resultados');
check(competidoresRubro($b, $f, 25, 0)['total'] === 1 && competidoresRubro($b, $f, 25, 0)['filas'][0]['ofertas'] === 0, 'no filtra actividad privada del mercado de otra cuenta');
check(competidoresRubro($a, $f + ['q' => 'Beta'], 25, 0)['total'] === 1, 'busca nombres entre seguidos');
check(competidoresRubro($a, $f + ['q' => '33333333'], 25, 0)['total'] === 1, 'busca RUT incluso sin actividad');
check(competidoresRubro($a, $f + ['region' => 'Región de Valparaíso'], 25, 0)['total'] === 2, 'región filtra actividad de los seguidos');
check(competidoresRubro($a, $f + ['tipo' => 'municipio'], 25, 0)['total'] === 2, 'tipo de comprador filtra actividad de los seguidos');
check(competidoresRubro($a, $f + ['orden' => 'tasa'], 25, 0)['total'] === 0, 'orden de tasa respeta mínimo de tres ofertas');
$p1 = competidoresRubro($a, $f, 1, 0); $p2 = competidoresRubro($a, $f, 1, 1);
check($p1['total'] === 3 && count($p1['filas']) === 1 && $p1['filas'][0]['id'] !== $p2['filas'][0]['id'], 'paginación estable incluso con montos empatados');

seccion('Peticiones de la ficha');
$peticion = static function (array $r): string {
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel_competidores.php') . ' ' . escapeshellarg(json_encode($r)));
};
cambiarSeguimientoCompetidor($a, $alfa, false, $u);
$base = ['usuario' => $u, 'get' => ['id' => $alfa]];
$post = ['accion' => 'seguir', '_csrf' => 'csrf-solo-pruebas'];
$html = $peticion($base + ['post' => $post]);
check(!isset(competidoresSeguidos($a)[$alfa]) && str_contains($html, 'Seguir competidor'), 'GET muestra el botón y nunca escribe');
$html = $peticion($base + ['metodo' => 'POST', 'post' => ['accion' => 'seguir']]);
check(str_contains($html, 'ESTADO_HTTP:419') && !isset(competidoresSeguidos($a)[$alfa]), 'POST sin CSRF rechazado');
$peticion(['get' => ['id' => $alfa], 'metodo' => 'POST', 'post' => $post]);
check(!isset(competidoresSeguidos($a)[$alfa]), 'sin sesión no se puede seguir');
$peticion($base + ['metodo' => 'POST', 'post' => ['accion' => 'otra', '_csrf' => 'csrf-solo-pruebas']]);
check(!isset(competidoresSeguidos($a)[$alfa]), 'acción desconocida no cambia estado');
cambiarSeguimientoCompetidor($b, $alfa, false, $ajeno);
$peticion($base + ['metodo' => 'POST', 'post' => $post + ['account_id' => $b]]);
check(isset(competidoresSeguidos($a)[$alfa]) && !isset(competidoresSeguidos($b)[$alfa]), 'la cuenta proviene de sesión e ignora account_id enviado');
$html = $peticion($base);
check(str_contains($html, 'Dejar de seguir') && str_contains($html, 'Siguiendo'), 'al recargar persiste el estado y ofrece quitarlo');
$html = $peticion(['usuario' => $u, 'pagina' => 'lista', 'get' => ['seguidos' => '1', 'q' => 'Alfa']]);
check(str_contains($html, 'Agencia Alfa') && str_contains($html, 'name="seguidos" value="1"') && str_contains($html, 'href="?seguidos=1"'), 'la lista conserva Seguidos al filtrar y limpiar filtros');
$peticion($base + ['metodo' => 'POST', 'post' => ['accion' => 'dejar_seguir', '_csrf' => 'csrf-solo-pruebas']]);
check(!isset(competidoresSeguidos($a)[$alfa]), 'dejar de seguir desde la ficha elimina solo ese seguimiento');
$html = $peticion(['usuario' => $u, 'get' => ['id' => 999999]]);
check(str_contains($html, 'ESTADO_HTTP:404'), 'proveedor inexistente mantiene respuesta 404');

seccion('Orden de participaciones en la ficha');
foreach ([['900-2-LE26', '-1 day', 9000000, 0], ['900-3-LE26', '-14 days', 2000000, 1]] as [$codigo, $fecha, $monto, $gano]) {
    $db->beginTransaction();
    guardarRegistro(registroDesdeApi(detalleApi($codigo, 'Campaña de prueba', date('Y-m-d', strtotime('+7 days')) . 'T15:00:00',
        ['Fechas' => ['FechaPublicacion' => date('Y-m-d', strtotime($fecha)) . 'T09:00:00']])['Listado'][0]), 'api', date('Y-m-d H:i:s'));
    $db->commit();
    $lid = licitacionIdPorCodigo($codigo);
    $db->prepare('INSERT INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES (?, ?, 40)')->execute([$a, $lid]);
    $db->prepare('INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, total_ofertado_clp) VALUES (?, ?, 1, ?, ?)')->execute([$lid, $alfa, $gano, $monto]);
}
$codigos = static fn (string $orden): array => array_column(fichaCompetidor($a, $alfa, $orden)['participaciones'], 'codigo_externo');
check($codigos('recientes') === ['900-1-LE26', '900-2-LE26', '900-3-LE26'], 'ordena todas las participaciones por fecha');
check($codigos('monto') === ['900-2-LE26', '900-3-LE26', '900-1-LE26'], 'mayor oferta ordena por monto, con desconocidos al final');
check($codigos('ganadas') === ['900-1-LE26', '900-3-LE26', '900-2-LE26'], 'ganadas primero prioriza adjudicaciones');
check($codigos('orden-invalido') === $codigos('recientes') && fichaCompetidor($b, $alfa, 'monto')['participaciones'] === [], 'orden desconocido usa fecha y conserva separación entre cuentas');
$html = $peticion(['usuario' => $u, 'get' => ['id' => $alfa, 'orden' => 'monto']]);
check(str_contains($html, 'value="monto" selected') && str_contains($html, 'id=' . $alfa . '&amp;orden=monto'), 'selector conserva el orden elegido también al seguir');
terminar();
