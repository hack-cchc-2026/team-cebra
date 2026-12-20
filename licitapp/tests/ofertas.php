<?php
/**
 * Carpeta de oferta: completar de una vez (como el agente) sin duplicar, ítems con su cita, tareas por requisito,
 * resumen (requisitos listos, puntaje estimado, próxima fecha), cambio de estado con confirmación, deshacer desde la
 * bitácora, fechas clave en la agenda diaria, aislamiento entre empresas y las páginas Carpeta de oferta y Tareas.
 */

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/ofertas.php';
require_once __DIR__ . '/../config/agenda_abm.php';

limpiarBase();
$db = getDB();

function pagina(string $script, int $usuario, array $opciones = []): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_panel.php') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode(['usuario' => $usuario] + $opciones)));
    return json_decode((string) $salida, true) ?: ['status' => 0, 'cuerpo' => (string) $salida, 'flashes' => []];
}
$sinAvisos = static fn (array $p): bool => $p['status'] === 200 && !preg_match('/(Warning|Notice|Deprecated|Fatal error)\b/', $p['cuerpo']);
$lanza = static function (callable $f): bool {
    try {
        $f();
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};

$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$otra = crearCuentaConPerfil('Otra agencia', perfilCebra());
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$claude = ['usuario_id' => $ana['id'], 'api_key_id' => null, 'origen' => 'claude'];
$cierre = date('Y-m-d 15:00:00', strtotime('+12 days'));
$db->prepare("INSERT INTO licitaciones (codigo_externo, nombre, codigo_estado, estado, organismo_codigo, organismo_nombre, region, sector, moneda, monto_estimado,
        fecha_publicacion, fecha_cierre, huella, fuente_ultima, ingested_at)
    VALUES ('1234-56-LE26', 'Campaña de difusión 2027', 5, 'Publicada', '5001', 'I MUNICIPALIDAD DE ALFA', 'Región de Valparaíso', 'Municipalidades', 'CLP', 30000000,
        NOW() - INTERVAL 3 DAY, ?, 'h', 'api', NOW())")->execute([$cierre]);
$l = licitacionDeOferta($cebra['id'], '1234-56-LE26');

seccion('Completar la carpeta');
check($l['seguimiento'] === 'nueva' && $lanza(fn () => licitacionDeOferta($cebra['id'], 'NO-EXISTE-1')), 'abre la carpeta de una licitación del índice');
$bases = ['fuente_archivo' => 'Bases administrativas.pdf'];
$paquete = [
    'resumen' => 'Campaña anual de difusión: radio, redes y vía pública. Contrato por 12 meses.',
    'recomendacion' => 'postular', 'recomendacion_motivo' => 'Es nuestro rubro y la competencia es baja.',
    'garantia_seriedad_monto' => 500000, 'garantia_seriedad_vence' => date('Y-m-d', strtotime('+90 days')),
    'requisitos' => [
        ['titulo' => 'Declaración jurada de no tener deudas laborales', 'tipo' => 'administrativo', 'excluyente' => true, 'fuente_pagina' => '8', 'fuente_cita' => 'Anexo N° 2'] + $bases,
        ['titulo' => 'Garantía de seriedad de la oferta', 'tipo' => 'garantia', 'excluyente' => true, 'fuente_pagina' => '12'] + $bases,
        ['titulo' => 'Portafolio con 3 campañas similares', 'tipo' => 'tecnico', 'responsable_id' => $beto['id']] + $bases,
    ],
    'criterios' => [
        ['titulo' => 'Oferta económica', 'ponderacion' => 50, 'autoevaluacion' => 80] + $bases,
        ['titulo' => 'Experiencia del oferente', 'ponderacion' => 30, 'autoevaluacion' => 60] + $bases,
        ['titulo' => 'Programa de integridad', 'ponderacion' => 20] + $bases,
    ],
    'fechas' => [
        ['titulo' => 'Plazo de preguntas', 'tipo' => 'preguntas', 'fecha' => date('Y-m-d 18:00', strtotime('+2 days'))],
        ['titulo' => 'Cierre de ofertas', 'tipo' => 'cierre', 'fecha' => substr($cierre, 0, 16)],
    ],
    'riesgos' => [['titulo' => 'Multas por atraso del 2 % diario', 'tipo' => 'alto', 'fuente_pagina' => '20'] + $bases],
    'crear_tareas' => true,
];
$r = completarOferta($cebra['id'], $l['id'], $paquete, $claude);
check($r['creados'] === 9 && $r['tareas'] === 3 && $r['datos'] === 5, 'crea los 9 ítems, los datos y una tarea por requisito pendiente');
check(decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'interesa', 'trabajar la carpeta deja la licitación en Seguimiento (Interesa)');
$items = itemsOferta($cebra['id'], $l['id']);
$req = array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito'));
check($req[0]['excluyente'] && $req[0]['fuente_archivo'] === 'Bases administrativas.pdf' && $req[0]['fuente_pagina'] === '8' && $req[0]['origen'] === 'claude',
    'cada ítem guarda de dónde sale y que lo agregó Claude');
$tarea = tareaPorId($cebra['id'], $req[2]['tarea_id']);
check($tarea['titulo'] === 'Requisito: Portafolio con 3 campañas similares' && $tarea['responsable_id'] === $beto['id'] && $tarea['fecha'] === date('Y-m-d', strtotime($cierre . ' -3 days'))
    && $tarea['licitacion_codigo'] === '1234-56-LE26', 'la tarea del requisito: su responsable, 3 días antes del cierre y ligada a la licitación');
$r = completarOferta($cebra['id'], $l['id'], ['criterios' => [['titulo' => 'OFERTA ECONÓMICA', 'ponderacion' => 45]], 'crear_tareas' => true], $claude);
check($r['creados'] === 0 && $r['actualizados'] === 1 && $r['tareas'] === 0 && count(itemsOferta($cebra['id'], $l['id'])) === 9, 'volver a completar actualiza en vez de duplicar');
$res = resumenOferta(itemsOferta($cebra['id'], $l['id']));
check($res['requisitos'] === 3 && $res['listos'] === 0 && $res['excluyentes_pendientes'] === 2 && $res['ponderacion_total'] == 95 && $res['puntaje_estimado'] == 54.0
    && $res['proxima_fecha']['titulo'] === 'Plazo de preguntas' && $res['riesgos_altos'] === 1, 'resumen: requisitos, puntaje estimado (45×80 % + 30×60 %), próxima fecha y riesgos');
foreach ([['clase' => 'criterio', 'titulo' => 'x', 'ponderacion' => 120], ['clase' => 'fecha', 'titulo' => 'x', 'tipo' => 'eclipse'], ['clase' => 'magia', 'titulo' => 'x'], ['clase' => 'requisito', 'titulo' => '']] as $malo) {
    check($lanza(fn () => guardarItemOferta($cebra['id'], $l['id'], $malo, $claude)), 'valida el ítem: ' . json_encode($malo));
}
check($lanza(fn () => guardarDatosOferta($cebra['id'], $l['id'], ['recomendacion' => 'quizas'], $claude)), 'valida la recomendación');
check(itemsOferta($otra['id'], $l['id']) === [] && ofertaDe($otra['id'], $l['id'])['resumen'] === null, 'otra empresa no ve la carpeta (la licitación es pública; la carpeta no)');

seccion('Estado con confirmación');
check($lanza(fn () => cambiarEstadoLicitacion($cebra['id'], $l['id'], 'postulada', $claude)), 'el agente no marca «postulada» sin confirmación');
cambiarEstadoLicitacion($cebra['id'], $l['id'], 'preparando', $claude);
check(decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'preparando', 'pero sí avanza a «Preparando oferta»');
cambiarEstadoLicitacion($cebra['id'], $l['id'], 'postulada', $claude, true);
check(decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'postulada', 'con la confirmación de la persona, la marca postulada');

seccion('Deshacer');
$bitacora = bitacoraOferta($cebra['id'], $l['id'], 200);
$deClaude = array_filter($bitacora, static fn (array $a): bool => $a['origen'] === 'claude');
check(count($deClaude) >= 20, 'la bitácora de la carpeta guarda todo lo que hizo el agente');
$fila = static fn (callable $f): array => array_values(array_filter(bitacoraOferta($cebra['id'], $l['id'], 300), $f))[0];
$postulada = $fila(static fn (array $a): bool => $a['entidad'] === 'licitacion' && $a['despues'] === 'postulada');
check(str_contains(deshacerActividad($cebra['id'], (int) $postulada['id'], $ana), 'Preparando') && decisionDe($cebra['id'], $l['id'])['seguimiento'] === 'preparando', 'deshacer el estado vuelve a Preparando');
check($lanza(fn () => deshacerActividad($cebra['id'], (int) $postulada['id'], $ana)), 'no se deshace dos veces');
$recomendacion = $fila(static fn (array $a): bool => $a['entidad'] === 'oferta' && $a['campo'] === 'recomendacion');
deshacerActividad($cebra['id'], (int) $recomendacion['id'], $ana);
check(ofertaDe($cebra['id'], $l['id'])['recomendacion'] === null, 'deshacer un dato de la oferta restaura el anterior');
$riesgo = $fila(static fn (array $a): bool => $a['entidad'] === 'oferta_item' && $a['accion'] === 'creado' && str_contains((string) $a['despues'], 'Multas'));
deshacerActividad($cebra['id'], (int) $riesgo['id'], $ana);
check(count(itemsOferta($cebra['id'], $l['id'], 'riesgo')) === 0 && count(itemsOferta($cebra['id'], $l['id'], 'riesgo', true)) === 1, 'deshacer un ítem creado lo quita (sin borrarlo)');
$anulado = $fila(static fn (array $a): bool => $a['entidad'] === 'oferta_item' && $a['accion'] === 'anulado');
deshacerActividad($cebra['id'], (int) $anulado['id'], $ana);
check(count(itemsOferta($cebra['id'], $l['id'], 'riesgo')) === 1, 'y deshacer el quitar lo devuelve');
$tareaCreada = $fila(static fn (array $a): bool => $a['entidad'] === 'tarea' && $a['accion'] === 'creada');
deshacerActividad($cebra['id'], (int) $tareaCreada['id'], $ana);
check(tareaPorId($cebra['id'], (int) $tareaCreada['entidad_id'])['estado'] === 'cancelada', 'deshacer una tarea creada la cancela');
check(actividadCuenta($cebra['id'], 0) === [] && $lanza(fn () => deshacerActividad($otra['id'], (int) $riesgo['id'], ['id' => $zoe['id']])), 'otra empresa no deshace nada mío');

seccion('Recordatorios');
cambiarEstadoLicitacion($cebra['id'], $l['id'], 'preparando', $claude);
$fechas = fechasClaveProximas($cebra['id']);
check(array_column($fechas, 'titulo') === ['Plazo de preguntas'], 'fechas clave de los próximos 3 días (el cierre en 12 días aún no)');
$agenda = agendaDiaria($cebra['id']);
check(!agendaVacia($agenda) && count($agenda['fechas']) === 1, 'entran en la agenda diaria');
putenv('APP_URL=https://app.licitapp.test');
$chat = mensajeChatAgenda('Cebra', $agenda)['text'];
check(str_contains($chat, 'Fechas clave de tus ofertas* (1)') && str_contains($chat, 'Plazo de preguntas') && str_contains($chat, 'panel/oferta.php?codigo=1234-56-LE26'),
    'el mensaje de Google Chat las agrupa y enlaza a la carpeta');
check(fechasClaveProximas($otra['id']) === [], 'cada empresa ve solo sus fechas');

seccion('Panel');
$p = pagina('oferta.php', $beto['id'], ['get' => ['codigo' => '1234-56-LE26']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Declaración jurada de no tener deudas laborales') && str_contains($p['cuerpo'], 'Excluyente')
    && str_contains($p['cuerpo'], 'Bases administrativas.pdf · p. 8') && str_contains($p['cuerpo'], '54,0') && str_contains($p['cuerpo'], 'Deshacer'),
    'la carpeta muestra requisitos con su cita, el puntaje estimado y la bitácora con deshacer');
check(pagina('oferta.php', $beto['id'], ['get' => ['codigo' => 'NO-EXISTE-1']])['status'] === 404, 'una licitación que no existe da 404');
$post = static fn (int $usuario, array $datos): array => pagina('oferta_accion.php', $usuario, ['metodo' => 'POST', 'post' => $datos + ['codigo' => '1234-56-LE26']]);
$garantia = array_values(array_filter(itemsOferta($cebra['id'], $l['id'], 'requisito'), static fn (array $i): bool => str_starts_with($i['titulo'], 'Garantía')))[0];
$r = $post($beto['id'], ['accion' => 'estado_item', 'item_id' => (string) $garantia['id'], 'estado' => 'listo']);
check(($r['flashes'][0]['tipo'] ?? '') === 'ok' && itemOfertaPorId($cebra['id'], $garantia['id'])['estado'] === 'listo'
    && tareaPorId($cebra['id'], $garantia['tarea_id'])['estado'] === 'hecha', 'marcar un requisito listo cierra su tarea');
$r = $post($beto['id'], ['accion' => 'agregar_item', 'clase' => 'fecha', 'titulo' => 'Visita a terreno', 'tipo' => 'visita', 'fecha' => date('Y-m-d\T10:00', strtotime('+1 day'))]);
check(($r['flashes'][0]['tipo'] ?? '') === 'ok' && count(itemsOferta($cebra['id'], $l['id'], 'fecha')) === 3, 'se agregan ítems a mano');
check(($post($zoe['id'], ['accion' => 'estado_item', 'item_id' => (string) $garantia['id'], 'estado' => 'pendiente'])['flashes'][0]['tipo'] ?? '') === 'error'
    && itemOfertaPorId($cebra['id'], $garantia['id'])['estado'] === 'listo', 'otra empresa no toca mis ítems');
$r = $post($ana['id'], ['accion' => 'subir_documento', 'tipo' => 'bases']);
check(($r['flashes'][0]['mensaje'] ?? '') === 'Elige un archivo.', 'subir sin archivo avisa');
$p = pagina('tareas.php', $ana['id']);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Requisito: Declaración jurada de no tener deudas laborales') && str_contains($p['cuerpo'], 'oferta.php?codigo=1234-56-LE26'),
    'Tareas muestra las mías con el enlace a su carpeta');
$p = pagina('tareas.php', $ana['id'], ['get' => ['todas' => '1', 'vista' => 'hechas']]);
check($sinAvisos($p) && str_contains($p['cuerpo'], 'Requisito: Garantía de seriedad de la oferta'), 'y las hechas del equipo');
check(str_contains(pagina('seguimiento.php', $beto['id'])['cuerpo'], 'data-c="oferta"'), 'Seguimiento abre la carpeta de oferta');

terminar();
