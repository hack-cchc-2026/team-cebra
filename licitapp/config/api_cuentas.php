<?php
/**
 * Respuestas de la API del agente: cuentas objetivo y su expediente, seguimiento, carpetas de oferta y tareas.
 * Qué ve Claude de cada cuenta y licitación. Nunca incluye notas privadas de Seguimiento ni el contenido de los
 * documentos (solo su nombre y tipo). Se carga después de api.php.
 */

require_once __DIR__ . '/ofertas.php';
require_once __DIR__ . '/senales.php';
// nombrePropio() y los textos de las cuentas viven en las vistas del panel (solo definen funciones y constantes).
require_once __DIR__ . '/vistas.php';
require_once __DIR__ . '/vistas_cuentas.php';

const NOTA_PROBIDAD_API = 'Mientras el organismo tenga una licitación de tu rubro publicada o en evaluación (ventana de silencio), '
    . 'solo se puede consultar por el foro de Mercado Público (art. 35 ter de la Ley de Compras): no propongas contactos, reuniones '
    . 'ni llamadas con el organismo. Las reuniones con autoridades se piden por Ley del Lobby y quedan públicas.';

/** Cuenta objetivo activa de la empresa autenticada por su código de organismo, o 404 (sin revelar si existe en otra empresa). */
function cuentaApiPorCodigo(array $cuenta, ?string $codigo): array
{
    if ($codigo === null || !preg_match('/^[A-Za-z0-9-]{1,20}$/', $codigo)) {
        jsonError(400, 'codigo_invalido', 'Indica el código del organismo comprador (campo "codigo" de ver_cuentas).');
    }
    $c = cuentaPorOrganismo($cuenta['account_id'], $codigo);
    if ($c === null || !$c['activa']) {
        jsonError(404, 'cuenta_no_encontrada', 'Ese comprador no es una cuenta objetivo de tu empresa. Usa ver_cuentas para ver la lista.');
    }
    return $c;
}

function silencioParaApi(array $silencio): ?array
{
    if (!$silencio) {
        return null;
    }
    return ['activa' => true, 'licitaciones' => array_map(static fn (array $l): array => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'] ?? null,
        'tipo' => $l['tipo'] ?? 'licitacion', 'cierre' => $l['fecha_cierre'] ?? null], $silencio), 'mensaje' => mensajeSilencio($silencio)];
}

/** Fila de ver_cuentas. */
function cuentaListaParaApi(array $c): array
{
    return [
        'codigo' => $c['organismo_codigo'],
        'nombre' => nombrePropio($c['organismo_nombre']),
        'etapa' => $c['etapa'],
        'etapa_nombre' => ETAPAS_CUENTA[$c['etapa']]['nombre'],
        'responsable' => $c['responsable'],
        'puntaje' => $c['puntaje']['puntaje'] ?? null,
        'tipo_comprador' => TIPOS_COMPRADOR[$c['tipo']] ?? null,
        'proxima_tarea' => $c['proxima'] ? ['titulo' => $c['proxima']['titulo'], 'fecha' => $c['proxima']['fecha']] : null,
        'tareas_atrasadas' => $c['atrasadas'],
        'ultima_interaccion' => $c['ultima_interaccion'],
        'en_silencio' => (bool) $c['silencio'],
    ];
}

function registroParaApi(array $r): array
{
    return ['id' => $r['id'], 'tipo' => $r['tipo'], 'titulo' => $r['titulo'], 'cuerpo' => $r['cuerpo'] !== null ? mb_strimwidth($r['cuerpo'], 0, 2000, '…') : null,
        'ocurrido_at' => $r['ocurrido_at'], 'asistentes' => array_column($r['asistentes'], 'nombre'), 'es_lobby' => $r['es_lobby'],
        'licitacion' => $r['licitacion_codigo'], 'autor' => textoAutor($r['autor'], $r['origen']), 'anulado' => $r['anulado'] ? $r['anulado_motivo'] : null];
}

