<?php
/**
 * Cuentas objetivo: puntaje (y nivel interno) de cada comprador, cuentas objetivo (alta, responsable, objetivo,
 * archivo y reactivación), tareas, ventana de silencio con licitaciones en curso, sugerencias, línea de
 * tiempo, agenda, señales (contratos por vencer y manuales, conversión en oportunidad), agenda diaria en las
 * alertas (Chat simulado, correo por transporte log) y aislamiento entre empresas.
 */

putenv('APP_ENCRYPTION_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('APP_URL=https://app.licitapp.test');
putenv('MAIL_TRANSPORT=log');
putenv('MAIL_LOG_DIR=' . sys_get_temp_dir() . '/licitapp_tests_abm_' . getmypid());
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/ingesta_zip.php';
require_once __DIR__ . '/../config/alertas.php';

limpiarBase();

const CAB_ABM = ['CodigoExterno', 'Nombre', 'CodigoEstado', 'Estado', 'CodigoOrganismo', 'NombreOrganismo', 'sector', 'RegionUnidad', 'Tipo',
    'CodigoMoneda', 'FechaPublicacion', 'FechaCierre', 'FechaAdjudicacion', 'NumeroOferentes', 'TiempoDuracionContrato',
    'UnidadTiempoDuracionContrato', 'Correlativo', 'Nombre producto genérico', 'Cantidad', 'RutProveedor', 'NombreProveedor',
    'RazonSocialProveedor', 'Monto Estimado Adjudicado', 'Estado Oferta', 'Moneda de la Oferta', 'Valor Total Ofertado', 'MontoLineaAdjudica',
    'Oferta seleccionada'];

function zipAbm(array $filas): string
{
    $csv = fopen('php://temp', 'w+');
    fputcsv($csv, CAB_ABM, ';', '"', '');
    foreach ($filas as $f) {
        fputcsv($csv, array_values(array_merge(array_fill_keys(CAB_ABM, 'NA'), $f)), ';', '"', '');
    }
    rewind($csv);
    $ruta = tempnam(sys_get_temp_dir(), 'licitapp_abm_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('lic.csv', mb_convert_encoding(stream_get_contents($csv), 'Windows-1252', 'UTF-8'));
    $zip->close();
    return $ruta;
}

$dia = static fn (string $intervalo): string => date('Y-m-d', strtotime($intervalo));
$org = static fn (string $codigo, string $nombre, string $sector): array => ['CodigoOrganismo' => $codigo, 'NombreOrganismo' => $nombre,
    'sector' => $sector, 'RegionUnidad' => 'Región de Valparaíso', 'Tipo' => 'LE', 'CodigoMoneda' => 'CLP', 'NumeroOferentes' => '2',
    'Correlativo' => '1', 'Nombre producto genérico' => 'SERVICIO', 'Cantidad' => '1'];
$muni = $org('7000', 'MUNICIPALIDAD DE PRUEBA', 'Municipalidades');
$hosp = $org('8000', 'HOSPITAL REGIONAL', 'Salud');
$uni = $org('9000', 'UNIVERSIDAD DE PRUEBA', 'Gob. Central, Universidades');
$sss = $org('9500', 'SERVICIO DE SALUD DEL SUR', 'Salud');
$adj = static fn (string $codigo, string $nombre, array $o, string $adjudicada, string $meses, string $monto): array => [
    'CodigoExterno' => $codigo, 'Nombre' => $nombre, 'CodigoEstado' => '8', 'Estado' => 'Adjudicada',
    'FechaPublicacion' => date('Y-m-d', strtotime("$adjudicada -40 days")), 'FechaCierre' => date('Y-m-d', strtotime("$adjudicada -20 days")),
    'FechaAdjudicacion' => $adjudicada, 'TiempoDuracionContrato' => $meses, 'UnidadTiempoDuracionContrato' => '4', 'Monto Estimado Adjudicado' => $monto,
] + $o;
$enCurso = static fn (string $codigo, string $nombre, array $o, string $estado, string $cierre): array => [
    'CodigoExterno' => $codigo, 'Nombre' => $nombre, 'CodigoEstado' => $estado, 'Estado' => $estado === '5' ? 'Publicada' : 'Cerrada',
    'FechaPublicacion' => date('Y-m-d', strtotime("$cierre -15 days")), 'FechaCierre' => $cierre,
] + $o;
$oferta = static fn (string $rut, string $nombre, string $valor, bool $gana): array => ['RutProveedor' => $rut, 'NombreProveedor' => $nombre,
    'RazonSocialProveedor' => "$nombre LIMITADA", 'Estado Oferta' => 'Aceptada', 'Moneda de la Oferta' => 'Peso Chileno', 'Valor Total Ofertado' => $valor,
    'MontoLineaAdjudica' => $gana ? $valor : '0', 'Oferta seleccionada' => $gana ? 'Seleccionada' : 'No Seleccionada'];

$zip = zipAbm([
    $adj('910-1-LE24', 'Campaña comunicacional anual', $muni, $dia('-22 months'), '24', '8000000') + $oferta('77.666.666-1', 'AGENCIA UNO', '8000000', true),
    $adj('910-1-LE24', 'Campaña comunicacional anual', $muni, $dia('-22 months'), '24', '8000000') + $oferta('76.000.001-3', 'MEDIOS DOS', '9000000', false),
    $enCurso('910-2-LE26', 'Servicio de difusión radial', $muni, '5', $dia('+10 days')),
    $adj('910-3-LE25', 'Video institucional y campaña', $hosp, $dia('-8 months'), '12', '15000000') + $oferta('76.000.001-3', 'MEDIOS DOS', '15000000', true),
    $adj('910-3-LE25', 'Video institucional y campaña', $hosp, $dia('-8 months'), '12', '15000000') + $oferta('77.666.666-1', 'AGENCIA UNO', '16000000', false),
    $enCurso('910-4-LE25', 'Campaña de difusión de salud', $hosp, '6', $dia('-200 days')),
    $enCurso('910-5-LE26', 'Diseño gráfico para campaña de admisión', $uni, '6', $dia('-20 days')),
    $adj('910-6-LE26', 'Plan de medios y publicidad', $uni, $dia('-3 months'), '6', '3000000') + $oferta('77.666.666-1', 'AGENCIA UNO', '3000000', true),
    $enCurso('910-7-LE26', 'Compra de neumáticos', $sss, '5', $dia('+12 days')),
]);
ingestarMes('2025-03', ['archivo' => $zip]);
@unlink($zip);

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe');
calcularMercadoCuenta($cebra['id']);
calcularMercadoCuenta($otra['id']);

$lanza = static function (callable $f): bool {
    try {
        $f();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
};

seccion('Puntaje de cuenta');
check(rangoPercentil([1.0, 2.0, 3.0, 4.0], 4.0) === 0.875 && rangoPercentil([5.0, 5.0], 5.0) === 0.5 && rangoPercentil([], 3.0) === 0.0, 'rango percentil con empates');
$p = puntajeCuentas($cebra['id']);
check(array_keys($p) !== [] && !array_diff(array_keys($p), ['7000', '8000', '9000']) && count($p) === 3, 'un puntaje por comprador del mercado (no el de neumáticos)');
check(array_sum(array_column($p['7000']['desglose'], 'puntos')) === $p['7000']['puntaje'] && $p['7000']['puntaje'] <= 100
    && array_sum(array_column($p['7000']['desglose'], 'max')) === 100, 'el puntaje es la suma explicada de seis factores (máximo 100)');
check($p['7000']['desglose']['intencion']['puntos'] === 25 && $p['7000']['desglose']['intencion']['por_vencer'] === 1 && $p['7000']['desglose']['intencion']['abiertas'] === 1,
    'intención: contrato por vencer y licitación abierta');
check($p['8000']['desglose']['calidad']['desiertas_pct'] === 0 && $p['8000']['desglose']['billetera']['percentil'] > $p['7000']['desglose']['billetera']['percentil'],
    'billetera relativa al resto de los compradores');
$puntajes = array_column($p, 'puntaje');
check(array_column($p, 'posicion') === [1, 2, 3] && array_column($p, 'nivel_sugerido') === [1, 1, 1] && $puntajes === ordenDescendente($puntajes),
    'ordenados de mayor a menor, con nivel sugerido');
check($p['7000']['relacion'] === null && $p['7000']['desglose']['relacion']['puntos'] === 0, 'sin RUT no hay relación propia');

seccion('Cuentas objetivo');
$c7 = guardarCuenta($cebra['id'], '7000', ['nivel' => 1, 'responsable_id' => $ana['id'], 'objetivo' => 'Ganar la próxima campaña'], $ana['id']);
check($c7['activa'] && $c7['nivel'] === 1 && $c7['responsable'] === 'Ana Pérez' && $c7['organismo_nombre'] === 'MUNICIPALIDAD DE PRUEBA', 'alta con nivel, responsable y objetivo');
check($lanza(fn () => guardarCuenta($cebra['id'], '8000', ['nivel' => 4])), 'el nivel debe ser 1, 2 o 3');
check($lanza(fn () => guardarCuenta($cebra['id'], '8000', ['responsable_id' => $zoe['id']])), 'el responsable debe ser del mismo equipo');
check($lanza(fn () => guardarCuenta($cebra['id'], 'NO-EXISTE', [])), 'solo organismos del índice');
$c7 = guardarCuenta($cebra['id'], '7000', ['meta_monto' => '$ 12.000.000', 'responsable_id' => '']);
check($c7['meta_monto'] === 12000000.0 && $c7['responsable_id'] === null && $c7['objetivo'] === 'Ganar la próxima campaña' && $c7['nivel'] === 1,
    'actualiza solo lo que viene (meta en pesos, sin responsable)');
check($c7['etapa'] === 'identificada' && $c7['etapa_desde'] === null, 'una cuenta nueva parte como identificada');
$c7 = guardarCuenta($cebra['id'], '7000', ['etapa' => 'relacion']);
check($c7['etapa'] === 'relacion' && $c7['etapa_desde'] !== null && $c7['nivel'] === 1, 'cambia de etapa y registra desde cuándo, sin tocar el nivel');
getDB()->prepare('UPDATE cuentas_objetivo SET etapa_desde = ? WHERE id = ?')->execute(['2026-01-01 00:00:00', $c7['id']]);
check(guardarCuenta($cebra['id'], '7000', ['etapa' => 'relacion'])['etapa_desde'] === '2026-01-01 00:00:00', 'la misma etapa no reinicia la fecha');
check($lanza(fn () => guardarCuenta($cebra['id'], '7000', ['etapa' => 'ganada'])), 'solo etapas conocidas');
$hist = getDB()->prepare("SELECT antes, despues, usuario_id FROM cuentas_historial WHERE cuenta_id = ? AND campo = 'etapa' ORDER BY id");
$hist->execute([$c7['id']]);
check($hist->fetchAll() === [['antes' => 'identificada', 'despues' => 'relacion', 'usuario_id' => null]], 'el cambio de etapa queda en el historial (repetir la misma etapa no suma)');
guardarCuenta($cebra['id'], '7000', ['etapa' => 'contacto'], $ana['id']);
$ev = array_values(array_filter(planCuenta($cebra['id'], '7000')['linea_tiempo'], static fn (array $e): bool => $e['tipo'] === 'etapa'));
check(count($ev) === 2 && $ev[0]['titulo'] === 'Pasó a Primer contacto' && str_contains($ev[0]['detalle'], 'Desde En relación') && str_contains($ev[0]['detalle'], 'Ana Pérez'),
    'la línea de tiempo del plan muestra los cambios de etapa, de dónde venía y quién la movió');
guardarCuenta($cebra['id'], '7000', ['etapa' => 'relacion']);
$c8 = guardarCuenta($cebra['id'], '8000', ['nivel' => 2]);
$c9 = guardarCuenta($cebra['id'], '9000', []);
check($c9['nivel'] === 2, 'sin nivel, entra como nivel 2');
check(nivelesPorOrganismo($cebra['id']) === ['7000' => 1, '8000' => 2, '9000' => 2] && nivelesPorOrganismo($otra['id']) === [], 'niveles por organismo, por empresa');
check(array_column(cuentasSugeridas($cebra['id'], $p), 'codigo') === [] && archivarCuenta($cebra['id'], '9000'), 'sugeridas excluye las ya elegidas; se puede archivar');
check(array_column(cuentasSugeridas($cebra['id'], $p), 'codigo') === ['9000'] && array_column(cuentasSugeridas($cebra['id'], $p, ['tipo' => 'salud']), 'codigo') === [],
    'una cuenta archivada vuelve a las sugeridas; filtro por tipo');
check(count(cuentasObjetivo($cebra['id'])) === 2, 'la archivada no aparece en la lista');

seccion('Ventana de silencio');
$s = ventanasSilencio($cebra['id'], ['7000', '8000', '9000', '9500']);
check(array_column($s['7000'] ?? [], 'codigo_externo') === ['910-2-LE26'] && $s['7000'][0]['abierta'], 'licitación del rubro abierta: silencio');
check(array_column($s['9000'] ?? [], 'codigo_externo') === ['910-5-LE26'] && !$s['9000'][0]['abierta'], 'cerrada hace 20 días (en evaluación): silencio');
check(!isset($s['8000']), 'cerrada hace más de ' . DIAS_MAX_EVALUACION . ' días sin resultado: dato desactualizado, sin silencio');
check(!isset($s['9500']), 'licitación de otro rubro que no sigues: sin silencio');
require_once __DIR__ . '/../config/decisiones.php';
$neum = licitacionIdPorCodigo('910-7-LE26');
guardarDecision($cebra['id'], $neum, $ana['id'], ['seguimiento' => 'interesa']);
check(array_column(ventanasSilencio($cebra['id'], ['9500'])['9500'] ?? [], 'codigo_externo') === ['910-7-LE26'], 'una licitación que sigues impone silencio aunque no sea de tu rubro');
guardarDecision($cebra['id'], $neum, $ana['id'], ['seguimiento' => 'descartada']);
check(ventanasSilencio($cebra['id'], ['9500']) === [], 'si la descartas, deja de contar');
guardarDecision($cebra['id'], licitacionIdPorCodigo('910-5-LE26'), $ana['id'], ['relevancia' => 'no_relevante']);
check(ventanasSilencio($cebra['id'], ['9000']) === [], 'tampoco si la marcaste como no relevante');
check(ventanasSilencio($otra['id'], ['7000'])['7000'][0]['codigo_externo'] === '910-2-LE26' && ventanasSilencio($otra['id'], ['9000'])['9000'][0]['codigo_externo'] === '910-5-LE26',
    'las decisiones de una empresa no cambian el silencio de otra');
check(silencioLicitacion($cebra['id'], ['organismo_codigo' => '7000', 'codigo_externo' => '910-2-LE26'])['codigo_externo'] === '910-2-LE26'
    && silencioLicitacion($cebra['id'], ['organismo_codigo' => '7000', 'codigo_externo' => '910-1-LE24']) === null, 'silencio de una licitación concreta (para su ficha)');

seccion('Tareas');
$autorAna = autorUsuario($ana['id']);
$lobby = crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'tipo' => 'lobby', 'titulo' => 'Pedir audiencia por Ley del Lobby', 'contacto' => '1',
    'fecha' => $dia('+20 days'), 'responsable_id' => $beto['id']], $autorAna);
check($lobby['contacto'] && $lobby['estado'] === 'pendiente' && $lobby['responsable_id'] === $beto['id'] && $lobby['cuenta_id'] === $c7['id'], 'tarea de contacto planificada');
$error = '';
try {
    actualizarTarea($cebra['id'], $lobby['id'], ['estado' => 'hecha'], $autorAna);
} catch (InvalidArgumentException $e) {
    $error = $e->getMessage();
}
check(str_contains($error, '910-2-LE26') && str_contains($error, 'foro') && tareaPorId($cebra['id'], $lobby['id'])['estado'] === 'pendiente',
    'durante el silencio, una tarea de contacto no se puede marcar como hecha');
check($lanza(fn () => crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'titulo' => 'Reunión', 'contacto' => '1', 'hecha' => '1'], $autorAna)), 'ni registrarse directamente como hecha');
$inv = crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'tipo' => 'investigar', 'titulo' => 'Investigar la cuenta', 'hecha' => '1', 'resultado' => 'Compra difusión cada marzo'], $autorAna);
check($inv['estado'] === 'hecha' && $inv['fecha'] === date('Y-m-d') && $inv['cerrada_at'] !== null && $inv['resultado'] === 'Compra difusión cada marzo',
    'las tareas sin contacto sí se registran en silencio');
