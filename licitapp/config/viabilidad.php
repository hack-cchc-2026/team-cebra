<?php
/**
 * Diagnóstico de viabilidad en 4 ejes de una oportunidad (journey del oferente, paso 9):
 *   · TÉCNICA     — ¿podemos hacer el objeto de la licitación? (afinidad de servicios/capacidades, excluyentes técnicos)
 *   · ECONÓMICA   — ¿nos conviene y entramos en rango? (monto vs tramo del perfil, precio histórico, garantía)
 *   · OPERATIVA   — ¿podemos entregarlo a tiempo y donde se pide? (cobertura regional, plazo hasta el cierre)
 *   · DOCUMENTAL  — ¿tenemos/podemos reunir lo exigido? (requisitos excluyentes pendientes, garantía vigente)
 *
 * Cada eje es un SEMÁFORO (verde / amarillo / rojo) con su motivo citado y las señales que lo sustentan. El Go/No-Go
 * global se deriva de los ejes: un eje rojo => no_go; algún amarillo => revisar; todos verdes => go.
 *
 * DETERMINISTA: todas las cifras salen de la afinidad del perfil (config/afinidad.php), de la licitación y de la carpeta
 * de oferta. El agente lo EXPLICA pero NO inventa números. El resultado se persiste en oferta_datos (columnas viab_*),
 * con la versión de la regla y una foto de los insumos (viab_inputs) para trazabilidad. Es distinto del interés
 * (decisiones.relevancia) y del Go humano (mover a 'preparando'): es un diagnóstico, no una decisión.
 */

require_once __DIR__ . '/afinidad.php';
require_once __DIR__ . '/ofertas.php';
require_once __DIR__ . '/documentos_oferta.php';
require_once __DIR__ . '/presupuesto_oferta.php';

/** Versión de la regla de viabilidad. Súbela si cambia la lógica, para poder comparar diagnósticos viejos. */
const VIABILIDAD_REGLA_VERSION = 'v3'; // v2: eje documental con la validación documental; v3: eje económico con el presupuesto XLSX

const VIABILIDAD_EJES = ['tecnica' => 'Técnica', 'economica' => 'Económica', 'operativa' => 'Operativa', 'documental' => 'Documental'];
const VIABILIDAD_SEMAFORO = ['verde' => 'Favorable', 'amarillo' => 'Con reservas', 'rojo' => 'Crítico'];
const VIABILIDAD_GO = ['go' => 'Go', 'revisar' => 'Revisar', 'no_go' => 'No-Go'];
/** Días hasta el cierre bajo los cuales el plazo pasa a ser un riesgo operativo/documental. */
const VIABILIDAD_DIAS_PLAZO_CORTO = 5;

/** El peor de dos estados de semáforo (rojo > amarillo > verde). */
function viabilidadPeor(string $a, string $b): string
{
    $orden = ['verde' => 0, 'amarillo' => 1, 'rojo' => 2];
    return ($orden[$b] ?? 0) > ($orden[$a] ?? 0) ? $b : $a;
}

/** Días calendario de hoy al cierre (negativo si ya pasó, null si no hay fecha). */
function viabilidadDiasAlCierre(?string $fechaCierre): ?int
{
    if (!$fechaCierre) {
        return null;
    }
    $ts = strtotime((string) $fechaCierre);
    return $ts === false ? null : (int) floor(($ts - strtotime('today')) / 86400);
}

/**
 * Calcula el diagnóstico de viabilidad (sin persistir). Devuelve ['codigo','licitacion','ejes'=>[eje=>[estado,motivo,
 * senales]],'go','regla_version','perfil_version','inputs','aviso'] o null si la licitación no es visible para la cuenta.
 */
