<?php
/**
 * BORRADOR de propuesta comercial y de costos (journey del oferente, incremento 8; migración 049).
 *
 * Cuándo: al decidir Go (la persona pasa la licitación a «Preparando oferta», en el panel o por WhatsApp) se genera
 * automáticamente un BORRADOR; también se puede (re)generar a mano desde la carpeta o el agente. Nunca se envía ni se
 * presenta solo: queda como propuesta tipo 'comercial' en estado «borrador», versionada en oferta_propuesta_versiones
 * (append-only) y sujeta a revisión → aprobación humana con el mismo ciclo que las demás propuestas.
 *
 * Qué cruza (todo determinista y trazable, sin LLM):
 *   · Contexto de la empresa (config/contexto_empresa.php): historia, obras, certificaciones… cada una con su fuente.
 *   · La licitación: nombre, descripción, ítems de ChileCompra, criterios y requisitos cargados en la carpeta.
 *   · Costos: partidas y precios del presupuesto XLSX validado (presupuesto_oferta.php), monto estimado publicado,
 *     monto a ofertar de la carpeta y el rango histórico de precio ganador (precios.php).
 *
 * Reglas de NO INVENTAR:
 *   · Cada cifra lleva 'fuente'. Si no hay dato, el valor es null con estado 'faltante' y queda en la lista de faltantes.
 *   · Lo que no es dato sino lectura (p. ej. aplicar el rango histórico a esta licitación) va en 'supuestos'.
 *   · Un argumento por criterio solo cita evidencia que efectivamente calza (términos en común con la licitación) y
 *     dice por qué calza; si nada calza, lo dice y lo deja como faltante.
 */

require_once __DIR__ . '/propuestas.php';
require_once __DIR__ . '/geo_chile.php';
require_once __DIR__ . '/contexto_empresa.php';
require_once __DIR__ . '/presupuesto_oferta.php';
require_once __DIR__ . '/normalizar.php';

const PROPUESTA_COMERCIAL_REGLA = 'v1';
const ESTADOS_DATO_COSTO = ['dato' => 'Dato', 'calculado' => 'Calculado', 'referencia' => 'Referencia', 'faltante' => 'Dato faltante'];
/** Familias de criterio (mismas que expediente.php) → secciones del contexto que sirven de evidencia. */
const EVIDENCIA_POR_FAMILIA = [
    'experiencia' => ['obra', 'experiencia', 'hito'],
    'tecnica' => ['certificacion', 'experiencia', 'linea_negocio'],
    'plazo' => ['tamano', 'cobertura'],
    'integridad' => ['hito', 'certificacion'],
    'sustentabilidad' => ['certificacion', 'reconocimiento'],
    'servicio' => ['cobertura', 'tamano'],
    'formales' => [],
    'precio' => [],
];