check($lanza(fn () => crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'titulo' => ' '], $autorAna))
    && $lanza(fn () => crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'titulo' => 'x', 'fecha' => '2026-02-30'], $autorAna)), 'valida título y fecha');
$lobby8 = crearTarea($cebra['id'], ['cuenta_id' => $c8['id'], 'tipo' => 'lobby', 'titulo' => 'Audiencia con el director', 'contacto' => '1'], $autorAna);
$lobby8 = actualizarTarea($cebra['id'], $lobby8['id'], ['estado' => 'hecha', 'resultado' => 'Audiencia con el director'], $autorAna);
check($lobby8['estado'] === 'hecha' && $lobby8['cerrada_at'] !== null && (int) $lobby8['cerrada_por'] === $ana['id'], 'sin licitación en curso, el contacto se registra (y quién la cerró)');
check($lobby8['paso_a_contacto'] && cuentaPorId($cebra['id'], $c8['id'])['etapa'] === 'contacto', 'el primer contacto hecho pasa la cuenta de Identificada a Primer contacto');
check(!marcarPrimerContacto($cebra['id'], cuentaPorId($cebra['id'], $c8['id'])) && !marcarPrimerContacto($cebra['id'], cuentaPorId($cebra['id'], $c7['id'])),
    'en otras etapas no la mueve (ni la devuelve)');