function diagnosticarViabilidad(int $accountId, string $codigo): ?array
{
    $analisis = analizarLicitacionParaCuenta($accountId, $codigo);
    if ($analisis === null) {
        return null;
    }
    $lic = $analisis['licitacion'];
    $afin = $analisis['afinidad']; // null si no hay perfil
    $licId = licitacionDeOferta($accountId, $codigo)['id'];
    $items = itemsOferta($accountId, $licId);
    $oferta = ofertaDe($accountId, $licId);
    $resumen = resumenOferta($items);
    $activa = $lic['activa'] === true || (isset($lic['activa']) && $lic['activa'] === null);
    $dias = viabilidadDiasAlCierre($lic['fecha_cierre']);

    $puntos = static fn (string $factor): ?int => isset($afin['desglose'][$factor]) ? (int) $afin['desglose'][$factor]['puntos'] : null;
    $evidencia = static fn (string $factor): string => $afin['desglose'][$factor]['evidencia'][0] ?? '';

    $ejes = [];

    // ---------------------------------------------------------------- TÉCNICA
    $reqTecnPend = array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito'
        && $i['excluyente'] && $i['estado'] === 'pendiente' && in_array($i['tipo'], ['tecnico', 'garantia'], true));
    if ($afin === null) {
        $ejes['tecnica'] = ['estado' => 'amarillo', 'motivo' => 'Falta configurar el perfil de la empresa para medir la afinidad técnica.',
            'senales' => [['clave' => 'perfil', 'valor' => 'sin perfil', 'fuente' => 'perfil']]];
    } elseif (!empty($afin['descartada'])) {
        $ejes['tecnica'] = ['estado' => 'rojo', 'motivo' => $afin['motivo_descarte'] ?: 'La licitación coincide con exclusiones del perfil.',
            'senales' => [['clave' => 'exclusion', 'valor' => $afin['motivo_descarte'], 'fuente' => 'perfil (exclusiones)']]];
    } elseif (empty($afin['coincide_servicios'])) {
        $ejes['tecnica'] = ['estado' => 'rojo', 'motivo' => 'Ningún servicio ni rubro del perfil aparece en la licitación.',
            'senales' => [['clave' => 'servicios', 'valor' => '0/40', 'fuente' => 'afinidad']]];
    } else {
        $ps = $puntos('servicios') ?? 0;
        $pc = $puntos('capacidades') ?? 0;
        $estado = $ps >= 25 ? 'verde' : 'amarillo';
        $motivo = sprintf('Afinidad de servicios %d/40 y capacidades %d/10. %s', $ps, $pc, $evidencia('servicios'));
        if ($reqTecnPend) {
            $estado = viabilidadPeor($estado, 'amarillo');
            $motivo .= sprintf(' Hay %d requisito(s) técnico/garantía excluyente(s) aún pendiente(s).', count($reqTecnPend));
        }
        $ejes['tecnica'] = ['estado' => $estado, 'motivo' => $motivo, 'senales' => [
            ['clave' => 'servicios', 'valor' => $ps . '/40', 'fuente' => 'afinidad'],
            ['clave' => 'capacidades', 'valor' => $pc . '/10', 'fuente' => 'afinidad'],
            ['clave' => 'req_tecnicos_excluyentes_pend', 'valor' => (string) count($reqTecnPend), 'fuente' => 'carpeta de oferta'],
        ]];
    }

    // ---------------------------------------------------------------- ECONÓMICA
    if ($afin === null) {
        $ejes['economica'] = ['estado' => 'amarillo', 'motivo' => 'Sin perfil no se puede comparar el monto con tu tramo de presupuesto.',
            'senales' => [['clave' => 'perfil', 'valor' => 'sin perfil', 'fuente' => 'perfil']]];
    } else {
        $pp = $puntos('presupuesto') ?? 0;
        $montoClp = $lic['monto']['clp_aprox'] ?? null;
        $perfil = cargarPerfil($accountId);
        $tieneRango = $perfil !== null && ($perfil['monto_min_clp'] !== null || $perfil['monto_max_clp'] !== null);
        if ($pp >= 15) {
            $estado = 'verde';
        } elseif ($pp > 0) {
            $estado = 'amarillo';
        } else {
            // 0 puntos: fuera de rango si hay monto y el perfil tiene tramo; si falta el dato, con reservas.
            $estado = ($montoClp !== null && $tieneRango) ? 'rojo' : 'amarillo';
        }
        $ejes['economica'] = ['estado' => $estado, 'motivo' => $evidencia('presupuesto') ?: 'Monto no evaluable.', 'senales' => [
            ['clave' => 'presupuesto', 'valor' => $pp . '/15', 'fuente' => 'afinidad'],
            ['clave' => 'monto_clp', 'valor' => $montoClp !== null ? number_format($montoClp, 0, ',', '.') : 'no publicado', 'fuente' => 'ChileCompra'],
            ['clave' => 'perfil_tramo', 'valor' => $tieneRango ? 'definido' : 'sin tramo', 'fuente' => 'perfil'],
        ]];
    }
    // Presupuesto de la oferta (incremento 4): un presupuesto incoherente o que no cuadra con el monto a ofertar es
    // crítico; uno con reservas deja el eje con reservas. Sin presupuesto XLSX el eje queda como estaba.
    $presu = presupuestoCarpeta($accountId, $licId);
    $vp = $presu['validacion'];
    if ($vp !== null) {
        $bloq = array_values(array_filter($vp['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'bloquea'));
        $rev = array_values(array_filter($vp['hallazgos'], static fn (array $h): bool => $h['severidad'] === 'revisar'));
        $estadoP = match ($vp['estado']) { 'incoherente', 'no_legible' => 'rojo', 'revisar' => 'amarillo', default => 'verde' };
        $ejes['economica']['estado'] = viabilidadPeor($ejes['economica']['estado'], $estadoP);
        $primero = $bloq[0]['texto'] ?? ($rev[0]['texto'] ?? null);
        $ejes['economica']['motivo'] = trim($ejes['economica']['motivo'] . ' Presupuesto «' . $presu['documento']['nombre'] . '»: ' . mb_strtolower($vp['estado_nombre'])
            . ($bloq ? sprintf(' (%d hallazgo(s) que bloquean)', count($bloq)) : ($rev ? sprintf(' (%d por revisar)', count($rev)) : ''))
            . ($primero ? ' — ' . mb_strimwidth($primero, 0, 160, '…') : '.'));
        array_push($ejes['economica']['senales'],
            ['clave' => 'presupuesto_estado', 'valor' => $vp['estado'], 'fuente' => 'validación de presupuesto ' . $vp['regla_version']],
            ['clave' => 'presupuesto_contraste', 'valor' => $vp['contraste']['estado'], 'fuente' => 'presupuesto vs. monto a ofertar'],
            ['clave' => 'presupuesto_hallazgos_bloquean', 'valor' => (string) count($bloq), 'fuente' => 'validación de presupuesto'],
            ['clave' => 'presupuesto_documento', 'valor' => (string) $presu['documento']['id'], 'fuente' => 'carpeta de oferta']);
    }

    // ---------------------------------------------------------------- OPERATIVA
    $estadoOp = 'verde';
    $senalesOp = [];
    $motivosOp = [];
    if (!$activa) {
        $estadoOp = 'rojo';
        $motivosOp[] = sprintf('La licitación no está abierta a ofertas (estado: %s).', $lic['estado']);
        $senalesOp[] = ['clave' => 'estado', 'valor' => $lic['estado'], 'fuente' => 'ChileCompra'];
    }
    if ($afin !== null) {
        $pr = $puntos('region');
        $senalesOp[] = ['clave' => 'region', 'valor' => ($pr ?? 0) . '/15', 'fuente' => 'afinidad'];
        if ($pr === 0 && !empty($lic['region'])) {
            $estadoOp = viabilidadPeor($estadoOp, 'rojo');
            $motivosOp[] = $evidencia('region') ?: 'Región fuera de la cobertura del perfil.';
        } elseif ($pr === 0) {
            $estadoOp = viabilidadPeor($estadoOp, 'amarillo');
            $motivosOp[] = 'Región de la unidad compradora no informada.';
        }
    }
    if ($dias !== null) {
        $senalesOp[] = ['clave' => 'dias_al_cierre', 'valor' => (string) $dias, 'fuente' => 'ChileCompra'];
        if ($dias < 0) {
            $estadoOp = viabilidadPeor($estadoOp, 'rojo');
            $motivosOp[] = 'El plazo de cierre ya venció.';
        } elseif ($dias <= VIABILIDAD_DIAS_PLAZO_CORTO) {
            $estadoOp = viabilidadPeor($estadoOp, 'amarillo');
            $motivosOp[] = sprintf('Cierra en %d día(s): queda poco margen operativo.', $dias);
        }
    } else {
        $motivosOp[] = 'Fecha de cierre no informada.';
        $estadoOp = viabilidadPeor($estadoOp, 'amarillo');
    }
    if (!$motivosOp) {
        $motivosOp[] = 'Cobertura regional y plazo compatibles.';
    }
    $ejes['operativa'] = ['estado' => $estadoOp, 'motivo' => implode(' ', $motivosOp), 'senales' => $senalesOp];

    // ---------------------------------------------------------------- DOCUMENTAL
    $estadoDoc = 'verde';
    $senalesDoc = [['clave' => 'excluyentes_pendientes', 'valor' => (string) $resumen['excluyentes_pendientes'], 'fuente' => 'carpeta de oferta'],
        ['clave' => 'requisitos', 'valor' => (string) $resumen['requisitos'], 'fuente' => 'carpeta de oferta']];
    $motivosDoc = [];
    // Validación documental (paso 13, migración 044): los excluyentes "pendientes" son los que no tienen un documento
    // válido ni se marcaron listos; un documento vencido es crítico; uno por vencer o por verificar, con reservas.
    $docs = estadoDocumentalCarpeta($accountId, $licId);
    $excluyentesPend = $resumen['excluyentes_pendientes'];
    if ($docs['disponible']) {
        $excluyentesPend = count(array_filter($docs['requisitos'], static fn (array $r): bool => $r['excluyente'] && !$r['cubre']
            && ($r['situacion'] === 'sin_documento' || ($r['situacion'] === 'no_cubre' && $r['estado_item'] === 'pendiente'))));
        foreach (['vencidos' => 'documentos_vencidos', 'por_vencer' => 'documentos_por_vencer', 'revisar' => 'documentos_por_verificar',
            'cubiertos_por_documento' => 'requisitos_cubiertos_por_documento'] as $k => $clave) {
            $senalesDoc[] = ['clave' => $clave, 'valor' => (string) $docs['resumen'][$k], 'fuente' => 'validación documental'];
        }
        $senalesDoc[0]['valor'] = (string) $excluyentesPend;
    }
    if ($resumen['requisitos'] === 0) {
        $estadoDoc = 'amarillo';
        $motivosDoc[] = 'Las bases aún no se analizan: la carpeta de oferta no tiene requisitos cargados.';
    } elseif ($excluyentesPend > 0) {
        $plazoCorto = $dias !== null && $dias <= VIABILIDAD_DIAS_PLAZO_CORTO;
        $estadoDoc = $plazoCorto ? 'rojo' : 'amarillo';
        $motivosDoc[] = sprintf('%d requisito(s) excluyente(s) pendiente(s)%s.', $excluyentesPend,
            $plazoCorto ? ' y el cierre está cerca' : '');
    } else {
        $motivosDoc[] = 'Sin requisitos excluyentes pendientes.';
    }
    if ($docs['disponible']) {
        $rd = $docs['resumen'];
        if ($rd['excluyentes_vencidos'] > 0) {
            $estadoDoc = viabilidadPeor($estadoDoc, 'rojo');
            $motivosDoc[] = sprintf('%d documento(s) de requisitos excluyentes vencido(s) al cierre.', $rd['excluyentes_vencidos']);
        } elseif ($rd['vencidos'] > 0) {
            $estadoDoc = viabilidadPeor($estadoDoc, 'amarillo');
            $motivosDoc[] = sprintf('%d documento(s) vencido(s) al cierre.', $rd['vencidos']);
        }
        if ($rd['revisar'] + $rd['no_cubre'] > 0) {
            $estadoDoc = viabilidadPeor($estadoDoc, 'amarillo');
            $motivosDoc[] = sprintf('%d documento(s) por verificar o que no cubren su requisito.', $rd['revisar'] + $rd['no_cubre']);
        }
        if ($rd['por_vencer'] > 0) {
            $estadoDoc = viabilidadPeor($estadoDoc, 'amarillo');
            $motivosDoc[] = sprintf('%d documento(s) vence(n) poco después del cierre.', $rd['por_vencer']);
        }
        if ($rd['cubiertos_por_documento'] > 0) {
            $motivosDoc[] = sprintf('%d requisito(s) acreditado(s) con documento validado.', $rd['cubiertos_por_documento']);
        }
    }
    // Garantía de seriedad: si tiene fecha de vencimiento y vence antes del cierre, es inadmisible.
    if (!empty($oferta['garantia_seriedad_vence']) && $lic['fecha_cierre']) {
        $senalesDoc[] = ['clave' => 'garantia_vence', 'valor' => (string) $oferta['garantia_seriedad_vence'], 'fuente' => 'carpeta de oferta'];
        if (strtotime((string) $oferta['garantia_seriedad_vence']) < strtotime(substr((string) $lic['fecha_cierre'], 0, 10))) {
            $estadoDoc = viabilidadPeor($estadoDoc, 'rojo');
            $motivosDoc[] = 'La garantía de seriedad vence antes del cierre.';
        }
    }
    $ejes['documental'] = ['estado' => $estadoDoc, 'motivo' => implode(' ', $motivosDoc), 'senales' => $senalesDoc];

    // ---------------------------------------------------------------- Go/No-Go derivado
    $estados = array_column($ejes, 'estado');
    $go = in_array('rojo', $estados, true) ? 'no_go' : (in_array('amarillo', $estados, true) ? 'revisar' : 'go');

    $inputs = [
        'regla_version' => VIABILIDAD_REGLA_VERSION,
        'generado_at' => date('Y-m-d H:i:s'),
        'perfil_version' => $analisis['perfil_version'],
        'afinidad_score' => $afin['score'] ?? null,
        'cobertura' => $afin['cobertura'] ?? null,
        'dias_al_cierre' => $dias,
        'activa' => $activa,
        'excluyentes_pendientes' => $excluyentesPend,
        'documental' => $docs['disponible'] ? $docs['resumen'] : null,
        'presupuesto' => $vp !== null ? ['documento_id' => $presu['documento']['id'], 'estado' => $vp['estado'], 'contraste' => $vp['contraste']['estado'], 'huella' => $vp['huella'], 'regla_version' => $vp['regla_version']] : null,
        'requisitos' => $resumen['requisitos'],
        'ejes' => array_map(static fn (array $e): array => ['estado' => $e['estado'], 'senales' => $e['senales']], $ejes),
    ];

    return [
        'codigo' => $lic['codigo'],
        'licitacion' => ['codigo' => $lic['codigo'], 'nombre' => $lic['nombre']],
        'ejes' => $ejes,
        'go' => $go,
        'regla_version' => VIABILIDAD_REGLA_VERSION,
        'perfil_version' => $analisis['perfil_version'],
        'inputs' => $inputs,
        'aviso' => 'Diagnóstico determinista de viabilidad; distinto del interés y del Go humano. Una persona confirma antes de ofertar.',
    ];
}

/**
 * Persiste un diagnóstico de viabilidad en oferta_datos (columnas viab_*), con la versión de la regla y la foto de
 * insumos. Deja en Seguimiento (Interesa) si no estaba y registra el Go/No-Go en la bitácora (se puede deshacer no
 * aplica aquí: es un recálculo, pero queda el rastro). Devuelve el diagnóstico guardado.
 */
function guardarViabilidad(int $accountId, int $licitacionId, array $diag, array $autor): array
{
    $e = $diag['ejes'];
    $antes = ofertaDe($accountId, $licitacionId);
    getDB()->prepare('INSERT INTO oferta_datos (account_id, licitacion_id, viab_tecnica, viab_tecnica_motivo, viab_economica, viab_economica_motivo,
            viab_operativa, viab_operativa_motivo, viab_documental, viab_documental_motivo, viab_go, viab_regla_version, viab_inputs,
            viab_actualizado_por, viab_actualizado_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE viab_tecnica = VALUES(viab_tecnica), viab_tecnica_motivo = VALUES(viab_tecnica_motivo),
            viab_economica = VALUES(viab_economica), viab_economica_motivo = VALUES(viab_economica_motivo),
            viab_operativa = VALUES(viab_operativa), viab_operativa_motivo = VALUES(viab_operativa_motivo),
            viab_documental = VALUES(viab_documental), viab_documental_motivo = VALUES(viab_documental_motivo),
            viab_go = VALUES(viab_go), viab_regla_version = VALUES(viab_regla_version), viab_inputs = VALUES(viab_inputs),
            viab_actualizado_por = VALUES(viab_actualizado_por), viab_actualizado_at = NOW()')
        ->execute([
            $accountId, $licitacionId,
            $e['tecnica']['estado'], mb_substr($e['tecnica']['motivo'], 0, 500),
            $e['economica']['estado'], mb_substr($e['economica']['motivo'], 0, 500),
            $e['operativa']['estado'], mb_substr($e['operativa']['motivo'], 0, 500),
            $e['documental']['estado'], mb_substr($e['documental']['motivo'], 0, 500),
            $diag['go'], $diag['regla_version'], codificarJson($diag['inputs']),
            $autor['usuario_id'] ?? null,
        ]);
    // Rastro en la bitácora solo si el Go/No-Go cambió (evita ruido en recálculos idénticos).
    if (($antes['viab_go'] ?? null) !== $diag['go']) {
        asegurarSeguimiento($accountId, $licitacionId, $autor);
        registrarActividad($accountId, cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null, 'oferta', $licitacionId, 'cambio', $autor,
            'viab_go', $antes['viab_go'] ?? null, $diag['go'], $licitacionId);
    }
    return $diag;
}

/** Diagnóstico ya guardado (desde oferta_datos), o null si nunca se calculó. Forma espejo de diagnosticarViabilidad['ejes'/'go']. */
function viabilidadGuardada(array $oferta): ?array
{
    if (empty($oferta['viab_go'])) {
        return null;
    }
    $ejes = [];
    foreach (array_keys(VIABILIDAD_EJES) as $k) {
        $ejes[$k] = ['estado' => $oferta["viab_$k"] ?? null, 'motivo' => $oferta["viab_{$k}_motivo"] ?? null];
    }
    return [
        'ejes' => $ejes,
        'go' => $oferta['viab_go'],
        'regla_version' => $oferta['viab_regla_version'] ?? null,
        'actualizado_at' => $oferta['viab_actualizado_at'] ?? null,
        'inputs' => isset($oferta['viab_inputs']) ? decodificarJson($oferta['viab_inputs']) : null,
    ];
}

/** Calcula y persiste de una vez (lo usa el panel al abrir la carpeta y el endpoint de viabilidad). */
function diagnosticarYGuardarViabilidad(int $accountId, string $codigo, array $autor): ?array
{
    $diag = diagnosticarViabilidad($accountId, $codigo);
    if ($diag === null) {
        return null;
    }
    $licId = licitacionDeOferta($accountId, $codigo)['id'];
    return guardarViabilidad($accountId, $licId, $diag, $autor);
}
