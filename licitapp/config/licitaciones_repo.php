<?php
/**
 * Guardado, versionado y lectura de licitaciones.
 *
 * Fusión entre fuentes (ZIP y API):
 * - Un valor vacío nunca borra uno existente (la API no trae sector ni criterios; el ZIP no trae hora de cierre).
 * - Si el dato entrante es más antiguo que el guardado (source_updated_at), solo completa vacíos.
 * - Una fecha sin hora (ZIP) no pisa la misma fecha con hora exacta (API).
 * - Un cambio en los campos de la huella sube la versión, queda en licitacion_versiones y deja
 *   desactualizadas las oportunidades calculadas con la versión anterior.
 */

require_once __DIR__ . '/normalizar.php';
require_once __DIR__ . '/geo_chile.php';

const CAMPOS_HUELLA = ['codigo_estado', 'fecha_cierre', 'monto_estimado', 'moneda', 'tipo', 'nombre', 'descripcion', 'criterios_evaluacion'];

/**
 * Filtro para consultas globales sobre el índice de ChileCompra: ignora las privadas, que son de cada cuenta.
 * Úsalo en cualquier consulta que no esté acotada por account_id: mercados, frescura, listados de regiones,
 * organismos, calibración, refresco, etc.
 */
const SQL_LICITACIONES_PUBLICAS = "l.origen = 'chilecompra'";

/**
 * Códigos de estado. El ZIP usa más códigos que la API: "Adjudicada" llega como 8, 9 o 10; "Revocada" como 15
 * (18 en la API); "Cerrada" como 6 y 11–14; "Suspendida" como 16 (19 en la API). Verificado con 2023–2026.
 */
const ESTADOS_ADJUDICADA = [8, 9, 10];
const ESTADOS_DESIERTA_REVOCADA = [7, 15, 18];
const ESTADOS_CERRADA = [6, 7, 11, 12, 13, 14, 15, 16, 18, 19];
const SQL_ADJUDICADA = 'l.codigo_estado IN (8, 9, 10)';
const SQL_DESIERTA_REVOCADA = 'l.codigo_estado IN (7, 15, 18)';

/** Licitación abierta a ofertas. El ZIP solo trae día de cierre: se considera abierta hasta el fin de ese día. */
const SQL_ACTIVA = "(l.codigo_estado = 5 AND (l.fecha_cierre IS NULL OR l.fecha_cierre >= NOW()
    OR (TIME(l.fecha_cierre) = '00:00:00' AND DATE(l.fecha_cierre) >= CURDATE())))";

/**
 * Tramos en UTM por tipo de licitación de Mercado Público (desde, hasta excluido; null = sin tope): L1/E2 menos de 100,
 * LE/CO de 100 a menos de 1.000, LP/B2 de 1.000 a menos de 2.000, LQ/H2 de 2.000 a menos de 5.000, LR/I2 5.000 o más.
 * (LP decía 1.000–5.000: el tramo 2.000–5.000 es de LQ.) Sirven cuando el monto no es público y para descartar outliers.
 */
const TRAMOS_UTM_POR_TIPO = [
    'L1' => [0, 100], 'E2' => [0, 100],
    'LE' => [100, 1000], 'CO' => [100, 1000],
    'LP' => [1000, 2000], 'B2' => [1000, 2000],
    'LQ' => [2000, 5000], 'H2' => [2000, 5000],
    'LR' => [5000, null], 'I2' => [5000, null],
];

/**
 * Filtro «Monto» (tamano): por el tipo de licitación, que es el tramo legal en UTM y existe aunque el monto no sea
 * público (la mitad de las licitaciones lo ocultan). Los rangos no se tocan: [desde, hasta) en UTM. Las licitaciones
 * cuyo tipo no tiene tramo (O1/O2 de obras, LS de servicios personales, sin tipo) entran por su monto estimado en CLP;
 * las que tampoco tienen monto no caben en ningún rango y se informan aparte (filtro tamano_sin_clasificar).
 */
const TAMANOS_LICITACION = [
    'chica' => ['tipos' => ['L1', 'E2'], 'utm' => [0, 100]],
    'mediana' => ['tipos' => ['LE', 'CO'], 'utm' => [100, 1000]],
    'grande' => ['tipos' => ['LP', 'LQ', 'B2', 'H2'], 'utm' => [1000, 5000]],
    'mayor' => ['tipos' => ['LR', 'I2'], 'utm' => [5000, null]],
];

/** Tipos con tramo legal (los de TAMANOS_LICITACION). */
function tiposConTramo(): array
{
    return array_merge(...array_values(array_column(TAMANOS_LICITACION, 'tipos')));
}