check(!$inv['paso_a_contacto'], 'una tarea sin contacto no cuenta como primer contacto');
$lobby8 = actualizarTarea($cebra['id'], $lobby8['id'], ['estado' => 'pendiente', 'fecha' => $dia('+5 days')], $autorAna);
check($lobby8['estado'] === 'pendiente' && $lobby8['cerrada_at'] === null && $lobby8['fecha'] === $dia('+5 days'), 'se puede reabrir y reprogramar');
$general = crearTarea($cebra['id'], ['titulo' => 'Renovar el certificado de vigencia'], $autorAna);
check($general['cuenta_id'] === null && $general['licitacion_id'] === null && $general['responsable_id'] === $ana['id'], 'una tarea general queda a nombre de quien la crea');
$deLicitacion = crearTarea($cebra['id'], ['titulo' => 'Garantía de seriedad', 'licitacion' => '910-2-LE26'], $autorAna);
check($deLicitacion['licitacion_codigo'] === '910-2-LE26' && $deLicitacion['cuenta_id'] === $c7['id'], 'la tarea de una licitación de una cuenta objetivo queda también en la cuenta');
check($lanza(fn () => crearTarea($cebra['id'], ['titulo' => 'x', 'licitacion' => 'NO-EXISTE-1'], $autorAna)), 'valida la licitación');
foreach ([$general, $deLicitacion] as $t) {
    actualizarTarea($cebra['id'], $t['id'], ['estado' => 'cancelada'], $autorAna);
}
seccion('Sugerencia de cliente');
check(sugerenciasCliente($cebra['id'], cuentasObjetivo($cebra['id'])) === [], 'sin adjudicaciones ni ganadas, no sugiere');
guardarDecision($cebra['id'], licitacionIdPorCodigo('910-1-LE24'), $ana['id'], ['seguimiento' => 'ganada']);
$sug = sugerenciasCliente($cebra['id'], cuentasObjetivo($cebra['id']));
check(($sug['7000']['ganadas'] ?? 0) === 1 && count($sug) === 1, 'una licitación ganada del organismo en 12 meses sugiere pasarla a cliente');
guardarCuenta($cebra['id'], '7000', ['etapa' => 'cliente']);
check(sugerenciasCliente($cebra['id'], cuentasObjetivo($cebra['id'])) === [], 'si ya es Cliente activo, no se sugiere');
check(sugerenciasCliente($otra['id'], cuentasObjetivo($otra['id'])) === [], 'las ganadas de una empresa no sugieren nada a otra');
guardarCuenta($cebra['id'], '7000', ['etapa' => 'relacion']);