/** El expediente completo de una cuenta, como lo ve Claude. */
function expedienteParaApi(int $accountId, array $c): array
{
    $plan = planCuenta($accountId, $c['organismo_codigo']);
    $p = $plan['puntaje'];
    $registros = array_slice(registrosCuenta($accountId, $c['id']), 0, 25);
    $senales = senalesAbiertas($accountId, $c['organismo_codigo']);
    return [
        'cuenta' => [
            'codigo' => $c['organismo_codigo'], 'nombre' => nombrePropio($c['organismo_nombre']), 'tipo_comprador' => TIPOS_COMPRADOR[$plan['tipo']] ?? null,
            'etapa' => $c['etapa'], 'etapa_nombre' => ETAPAS_CUENTA[$c['etapa']]['nombre'],
            'etapa_desde' => $c['etapa_desde'], 'responsable' => $c['responsable'], 'objetivo' => $c['objetivo'], 'meta_12_meses' => $c['meta_monto'],
            'avance_meta_pct' => $plan['avance_meta'],
        ],
        'por_que' => $p ? ['puntaje' => $p['puntaje'], 'posicion' => $p['posicion'],
            'factores' => array_map(static fn (array $d): array => ['puntos' => $d['puntos'], 'max' => $d['max']], $p['desglose'])] : null,
        'ventana_silencio' => silencioParaApi($plan['silencio']),
        'como_evalua' => perfilEvaluacionComprador($accountId, $c['organismo_codigo']),
        'contactos' => array_map(static fn (array $k): array => ['id' => $k['id'], 'nombre' => $k['nombre'], 'cargo' => $k['cargo'], 'unidad' => $k['unidad'],
            'rol' => ROLES_CONTACTO[$k['rol']], 'email' => $k['email'], 'telefono' => $k['telefono'], 'nota' => $k['nota']], contactosCuenta($accountId, $c['id'])),
        'tareas_pendientes' => array_map(static fn (array $t): array => tareaParaApi($t) + ['implica_contacto' => (bool) $t['contacto'],
            'en_pausa' => $t['contacto'] && $plan['silencio']], $plan['pendientes']),
        'tareas_sugeridas' => array_map(static fn (array $s): array => ['titulo' => $s['titulo'], 'fecha' => $s['fecha'], 'motivo' => $s['motivo'],
            'licitacion' => $s['licitacion'] ?? null], $plan['sugeridas']),
        'registros_recientes' => array_map('registroParaApi', $registros),
        'senales' => array_map(static fn (array $s): array => ['titulo' => $s['titulo'], 'origen' => $s['origen'], 'fecha_estimada' => $s['fecha_estimada'],
            'licitacion_publicada' => $s['candidata']['codigo_externo'] ?? null], $senales),
        'contratos_por_vencer' => array_map(static fn (array $v): array => ['codigo' => $v['codigo_externo'], 'nombre' => $v['nombre'], 'fin_estimado' => $v['fin'],
            'monto_clp' => $v['monto_adjudicado_clp'] !== null ? (float) $v['monto_adjudicado_clp'] : null, 'proveedor_actual' => $v['ganador']], $plan['por_vencer']),
        'licitaciones_en_seguimiento' => array_map(static fn (array $l): array => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'],
            'etapa' => SEGUIMIENTO[$l['seguimiento']] ?? $l['seguimiento'], 'cierre' => $l['fecha_cierre']], licitacionesDeCuenta($accountId, $c['organismo_codigo'], 20)),
        'documentos' => array_map(static fn (array $d): array => ['nombre' => $d['nombre'], 'tipo' => TIPOS_DOCUMENTO[$d['tipo']], 'subido' => $d['created_at'],
            'licitacion' => $d['licitacion_codigo']], array_values(array_filter(documentosCuenta($accountId, $c['id']), static fn (array $d): bool => !$d['anulado']))),
    ];
}

