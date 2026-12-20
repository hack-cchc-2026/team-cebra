<?php
/**
 * Bandeja única de Oportunidades: licitaciones y Compras Ágiles juntas (ordenadas por cierre, con su etiqueta),
 * estados equivalentes, contadores, filtros por tipo y el menú con un solo contador.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/vistas.php';
require_once __DIR__ . '/../config/oportunidades.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$perfil = cargarPerfil($cebra['id']);
$dia = static fn (float $dias): string => date('Y-m-d\TH:i:s', (int) (time() + $dias * 86400));

// Licitaciones abiertas: cierran en 2 y en 10 días.
getDB()->beginTransaction();
foreach ([['B-L1', 'Campaña de difusión radial', 2], ['B-L2', 'Producción de video institucional', 10]] as [$codigo, $nombre, $dias]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $dia($dias))['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/calcular_afinidad.php') . ' 2>&1');
// Compras Ágiles abiertas: cierran en 3 horas y en 5 días.
foreach ([['B-C1', 'Difusión de campaña en radio local', 0.125], ['B-C2', 'Diseño de afiches para campaña', 5]] as [$codigo, $nombre, $dias]) {
    $ca = ['codigo' => $codigo, 'nombre' => $nombre, 'estado' => 'publicada', 'convocatoria' => 1, 'organismo_nombre' => 'MUNICIPALIDAD DE PRUEBA',
        'region' => 'Región de Valparaíso', 'region_codigo' => 5, 'fecha_publicacion' => date('Y-m-d H:i:s', time() - 3600),
        'fecha_cierre' => date('Y-m-d H:i:s', (int) (time() + $dias * 86400)), 'moneda' => 'CLP', 'monto_disponible' => 2000000, 'monto_clp' => 2000000, 'total_ofertas' => 0];
    $id = guardarCompraAgil($ca)['id'];
    $r = afinidadCompraAgil($perfil, $ca, []);
    guardarOportunidadCa($cebra['id'], $id, $perfil, ['score' => 80, 'coincide_servicios' => true, 'descartada' => false] + $r, true);
}
$codigosEnOrden = static function (string $html): array {
    preg_match_all('/<span>(B-[LC]\d)<\/span>/', $html, $m);
    return $m[1];
};

seccion('Todas juntas');
$p = pagina('oportunidades.php', $ana['id']);
check($p['status'] === 200 && !preg_match('/(Warning|Notice|Fatal error)\b/', $p['cuerpo']), 'la bandeja carga sin avisos de PHP');
check($codigosEnOrden($p['cuerpo']) === ['B-C1', 'B-L1', 'B-C2', 'B-L2'], 'licitaciones y Compras Ágiles van juntas, la que cierra antes primero');
check(substr_count($p['cuerpo'], 'tipo-oportunidad tipo-ca') === 2 && substr_count($p['cuerpo'], 'tipo-oportunidad tipo-licitacion') === 2, 'cada tarjeta dice de qué tipo es');
check(str_contains($p['cuerpo'], 'Oportunidades, 4 por revisar') && !str_contains($p['cuerpo'], 'panel/compra_agil.php'), 'el menú tiene un solo ítem con el contador sumado (sin Compra Ágil aparte)');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['orden' => 'score']]);
check(count($codigosEnOrden($p['cuerpo'])) === 4, 'también se puede ordenar por afinidad');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['plazo' => '3']]);
check($codigosEnOrden($p['cuerpo']) === ['B-C1', 'B-L1'], '"Cierran en 3 días" filtra ambos tipos');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['q' => 'afiches']]);
check($codigosEnOrden($p['cuerpo']) === ['B-C2'], 'la búsqueda filtra ambos tipos');

seccion('Estados');
guardarDecisionCompraAgil($cebra['id'], 'B-C1', $ana['id'], 'interesa');
guardarDecision($cebra['id'], licitacionIdPorCodigo('B-L2'), $ana['id'], ['relevancia' => 'relevante']);
$p = pagina('oportunidades.php', $ana['id']);
check($codigosEnOrden($p['cuerpo']) === ['B-L1', 'B-C2'], 'lo marcado (cotizar, me sirve) sale de "Por revisar"');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['vista' => 'interesan']]);
check($codigosEnOrden($p['cuerpo']) === ['B-C1', 'B-L2'], 'y queda en "Me interesan", juntas');

seccion('Por tipo');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['tipo' => 'compra_agil']]);
check($codigosEnOrden($p['cuerpo']) === ['B-C2'] && str_contains($p['cuerpo'], 'name="llamado"') && str_contains($p['cuerpo'], 'Abiertas para ti'),
    'Compra Ágil: solo las suyas, con sus estados y filtros (región, llamado, compradores)');
$p = pagina('oportunidades.php', $ana['id'], ['get' => ['tipo' => 'licitaciones', 'vista' => 'relevantes']]);
check($codigosEnOrden($p['cuerpo']) === ['B-L2'] && !str_contains($p['cuerpo'], 'name="llamado"'), 'Licitaciones: sus estados (Me sirven) y sin filtros de Compra Ágil');
$p = pagina('compra_agil_ficha.php', $ana['id'], ['get' => ['codigo' => 'B-C2']]);
check($p['status'] === 200 && str_contains($p['cuerpo'], 'oportunidades.php?tipo=compra_agil'), 'la ficha de Compra Ágil vuelve a la bandeja');

terminar();