seccion('Aislamiento');
check($lanza(fn () => crearTarea($otra['id'], ['cuenta_id' => $c7['id'], 'titulo' => 'x'], autorUsuario(null))), 'otra empresa no puede agregar tareas a mis cuentas');
check($lanza(fn () => actualizarTarea($otra['id'], $lobby['id'], ['estado' => 'cancelada'], autorUsuario(null))) && tareaPorId($otra['id'], $lobby['id']) === null, 'ni ver o cambiar mis tareas');
check(cuentasObjetivo($otra['id']) === [] && planCuenta($otra['id'], '7000') === null && agendaTareas($otra['id']) === ['atrasadas' => [], 'semana' => [], 'proximas' => []],
    'ni ver mis cuentas, planes o agenda');
check(!archivarCuenta($otra['id'], '7000') && cuentaPorOrganismo($cebra['id'], '7000')['activa'], 'ni archivarlas');

seccion('Plan de cuenta');
$plan = planCuenta($cebra['id'], '7000');
$tiposSugeridos = array_column($plan['sugeridas'], 'tipo');
check($plan['tipo'] === 'municipio' && $plan['puntaje']['codigo'] === '7000' && count($plan['pendientes']) === 1 && $plan['hechas'] === 1, 'plan con tipo, puntaje y tareas');
check(in_array('foro', $tiposSugeridos, true) && in_array('Preguntas en el foro de 910-2-LE26', array_column($plan['sugeridas'], 'titulo'), true),
    'sugiere usar el foro de la licitación abierta');
