<?php
/**
 * Seguimiento: pasos de preparación, responsable, efecto de postular/volver atrás, tablero por etapas,
 * avisos según el estado oficial, métricas del pipeline, radar de cierres e historial legible.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/seguimiento.php';

limpiarBase();

$dia = static fn (int $dias, string $hora = '15:00:00'): string => date('Y-m-d', strtotime("$dias days")) . 'T' . $hora;
getDB()->beginTransaction();
foreach ([
    ['S-1', 'Campaña de verano', $dia(2), []],
    ['S-2', 'Sitio web municipal', $dia(20), ['MontoEstimado' => 5000000]],
    ['S-3', 'Video institucional', $dia(-3), []],
    ['S-4', 'Material gráfico', $dia(-40), ['CodigoEstado' => 8, 'Estado' => 'Adjudicada', 'MontoEstimado' => 30000000]],
    ['S-5', 'Plan de medios', $dia(-40), ['CodigoEstado' => 8, 'Estado' => 'Adjudicada', 'MontoEstimado' => 10000000]],
    ['S-6', 'Diseño de marca', $dia(-40), ['CodigoEstado' => 7, 'Estado' => 'Desierta']],
] as [$codigo, $nombre, $cierre, $extra]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $cierre, $extra)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$intruso = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe');
$id = static fn (string $codigo): int => licitacionIdPorCodigo($codigo);

seccion('Pasos de preparación y responsable');
$d = guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['seguimiento' => 'preparando', 'preparacion' => ['tecnica', 'inventado', 'bases', 'bases']]);
check(pasosPreparacion($d['preparacion']) === ['bases', 'tecnica'], 'guarda solo pasos válidos, sin repetir y en orden');
$d = guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['responsable_id' => $beto['id']]);
check((int) $d['responsable_id'] === $beto['id'], 'asigna un responsable del equipo');
$lanzo = false;
try {
    guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['responsable_id' => $intruso['id']]);
} catch (InvalidArgumentException) {
    $lanzo = true;
}
check($lanzo && (int) decisionDe($cebra['id'], $id('S-1'))['responsable_id'] === $beto['id'], 'rechaza un responsable de otra empresa');
check(guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['responsable_id' => ''])['responsable_id'] === null, 'vacío deja sin responsable');
guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['responsable_id' => $beto['id']]);

seccion('Postular y volver atrás');
$d = guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['seguimiento' => 'postulada']);
check(pasosPreparacion($d['preparacion']) === ['bases', 'tecnica', 'envio'], 'postular marca “ingresar la oferta”');
$d = guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['seguimiento' => 'preparando']);
check(pasosPreparacion($d['preparacion']) === ['bases', 'tecnica'], 'volver a preparar la desmarca y conserva el resto');
$d = guardarDecision($cebra['id'], $id('S-1'), $ana['id'], ['nota' => 'Pedir certificado']);
check(pasosPreparacion($d['preparacion']) === ['bases', 'tecnica'], 'otros cambios no tocan los pasos');

seccion('Tablero');
guardarDecision($cebra['id'], $id('S-2'), $ana['id'], ['seguimiento' => 'interesa']);
guardarDecision($cebra['id'], $id('S-3'), $ana['id'], ['seguimiento' => 'interesa']);
guardarDecision($cebra['id'], $id('S-4'), $ana['id'], ['seguimiento' => 'postulada']);
guardarDecision($cebra['id'], $id('S-5'), $ana['id'], ['seguimiento' => 'ganada']);
guardarDecision($cebra['id'], $id('S-6'), $ana['id'], ['seguimiento' => 'postulada']);
guardarDecision($otra['id'], $id('S-2'), $intruso['id'], ['seguimiento' => 'ganada']);
$t = tableroSeguimiento($cebra['id']);
$codigos = static fn (string $etapa): array => array_column($t['columnas'][$etapa], 'codigo');
check($codigos('interesa') === ['S-3', 'S-2'] && $codigos('preparando') === ['S-1'] && $codigos('ganada') === ['S-5'],
    'tarjetas por etapa, la que cierra antes primero');
check($codigos('perdida') === [] && !in_array('S-2', $codigos('ganada'), true), 'solo muestra las decisiones de la empresa');
$s1 = $t['columnas']['preparando'][0];
check($s1['responsable'] === 'Beto Rojas' && $s1['preparacion'] === ['bases', 'tecnica'] && $s1['nota'] === 'Pedir certificado', 'la tarjeta trae responsable, pasos y nota');
check($s1['dias'] === 2 && $s1['ventana'] !== null && $s1['ventana'] >= 0 && $s1['ventana'] <= 100, 'días para el cierre y avance del plazo');
check($s1['etapa_desde'] !== null && $s1['movida_por'] === 'Ana Pérez', 'sabe desde cuándo está en la etapa y quién la movió');

seccion('Avisos según el estado oficial');
$porCodigo = array_column(array_merge(...array_values($t['columnas'])), 'aviso', 'codigo');
check(($porCodigo['S-3']['tipo'] ?? null) === 'cerro', 'cerró sin postular → pide archivar o confirmar');
check(($porCodigo['S-4']['tipo'] ?? null) === 'resultado' && isset($porCodigo['S-4']['acciones']['ganada'], $porCodigo['S-4']['acciones']['perdida']),
    'postulada y adjudicada → pide registrar el resultado');
check(($porCodigo['S-6']['tipo'] ?? null) === 'desierta', 'postulada y desierta → ofrece archivar');
check($porCodigo['S-1'] === null && $porCodigo['S-2'] === null, 'sin aviso cuando no hay nada que hacer');

seccion('Métricas y radar');
$m = $t['metricas'];
check($m['total'] === 6 && $m['por_etapa']['interesa']['n'] === 2, 'conteo por etapa');
check($m['en_juego']['n'] === 4 && $m['en_juego']['valor'] === 20000000.0 + 5000000 + 30000000 + 20000000,
    'en juego: abiertas en evaluación o preparación, y todo lo postulado');
check($m['cierran_semana']['n'] === 1 && $m['cierran_semana']['proxima']['codigo'] === 'S-1', 'cierran en 7 días y cuál es la próxima');
check($m['tasa'] === 100 && $m['ganado']['valor'] === 10000000.0 && $m['resueltas'] === 1, 'tasa de adjudicación y monto ganado');
check($m['embudo'] === ['seguidas' => 6, 'preparadas' => 4, 'postuladas' => 3, 'ganadas' => 1], 'embudo: cuántas llegaron a cada etapa');
check(fraseEmbudo($m) === 'De 6 licitaciones seguidas, 3 llegaron a postularse y ganaste 1.', 'frase del embudo');
check(array_column($t['radar'][2], 'codigo') === ['S-1'] && $t['radar'][3] === [] && count($t['radar']) === DIAS_RADAR,
    'radar: cierres de los próximos 14 días por día');
check(!in_array('S-2', array_merge(...array_map(static fn ($d) => array_column($d, 'codigo'), $t['radar'])), true), 'lo que cierra en 20 días no entra al radar');
check(fraseEmbudo(metricasPipeline(array_fill_keys(ETAPAS_TABLERO, []))) === 'Aún no sigues licitaciones. Marca “Interesa” en una oportunidad para empezar.', 'tablero vacío');

seccion('Historial legible');
$historial = historialDecision($cebra['id'], $id('S-1'));
$textos = array_map(static fn (array $h): string => textoCambioDecision($h, usuariosDeCuenta($cebra['id'])), $historial);
check(in_array('Responsable → Beto Rojas', $textos, true), 'responsable con nombre');
check(in_array('Preparación de la oferta → 3 de 7 pasos', $textos, true), 'pasos como avance');
check(in_array('Estado → Preparando oferta', $textos, true), 'estado con su nombre');

seccion('Muchos resultados');
getDB()->beginTransaction();
for ($i = 1; $i <= 12; $i++) {
    guardarRegistro(registroDesdeApi(detalleApi("R-$i", "Resultado $i", $dia(-30), ['CodigoEstado' => 8, 'Estado' => 'Adjudicada', 'MontoEstimado' => 1000000])['Listado'][0]),
        'api', date('Y-m-d H:i:s'));
}
getDB()->commit();
for ($i = 1; $i <= 12; $i++) {
    guardarDecision($cebra['id'], $id("R-$i"), $ana['id'], ['seguimiento' => $i <= 10 ? 'ganada' : 'perdida']);
}
$t = tableroSeguimiento($cebra['id']);
check(count($t['columnas']['ganada']) === LIMITE_RESULTADOS && !in_array('S-5', array_column($t['columnas']['ganada'], 'codigo'), true),
    'el tablero trae solo las ganadas más recientes');
check(count($t['columnas']['perdida']) === 2 && count($t['columnas']['interesa']) === 2, 'lo que está en curso no se recorta');
check($t['totales']['ganada'] === ['n' => 11, 'valor' => 10000000.0 + 10 * 1000000] && $t['totales']['perdida']['n'] === 2, 'totales de toda la historia');
check($t['metricas']['tasa'] === 85 && $t['metricas']['ganado']['n'] === 11 && $t['metricas']['ganado']['valor'] === 20000000.0,
    'tasa y monto ganado usan los totales, no solo lo que se ve');
check($t['metricas']['por_etapa']['ganada']['n'] === 11 && $t['metricas']['total'] === 18, 'conteos por etapa con los totales');
$h = historialResultados($cebra['id'], [], 5, 10);
check($h['total'] === 13 && count($h['filas']) === 3, 'historial completo y paginado');
check(historialResultados($cebra['id'], ['resultado' => 'perdida'], 25, 0)['total'] === 2, 'historial por resultado');
check(historialResultados($cebra['id'], ['q' => 'Resultado 1'], 25, 0)['total'] === 4, 'historial por texto (1, 10, 11 y 12)');
check(historialResultados($cebra['id'], ['anio' => (int) date('Y') - 1], 25, 0)['total'] === 0 && aniosResultados($cebra['id']) === [(int) date('Y')],
    'historial por año');
check(historialResultados($otra['id'], [], 25, 0)['total'] === 1, 'el historial es de cada empresa');
check(celdaCsv('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")" && celdaCsv('@SUMA') === "'@SUMA" && celdaCsv('Plan de medios') === 'Plan de medios',
    'el CSV no deja fórmulas ejecutables');

terminar();