/** Error de dominio de una escritura: 409 si es la ventana de silencio, 422 si son datos inválidos. */
function errorEscrituraApi(InvalidArgumentException $e): void
{
    $silencio = str_starts_with($e->getMessage(), 'Ventana de silencio');
    jsonError($silencio ? 409 : 422, $silencio ? 'ventana_silencio' : 'datos_invalidos', $e->getMessage());
}

/** Clave de idempotencia de la cabecera Idempotency-Key, separada por key (dos conexiones no chocan). */
function idempotenciaApi(array $cuenta): string
{
    $valor = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    return $valor !== '' && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $valor) ? $cuenta['key_id'] . ':' . $valor : '';
}

/* ------------------------------------------------------------------ ofertas, seguimiento y tareas (agente) */

const NOTA_ESCRITURA_API = 'Lo que escribes queda a nombre de la persona dueña de la key, en la bitácora, y se puede deshacer desde el panel. '
    . 'Marcar una oferta como postulada, ganada o perdida exige preguntarle antes a la persona (confirmado: true).';

/** Persona del equipo por id, correo o nombre (sin distinguir mayúsculas ni tildes). null si viene vacío; 422 si no existe. */
function responsableApi(int $accountId, mixed $valor): ?int
{
    if ($valor === null || $valor === '') {
        return null;
    }
    $usuarios = usuariosDeCuenta($accountId);
    if (is_int($valor) || ctype_digit((string) $valor)) {
        return isset($usuarios[(int) $valor]) ? (int) $valor : throw new InvalidArgumentException('Esa persona no es del equipo.');
    }
    $buscado = normalizarTexto((string) $valor);
    $correos = getDB()->prepare('SELECT id FROM usuarios WHERE account_id = ? AND activo = 1 AND email = ?');
    $correos->execute([$accountId, mb_strtolower(trim((string) $valor))]);
    if (($id = $correos->fetchColumn()) !== false) {
        return (int) $id;
    }
    foreach ($usuarios as $id => $nombre) {
        if (normalizarTexto($nombre) === $buscado || str_starts_with(normalizarTexto($nombre), $buscado . ' ')) {
            return (int) $id;
        }
    }
    throw new InvalidArgumentException('No encontramos a «' . $valor . '» en el equipo. Equipo: ' . implode(', ', $usuarios) . '.');
}

function tareaParaApi(array $t): array
{
    return ['id' => $t['id'], 'titulo' => $t['titulo'], 'detalle' => $t['detalle'], 'fecha' => $t['fecha'], 'estado' => $t['estado'],
        'responsable' => $t['responsable'], 'licitacion' => $t['licitacion_codigo'] ?? null,
        'cuenta' => !empty($t['organismo_nombre']) ? nombrePropio($t['organismo_nombre']) : null, 'resultado' => $t['resultado'],
        'creada_por_claude' => ($t['origen'] ?? '') === 'claude'];
}

function itemOfertaParaApi(array $i): array
{
    return array_filter(['id' => $i['id'], 'clase' => $i['clase'], 'titulo' => $i['titulo'], 'detalle' => $i['detalle'], 'tipo' => $i['tipo'],
        'excluyente' => $i['clase'] === 'requisito' ? $i['excluyente'] : null, 'ponderacion' => $i['ponderacion'], 'autoevaluacion' => $i['autoevaluacion'],
        'fecha' => $i['fecha'], 'estado' => in_array($i['clase'], ['requisito', 'riesgo'], true) ? $i['estado'] : null, 'responsable' => $i['responsable'],
        'documento' => $i['documento_nombre'], 'tarea' => $i['tarea_id'] ? ['id' => $i['tarea_id'], 'estado' => $i['tarea_estado']] : null,
        'fuente' => $i['fuente_archivo'] || $i['fuente_cita'] ? ['archivo' => $i['fuente_archivo'], 'pagina' => $i['fuente_pagina'], 'cita' => $i['fuente_cita']] : null],
        static fn ($v): bool => $v !== null);
}