check(in_array('Preparar la renovación de 910-1-LE24', array_column($plan['sugeridas'], 'titulo'), true), 'sugiere preparar la renovación del contrato por vencer');
check(!array_intersect(['investigar', 'lobby', 'contenido', 'caso_exito', 'campana', 'seminario'], $tiposSugeridos), 'solo sugiere tareas que salen de sus señales (nada de jugadas de marketing)');
check(array_values(array_filter($plan['sugeridas'], static fn (array $x): bool => $x['tipo'] === 'foro'))[0]['licitacion'] === '910-2-LE26', 'la sugerida del foro queda ligada a su licitación');
$tiposLinea = array_column($plan['linea_tiempo'], 'tipo');
check(in_array('tarea', $tiposLinea, true) && in_array('publicacion', $tiposLinea, true) && in_array('alta', $tiposLinea, true) && !in_array('adjudicacion', $tiposLinea, true),
    'línea de tiempo: tareas, publicaciones de 12 meses y alta (la adjudicación de hace 22 meses queda fuera)');
check(array_column($plan['linea_tiempo'], 'fecha') === ordenDescendente(array_column($plan['linea_tiempo'], 'fecha')), 'lo más reciente primero');
check(planCuenta($cebra['id'], '9000') === null, 'una cuenta archivada no tiene plan activo');
$plan8 = planCuenta($cebra['id'], '8000');
check(!in_array('foro', array_column($plan8['sugeridas'], 'tipo'), true), 'sin licitación en curso, no sugiere el foro');
guardarDecision($cebra['id'], licitacionIdPorCodigo('910-3-LE25'), $ana['id'], ['seguimiento' => 'perdida']);
check(in_array('Pedir el acta de 910-3-LE25', array_column(planCuenta($cebra['id'], '8000')['sugeridas'], 'titulo'), true), 'después de perder, sugiere pedir el acta');