/** [condición SQL, parámetros] del rango de monto $clave sobre el alias l (ver TAMANOS_LICITACION). */
function condicionTamano(string $clave): array
{
    $t = TAMANOS_LICITACION[$clave] ?? null;
    if ($t === null) {
        return ['1 = 0', []];
    }
    $todos = tiposConTramo();
    [$desde, $hasta] = $t['utm'];
    $utm = (float) tasaClp('UTM');
    $porMonto = sqlMontoClp() . ' >= ?' . ($hasta !== null ? ' AND ' . sqlMontoClp() . ' < ?' : '');
    $params = array_merge($t['tipos'], $todos, [$desde * $utm], $hasta !== null ? [$hasta * $utm] : []);
    return ['(l.tipo IN (' . implode(',', array_fill(0, count($t['tipos']), '?')) . ') OR ((l.tipo IS NULL OR l.tipo NOT IN ('
        . implode(',', array_fill(0, count($todos), '?')) . ")) AND l.monto_estimado IS NOT NULL AND $porMonto))", $params];
}

/** [condición SQL, parámetros] de las licitaciones que no caben en ningún rango de monto: sin tramo legal y sin monto. */
function condicionSinTamano(): array
{
    $todos = tiposConTramo();
    return ['((l.tipo IS NULL OR l.tipo NOT IN (' . implode(',', array_fill(0, count($todos), '?')) . ')) AND l.monto_estimado IS NULL)', $todos];
}

function tasaClp(?string $moneda): ?float
{
    return match (strtoupper((string) $moneda)) {
        'CLP', '' => 1.0,
        'CLF', 'UF' => (float) env('VALOR_UF', '39500'),
        'UTM' => (float) env('VALOR_UTM', '69000'),
        'USD' => (float) env('VALOR_USD', '950'),
        'EUR' => (float) env('VALOR_EUR', '1030'),
        default => null,
    };
}

function montoEnClp(?float $monto, ?string $moneda): ?float
{
    $tasa = tasaClp($moneda);
    return ($monto === null || $tasa === null) ? null : round($monto * $tasa);
}

/** Expresión SQL del monto en CLP (las tasas son floats de .env, no texto del usuario). */
function sqlMontoClp(): string
{
    $t = static fn (string $m): string => (string) (float) tasaClp($m);
    return "(CASE l.moneda WHEN 'CLF' THEN l.monto_estimado * {$t('CLF')} WHEN 'UTM' THEN l.monto_estimado * {$t('UTM')}"
        . " WHEN 'USD' THEN l.monto_estimado * {$t('USD')} WHEN 'EUR' THEN l.monto_estimado * {$t('EUR')} ELSE l.monto_estimado END)";
}

function huellaLicitacion(array $l): string
{
    $base = [];
    foreach (CAMPOS_HUELLA as $campo) {
        $valor = $l[$campo] ?? null;
        // Montos como texto con 2 decimales: la huella no depende de serialize_precision ni del tipo leído de MySQL.
        $base[$campo] = $valor === null ? null : ($campo === 'monto_estimado' ? number_format((float) $valor, 2, '.', '') : (string) $valor);
    }
    return sha1(codificarJson($base));
}

function esFechaSinHora(?string $fecha): bool
{
    return $fecha !== null && str_ends_with($fecha, ' 00:00:00');
}

/** Fusiona el registro entrante sobre el guardado según las reglas del encabezado. */
function fusionarLicitacion(array $actual, array $nueva, bool $entranteMasNuevo): array
{
    $resultado = $actual;
    foreach ($nueva as $campo => $valor) {
        if ($valor === null) {
            continue;
        }
        $previo = $actual[$campo] ?? null;
        if ($previo !== null && !$entranteMasNuevo) {
            continue;
        }
        if (str_starts_with($campo, 'fecha_') && esFechaSinHora($valor) && $previo !== null
            && !esFechaSinHora($previo) && substr($previo, 0, 10) === substr($valor, 0, 10)) {
            continue;
        }
        $resultado[$campo] = $valor;
    }
    return $resultado;
}

/**
 * Inserta o actualiza una licitación y sus líneas.
 * Devuelve 'nueva', 'cambiada' o 'igual'. La transacción la maneja quien llama (por lotes).
 */