/** La carpeta de oferta completa, como la ve el agente. */
function ofertaParaApi(int $accountId, array $l): array
{
    $items = itemsOferta($accountId, $l['id']);
    $resumen = resumenOferta($items);
    $o = ofertaDe($accountId, $l['id']);
    $cuenta = cuentaDeLicitacion($accountId, $l['id']);
    $silencio = silencioLicitacion($accountId, ['organismo_codigo' => $l['organismo_codigo'], 'codigo_externo' => $l['codigo_externo']]);
    return [
        'licitacion' => ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'], 'comprador' => nombrePropio($l['organismo_nombre']),
            'codigo_comprador' => $l['organismo_codigo'], 'estado_oficial' => $l['estado'], 'publicada' => $l['fecha_publicacion'], 'cierre' => $l['fecha_cierre'],
            'monto_estimado' => $l['monto_estimado'] !== null ? (float) $l['monto_estimado'] : null, 'moneda' => $l['moneda'],
            'criterios_publicados' => $l['criterios_evaluacion']],
        'estado' => $l['seguimiento'], 'estado_nombre' => SEGUIMIENTO[$l['seguimiento']] ?? $l['seguimiento'], 'responsable' => $l['responsable'],
        'es_cuenta_objetivo' => $cuenta !== null,
        'en_silencio' => $silencio !== null,
        'datos' => ['resumen' => $o['resumen'], 'recomendacion' => $o['recomendacion'], 'recomendacion_motivo' => $o['recomendacion_motivo'],
            'monto_oferta' => $o['monto_oferta'] !== null ? (float) $o['monto_oferta'] : null,
            'garantia_seriedad_monto' => $o['garantia_seriedad_monto'] !== null ? (float) $o['garantia_seriedad_monto'] : null,
            'garantia_seriedad_vence' => $o['garantia_seriedad_vence']],
        'resumen_carpeta' => ['proxima_fecha' => $resumen['proxima_fecha'] ? itemOfertaParaApi($resumen['proxima_fecha']) : null] + $resumen,
        'requisitos' => array_map('itemOfertaParaApi', array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito'))),
        'criterios' => array_map('itemOfertaParaApi', array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'criterio'))),
        'fechas' => array_map('itemOfertaParaApi', array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'fecha'))),
        'riesgos' => array_map('itemOfertaParaApi', array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'riesgo'))),
        'documentos' => array_map(static fn (array $d): array => ['nombre' => $d['nombre'], 'tipo' => TIPOS_DOCUMENTO[$d['tipo']], 'subido' => $d['created_at']],
            array_values(array_filter(documentosLicitacion($accountId, $l['id']), static fn (array $d): bool => !$d['anulado']))),
        'tareas_pendientes' => array_map('tareaParaApi', listarTareas($accountId, ['licitacion_id' => $l['id']])),
        'equipo' => array_values(usuariosDeCuenta($accountId)),
        'ultimos_cambios' => array_map(static fn (array $a): array => ['cuando' => $a['created_at'], 'quien' => textoAutor($a['usuario'], $a['origen']),
            'que' => textoActividadFila($a)], bitacoraOferta($accountId, $l['id'], 15)),
    ];
}

/** Licitación de la carpeta por el código del cuerpo o de la consulta; 404 si no está en el índice. */
function licitacionApi(array $cuenta, ?string $codigo): array
{
    if ($codigo === null || !preg_match('/^[A-Za-z0-9][A-Za-z0-9\-]{2,39}$/', $codigo)) {
        jsonError(400, 'codigo_invalido', 'Indica el código oficial de la licitación, p. ej. 1234-56-LE26');
    }
    try {
        return licitacionDeOferta($cuenta['account_id'], $codigo);
    } catch (InvalidArgumentException $e) {
        jsonError(404, 'no_indexada', $e->getMessage());
    }
}