seccion('Relación y meta');
getDB()->prepare('UPDATE perfiles SET rut_empresa = ? WHERE account_id = ?')->execute(['77666666-1', $cebra['id']]);
$p = puntajeCuentas($cebra['id']);
check($p['7000']['desglose']['relacion']['puntos'] === 5 && $p['8000']['desglose']['relacion']['puntos'] === 3, 'con RUT: ganaste (5) u ofertaste (3)');
$c9 = guardarCuenta($cebra['id'], '9000', ['meta_monto' => '6000000']);
check($c9['activa'] && $c9['id'] === cuentaPorOrganismo($cebra['id'], '9000')['id'], 'volver a agregar reactiva la misma cuenta');
check(planCuenta($cebra['id'], '9000')['avance_meta'] === 50, 'avance de la meta: lo adjudicado en 12 meses ÷ meta');

seccion('Lista y agenda');
crearTarea($cebra['id'], ['cuenta_id' => $c7['id'], 'tipo' => 'contenido', 'titulo' => 'Enviar una guía útil', 'contacto' => '1', 'fecha' => $dia('-2 days')], $autorAna);
crearTarea($cebra['id'], ['cuenta_id' => $c8['id'], 'tipo' => 'campana', 'titulo' => 'Campaña dirigida', 'contacto' => '1', 'fecha' => $dia('+20 days')], $autorAna);
crearTarea($cebra['id'], ['cuenta_id' => $c8['id'], 'tipo' => 'seminario', 'titulo' => 'Invitar al seminario', 'contacto' => '1', 'fecha' => $dia('+60 days')], $autorAna);
crearTarea($cebra['id'], ['cuenta_id' => $c8['id'], 'tipo' => 'investigar', 'titulo' => 'Revisar su gasto'], $autorAna);
$lista = array_column(cuentasObjetivo($cebra['id']), null, 'organismo_codigo');
check($lista['7000']['proxima']['tipo'] === 'contenido' && $lista['7000']['atrasadas'] === 1 && count($lista['7000']['silencio']) === 1, 'próxima tarea, atrasadas y silencio por cuenta');
check($lista['8000']['proxima']['tipo'] === 'lobby' && end($lista['8000']['pendientes'])['tipo'] === 'investigar' && $lista['8000']['ultima_interaccion'] === null,
    'las sin fecha van al final');
check(array_keys(cuentasObjetivo($cebra['id'], ['nivel' => 2])) === [0, 1] && count(cuentasObjetivo($cebra['id'], ['q' => 'hospital'])) === 1, 'filtros por nivel y nombre');
$r = resumenCuentas(cuentasObjetivo($cebra['id']));
check($r['total'] === 3 && $r['con_tareas'] === 2 && $r['en_silencio'] === 1 && $r['atrasadas'] === 1, 'indicadores de la lista');
$ag = agendaTareas($cebra['id']);
check(array_column($ag['atrasadas'], 'tipo') === ['contenido'] && $ag['atrasadas'][0]['en_pausa'], 'agenda: atrasadas (en pausa por silencio)');
check(array_column($ag['semana'], 'tipo') === ['lobby'] && !$ag['semana'][0]['en_pausa'] && array_column($ag['proximas'], 'tipo') === ['lobby', 'campana'],
    'agenda: próximos 7 días y hasta 30 (lo más lejano y lo sin fecha no aparecen)');