/** ¿Está aplicada la 049 en lo que necesita el borrador (columna estructura + tipo 'comercial')? Cacheado. */
function propuestaComercialDisponible(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $col = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'oferta_propuesta_versiones' AND COLUMN_NAME = 'estructura'")->fetchColumn() === 1;
            $tipo = (string) getDB()->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'oferta_propuestas' AND COLUMN_NAME = 'tipo'")->fetchColumn();
            $ok = $col && str_contains($tipo, "'comercial'");
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

/* ================================================================== licitación y términos */

/** Datos de la licitación para el borrador (descripción, ubicación, ítems ChileCompra). */
function licitacionParaBorrador(int $licitacionId): array
{
    $s = getDB()->prepare('SELECT id, codigo_externo, nombre, descripcion, criterios_evaluacion, organismo_codigo, organismo_nombre, unidad_nombre, region, comuna,
            moneda, monto_estimado, fecha_publicacion, fecha_cierre, duracion_meses, link, origen FROM licitaciones WHERE id = ?');
    $s->execute([$licitacionId]);
    $l = $s->fetch() ?: throw new InvalidArgumentException('La licitación no existe.');
    $i = getDB()->prepare('SELECT correlativo, nombre_producto, descripcion, unidad, cantidad, rubro1, rubro2, rubro3 FROM licitacion_items WHERE licitacion_id = ? ORDER BY correlativo');
    $i->execute([$licitacionId]);
    $l['items'] = $i->fetchAll();
    return $l;
}

/** Texto normalizado de la licitación con el que se cruza el contexto (nombre, descripción, ítems, criterios y requisitos). */
function textoLicitacionParaCruce(array $l, array $itemsCarpeta): string
{
    $partes = [$l['nombre'], $l['descripcion'], $l['criterios_evaluacion'], $l['organismo_nombre']];
    foreach ($l['items'] as $it) {
        array_push($partes, $it['nombre_producto'], $it['descripcion'], $it['rubro1'], $it['rubro2'], $it['rubro3']);
    }
    foreach ($itemsCarpeta as $it) {
        if (in_array($it['clase'], ['requisito', 'criterio'], true)) {
            array_push($partes, preg_replace('/^DEMO\s*[—-]\s*/u', '', (string) $it['titulo']), $it['detalle']);
        }
    }
    return ' ' . normalizarTexto(implode(' ', array_filter(array_map('strval', $partes)))) . ' ';
}

/** Raíz simple (singular aproximado) para cruzar «luminarias»/«luminaria», «obras»/«obra». */
function raizTermino(string $t): string
{
    $palabras = explode(' ', $t);
    foreach ($palabras as &$p) {
        if (mb_strlen($p) > 4 && str_ends_with($p, 'es')) {
            $p = mb_substr($p, 0, -2);
        } elseif (mb_strlen($p) > 3 && str_ends_with($p, 's')) {
            $p = mb_substr($p, 0, -1);
        }
    }
    return implode(' ', $palabras);
}

/**
 * Qué términos de la entrada aparecen en el texto de la licitación (palabra o frase completa, singular o plural).
 * 'mandante público' calza si el comprador es un organismo del Estado (toda licitación de ChileCompra lo es).
 */
function terminosQueCalzan(array $entrada, string $textoLic, bool $compradorPublico): array
{
    $r = [];
    foreach (terminosEntradaContexto($entrada) as $t) {
        if ($t === 'mandante publico') {
            if ($compradorPublico) {
                $r[] = 'mandante público (el comprador es un organismo del Estado)';
            }
            continue;
        }
        if (in_array($t, ['mandante privado', 'chile', 'nacional'], true)) {
            continue;
        }
        $raiz = raizTermino($t);
        if (mb_strlen($raiz) < 4) {
            continue;
        }
        if (preg_match('/ ' . preg_quote($raiz, '/') . '(s|es)? /u', $textoLic)) {
            $r[] = $t;
        }
    }
    return array_values(array_unique($r));
}

/**
 * Palabras del rubro tan comunes en las bases que, solas, no prueban experiencia similar: suman poco y no bastan para
 * que una entrada «calce» (una obra de salud no calza con una de bolardos solo porque ambas dicen «mantención»).
 */
const TERMINOS_GENERICOS_CRUCE = ['mantencion', 'conservacion', 'reparacion', 'mejoramiento', 'construccion', 'servicio', 'servicios', 'obra', 'obras',
    'civil', 'civiles', 'obras civiles', 'obra civil', 'infraestructura', 'instalaciones', 'electricas', 'proyecto', 'ejecucion', 'obras menores'];

/**
 * Entradas de contexto que calzan con la licitación, ordenadas por cuántos términos calzan (y obras primero). Si se da
 * $tituloLic, cada término que aparece en el TÍTULO de la licitación pesa más: es lo que el mandante compra.
 */
function contextoQueCalza(array $contexto, string $textoLic, bool $compradorPublico, ?array $secciones = null, ?string $tituloLic = null): array
{
    $titulo = $tituloLic !== null ? ' ' . normalizarTexto($tituloLic) . ' ' : null;
    $peso = ['obra' => 20, 'experiencia' => 6, 'certificacion' => 2, 'hito' => 1, 'linea_negocio' => 1, 'reconocimiento' => 1, 'cobertura' => 1, 'tamano' => 0, 'historia' => 0];
    $r = [];
    foreach ($contexto as $e) {
        if ($secciones !== null && !in_array($e['seccion'], $secciones, true)) {
            continue;
        }
        $calza = terminosQueCalzan($e, $textoLic, $compradorPublico);
        $sustantivos = array_filter($calza, static fn (string $t): bool => !str_starts_with($t, 'mandante público'));
        $especificos = array_values(array_filter($sustantivos, static fn (string $t): bool => !in_array($t, TERMINOS_GENERICOS_CRUCE, true)));
        if (!$especificos) {
            continue; // calzar solo por «es un comprador público» o por palabras genéricas no es experiencia que calce
        }
        $enTitulo = $titulo !== null ? count(terminosQueCalzan(['etiquetas' => $especificos, 'titulo' => ''], $titulo, false)) : 0;
        $r[] = $e + ['calza_por' => $calza, 'puntaje' => count($especificos) * 10 + (count($sustantivos) - count($especificos)) * 3 + $enTitulo * 8
            + count($calza) + ($peso[$e['seccion']] ?? 0)];
    }
    usort($r, static fn (array $a, array $b): int => [$b['puntaje'], $b['anio'] ?? 0] <=> [$a['puntaje'], $a['anio'] ?? 0]);
    return $r;
}

/** Evidencia compacta (para la estructura y el PPT). */
function evidenciaContexto(array $e): array
{
    return ['id' => $e['id'], 'seccion' => $e['seccion'], 'titulo' => $e['titulo'], 'detalle' => $e['detalle'], 'anio' => $e['anio'], 'entidad' => $e['entidad'],
        'calza_por' => $e['calza_por'] ?? [], 'cita' => $e['fuente_cita'], 'fuente' => citaContexto($e), 'fuente_url' => $e['fuente_url'], 'es_demo' => $e['es_demo']];
}

/* ================================================================== costos */

/** Valor de costo con su procedencia. $valor string|float|null. */
function cifraCosto(mixed $valor, string $estado, string $fuente, ?string $nota = null): array
{
    return ['valor' => $valor === null || $valor === '' ? null : (string) $valor, 'estado' => $valor === null || $valor === '' ? 'faltante' : $estado,
        'fuente' => $fuente, 'nota' => $nota];
}

/**
 * Borrador de COSTOS de la licitación: partidas del presupuesto XLSX (o, si no hay, las líneas publicadas en ChileCompra
 * sin precio), totales del pie del presupuesto, referencias (estimado publicado, monto a ofertar, rango histórico de
 * precio ganador) y la lista explícita de supuestos y de datos faltantes. NUNCA pone un precio que no esté en una fuente.
 */
function borradorCostos(int $accountId, array $l, array $oferta): array
{
    $moneda = $l['moneda'] ?: 'CLP';
    $supuestos = [];
    $faltantes = [];
    $lineas = [];
    $totales = [];
    $origen = 'sin_presupuesto';
    $presu = presupuestoCarpeta($accountId, (int) $l['id']);
    $v = $presu['validacion'] ?? null;
    if ($v !== null && $v['estado'] !== 'no_legible' && $v['partidas']) {
        $origen = 'presupuesto_xlsx';
        $doc = $presu['documento'];
        $base = '«' . $doc['nombre'] . '», hoja ' . $v['hoja'];
        foreach ($v['partidas'] as $p) {
            $fila = $base . ', fila ' . $p['fila'];
            $faltaPu = $p['pu'] === null;
            $lineas[] = [
                'codigo' => $p['codigo'], 'concepto' => $p['descripcion'], 'unidad' => $p['unidad'],
                'cantidad' => cifraCosto($p['cantidad'], 'dato', $fila),
                'precio_unitario' => cifraCosto($p['pu'], 'dato', $fila . (!empty($p['pu_origen']) ? ' (precio tomado del APU)' : ' (precio escrito a mano, sin APU)')),
                'total' => cifraCosto($p['total'], 'dato', $fila),
                'apu' => !empty($p['pu_origen']),
            ];
            if ($faltaPu) {
                $faltantes[] = 'Partida ' . ($p['codigo'] ?? '') . ' «' . ($p['descripcion'] ?? 's/d') . '»: sin precio unitario en el presupuesto (' . $fila . ').';
            }
        }
        $rotulos = ['costo_directo' => 'Costo directo', 'gastos_generales' => 'Gastos generales', 'utilidades' => 'Utilidades', 'total_neto' => 'Total neto', 'iva' => 'IVA', 'total' => 'Total con IVA'];
        foreach ($rotulos as $k => $rot) {
            $t = $v['totales'][$k] ?? null;
            $totales[] = ['clave' => $k, 'concepto' => $rot] + cifraCosto($t['valor'] ?? null, 'dato', $t ? $base . ', celda ' . $t['celda'] . ($t['rotulo'] ? ' «' . $t['rotulo'] . '»' : '') : 'no está en el presupuesto');
        }
        foreach ($totales as $t) {
            if ($t['valor'] === null && in_array($t['clave'], ['costo_directo', 'total_neto'], true)) {
                $faltantes[] = $t['concepto'] . ': el presupuesto no lo trae; no se calcula a ojo.';
            }
        }
        if ($v['estado'] !== 'coherente') {
            $supuestos[] = 'El presupuesto quedó «' . $v['estado_nombre'] . '» en la validación: revisa sus hallazgos antes de usar estas cifras.';
        }
        $supuestos[] = 'Las cifras son las del archivo tal como está (validación determinista, regla ' . $v['regla_version'] . '); no se recalculan ni se ajustan a precios de mercado.';
        $moneda = $v['moneda'] ?: $moneda;
    } else {
        $origen = 'items_chilecompra';
        foreach ($l['items'] as $it) {
            $lineas[] = [
                'codigo' => (string) $it['correlativo'], 'concepto' => $it['nombre_producto'] . ($it['descripcion'] ? ' — ' . mb_strimwidth((string) $it['descripcion'], 0, 160, '…') : ''),
                'unidad' => $it['unidad'],
                'cantidad' => cifraCosto($it['cantidad'], 'dato', 'ChileCompra, ítem ' . $it['correlativo']),
                'precio_unitario' => cifraCosto(null, 'faltante', 'sin presupuesto cargado'),
                'total' => cifraCosto(null, 'faltante', 'sin presupuesto cargado'),
                'apu' => false,
            ];
        }
        $faltantes[] = 'No hay presupuesto XLSX legible en la carpeta: faltan las partidas, los precios unitarios y los APU. Súbelo asociado al anexo económico.';
        foreach (['costo_directo' => 'Costo directo', 'total_neto' => 'Total neto', 'total' => 'Total con IVA'] as $k => $rot) {
            $totales[] = ['clave' => $k, 'concepto' => $rot] + cifraCosto(null, 'faltante', 'sin presupuesto cargado');
        }
    }

    $referencias = [];
    $estimado = $l['monto_estimado'] !== null && (float) $l['monto_estimado'] > 0 ? (string) $l['monto_estimado'] : null;
    $referencias[] = ['clave' => 'monto_estimado', 'concepto' => 'Monto estimado publicado'] + cifraCosto($estimado, 'dato', 'ChileCompra (licitación ' . $l['codigo_externo'] . ')');
    if ($estimado === null) {
        $faltantes[] = 'El comprador no publicó el monto estimado.';
    }
    $montoOferta = $oferta['monto_oferta'] !== null && (float) $oferta['monto_oferta'] > 0 ? (string) $oferta['monto_oferta'] : null;
    $referencias[] = ['clave' => 'monto_oferta', 'concepto' => 'Monto a ofertar (carpeta)'] + cifraCosto($montoOferta, 'dato', 'Carpeta de oferta, «Resumen y decisión» (lo ingresó tu equipo)');
    if ($montoOferta === null) {
        $faltantes[] = 'Falta el monto a ofertar en «Resumen y decisión» de la carpeta.';
    }
    if ($estimado !== null && $montoOferta !== null) {
        $pct = round(100 * (float) $montoOferta / (float) $estimado, 1);
        $referencias[] = ['clave' => 'oferta_vs_estimado', 'concepto' => 'Oferta / estimado'] + cifraCosto((string) $pct, 'calculado', 'monto a ofertar ÷ monto estimado', 'porcentaje');
    }
    $rango = null;
    if ($l['origen'] === 'chilecompra' || $l['origen'] === null) {
        try {
            require_once __DIR__ . '/inteligencia.php';
            require_once __DIR__ . '/precios.php';
            $rango = rangoPrecioPara($accountId, 'licitaciones', $l['organismo_codigo'], $l['organismo_nombre'], $estimado !== null ? (float) $estimado : null);
        } catch (Throwable) {
            $rango = null;
        }
    }
    if ($rango !== null) {
        $fuenteRango = sprintf('Histórico de adjudicaciones (%d casos, base: %s)', $rango['casos'], $rango['base_rotulo']);
        $referencias[] = ['clave' => 'precio_ganador_mediana', 'concepto' => 'Precio ganador típico (mediana, % del estimado)'] + cifraCosto((string) round(100 * $rango['mediana'], 1), 'referencia', $fuenteRango, 'porcentaje');
        if ($rango['montos'] !== null) {
            $referencias[] = ['clave' => 'precio_ganador_rango', 'concepto' => 'Rango típico de precio ganador (p25–p75)'] + cifraCosto($rango['montos']['p25'] . '–' . $rango['montos']['p75'], 'referencia', $fuenteRango, 'rango');
        }
        $supuestos[] = 'El rango de precio ganador es histórico (' . $rango['base_rotulo'] . ') y se aplica a esta licitación como referencia, no como precio de esta obra.';
    } else {
        $faltantes[] = 'No hay suficientes adjudicaciones comparables para un rango de precio ganador de referencia.';
    }
    if ($moneda !== 'CLP') {
        $supuestos[] = 'Montos en ' . $moneda . ' (moneda de la fuente); no se convierten.';
    }

    return ['origen' => $origen, 'moneda' => $moneda, 'lineas' => $lineas, 'totales' => $totales, 'referencias' => $referencias,
        'supuestos' => array_values(array_unique($supuestos)), 'faltantes' => array_values(array_unique($faltantes)),
        'presupuesto' => $presu['documento'] ?? null, 'presupuesto_estado' => $v['estado_nombre'] ?? null];
}

/* ================================================================== propuesta */

/** Familia de un criterio por su título/detalle (reusa FAMILIAS_CRITERIO de expediente.php). */
function familiaCriterio(string $titulo, ?string $detalle = null): ?string
{
    require_once __DIR__ . '/expediente.php';
    $t = normalizarTexto(preg_replace('/^DEMO\s*[—-]\s*/u', '', $titulo) . ' ' . (string) $detalle);
    foreach (FAMILIAS_CRITERIO as $clave => [, $patron]) {
        if (preg_match($patron, normalizarTexto(preg_replace('/^DEMO\s*[—-]\s*/u', '', $titulo)))) {
            return $clave;
        }
    }
    foreach (FAMILIAS_CRITERIO as $clave => [, $patron]) {
        if (preg_match($patron, $t)) {
            return $clave;
        }
    }
    return null;
}

/** Monto legible en pesos (o la moneda dada) a partir de string/float. */
function montoBorrador(?string $v, string $moneda = 'CLP'): string
{
    if ($v === null || $v === '') {
        return 'dato faltante';
    }
    if (str_contains($v, '–')) {
        return implode(' – ', array_map(static fn (string $x): string => montoBorrador(trim($x), $moneda), explode('–', $v)));
    }
    $n = (float) $v;
    return $moneda === 'CLP' ? '$' . number_format($n, 0, ',', '.') : $moneda . ' ' . number_format($n, 2, ',', '.');
}

/**
 * Argumento para UN criterio de evaluación real de la licitación: qué se puede decir, con qué evidencia (citada) y qué
 * falta. 'fuerza': fuerte (evidencia directa), media (evidencia parcial), sin_evidencia.
 */
function argumentoCriterio(array $criterio, ?string $familia, array $contexto, string $textoLic, array $costos, array $requisitos, array $l, ?array $tecnica): array
{
    $evid = [];
    $faltan = [];
    $texto = '';
    $fuerza = 'sin_evidencia';
    $ref = static fn (string $k): ?array => array_values(array_filter($costos['referencias'], static fn (array $r): bool => $r['clave'] === $k))[0] ?? null;
    switch ($familia) {
        case 'precio':
            $mo = $ref('monto_oferta');
            $pct = $ref('oferta_vs_estimado');
            $rango = $ref('precio_ganador_rango');
            $med = $ref('precio_ganador_mediana');
            if ($mo && $mo['valor'] !== null) {
                $texto = 'Oferta de ' . montoBorrador($mo['valor'], $costos['moneda']);
                if ($pct) {
                    $texto .= ' (' . str_replace('.', ',', $pct['valor']) . ' % del monto estimado publicado)';
                }
                $texto .= '.';
                if ($med) {
                    $texto .= ' Referencia histórica: el precio ganador típico es ' . str_replace('.', ',', $med['valor']) . ' % del estimado'
                        . ($rango ? ' (rango ' . montoBorrador($rango['valor'], $costos['moneda']) . ')' : '') . '.';
                    $texto .= ' Si el criterio premia el menor precio, conviene contrastar la oferta con ese rango antes de cerrarla.';
                }
                $fuerza = $pct ? 'fuerte' : 'media';
            } else {
                $texto = 'Sin monto a ofertar no se puede argumentar el precio.';
                $faltan[] = 'Monto a ofertar (carpeta → Resumen y decisión).';
            }
            if ($costos['origen'] !== 'presupuesto_xlsx') {
                $faltan[] = 'Presupuesto con partidas y APU que respalde el precio.';
            }
            break;
        case 'plazo':
            $texto = $l['duracion_meses'] ? 'La licitación publica una duración de ' . (int) $l['duracion_meses'] . ' mes(es).' : 'La carpeta no tiene el plazo de ejecución a ofertar.';
            $faltan[] = 'Plazo de ejecución ofertado y su programa (carta Gantt): no hay dato en la carpeta; no se propone un plazo a ojo.';
            foreach (contextoQueCalza($contexto, $textoLic, true, ['tamano']) as $e) {
                $evid[] = evidenciaContexto($e);
            }
            if (!$evid) {
                foreach (array_slice(array_values(array_filter($contexto, static fn (array $e): bool => $e['seccion'] === 'tamano')), 0, 2) as $e) {
                    $evid[] = evidenciaContexto($e + ['calza_por' => ['capacidad para dotar la obra']]);
                }
            }
            $fuerza = $evid ? 'media' : 'sin_evidencia';
            if ($evid) {
                $texto .= ' Como respaldo de capacidad para cumplir plazos, la empresa acredita: ' . implode('; ', array_map(static fn (array $x): string => $x['titulo'], $evid)) . '.';
            }
            break;
        default:
            $secciones = EVIDENCIA_POR_FAMILIA[$familia ?? ''] ?? ['obra', 'experiencia', 'certificacion'];
            $calzan = $secciones ? contextoQueCalza($contexto, $textoLic, true, $secciones) : [];
            if ($familia === 'tecnica' || $familia === 'sustentabilidad' || $familia === 'integridad') {
                // Las certificaciones calzan con el criterio por su tema (calidad, ambiente, seguridad, integridad), no por la obra.
                $temas = ['tecnica' => '/calidad|iso 9001|bim|seguridad|iso 45001/', 'sustentabilidad' => '/ambient|iso 14001|genero|3262|sustentab|sostenib/',
                    'integridad' => '/prevencion de delitos|integridad|compliance/'][$familia];
                foreach ($contexto as $e) {
                    if (in_array($e['seccion'], ['certificacion', 'hito', 'reconocimiento'], true)
                        && preg_match($temas, normalizarTexto($e['titulo'] . ' ' . implode(' ', $e['etiquetas'])))) {
                        $calzan[] = $e + ['calza_por' => ['tema del criterio: ' . (FAMILIAS_CRITERIO[$familia][0] ?? $familia)], 'puntaje' => 5];
                    }
                }
            }
            $vistos = [];
            foreach ($calzan as $e) {
                if (!isset($vistos[$e['id']])) {
                    $vistos[$e['id']] = true;
                    $evid[] = evidenciaContexto($e);
                }
            }
            $evid = array_slice($evid, 0, 4);
            if ($evid) {
                $fuerza = count($evid) >= 2 ? 'fuerte' : 'media';
                $texto = 'Evidencia de la empresa que calza con lo que pide esta licitación: ' . implode('; ', array_map(
                    static fn (array $x): string => $x['titulo'] . ($x['anio'] ? ' (' . $x['anio'] . ')' : '') . ' — calza por ' . implode(', ', array_slice($x['calza_por'], 0, 4)), $evid)) . '.';
            } else {
                $texto = 'El contexto de la empresa no tiene evidencia que calce con este criterio.';
                $faltan[] = 'Agregar al contexto de la empresa experiencia u obras de este tipo (con su fuente).';
            }
            if ($familia === 'experiencia') {
                foreach ($requisitos as $r) {
                    if (preg_match('/experiencia|obras? similar|certificad/', normalizarTexto($r['titulo'] . ' ' . $r['detalle']))) {
                        $faltan[] = 'Las bases piden: «' . preg_replace('/^DEMO\s*[—-]\s*/u', '', $r['titulo']) . '»' . ($r['detalle'] ? ' (' . $r['detalle'] . ')' : '')
                            . '. Verifica que estas obras se puedan acreditar con certificados del mandante.';
                    }
                }
            }
            if ($familia === 'tecnica' && $tecnica !== null) {
                $texto .= ' La propuesta técnica de la carpeta (' . $tecnica['rotulo'] . ') desarrolla la metodología.';
            }
    }
    return ['criterio' => preg_replace('/^DEMO\s*[—-]\s*/u', '', $criterio['titulo']), 'detalle' => $criterio['detalle'] ?? null,
        'ponderacion' => $criterio['ponderacion'] ?? null, 'familia' => $familia, 'familia_nombre' => $familia !== null ? (FAMILIAS_CRITERIO[$familia][0] ?? $familia) : 'Otro',
        'fuente_criterio' => $criterio['fuente'] ?? 'Carpeta de oferta, criterios de evaluación', 'argumento' => $texto, 'fuerza' => $fuerza, 'evidencias' => $evid, 'faltantes' => $faltan];
}

/**
 * Arma el borrador estructurado (sin guardarlo). Devuelve ['estructura' => [...], 'contenido' => texto, 'insumos' => [...]].
 */
function armarBorradorComercial(int $accountId, int $licitacionId, string $motivo = 'manual'): array
{
    require_once __DIR__ . '/expediente.php';
    $l = licitacionParaBorrador($licitacionId);
    $oferta = ofertaDe($accountId, $licitacionId);
    $items = itemsOferta($accountId, $licitacionId);
    $contexto = contextoEmpresa($accountId);
    $porSeccion = [];
    foreach ($contexto as $e) {
        $porSeccion[$e['seccion']][] = $e;
    }
    $textoLic = textoLicitacionParaCruce($l, $items);
    $compradorPublico = in_array($l['origen'], ['chilecompra', null], true);
    $costos = borradorCostos($accountId, $l, $oferta);
    // Solo el nombre de la cuenta: la propuesta (y el enlace público) no expone RUT, correos ni otros datos de la cuenta.
    $cuenta = getDB()->prepare('SELECT nombre FROM accounts WHERE id = ?');
    $cuenta->execute([$accountId]);
    $emp = ['nombre' => $cuenta->fetchColumn() ?: null];

    // Propuesta técnica de la carpeta (aprobada si la hay; si no, la versión actual en borrador).
    $tecnica = null;
    $pt = propuestaPorTipo($accountId, $licitacionId, 'tecnica');
    if ($pt !== null && $pt['version_actual'] > 0) {
        $vn = $pt['version_aprobada'] ?? $pt['version_actual'];
        $vt = versionPropuesta($accountId, $pt['id'], $vn);
        if ($vt && trim((string) $vt['contenido']) !== '') {
            $tecnica = ['rotulo' => 'v' . $vn . ($pt['version_aprobada'] ? ' aprobada' : ' en ' . mb_strtolower(ESTADOS_PROPUESTA[$pt['estado']])),
                'titulo' => $vt['titulo'], 'resumen' => mb_strimwidth(trim((string) $vt['contenido']), 0, 900, '…'), 'fuente' => 'Propuesta técnica de la carpeta, v' . $vn];
        }
    }

    // Criterios reales: los de la carpeta (con ponderación); si no hay, los publicados en ChileCompra.
    $criterios = [];
    foreach ($items as $it) {
        if ($it['clase'] === 'criterio' && !$it['anulado']) {
            $criterios[] = ['titulo' => $it['titulo'], 'detalle' => $it['detalle'], 'ponderacion' => $it['ponderacion'],
                'fuente' => 'Carpeta de oferta' . ($it['fuente_archivo'] ? ' · ' . $it['fuente_archivo'] . ($it['fuente_pagina'] ? ' p. ' . $it['fuente_pagina'] : '') : ' · criterios de evaluación')];
        }
    }
    if (!$criterios && trim((string) $l['criterios_evaluacion']) !== '') {
        foreach (array_filter(array_map('trim', explode(';', (string) $l['criterios_evaluacion']))) as $c) {
            $pond = preg_match('/(\d+(?:[.,]\d+)?)\s*%/', $c, $m) ? (float) str_replace(',', '.', $m[1]) : null;
            $criterios[] = ['titulo' => $c, 'detalle' => null, 'ponderacion' => $pond, 'fuente' => 'ChileCompra, criterios publicados'];
        }
    }
    usort($criterios, static fn (array $a, array $b): int => ($b['ponderacion'] ?? -1) <=> ($a['ponderacion'] ?? -1));
    $requisitos = array_values(array_filter($items, static fn (array $i): bool => $i['clase'] === 'requisito' && !$i['anulado']));
    $argumentos = array_map(static fn (array $c): array => argumentoCriterio($c, familiaCriterio($c['titulo'], $c['detalle']), $contexto, $textoLic, $costos, $requisitos, $l, $tecnica), $criterios);

    $calzaExp = array_map('evidenciaContexto', array_slice(contextoQueCalza($contexto, $textoLic, $compradorPublico, ['obra', 'experiencia', 'linea_negocio', 'hito'], (string) $l['nombre']), 0, 6));
    $calzaCert = array_map('evidenciaContexto', array_slice(contextoQueCalza($contexto, $textoLic, $compradorPublico, ['certificacion', 'reconocimiento']), 0, 4));
    // Certificaciones relevantes por criterio (calidad/seguridad/ambiente) aunque no compartan palabras con la obra.
    foreach ($argumentos as $a) {
        foreach ($a['evidencias'] as $ev) {
            if (in_array($ev['seccion'], ['certificacion', 'reconocimiento'], true) && !in_array($ev['id'], array_column($calzaCert, 'id'), true)) {
                $calzaCert[] = $ev;
            }
        }
    }

    $faltantes = $costos['faltantes'];
    if (!$contexto) {
        $faltantes[] = contextoEmpresaDisponible() ? 'La empresa no tiene contexto cargado (historia, obras, certificaciones): la propuesta no puede argumentar experiencia.'
            : 'Falta aplicar la migración 049 para guardar el contexto de la empresa.';
    }
    if (!$criterios) {
        $faltantes[] = 'La carpeta no tiene criterios de evaluación cargados y ChileCompra no los publica: la propuesta no puede orientarse a cómo se evalúa.';
    }
    if ($tecnica === null) {
        $faltantes[] = 'No hay propuesta técnica redactada en la carpeta para resumir.';
    }
    foreach ($argumentos as $a) {
        foreach ($a['faltantes'] as $f) {
            $faltantes[] = $a['criterio'] . ': ' . $f;
        }
    }
    $pendientesReq = array_values(array_filter($requisitos, static fn (array $r): bool => $r['estado'] === 'pendiente'));

    $estructura = [
        'tipo' => 'propuesta_comercial', 'regla_version' => PROPUESTA_COMERCIAL_REGLA, 'generado_at' => date('Y-m-d H:i:s'), 'motivo' => $motivo,
        'aviso' => 'BORRADOR generado automáticamente a partir de los datos de la carpeta y del contexto de la empresa. No se envía ni se presenta solo: requiere revisión y aprobación humana.',
        'demo' => contextoTieneDemo($contexto),
        'empresa' => [
            'nombre' => $emp['nombre'],
            'historia' => array_map('evidenciaContexto', $porSeccion['historia'] ?? []),
            'hitos' => array_map('evidenciaContexto', $porSeccion['hito'] ?? []),
            'lineas_negocio' => array_map('evidenciaContexto', $porSeccion['linea_negocio'] ?? []),
            'tamano' => array_map('evidenciaContexto', $porSeccion['tamano'] ?? []),
            'cobertura' => array_map('evidenciaContexto', $porSeccion['cobertura'] ?? []),
        ],
        'licitacion' => [
            'codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'], 'organismo' => $l['organismo_nombre'], 'unidad' => $l['unidad_nombre'],
            'region' => $l['region'], 'comuna' => $l['comuna'], 'moneda' => $l['moneda'], 'monto_estimado' => $l['monto_estimado'],
            'fecha_cierre' => $l['fecha_cierre'], 'duracion_meses' => $l['duracion_meses'], 'link' => $l['link'],
        ],
        'experiencia_calza' => $calzaExp,
        'certificaciones_calzan' => array_slice($calzaCert, 0, 5),
        'entendimiento' => [
            'descripcion' => $l['descripcion'] ? mb_strimwidth(trim((string) $l['descripcion']), 0, 1200, '…') : null,
            'fuente' => 'ChileCompra, ficha de la licitación ' . $l['codigo_externo'],
            'items' => array_map(static fn (array $i): array => ['correlativo' => $i['correlativo'], 'producto' => $i['nombre_producto'], 'cantidad' => $i['cantidad'], 'unidad' => $i['unidad']], $l['items']),
            'requisitos' => array_map(static fn (array $r): array => ['titulo' => preg_replace('/^DEMO\s*[—-]\s*/u', '', $r['titulo']), 'excluyente' => $r['excluyente'], 'estado' => $r['estado']], $requisitos),
        ],
        'criterios' => $argumentos,
        'propuesta_tecnica' => $tecnica,
        'costos' => $costos,
        'cierre' => [
            'proximos_pasos' => array_values(array_filter([
                'Revisar este borrador y corregir lo que no corresponda (cada cambio queda como versión nueva).',
                $pendientesReq ? 'Completar ' . count($pendientesReq) . ' requisito(s) pendiente(s): ' . implode('; ', array_map(static fn (array $r): string => preg_replace('/^DEMO\s*[—-]\s*/u', '', $r['titulo']), array_slice($pendientesReq, 0, 3))) . '.' : null,
                $costos['origen'] !== 'presupuesto_xlsx' ? 'Subir el presupuesto XLSX (partidas + APU) para reemplazar los datos faltantes de costos.' : null,
                $l['fecha_cierre'] ? 'Presentar antes del cierre: ' . date('d-m-Y H:i', strtotime((string) $l['fecha_cierre'])) . ' (lo hace una persona en Mercado Público).' : null,
            ])),
        ],
        'faltantes' => array_values(array_unique($faltantes)),
    ];
    $estructura['fuentes'] = fuentesBorrador($estructura);
    // Incremento 10: capa de REDACCIÓN (lo que se itera con IA en la Fase 1). Arranca determinista, desde los datos.
    $estructura['redaccion'] = redaccionInicial($estructura);
    return ['estructura' => $estructura, 'contenido' => textoBorradorComercial($estructura),
        'insumos' => ['regla_version' => PROPUESTA_COMERCIAL_REGLA, 'motivo' => $motivo, 'criterios' => count($criterios), 'contexto' => count($contexto),
            'costos_origen' => $costos['origen'], 'presupuesto' => $costos['presupuesto']['nombre'] ?? null, 'demo' => $estructura['demo']]];
}

/** Lista única de fuentes citadas en el borrador (para la lámina de fuentes y el enlace en vivo). */
function fuentesBorrador(array $e): array
{
    $f = [];
    $agregar = static function (?string $titulo, ?string $url) use (&$f): void {
        if ($titulo === null && $url === null) {
            return;
        }
        $k = $url ?? $titulo;
        $f[$k] ??= ['titulo' => $titulo ?? $url, 'url' => $url];
    };
    $evs = array_merge($e['empresa']['historia'], $e['empresa']['hitos'], $e['empresa']['lineas_negocio'], $e['empresa']['tamano'], $e['empresa']['cobertura'],
        $e['experiencia_calza'], $e['certificaciones_calzan']);
    foreach ($e['criterios'] as $c) {
        $evs = array_merge($evs, $c['evidencias']);
    }
    foreach ($evs as $ev) {
        $agregar(preg_replace('/, p\. .*$| — https?:.*$/u', '', $ev['fuente']), $ev['fuente_url']);
    }
    $agregar('ChileCompra — ficha de la licitación ' . $e['licitacion']['codigo'], $e['licitacion']['link']);
    if (!empty($e['costos']['presupuesto'])) {
        $agregar('Presupuesto de la carpeta: ' . $e['costos']['presupuesto']['nombre'], null);
    }
    return array_values($f);
}

/** Primeras $n oraciones de un texto (para la redacción inicial; no corta palabras). */
function primerasOraciones(?string $t, int $n = 1): string
{
    $t = trim(preg_replace('/\s+/u', ' ', (string) $t));
    if ($t === '') {
        return '';
    }
    $partes = preg_split('/(?<=[.!?])\s+(?=[A-ZÁÉÍÓÚÑ«"])/u', $t) ?: [$t];
    return trim(implode(' ', array_slice($partes, 0, $n)));
}

/** Título legible si viene TODO EN MAYÚSCULAS (como publica ChileCompra). */
function tituloLegibleBorrador(string $t): string
{
    return $t !== '' && mb_strtoupper($t) === $t ? mb_strtoupper(mb_substr(mb_strtolower($t), 0, 1)) . mb_substr(mb_strtolower($t), 1) : $t;
}

/**
 * Redacción inicial (incremento 10): el texto comercial que se itera con IA en la Fase 1 — título, resumen ejecutivo,
 * propuesta de valor, enfoque, alcance y cierre. Sale SOLO de los datos ya armados (nada inventado; lo que falta lo
 * dice). Los argumentos por criterio, los costos y la evidencia siguen siendo los de la estructura.
 */
function redaccionInicial(array $e): array
{
    $l = $e['licitacion'];
    $emp = $e['empresa']['nombre'] ?? 'La empresa';
    $nombre = tituloLegibleBorrador((string) $l['nombre']);
    $mandante = $l['organismo'] ?: 'el mandante';
    $exp = array_slice($e['experiencia_calza'] ?? [], 0, 3);
    $resumen = $emp . ' propone ejecutar «' . $nombre . '» para ' . $mandante . '.';
    $resumen .= $exp ? ' Su experiencia que calza con el encargo: ' . implode('; ', array_map(static fn (array $x): string => $x['titulo'], $exp)) . '.'
        : ' Falta acreditar experiencia que calce con este encargo (hay que completar el contexto de la empresa).';
    $valor = [];
    foreach (array_slice($e['criterios'] ?? [], 0, 4) as $c) {
        if (($c['fuerza'] ?? '') !== 'sin_evidencia' && trim((string) $c['argumento']) !== '') {
            $valor[] = $c['criterio'] . ': ' . primerasOraciones($c['argumento']);
        }
    }
    if (!$valor) {
        $valor[] = 'Dato faltante: no hay criterios con evidencia para argumentar la propuesta de valor.';
    }
    $t = $e['propuesta_tecnica'] ?? null;
    $enfoque = $t ? primerasOraciones($t['resumen'], 2) : 'Dato faltante: no hay propuesta técnica redactada en la carpeta para describir el enfoque.';
    $items = $e['entendimiento']['items'] ?? [];
    $alcance = $items ? 'El encargo comprende ' . count($items) . ' ítem(s) publicados en ChileCompra: '
            . implode('; ', array_map(static fn (array $i): string => (string) $i['producto'], array_slice($items, 0, 3))) . (count($items) > 3 ? '; entre otros' : '') . '.'
        : (($d = primerasOraciones($e['entendimiento']['descripcion'] ?? null)) !== '' ? $d : 'Dato faltante: la licitación no publica ítems ni descripción del alcance.');
    return [
        'titulo' => 'Propuesta comercial para ' . mb_strimwidth($nombre, 0, 170, '…'),
        'resumen' => $resumen,
        'propuesta_valor' => $valor,
        'enfoque' => $enfoque,
        'alcance' => $alcance,
        'cierre' => $emp . ' queda a disposición de ' . $mandante . ' para aclarar cualquier punto de esta propuesta.',
    ];
}

/** La estructura con su redacción (las versiones anteriores al incremento 10 no la tienen: se arma desde los datos). */
function asegurarRedaccion(array $e): array
{
    if (!isset($e['redaccion']) || !is_array($e['redaccion'])) {
        $e['redaccion'] = redaccionInicial($e);
    }
    return $e;
}

/** Versión en texto del borrador (contenido editable de la versión; también lo usa WhatsApp). */
function textoBorradorComercial(array $e): string
{
    $l = $e['licitacion'];
    $r = asegurarRedaccion($e)['redaccion'];
    $s = "BORRADOR DE PROPUESTA COMERCIAL — " . $l['codigo'] . "\n" . $l['nombre'] . "\n" . $l['organismo'] . "\n";
    $s .= $e['aviso'] . "\n";
    if ($e['demo']) {
        $s .= "ATENCIÓN: el contexto de la empresa es FICTICIO, de DEMOSTRACIÓN (no describe una empresa real).\n";
    }
    $s .= "\n" . mb_strtoupper($r['titulo']) . "\n\nRESUMEN EJECUTIVO\n" . $r['resumen'] . "\n\nPROPUESTA DE VALOR\n";
    foreach ($r['propuesta_valor'] as $x) {
        $s .= '- ' . $x . "\n";
    }
    $s .= "\nENFOQUE\n" . $r['enfoque'] . "\n\nALCANCE\n" . $r['alcance'] . "\n";
    $s .= "\n1. QUIÉNES SOMOS\n";
    foreach (array_merge($e['empresa']['historia'], array_slice($e['empresa']['tamano'], 0, 3)) as $x) {
        $s .= '- ' . $x['titulo'] . ' [' . $x['fuente'] . "]\n";
    }
    $s .= "\n2. EXPERIENCIA Y LOGROS QUE CALZAN CON ESTA LICITACIÓN\n";
    foreach (array_merge($e['experiencia_calza'], $e['certificaciones_calzan']) as $x) {
        $s .= '- ' . $x['titulo'] . ($x['anio'] ? ' (' . $x['anio'] . ')' : '') . ' — calza por: ' . implode(', ', $x['calza_por']) . ' [' . $x['fuente'] . "]\n";
    }
    if (!$e['experiencia_calza'] && !$e['certificaciones_calzan']) {
        $s .= "- (sin evidencia que calce: completar el contexto de la empresa)\n";
    }
    $s .= "\n3. ENTENDIMIENTO DEL ENCARGO\n" . ($e['entendimiento']['descripcion'] ?? '(la licitación no publica descripción)') . ' [' . $e['entendimiento']['fuente'] . "]\n";
    $s .= "\n4. RESPUESTA A LOS CRITERIOS DE EVALUACIÓN\n";
    foreach ($e['criterios'] as $c) {
        $s .= '- ' . $c['criterio'] . ($c['ponderacion'] !== null ? ' (' . rtrim(rtrim(number_format((float) $c['ponderacion'], 2, ',', ''), '0'), ',') . ' %)' : '') . ': ' . $c['argumento'] . "\n";
        foreach ($c['faltantes'] as $f) {
            $s .= '  · Falta: ' . $f . "\n";
        }
    }
    if (!$e['criterios']) {
        $s .= "- (sin criterios cargados)\n";
    }
    $s .= "\n5. PROPUESTA TÉCNICA (RESUMEN)\n" . ($e['propuesta_tecnica'] ? $e['propuesta_tecnica']['resumen'] . ' [' . $e['propuesta_tecnica']['fuente'] . "]\n" : "(no hay propuesta técnica redactada)\n");
    $c = $e['costos'];
    $s .= "\n6. RESUMEN DE COSTOS (" . ($c['origen'] === 'presupuesto_xlsx' ? 'del presupuesto ' . ($c['presupuesto']['nombre'] ?? '') : 'sin presupuesto cargado') . ")\n";
    foreach (array_merge($c['totales'], $c['referencias']) as $t) {
        $s .= '- ' . $t['concepto'] . ': ' . valorCostoTexto($t, $c['moneda']) . ' [' . $t['fuente'] . "]\n";
    }
    foreach ($c['supuestos'] as $x) {
        $s .= '  Supuesto: ' . $x . "\n";
    }
    $s .= "\n7. CIERRE Y PRÓXIMOS PASOS\n" . $r['cierre'] . "\n";
    foreach ($e['cierre']['proximos_pasos'] as $x) {
        $s .= '- ' . $x . "\n";
    }
    $s .= "\nDATOS FALTANTES\n";
    foreach ($e['faltantes'] as $x) {
        $s .= '- ' . $x . "\n";
    }
    return mb_substr($s, 0, MAX_CONTENIDO_PROPUESTA);
}

/** Valor de una cifra de costos para mostrar (respeta faltante, porcentaje y rango). */
function valorCostoTexto(array $t, string $moneda): string
{
    if ($t['valor'] === null) {
        return 'dato faltante';
    }
    return match ($t['nota'] ?? null) {
        'porcentaje' => str_replace('.', ',', $t['valor']) . ' %',
        'rango' => montoBorrador($t['valor'], $moneda),
        default => montoBorrador($t['valor'], $moneda),
    };
}

/* ================================================================== persistencia */

/** La propuesta comercial de la licitación, o null. */
function propuestaComercial(int $accountId, int $licitacionId): ?array
{
    return propuestaComercialDisponible() ? propuestaPorTipo($accountId, $licitacionId, 'comercial') : null;
}

/** Una versión de la comercial con su estructura decodificada. */
function versionComercial(int $accountId, int $propuestaId, int $version): ?array
{
    $v = versionPropuesta($accountId, $propuestaId, $version);
    if ($v === null) {
        return null;
    }
    $v['estructura'] = isset($v['estructura']) && $v['estructura'] !== null && $v['estructura'] !== '' ? json_decode((string) $v['estructura'], true) : null;
    return $v;
}

/**
 * Genera y guarda una versión NUEVA del borrador comercial (crea la propuesta si no existe). Queda en «borrador»
 * (si estaba aprobada, se reabre: es otra versión). Devuelve ['propuesta', 'version' (con estructura)].
 */
function generarBorradorComercial(int $accountId, int $licitacionId, array $autor, string $motivo = 'manual'): array
{
    if (!propuestaComercialDisponible()) {
        throw new InvalidArgumentException('El borrador de propuesta comercial aún no está activado (falta aplicar la migración 049).');
    }
    require_once __DIR__ . '/propuesta_fases.php';
    if (($actual = propuestaComercial($accountId, $licitacionId)) !== null) {
        exigirFase1($accountId, $actual, 'regenerar el borrador');
    }
    $b = armarBorradorComercial($accountId, $licitacionId, $motivo);
    $l = $b['estructura']['licitacion'];
    $p = insertarVersionPropuesta($accountId, $licitacionId, 'comercial', [
        'titulo' => 'Borrador propuesta comercial — ' . mb_strimwidth((string) $l['nombre'], 0, 200, '…'),
        'contenido' => $b['contenido'], 'insumos' => $b['insumos'],
    ], $autor, $b['estructura']);
    // Incremento 10: cada versión es una ronda con su nota (control de cambios de la Fase 1).
    require_once __DIR__ . '/propuesta_fases.php';
    registrarRondaPropuesta($accountId, $p['id'], $p['version_actual'], 'generado', $motivo === 'go'
        ? 'Borrador inicial generado al decidir Go, desde los datos de la carpeta y el contexto de la empresa.'
        : 'Borrador regenerado desde los datos de hoy (contexto, carpeta y presupuesto); reemplaza la redacción anterior.', null, null, $autor);
    return ['propuesta' => $p, 'version' => versionComercial($accountId, $p['id'], $p['version_actual'])];
}

/**
 * Gancho del Go: al pasar a «Preparando oferta» genera el borrador SOLO si aún no existe (no pisa ni versiona de más
 * lo que la persona ya trabajó). Nunca rompe el cambio de estado: si falla, lo registra y devuelve null.
 */
function generarBorradorComercialSiGo(int $accountId, int $licitacionId, array $autor): ?array
{
    try {
        if (!propuestaComercialDisponible() || propuestaComercial($accountId, $licitacionId) !== null) {
            return null;
        }
        return generarBorradorComercial($accountId, $licitacionId, ['usuario_id' => $autor['usuario_id'] ?? null, 'api_key_id' => $autor['api_key_id'] ?? null,
            'origen' => 'sistema'], 'go');
    } catch (Throwable $e) {
        logMsg('error', 'Borrador comercial al decidir Go: ' . $e->getMessage(), ['account_id' => $accountId, 'licitacion_id' => $licitacionId]);
        return null;
    }
}

/** El borrador comercial como lo ve el agente / la API (sin todo el detalle de partidas). */
function borradorComercialParaApi(int $accountId, int $licitacionId, ?int $version = null): array
{
    if (!propuestaComercialDisponible()) {
        return ['disponible' => false, 'mensaje' => 'El borrador de propuesta comercial no está activado (falta la migración 049).'];
    }
    $p = propuestaComercial($accountId, $licitacionId);
    if ($p === null || $p['version_actual'] < 1) {
        return ['disponible' => true, 'borrador' => null, 'mensaje' => 'Aún no hay borrador comercial. Se genera al pasar la licitación a «Preparando oferta» o con generar_borrador_comercial.'];
    }
    $v = versionComercial($accountId, $p['id'], $version ?? $p['version_actual']);
    $e = $v['estructura'] ?? null;
    return [
        'disponible' => true,
        'borrador' => [
            'propuesta_id' => $p['id'], 'estado' => $p['estado'], 'estado_nombre' => ESTADOS_PROPUESTA[$p['estado']], 'version' => $v['version'] ?? null,
            'version_actual' => $p['version_actual'], 'version_aprobada' => $p['version_aprobada'], 'generado_at' => $e['generado_at'] ?? $v['created_at'] ?? null,
            'usa_datos_demo' => $e['demo'] ?? false, 'aviso' => $e['aviso'] ?? null,
            'criterios' => array_map(static fn (array $c): array => ['criterio' => $c['criterio'], 'ponderacion' => $c['ponderacion'], 'fuerza' => $c['fuerza'],
                'argumento' => $c['argumento'], 'evidencias' => array_map(static fn (array $x): string => $x['titulo'] . ' [' . $x['fuente'] . ']', $c['evidencias']), 'faltantes' => $c['faltantes']], $e['criterios'] ?? []),
            'experiencia_que_calza' => array_map(static fn (array $x): string => $x['titulo'] . ' — calza por ' . implode(', ', $x['calza_por']), $e['experiencia_calza'] ?? []),
            'costos' => $e === null ? null : ['origen' => $e['costos']['origen'], 'moneda' => $e['costos']['moneda'],
                'totales' => array_map(static fn (array $t): array => ['concepto' => $t['concepto'], 'valor' => $t['valor'], 'estado' => $t['estado'], 'fuente' => $t['fuente']], $e['costos']['totales']),
                'referencias' => array_map(static fn (array $t): array => ['concepto' => $t['concepto'], 'valor' => $t['valor'], 'estado' => $t['estado'], 'fuente' => $t['fuente'], 'nota' => $t['nota']], $e['costos']['referencias']),
                'partidas' => count($e['costos']['lineas']), 'supuestos' => $e['costos']['supuestos']],
            'faltantes' => $e['faltantes'] ?? [],
        ],
        'nota' => 'Es un BORRADOR: no se envía ni se presenta solo. Montos como texto exacto: no los redondees ni inventes. Los datos faltantes van como null.',
    ];
}