function guardarRegistro(array $registro, string $fuente, ?string $sourceUpdatedAt): string
{
    $db = getDB();
    if (isset($registro['ofertas'])) {
        // El ZIP marca algunas ofertas como "seleccionadas" antes de adjudicar: solo cuentan si está adjudicada.
        if (!in_array((int) ($registro['licitacion']['codigo_estado'] ?? 0), ESTADOS_ADJUDICADA, true)) {
            foreach ($registro['ofertas'] as &$o) {
                $o['lineas_ganadas'] = 0;
                $o['total_adjudicado'] = 0.0;
            }
            unset($o);
            $registro['licitacion']['monto_adjudicado'] = null;
        }
        $registro['licitacion']['monto_adjudicado_clp'] = montoAdjudicadoClp($registro['licitacion'], $registro['ofertas']);
    }
    $estimadoClp = isset($registro['licitacion']['monto_estimado'])
        ? montoEnClp((float) $registro['licitacion']['monto_estimado'], $registro['licitacion']['moneda'] ?? 'CLP') : null;
    $nueva = $registro['licitacion'];
    $codigo = $nueva['codigo_externo'] ?? null;
    if (!$codigo) {
        throw new InvalidArgumentException('Registro sin codigo_externo');
    }
    $ahora = date('Y-m-d H:i:s');

    $sel = $db->prepare('SELECT * FROM licitaciones WHERE codigo_externo = ? FOR UPDATE');
    $sel->execute([$codigo]);
    $actual = $sel->fetch();

    if (!$actual) {
        $fila = $nueva + ['huella' => huellaLicitacion($nueva)];
        $fila['version'] = 1;
        $fila['fuente_ultima'] = $fuente;
        $fila['source_updated_at'] = $sourceUpdatedAt;
        $fila['ingested_at'] = $ahora;
        $fila['refreshed_at'] = $fuente === 'api' ? $ahora : null;
        $columnas = array_keys($fila);
        $db->prepare(sprintf(
            'INSERT INTO licitaciones (%s) VALUES (%s)',
            implode(',', $columnas),
            implode(',', array_fill(0, count($columnas), '?'))
        ))->execute(array_values($fila));
        $id = (int) $db->lastInsertId();
        guardarItems($id, $registro['items'] ?? [], true);
        if (isset($registro['ofertas'])) {
            guardarOfertas($id, $registro['ofertas'], null, $estimadoClp, $nueva['tipo'] ?? null);
        }
        actualizarTextoBusqueda($id);
        return 'nueva';
    }

    $id = (int) $actual['id'];
    $entranteMasNuevo = $actual['source_updated_at'] === null || $sourceUpdatedAt === null
        || $sourceUpdatedAt >= $actual['source_updated_at'];

    // Normaliza tipos de lo leído desde MySQL para comparar contra lo entrante.
    $actualTipado = $actual;
    foreach (['monto_estimado'] as $campo) {
        $actualTipado[$campo] = $actual[$campo] === null ? null : (float) $actual[$campo];
    }
    foreach (['codigo_estado', 'visibilidad_monto', 'numero_oferentes'] as $campo) {
        $actualTipado[$campo] = $actual[$campo] === null ? null : (int) $actual[$campo];
    }

    $fusion = fusionarLicitacion($actualTipado, $nueva, $entranteMasNuevo);
    $huella = huellaLicitacion($fusion);
    $cambio = $huella !== $actual['huella'];
    $version = (int) $actual['version'] + ($cambio ? 1 : 0);

    $set = [];
    $valores = [];
    foreach (array_keys($nueva) as $campo) {
        if ($campo === 'codigo_externo') {
            continue;
        }
        $set[] = "$campo = ?";
        $valores[] = $fusion[$campo];
    }
    $set[] = 'huella = ?';
    $valores[] = $huella;
    $set[] = 'version = ?';
    $valores[] = $version;
    $set[] = 'fuente_ultima = ?';
    $valores[] = $fuente;
    $set[] = 'ingested_at = ?';
    $valores[] = $ahora;
    if ($entranteMasNuevo && $sourceUpdatedAt !== null) {
        $set[] = 'source_updated_at = ?';
        $valores[] = $sourceUpdatedAt;
    }
    if ($fuente === 'api') {
        $set[] = 'refreshed_at = ?';
        $valores[] = $ahora;
    }
    $valores[] = $id;
    $db->prepare('UPDATE licitaciones SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($valores);

    if ($cambio) {
        $cambios = [];
        foreach (CAMPOS_HUELLA as $campo) {
            $antes = $actualTipado[$campo] ?? null;
            $despues = $fusion[$campo] ?? null;
            if ((string) $antes !== (string) $despues) {
                $cambios[$campo] = [$antes, $despues];
            }
        }
        $db->prepare('INSERT INTO licitacion_versiones (licitacion_id, version, huella, cambios, fuente) VALUES (?,?,?,?,?)')
            ->execute([$id, $version, $huella, codificarJson($cambios), $fuente]);
    }

    $hayItemsNuevos = guardarItems($id, $registro['items'] ?? [], $entranteMasNuevo);
    if (isset($registro['ofertas']) && $entranteMasNuevo) {
        guardarOfertas($id, $registro['ofertas'], $actual['ofertas_huella'], $estimadoClp, $fusion['tipo'] ?? $actual['tipo'] ?? null);
    }
    if ($cambio || $hayItemsNuevos) {
        actualizarTextoBusqueda($id);
    }
    return $cambio ? 'cambiada' : 'igual';
}

/**
 * Monto adjudicado en CLP: suma de lo ganado por cada proveedor; si no hay, el total que informa la licitación.
 * Se descarta si supera FACTOR_MAXIMO_SOBRE_ESTIMADO veces el estimado (error de digitación en el origen).
 */
function montoAdjudicadoClp(array $l, array $ofertas): ?float
{
    $estimado = isset($l['monto_estimado']) ? montoEnClp((float) $l['monto_estimado'], $l['moneda'] ?? 'CLP') : null;
    $total = 0.0;
    foreach ($ofertas as $o) {
        $total += (float) montoEnClp($o['total_adjudicado'] ?: null, $o['moneda'] ?? $l['moneda'] ?? 'CLP');
    }
    if ($total > 0) {
        return montoPlausibleSegun(round($total), $estimado, $l['tipo'] ?? null);
    }
    return isset($l['monto_adjudicado']) ? montoPlausibleSegun(montoEnClp((float) $l['monto_adjudicado'], $l['moneda'] ?? 'CLP'), $estimado, $l['tipo'] ?? null) : null;
}

/**
 * Reemplaza las ofertas de la licitación (una fila por proveedor) si cambiaron. Los proveedores se
 * identifican por RUT; el nombre se actualiza con el último dato. Los montos en CLP absurdos frente al estimado de
 * la licitación quedan nulos (el monto original se conserva en total_ofertado / total_adjudicado).
 */
function guardarOfertas(int $licitacionId, array $ofertas, ?string $huellaActual, ?float $estimadoClp = null, ?string $tipo = null): void
{
    ksort($ofertas);
    $huella = sha1(serialize(array_map(static fn (array $o): array => [$o['lineas_ofertadas'], $o['lineas_ganadas'],
        round($o['total_ofertado'], 2), round($o['total_adjudicado'], 2), $o['moneda'], $o['rechazada']], $ofertas)));
    if ($huella === $huellaActual) {
        return;
    }
    $db = getDB();
    $db->prepare('DELETE FROM ofertas WHERE licitacion_id = ?')->execute([$licitacionId]);
    if ($ofertas) {
        $marcas = implode(',', array_fill(0, count($ofertas), '(?,?,?)'));
        $valores = [];
        foreach ($ofertas as $o) {
            array_push($valores, $o['rut'], $o['nombre'], $o['razon_social']);
        }
        $db->prepare("INSERT INTO proveedores (rut, nombre, razon_social) VALUES $marcas
            ON DUPLICATE KEY UPDATE nombre = COALESCE(VALUES(nombre), nombre), razon_social = COALESCE(VALUES(razon_social), razon_social)")
            ->execute($valores);
        $ruts = array_keys($ofertas);
        $stmt = $db->prepare('SELECT rut, id FROM proveedores WHERE rut IN (' . implode(',', array_fill(0, count($ruts), '?')) . ')');
        $stmt->execute($ruts);
        $ids = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $filas = [];
        $valores = [];
        foreach ($ofertas as $rut => $o) {
            $filas[] = '(?,?,?,?,?,?,?,?,?,?,?)';
            array_push($valores, $licitacionId, $ids[$rut], $o['lineas_ofertadas'], $o['lineas_ganadas'], $o['moneda'],
                round($o['total_ofertado'], 2), $o['total_adjudicado'] > 0 ? round($o['total_adjudicado'], 2) : null,
                montoPlausibleSegun(montoEnClp($o['total_ofertado'] ?: null, $o['moneda'] ?? 'CLP'), $estimadoClp, $tipo),
                montoPlausibleSegun(montoEnClp($o['total_adjudicado'] ?: null, $o['moneda'] ?? 'CLP'), $estimadoClp, $tipo),
                $o['rechazada'] ? 1 : 0, $o['fecha_envio']);
        }
        $db->prepare('INSERT INTO ofertas (licitacion_id, proveedor_id, lineas_ofertadas, lineas_ganadas, moneda, total_ofertado,
                total_adjudicado, total_ofertado_clp, total_adjudicado_clp, rechazada, fecha_envio) VALUES ' . implode(',', $filas))
            ->execute($valores);
    }
    $db->prepare('UPDATE licitaciones SET ofertas_huella = ? WHERE id = ?')->execute([$huella, $licitacionId]);
}

/** Upsert de líneas por correlativo. Si el dato es más antiguo solo agrega líneas que faltan. */
function guardarItems(int $licitacionId, array $items, bool $sobrescribir): bool
{
    if (!$items) {
        return false;
    }
    $columnas = ['licitacion_id', 'correlativo', 'codigo_producto_onu', 'rubro1', 'rubro2', 'rubro3', 'nombre_producto', 'descripcion', 'unidad', 'cantidad'];
    $sql = 'INSERT ' . ($sobrescribir ? '' : 'IGNORE ') . 'INTO licitacion_items (' . implode(',', $columnas) . ') VALUES '
        . implode(',', array_fill(0, count($items), '(' . implode(',', array_fill(0, count($columnas), '?')) . ')'));
    if ($sobrescribir) {
        // COALESCE: un valor vacío entrante no borra el guardado.
        $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(
            static fn (string $c): string => "$c = COALESCE(VALUES($c), $c)",
            array_slice($columnas, 2)
        ));
    }
    $valores = [];
    foreach ($items as $item) {
        $valores[] = $licitacionId;
        foreach (array_slice($columnas, 1) as $c) {
            $valores[] = $item[$c] ?? null;
        }
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute($valores);
    return $stmt->rowCount() > 0;
}

function actualizarTextoBusqueda(int $id): void
{
    $db = getDB();
    $l = $db->prepare('SELECT nombre, descripcion, organismo_nombre FROM licitaciones WHERE id = ?');
    $l->execute([$id]);
    $partes = array_values(array_filter($l->fetch() ?: []));
    $i = $db->prepare('SELECT nombre_producto, descripcion, rubro1, rubro2, rubro3 FROM licitacion_items WHERE licitacion_id = ? ORDER BY correlativo');
    $i->execute([$id]);
    foreach ($i->fetchAll() as $item) {
        foreach ($item as $valor) {
            if ($valor !== null) {
                $partes[] = $valor;
            }
        }
    }
    $texto = mb_substr(implode(' · ', array_unique($partes)), 0, 30000);
    $db->prepare('UPDATE licitaciones SET texto_busqueda = ? WHERE id = ?')->execute([$texto, $id]);
}

/* ------------------------------------------------------------------ lectura */

function antiguedadHoras(?string $desde): ?float
{
    if ($desde === null) {
        return null;
    }
    return round((time() - strtotime($desde)) / 3600, 1);
}

/** Campos públicos de una licitación con frescura, para listados y fichas. */
function presentarLicitacion(array $l, bool $completa = false): array
{
    $ultimaEscritura = max((string) $l['ingested_at'], (string) ($l['refreshed_at'] ?? ''));
    $monto = $l['monto_estimado'] !== null ? (float) $l['monto_estimado'] : null;
    $tramo = TRAMOS_UTM_POR_TIPO[$l['tipo'] ?? ''] ?? null;
    $datos = [
        'codigo' => $l['codigo_externo'],
        'nombre' => $l['nombre'],
        'estado' => $l['estado'],
        'activa' => isset($l['activa']) ? (bool) $l['activa'] : null,
        'tipo' => $l['tipo'],
        'organismo' => $l['organismo_nombre'],
        'organismo_codigo' => $l['organismo_codigo'],
        'sector' => $l['sector'],
        'region' => $l['region'],
        'comuna' => $l['comuna'],
        // Para mostrar: la comuna solo si es de esa región (ChileCompra a veces guarda la de una oficina central).
        'ubicacion' => geoUbicacionTexto($l['comuna'], $l['region']),
        'monto' => [
            'valor' => $monto,
            'moneda' => $l['moneda'],
            'clp_aprox' => montoEnClp($monto, $l['moneda']),
            'publico' => $l['visibilidad_monto'] === null ? null : (int) $l['visibilidad_monto'] === 1,
            'tramo_utm_por_tipo' => $tramo,
        ],
        'fecha_publicacion' => $l['fecha_publicacion'],
        'fecha_cierre' => $l['fecha_cierre'],
        'cierre_con_hora' => $l['fecha_cierre'] !== null && !esFechaSinHora($l['fecha_cierre']),
        'link' => $l['link'],
        'frescura' => [
            'fuente_ultima' => $l['fuente_ultima'],
            'source_updated_at' => $l['source_updated_at'],
            'ingested_at' => $l['ingested_at'],
            'refreshed_at' => $l['refreshed_at'],
            'antiguedad_horas' => antiguedadHoras($ultimaEscritura),
        ],
    ];
    if (isset($l['relevancia'])) {
        $datos['relevancia'] = round((float) $l['relevancia'], 3);
    }
    if ($completa) {
        $datos['descripcion'] = $l['descripcion'];
        $datos['criterios_evaluacion'] = $l['criterios_evaluacion'];
        $datos['unidad_compra'] = $l['unidad_nombre'];
        $datos['monto_adjudicado_clp'] = $l['monto_adjudicado_clp'] !== null ? (float) $l['monto_adjudicado_clp'] : null;
        $datos['duracion_meses'] = $l['duracion_meses'] !== null ? (float) $l['duracion_meses'] : null;
        $datos['numero_oferentes'] = $l['numero_oferentes'] !== null ? (int) $l['numero_oferentes'] : null;
        $datos['fecha_adjudicacion'] = $l['fecha_adjudicacion'];
        $datos['version'] = (int) $l['version'];
    } else {
        $desc = (string) $l['descripcion'];
        $datos['descripcion_corta'] = mb_strlen($desc) > 300 ? mb_substr($desc, 0, 300) . '…' : ($desc ?: null);
    }
    return $datos;
}

/** Palabras que no aportan a la búsqueda (español + lista por defecto de InnoDB con 3 o más letras). */
const PALABRAS_VACIAS = ['del', 'las', 'los', 'para', 'por', 'con', 'una', 'uno', 'unos', 'unas', 'que', 'sus', 'entre',
    'sobre', 'desde', 'como', 'mas', 'más', 'este', 'esta', 'the', 'and', 'for', 'from', 'with', 'com', 'www', 'und',
    'about', 'are', 'how', 'that', 'this', 'was', 'what', 'when', 'where', 'who', 'will'];

/** Términos significativos de una consulta: 3 letras o más, sin palabras vacías ni repetidos. */
function palabrasConsulta(string $q): array
{
    $palabras = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY);
    return array_values(array_unique(array_filter(
        $palabras,
        static fn (string $p): bool => mb_strlen($p) >= 3 && !in_array($p, PALABRAS_VACIAS, true)
    )));
}

/** "+palabra*" por cada término significativo si son entre 1 y 4; null = usar lenguaje natural. */
function consultaFulltextBooleana(string $q): ?string
{
    $palabras = palabrasConsulta($q);
    if (!$palabras || count($palabras) > 4) {
        return null;
    }
    return implode(' ', array_map(static fn (string $p): string => '+' . $p . '*', $palabras));
}

function soloActivas(array $f): bool
{
    return ($f['estado'] ?? 'activas') === 'activas';
}

/** Hasta este largo de período (en días) se busca el texto fila por fila dentro del rango, sin el índice FULLTEXT. */
const DIAS_TEXTO_SIN_INDICE = 120;

/**
 * ¿Buscar el texto sin el índice FULLTEXT? Sí en las abiertas y en períodos cortos: con una palabra común el índice
 * recorre cientos de miles de licitaciones de todo el histórico (1,5 s), mientras que 3 meses son ~30 mil filas
 * (0,2–0,3 s). En períodos largos el índice es más rápido.
 */
function textoSinIndice(array $f): bool
{
    if (soloActivas($f)) {
        return true;
    }
    if (empty($f['publicada_desde'])) {
        return false;
    }
    $dias = (strtotime((string) ($f['publicada_hasta'] ?? date('Y-m-d'))) - strtotime((string) $f['publicada_desde'])) / 86400;
    return $dias <= DIAS_TEXTO_SIN_INDICE;
}

/**
 * Condición de texto: [sql, parámetros]. Sin índice (abiertas y períodos cortos, ver textoSinIndice) se filtra con LIKE;
 * si no, con el índice FULLTEXT. Hasta 4 palabras, todas obligatorias.
 */
function condicionTexto(string $q, bool $sinIndice): array
{
    if ($sinIndice) {
        $palabras = palabrasConsulta($q) ?: [$q];
        return ['(' . implode(count($palabras) <= 4 ? ' AND ' : ' OR ', array_fill(0, count($palabras), 'l.texto_busqueda LIKE ?')) . ')',
            array_map(static fn (string $p): string => '%' . addcslashes($p, '%_\\') . '%', $palabras)];
    }
    $booleana = consultaFulltextBooleana($q);
    return [$booleana !== null ? 'MATCH(l.texto_busqueda) AGAINST (? IN BOOLEAN MODE)' : 'MATCH(l.texto_busqueda) AGAINST (? IN NATURAL LANGUAGE MODE)',
        [$booleana ?? $q]];
}

/**
 * Relevancia coherente con condicionTexto(): sin índice, cuántas palabras están en el nombre (valen doble) y en el
 * texto; con índice, la misma expresión MATCH del filtro (MySQL la calcula una sola vez).
 */
function relevanciaTexto(string $q, bool $sinIndice): array
{
    if (!$sinIndice) {
        return condicionTexto($q, false);
    }
    $patrones = array_map(static fn (string $p): string => '%' . addcslashes($p, '%_\\') . '%', palabrasConsulta($q) ?: [$q]);
    $sql = implode(' + ', array_merge(array_fill(0, count($patrones), '2 * (l.nombre LIKE ?)'), array_fill(0, count($patrones), '(l.texto_busqueda LIKE ?)')));
    return ["($sql)", array_merge($patrones, $patrones)];
}

/**
 * Búsqueda paginada sobre el índice local.
 * Filtros: q, estado (activas|cerradas|adjudicadas|todas), region (cualquier redacción; si no es región, parte del nombre),
 * comuna (una o varias, con sus variantes: geo_chile.php), zona (slug de zonas_geo), tipo, tipos (lista), organismo,
 * tamano (chica|mediana|grande|mayor: TAMANOS_LICITACION), monto_min, monto_max (CLP aprox. del monto estimado; las sin monto
 * no entran), cierre_desde, cierre_hasta, publicada_desde, publicada_hasta (AAAA-MM-DD),
 * orden (relevancia|cierre|recientes|monto; por defecto relevancia si hay texto y luego cierre o publicación).
 */
function buscarLicitaciones(array $f, int $limite, int $offset): array
{
    [$where, $params] = condicionesBusqueda($f);
    $select = 'l.id';
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        [$relevancia, $paramsRelevancia] = relevanciaTexto($q, textoSinIndice($f));
        $select .= ", $relevancia AS relevancia";
        $params = array_merge($paramsRelevancia, $params);
    }
    // Primero los ids de la página y después sus filas: ordenar filas completas (con descripciones largas) era lo más caro.
    $stmt = getDB()->prepare("SELECT $select FROM licitaciones l WHERE " . implode(' AND ', $where)
        . ' ORDER BY ' . ordenBusqueda($f, $q !== '') . ' LIMIT ' . ($limite + 1) . ' OFFSET ' . $offset);
    $stmt->execute($params);
    $pagina = $stmt->fetchAll();
    $hayMas = count($pagina) > $limite;
    $pagina = array_slice($pagina, 0, $limite);
    if (!$pagina) {
        return ['items' => [], 'hay_mas' => false];
    }
    $ids = array_map(static fn (array $p): int => (int) $p['id'], $pagina);
    $filas = getDB()->prepare('SELECT l.*, ' . SQL_ACTIVA . ' AS activa FROM licitaciones l WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $filas->execute($ids);
    $porId = array_column($filas->fetchAll(), null, 'id');
    $items = [];
    foreach ($pagina as $p) {
        if (isset($porId[$p['id']])) {
            $items[] = presentarLicitacion($porId[$p['id']] + (isset($p['relevancia']) ? ['relevancia' => $p['relevancia']] : []));
        }
    }
    return ['items' => $items, 'hay_mas' => $hayMas];
}

/** Total de resultados para los mismos filtros de buscarLicitaciones(). */
function contarLicitaciones(array $f): int
{
    [$where, $params] = condicionesBusqueda($f);
    $stmt = getDB()->prepare('SELECT COUNT(*) FROM licitaciones l WHERE ' . implode(' AND ', $where));
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Totales de las pestañas: activas con sus filtros y el histórico (todas, adjudicadas, cerradas) en un solo recorrido
 * agrupado por estado; contar cada pestaña por separado repetía la búsqueda de texto sobre todo el índice.
 */
function contarPorEstado(array $fActivas, array $fHistorico): array
{
    [$where, $params] = condicionesBusqueda(['estado' => 'todas'] + $fHistorico);
    $stmt = getDB()->prepare('SELECT l.codigo_estado, COUNT(*) FROM licitaciones l WHERE ' . implode(' AND ', $where) . ' GROUP BY l.codigo_estado');
    $stmt->execute($params);
    $porEstado = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    $suma = static fn (array $codigos): int => array_sum(array_intersect_key($porEstado, array_flip($codigos)));
    return ['activas' => contarLicitaciones(['estado' => 'activas'] + $fActivas), 'todas' => array_sum($porEstado),
        'adjudicadas' => $suma(ESTADOS_ADJUDICADA), 'cerradas' => $suma(ESTADOS_CERRADA)];
}

/**
 * [condiciones WHERE, parámetros] de una búsqueda. Si se pasa 'account_id', acota a lo visible para esa
 * cuenta (públicas de ChileCompra + privadas propias); sin cuenta, solo ChileCompra. 'solo_privadas' limita
 * la búsqueda a las privadas de la cuenta (badge/filtro del panel).
 */
function condicionesBusqueda(array $f): array
{
    $where = [];
    $params = [];
    $accountId = isset($f['account_id']) ? (int) $f['account_id'] : null;
    if (!empty($f['solo_privadas']) && $accountId !== null) {
        $where[] = "l.account_id = ? AND l.origen = 'privada'";
        $params[] = $accountId;
    } else {
        require_once __DIR__ . '/licitaciones_privadas.php';
        [$visibilidad, $paramsVis] = sqlVisibleLicitaciones($accountId);
        $where[] = $visibilidad;
        array_push($params, ...$paramsVis);
    }
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        // El filtro exige todas las palabras en consultas cortas (si no, "marketing digital" trae
        // cualquier cosa que diga "digital"); con más palabras basta con algunas.
        [$where[], $paramsTexto] = condicionTexto($q, textoSinIndice($f));
        array_push($params, ...$paramsTexto);
    }
    $where[] = match ($f['estado'] ?? 'activas') {
        'activas' => SQL_ACTIVA,
        'cerradas' => 'l.codigo_estado IN (' . implode(', ', ESTADOS_CERRADA) . ')',
        'adjudicadas' => SQL_ADJUDICADA,
        default => '1=1',
    };
    // Región en cualquier redacción ("RM", "Metropolitana", "Región del Ñuble", "VIII"): se traduce al código CUT y de
    // vuelta a todas las redacciones guardadas. Un texto que no es región se busca como parte del nombre, como antes.
    if (!empty($f['region'])) {
        [$where[], $paramsRegion] = geoCondicionRegion('l.region', trim((string) $f['region']));
        array_push($params, ...$paramsRegion);
    }
    if (!empty($f['organismo'])) {
        $where[] = 'l.organismo_nombre LIKE ?';
        $params[] = '%' . $f['organismo'] . '%';
    }
    // Comuna (una o varias): la comuna oficial más sus variantes guardadas ("Santiago" = "Santiago Centro", "Tiltil" =
    // "Til Til"), nunca por parte del nombre: "Santiago" no trae "Santiago de la Costa" ni la región entera.
    if (!empty($f['comuna'])) {
        [$condicionComuna, $paramsComuna] = geoCondicionComuna('l.comuna', $f['comuna']);
        if ($paramsComuna) {
            $where[] = $condicionComuna;
            array_push($params, ...$paramsComuna);
        }
    }
    // Zona del Gran Santiago (incremento 7): comunas de la zona según las tablas zonas_geo*, siempre con su región.
    // Llega ya conciliada con región y comuna (conciliarZona); aquí solo se traduce a SQL.
    require_once __DIR__ . '/zonas_geo.php';
    if (isset($f['zona']) && trim((string) $f['zona']) !== '' && zonasSantiagoActivas()) {
        [$where[], $paramsZona] = condicionZona(trim((string) $f['zona']));
        array_push($params, ...$paramsZona);
    }
    // Licitaciones en que ofertó un proveedor (por el índice de ofertas por proveedor).
    if (!empty($f['proveedor'])) {
        $where[] = 'l.id IN (SELECT o.licitacion_id FROM ofertas o WHERE o.proveedor_id = ?' . (!empty($f['proveedor_gano']) ? ' AND o.lineas_ganadas > 0' : '') . ')';
        $params[] = (int) $f['proveedor'];
    }
    // Rango de monto (tamano) o las que no caben en ninguno (tamano_sin_clasificar), ver TAMANOS_LICITACION.
    if (!empty($f['tamano'])) {
        [$where[], $paramsTamano] = condicionTamano((string) $f['tamano']);
        array_push($params, ...$paramsTamano);
    }
    if (!empty($f['tamano_sin_clasificar'])) {
        [$where[], $paramsTamano] = condicionSinTamano();
        array_push($params, ...$paramsTamano);
    }
    $tipos = !empty($f['tipos']) ? (array) $f['tipos'] : (!empty($f['tipo']) ? [$f['tipo']] : []);
    if ($tipos) {
        $where[] = 'l.tipo IN (' . implode(',', array_fill(0, count($tipos), '?')) . ')';
        array_push($params, ...array_map(static fn ($t): string => strtoupper((string) $t), array_values($tipos)));
    }
    if (isset($f['monto_min']) && is_numeric($f['monto_min'])) {
        $where[] = sqlMontoClp() . ' >= ?';
        $params[] = (float) $f['monto_min'];
    }
    if (isset($f['monto_max']) && is_numeric($f['monto_max'])) {
        $where[] = sqlMontoClp() . ' <= ?';
        $params[] = (float) $f['monto_max'];
    }
    foreach (['cierre_desde' => ['l.fecha_cierre', '>='], 'cierre_hasta' => ['l.fecha_cierre', '<=']] as $clave => [$columna, $op]) {
        if (!empty($f[$clave]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f[$clave])) {
            $where[] = "DATE($columna) $op ?";
            $params[] = $f[$clave];
        }
    }
    // Publicación sin DATE() sobre la columna, para que use el índice por fecha.
    if (!empty($f['publicada_desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['publicada_desde'])) {
        $where[] = 'l.fecha_publicacion >= ?';
        $params[] = $f['publicada_desde'] . ' 00:00:00';
    }
    if (!empty($f['publicada_hasta']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['publicada_hasta'])) {
        $where[] = 'l.fecha_publicacion < ? + INTERVAL 1 DAY';
        $params[] = $f['publicada_hasta'];
    }
    return [$where, $params];
}

function ordenBusqueda(array $f, bool $hayTexto): string
{
    $activas = ($f['estado'] ?? 'activas') === 'activas';
    $porDefecto = $activas ? 'l.fecha_cierre ASC' : 'l.fecha_publicacion DESC';
    $orden = match ($f['orden'] ?? null) {
        // En el histórico, "cierre" muestra primero lo que cerró más recientemente.
        'cierre' => ['l.fecha_cierre IS NULL', $activas ? 'l.fecha_cierre ASC' : 'l.fecha_cierre DESC'],
        'recientes' => ['l.fecha_publicacion DESC'],
        'monto' => ['l.monto_estimado IS NULL', sqlMontoClp() . ' DESC'],
        default => $hayTexto ? ['relevancia DESC', $porDefecto] : [$porDefecto],
    };
    $orden[] = 'l.id DESC';
    return implode(', ', $orden);
}

/**
 * Ficha de una licitación por su código. Si se pasa $accountId, también muestra las privadas de esa cuenta;
 * sin cuenta solo las públicas de ChileCompra. Una privada de otra cuenta devuelve null, igual que si no existiera.
 */
function obtenerLicitacionPorCodigo(string $codigo, ?int $accountId = null): ?array
{
    require_once __DIR__ . '/licitaciones_privadas.php';
    [$visibilidad, $paramsVis] = sqlVisibleLicitaciones($accountId);
    $db = getDB();
    $stmt = $db->prepare('SELECT l.*, ' . SQL_ACTIVA . ' AS activa FROM licitaciones l WHERE l.codigo_externo = ? AND ' . $visibilidad);
    $stmt->execute(array_merge([$codigo], $paramsVis));
    $l = $stmt->fetch();
    if (!$l) {
        return null;
    }
    $datos = presentarLicitacion($l, true);
    $items = $db->prepare('SELECT correlativo, codigo_producto_onu, rubro1, rubro2, rubro3, nombre_producto, descripcion, unidad, cantidad
        FROM licitacion_items WHERE licitacion_id = ? ORDER BY correlativo LIMIT 100');
    $items->execute([$l['id']]);
    $datos['items'] = $items->fetchAll();
    $versiones = $db->prepare('SELECT version, cambios, fuente, created_at FROM licitacion_versiones WHERE licitacion_id = ? ORDER BY version DESC LIMIT 10');
    $versiones->execute([$l['id']]);
    $datos['cambios'] = array_map(static function (array $v): array {
        $v['cambios'] = decodificarJson($v['cambios']);
        return $v;
    }, $versiones->fetchAll());
    $datos['_id'] = (int) $l['id'];
    return $datos;
}