check(array_column(agendaTareas($cebra['id'], $beto['id'])['proximas'], 'tipo') === ['lobby'], 'agenda de una persona');


seccion('Señales');
check(sincronizarSenales($cebra['id']) === 3 && sincronizarSenales($cebra['id']) === 0, 'una señal por contrato por vencer de cada cuenta objetivo, sin repetir');
check(sincronizarSenales($otra['id']) === 0 && senalesAbiertas($otra['id']) === [], 'sin cuentas objetivo no hay señales automáticas');
$abiertas = array_column(senalesAbiertas($cebra['id']), null, 'organismo_codigo');
$s7 = $abiertas['7000'];
check($s7['origen'] === 'contrato' && $s7['contrato_codigo'] === '910-1-LE24' && $s7['incumbente'] === 'AGENCIA UNO' && $s7['monto_referencia'] === 8000000.0,
    'la señal trae el contrato, quién lo tiene y lo que se pagó');
check(($s7['candidata']['codigo_externo'] ?? null) === '910-2-LE26' && $s7['candidata']['abierta'], 'detecta la licitación publicada que puede ser la renovación');
check($abiertas['8000']['candidata'] === null, 'una publicada antes de la ventana de renovación no cuenta');
check($abiertas['9000']['candidata'] === null, 'tampoco una que marcaste como no relevante');
check(array_column(senalesAbiertas($cebra['id']), 'organismo_codigo') === ['7000', '9000', '8000'], 'la que vence antes, primero');
$manual = crearSenal($cebra['id'], ['organismo' => '8000', 'titulo' => 'Campaña de verano', 'fecha_estimada' => $dia('+10 days'), 'monto' => '5.000.000',
    'responsable_id' => $beto['id']], $ana['id']);
check($manual['origen'] === 'manual' && $manual['monto_referencia'] === 5000000.0 && $manual['responsable_id'] === $beto['id'] && $manual['estado'] === 'abierta',
    'señal manual con fecha estimada, monto y responsable');
check($lanza(fn () => crearSenal($cebra['id'], ['organismo' => 'NO-EXISTE', 'titulo' => 'x'])) && $lanza(fn () => crearSenal($cebra['id'], ['organismo' => '8000', 'titulo' => ' ']))
    && $lanza(fn () => crearSenal($cebra['id'], ['contrato' => '910-2-LE26'])), 'valida comprador, descripción y que el contrato esté adjudicado');
check(crearSenal($cebra['id'], ['contrato' => '910-3-LE25'])['id'] === $abiertas['8000']['id'], 'seguir un contrato que ya es señal devuelve la misma');
cambiarEstadoSenal($cebra['id'], $abiertas['8000']['id'], 'descartada');
check(sincronizarSenales($cebra['id']) === 0 && !in_array($abiertas['8000']['id'], array_column(senalesAbiertas($cebra['id']), 'id'), true), 'una descartada no vuelve sola');
check(crearSenal($cebra['id'], ['contrato' => '910-3-LE25'])['estado'] === 'abierta', 'pero se puede volver a seguir desde el contrato');
check((senalesPorContrato($cebra['id'])[licitacionIdPorCodigo('910-1-LE24')] ?? null) === 'abierta', 'marca los contratos que ya se siguen');
check($lanza(fn () => convertirSenal($otra['id'], $s7['id'], '910-2-LE26')) && $lanza(fn () => cambiarEstadoSenal($otra['id'], $s7['id'], 'descartada')),
    'otra empresa no puede tocar mis señales');
$conv = convertirSenal($cebra['id'], $s7['id'], '910-2-LE26', $ana['id']);
$d = decisionDe($cebra['id'], licitacionIdPorCodigo('910-2-LE26'));
check($conv['estado'] === 'convertida' && $conv['licitacion_id'] === licitacionIdPorCodigo('910-2-LE26') && $d['seguimiento'] === 'interesa' && $d['origen'] === 'senal',
    'convertir: la licitación pasa a Interesa con origen "señal"');
check(resumenSenales($cebra['id'], senalesAbiertas($cebra['id']))['convertidas'] === 1 && $lanza(fn () => convertirSenal($cebra['id'], $s7['id'], '910-2-LE26')),
    'cuenta como negocio visto antes de publicarse; no se convierte dos veces');
guardarDecision($cebra['id'], licitacionIdPorCodigo('910-2-LE26'), $ana['id'], ['seguimiento' => 'preparando']);
$otraSenal = crearSenal($cebra['id'], ['organismo' => '7000', 'titulo' => 'Difusión radial'], $ana['id']);
check((array_column(senalesAbiertas($cebra['id'], '7000'), null, 'id')[$otraSenal['id']]['candidata']['codigo_externo'] ?? null) === '910-2-LE26',
    'una señal manual reconoce lo publicado desde poco antes de crearla');

seccion('Agenda diaria');
crearTarea($cebra['id'], ['cuenta_id' => $c8['id'], 'tipo' => 'rfi', 'titulo' => 'Responder la consulta al mercado', 'fecha' => date('Y-m-d')], $autorAna);
$agenda = agendaDiaria($cebra['id']);
check(array_column($agenda['tareas'], 'tipo') === ['contenido', 'rfi'] && $agenda['tareas'][0]['en_pausa'], 'tareas atrasadas o para hoy (con su pausa por silencio)');
check(array_column($agenda['publicadas'], 'titulo') === ['Difusión radial'] && array_column($agenda['pronto'], 'titulo') === ['Campaña de verano'],
    'señales con licitación publicada y las que se esperan en 30 días');
convertirSenal($cebra['id'], $otraSenal['id'], '910-2-LE26', $ana['id']);
check(decisionDe($cebra['id'], licitacionIdPorCodigo('910-2-LE26'))['seguimiento'] === 'preparando', 'convertir no hace retroceder lo que ya avanzó en el seguimiento');
$chat = mensajeChatAgenda('Cebra', $agenda)['text'];
check(str_contains($chat, 'Tareas de hoy y atrasadas* (2)') && str_contains($chat, 'en pausa') && str_contains($chat, '910-2-LE26')
    && str_contains($chat, 'https://app.licitapp.test/panel/plan_cuenta.php?codigo=7000'), 'mensaje de Chat agrupado y con enlaces al panel (la señal lleva al plan de su cuenta)');
check(agendaVacia(agendaDiaria($otra['id'])), 'sin cuentas objetivo, agenda vacía');
$enviados = [];
transporteChat(static function (string $url, array $cuerpo) use (&$enviados): array {
    $enviados[] = $cuerpo['text'];
    return ['ok' => true, 'error' => ''];
});
guardarConfigAlertas($cebra['id'], ['email_activo' => '1', 'emails' => 'ana@cebra.test', 'chat_activo' => '1', 'avisar_agenda' => '1', 'resumen_hora' => '0',
    'chat_webhook' => 'https://chat.googleapis.com/v1/spaces/AAAA/messages?key=k&token=t']);
check(enviarAgendaChat($cebra['id'])['enviados'] === 1 && str_contains($enviados[0] ?? '', 'Agenda del día') && enviarAgendaChat($cebra['id'])['enviados'] === 0,
    'Google Chat: la agenda sale una vez al día');
$r = enviarResumenEmail($cebra['id'], true);
$archivos = glob(getenv('MAIL_LOG_DIR') . '/*.eml');
$eml = $archivos ? (string) file_get_contents($archivos[0]) : '';
$html = base64_decode((string) preg_replace('/\s+/', '', explode("\r\n\r\n", explode('Content-Type: text/html; charset=UTF-8', $eml)[1] ?? '', 2)[1] ?? ''));
check(($r['destinatarios'] ?? 0) === 1 && str_contains($html, 'Tu agenda del día') && str_contains($html, 'Campaña de verano'),
    'correo: la agenda va en el resumen aunque no haya licitaciones nuevas');
guardarConfigAlertas($cebra['id'], ['email_activo' => '1', 'emails' => 'ana@cebra.test', 'avisar_agenda' => '', 'resumen_hora' => '0']);
check(!configAlertas($cebra['id'])['avisar_agenda'] && (enviarResumenEmail($cebra['id'], true)['sin_novedades'] ?? false), 'se puede desactivar');
foreach (glob(getenv('MAIL_LOG_DIR') . '/*.eml') as $a) {
    @unlink($a);
}
@rmdir((string) getenv('MAIL_LOG_DIR'));

terminar();

function ordenDescendente(array $valores): array
{
    rsort($valores);
    return $valores;
}
