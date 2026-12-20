<?php
/**
 * Convierte filas del CSV masivo y respuestas de la API v1 a un mismo "registro":
 *   ['licitacion' => [columna => valor], 'items' => [correlativo => [columna => valor]], 'ofertas' => [rut => …] (solo CSV)]
 *
 * Reglas del CSV verificadas en Etapa 1 (lic_2026-9.csv):
 * - Codificación Windows-1252, separador ';', textos con saltos de línea entre comillas.
 * - "NA", "" y " " significan vacío; "1900-01-01" es fecha vacía.
 * - Fechas solo con día (AAAA-MM-DD); la API sí trae hora.
 * - Decimales con coma ("19,09").
 */

const ESTADOS_LICITACION = [
    5 => 'Publicada',
    6 => 'Cerrada',
    7 => 'Desierta',
    8 => 'Adjudicada',
    18 => 'Revocada',
    19 => 'Suspendida',
];

function valorVacio(mixed $valor): bool
{
    return $valor === null || (is_string($valor) && in_array(trim($valor), ['', 'NA', 'null'], true));
}

function textoLimpio(mixed $valor, int $max = 0): ?string
{
    if (valorVacio($valor)) {
        return null;
    }
    $texto = trim(preg_replace('/\s+/u', ' ', (string) $valor));
    if ($texto === '') {
        return null;
    }
    return $max > 0 ? mb_substr($texto, 0, $max) : $texto;
}

function enteroONulo(mixed $valor): ?int
{
    if (valorVacio($valor) || !is_numeric(str_replace(',', '.', (string) $valor))) {
        return null;
    }
    return (int) $valor;
}

function decimalONulo(mixed $valor): ?float
{
    if (valorVacio($valor)) {
        return null;
    }
    $numero = str_replace(',', '.', trim((string) $valor));
    return is_numeric($numero) ? (float) $numero : null;
}

/** Acepta "2026-09-22", "2026-09-22T15:00:00" o "2026-09-22 15:00:00". Devuelve 'Y-m-d H:i:s' o null. */
function fechaONula(mixed $valor): ?string
{
    if (valorVacio($valor)) {
        return null;
    }
    $texto = substr(str_replace('T', ' ', trim((string) $valor)), 0, 19);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/', $texto, $m)) {
        return null;
    }
    if ((int) $m[1] < 1990) {
        return null;
    }
    return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00');
}

/** Minúsculas y sin tildes, para comparar términos del perfil con textos de licitaciones. */
function normalizarTexto(?string $texto): string
{
    if ($texto === null) {
        return '';
    }
    $texto = mb_strtolower($texto);
    $texto = strtr($texto, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
    ]);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $texto));
}

/* ------------------------------------------------------------------ CSV */

/** Índice nombre-normalizado => posición; tolera el encabezado "Nombre producto genrico" mal codificado. */
function indiceEncabezadoCsv(array $encabezado, string $codificacion = 'Windows-1252'): array
{
    $indice = ['_codificacion' => $codificacion];
    foreach ($encabezado as $pos => $nombre) {
        $clave = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $nombre));
        $indice[$clave] = $indice[$clave] ?? $pos;
    }
    foreach ($indice as $clave => $pos) {
        if (str_starts_with($clave, 'nombreproductogen')) {
            $indice['nombreproductogenerico'] = $pos;
        }
    }
    $requeridas = ['codigoexterno', 'nombre', 'codigoestado', 'fechacierre', 'correlativo'];
    foreach ($requeridas as $columna) {
        if (!isset($indice[$columna])) {
            throw new RuntimeException("El CSV no trae la columna requerida '$columna'. ¿Cambió el formato?");
        }
    }
    return $indice;
}

/**
 * Detecta la codificación del archivo con una muestra inicial. Hoy es Windows-1252;
 * si ChileCompra lo cambia a UTF-8 seguirá funcionando sin tocar código.
 */
function detectarCodificacionCsv(string $muestra): string
{
    return mb_check_encoding($muestra, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
}

/** Lee un campo de una fila del CSV convirtiéndolo a UTF-8 ($indice['_codificacion']). */
function campoCsv(array $fila, array $indice, string $columna): ?string
{
    $pos = $indice[$columna] ?? null;
    if ($pos === null || !array_key_exists($pos, $fila)) {
        return null;
    }
    $valor = $fila[$pos];
    if (valorVacio($valor)) {
        return null;
    }
    $codificacion = $indice['_codificacion'] ?? 'Windows-1252';
    // La muestra inicial puede ser solo ASCII: si un campo posterior no es UTF-8 válido, se convierte igual.
    if ($codificacion === 'UTF-8' && mb_check_encoding($valor, 'UTF-8')) {
        return $valor;
    }
    return mb_convert_encoding($valor, 'UTF-8', $codificacion === 'UTF-8' ? 'Windows-1252' : $codificacion);
}

/** Datos de la licitación tomados de la primera fila de su bloque. */
function licitacionDesdeCsv(array $fila, array $indice): array
{
    $c = static fn (string $col): ?string => campoCsv($fila, $indice, $col);
    $codigoEstado = enteroONulo($c('codigoestado'));
    return [
        'codigo_externo' => textoLimpio($c('codigoexterno'), 40),
        'nombre' => textoLimpio($c('nombre'), 500) ?? '(sin nombre)',
        'descripcion' => textoLimpio($c('descripcion')),
        'criterios_evaluacion' => textoLimpio($c('criteriosevaluacion')),
        'codigo_estado' => $codigoEstado,
        'estado' => textoLimpio($c('estado'), 40) ?? (ESTADOS_LICITACION[$codigoEstado] ?? null),
        'tipo' => textoLimpio($c('tipo'), 5),
        'organismo_codigo' => textoLimpio($c('codigoorganismo'), 20),
        'organismo_nombre' => textoLimpio($c('nombreorganismo'), 255),
        'sector' => textoLimpio($c('sector'), 100),
        'unidad_nombre' => textoLimpio($c('nombreunidad'), 255),
        'region' => textoLimpio($c('regionunidad'), 100),
        'comuna' => textoLimpio($c('comunaunidad'), 100),
        'moneda' => textoLimpio($c('codigomoneda'), 5),
        'monto_estimado' => ($m = montoPlausible(decimalONulo($c('montoestimado')))) ? $m : null,
        'visibilidad_monto' => visibilidadMonto($c('visibilidadmonto')),
        'fecha_publicacion' => fechaONula($c('fechapublicacion')),
        'fecha_cierre' => fechaONula($c('fechacierre')),
        'fecha_adjudicacion' => fechaONula($c('fechaadjudicacion')),
        'numero_oferentes' => enteroONulo($c('numerooferentes')),
        'link' => textoLimpio($c('link'), 500),
        'monto_adjudicado' => (($m = montoPlausible(decimalONulo($c('montoestimadoadjudicado')))) && $m > 0) ? $m : null,
        'duracion_meses' => duracionContratoMeses(decimalONulo($c('tiempoduracioncontrato')), enteroONulo($c('unidadtiempoduracioncontrato'))),
        'reclamos_organismo' => enteroONulo($c('cantidadreclamos')),
    ];
}

/**
 * Duración del contrato en meses. Unidades del CSV verificadas con los datos de agosto de 2026:
 * 4 = meses (12, 24, 36…), 2 = días (30, 60, 90…), 3 = semanas. 1 y 0 vienen casi siempre en 0: sin dato.
 */
function duracionContratoMeses(?float $tiempo, ?int $unidad): ?float
{
    if ($tiempo === null || $tiempo <= 0) {
        return null;
    }
    $meses = match ($unidad) {
        4 => $tiempo,
        2 => $tiempo / 30.44,
        3 => $tiempo * 7 / 30.44,
        default => null,
    };
    return $meses === null || $meses > 240 ? null : round($meses, 2);
}

/** VisibilidadMonto: 1 = monto público, 0 = oculto; cualquier otro valor es un error del dato y se descarta. */
function visibilidadMonto(mixed $valor): ?int
{
    $v = enteroONulo($valor);
    return $v === 0 || $v === 1 ? $v : null;
}

/**
 * Descarta montos imposibles (negativos o sobre 10 billones): algunos proveedores tipean cifras absurdas
 * que desbordan las columnas y distorsionan las sumas.
 */
function montoPlausible(?float $monto): ?float
{
    return $monto === null || $monto < 0 || $monto > 1e13 ? null : $monto;
}

/** Un monto adjudicado u ofertado sobre este múltiplo del estimado de su licitación se toma como error de digitación. */
const FACTOR_MAXIMO_SOBRE_ESTIMADO = 20;
/** Bajo este estimado no se compara: hay licitaciones con estimados simbólicos ($1) o montos no públicos. */
const ESTIMADO_MINIMO_COMPARABLE = 100000;

/**
 * montoPlausible y, además, descarta un monto que supere FACTOR_MAXIMO_SOBRE_ESTIMADO veces:
 * - el estimado de la licitación en pesos (si es de al menos ESTIMADO_MINIMO_COMPARABLE): en el ZIP hay adjudicaciones
 *   de $774.000 millones sobre estimados de $12,5 millones, y ofertas en pesos marcadas como UF (×39.000);
 * - el máximo del tramo de su tipo (TRAMOS_UTM_POR_TIPO, p. ej. una LE es de hasta 1.000 UTM): atrapa las licitaciones
 *   cuyo estimado también viene en la moneda equivocada (3 camionetas por $3,7 billones).
 * Esos errores inflaban el mercado, la cuota y los competidores.
 */
function montoPlausibleSegun(?float $monto, ?float $estimadoClp, ?string $tipo = null): ?float
{
    $monto = montoPlausible($monto);
    if ($monto === null) {
        return null;
    }
    if ($estimadoClp !== null && $estimadoClp >= ESTIMADO_MINIMO_COMPARABLE && $monto > FACTOR_MAXIMO_SOBRE_ESTIMADO * $estimadoClp) {
        return null;
    }
    $tramo = TRAMOS_UTM_POR_TIPO[strtoupper((string) $tipo)] ?? null;
    if ($tramo !== null && $tramo[1] !== null && $monto > FACTOR_MAXIMO_SOBRE_ESTIMADO * $tramo[1] * (float) env('VALOR_UTM', '69000')) {
        return null;
    }
    return $monto;
}

/** "77.666.666-1" → "77666666-1". Null si no parece un RUT. */
function normalizarRut(?string $rut): ?string
{
    $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', (string) $rut));
    if (strlen($limpio) < 2 || !preg_match('/^\d+[0-9K]$/', $limpio)) {
        return null;
    }
    $cuerpo = ltrim(substr($limpio, 0, -1), '0');
    // Un RUT tiene a lo más 9 dígitos antes del verificador: lo demás es un error de tipeo del proveedor.
    return $cuerpo === '' || strlen($cuerpo) > 9 ? null : $cuerpo . '-' . substr($limpio, -1);
}

/** Moneda de la oferta ("Peso Chileno", "Dolar", "Unidad de Fomento") → código usado en el resto del sistema. */
function monedaOferta(?string $moneda): ?string
{
    $m = normalizarTexto($moneda);
    return match (true) {
        $m === '' => null,
        str_contains($m, 'peso') => 'CLP',
        str_contains($m, 'dolar') => 'USD',
        str_contains($m, 'fomento') => 'CLF',
        str_contains($m, 'euro') => 'EUR',
        str_contains($m, 'tributaria') || $m === 'utm' => 'UTM',
        default => null,
    };
}

/** Oferta de una fila (una línea de un proveedor). Null si la fila no trae proveedor. */
function ofertaDesdeCsv(array $fila, array $indice): ?array
{
    $c = static fn (string $col): ?string => campoCsv($fila, $indice, $col);
    $rut = normalizarRut($c('rutproveedor'));
    if ($rut === null) {
        return null;
    }
    $ganada = normalizarTexto($c('ofertaseleccionada')) === 'seleccionada';
    return [
        'rut' => $rut,
        'nombre' => textoLimpio($c('nombreproveedor'), 255),
        'razon_social' => textoLimpio($c('razonsocialproveedor'), 255),
        'moneda' => monedaOferta($c('monedadelaoferta')),
        'total_ofertado' => montoPlausible(decimalONulo($c('valortotalofertado'))),
        'total_adjudicado' => $ganada ? montoPlausible(decimalONulo($c('montolineaadjudica'))) : null,
        'ganada' => $ganada,
        'rechazada' => normalizarTexto($c('estadooferta')) === 'rechazada',
        'fecha_envio' => ($fecha = fechaONula($c('fechaenviooferta'))) ? substr($fecha, 0, 10) : null,
    ];
}

/** Suma la línea de un proveedor a su oferta acumulada en la licitación. */
function acumularOferta(array &$ofertas, array $o): void
{
    $a = &$ofertas[$o['rut']];
    if ($a === null) {
        $a = ['rut' => $o['rut'], 'nombre' => $o['nombre'], 'razon_social' => $o['razon_social'], 'moneda' => $o['moneda'],
            'lineas_ofertadas' => 0, 'lineas_ganadas' => 0, 'total_ofertado' => 0.0, 'total_adjudicado' => 0.0,
            'rechazada' => false, 'fecha_envio' => $o['fecha_envio']];
    }
    $a['lineas_ofertadas'] = min(65535, $a['lineas_ofertadas'] + 1);
    $a['lineas_ganadas'] = min(65535, $a['lineas_ganadas'] + ($o['ganada'] ? 1 : 0));
    $a['total_ofertado'] += (float) $o['total_ofertado'];
    $a['total_adjudicado'] += (float) $o['total_adjudicado'];
    $a['rechazada'] = $a['rechazada'] || $o['rechazada'];
    if ($o['fecha_envio'] !== null && ($a['fecha_envio'] === null || $o['fecha_envio'] < $a['fecha_envio'])) {
        $a['fecha_envio'] = $o['fecha_envio'];
    }
}

/** Línea de adquisición de una fila (las filas se repiten por cada oferta; el correlativo deduplica). */
function itemDesdeCsv(array $fila, array $indice): ?array
{
    $c = static fn (string $col): ?string => campoCsv($fila, $indice, $col);
    $correlativo = enteroONulo($c('correlativo'));
    if ($correlativo === null) {
        return null;
    }
    return [
        'correlativo' => $correlativo,
        'codigo_producto_onu' => textoLimpio($c('codigoproductoonu'), 20),
        'rubro1' => textoLimpio($c('rubro1'), 255),
        'rubro2' => textoLimpio($c('rubro2'), 255),
        'rubro3' => textoLimpio($c('rubro3'), 255),
        'nombre_producto' => textoLimpio($c('nombreproductogenerico') ?? $c('nombrelineaadquisicion'), 500),
        'descripcion' => textoLimpio($c('descripcionlineaadquisicion')),
        'unidad' => textoLimpio($c('unidadmedida'), 100),
        'cantidad' => decimalONulo($c('cantidad')),
    ];
}

/* ------------------------------------------------------------------ API v1 */

/** Elemento de "Listado" de licitaciones.json?codigo=… (detalle completo). */
function registroDesdeApi(array $l): array
{
    $comprador = is_array($l['Comprador'] ?? null) ? $l['Comprador'] : [];
    $fechas = is_array($l['Fechas'] ?? null) ? $l['Fechas'] : [];
    $codigoEstado = enteroONulo($l['CodigoEstado'] ?? null);

    $licitacion = [
        'codigo_externo' => textoLimpio($l['CodigoExterno'] ?? null, 40),
        'nombre' => textoLimpio($l['Nombre'] ?? null, 500) ?? '(sin nombre)',
        'descripcion' => textoLimpio($l['Descripcion'] ?? null),
        'criterios_evaluacion' => null,
        'codigo_estado' => $codigoEstado,
        'estado' => textoLimpio($l['Estado'] ?? null, 40) ?? (ESTADOS_LICITACION[$codigoEstado] ?? null),
        'tipo' => textoLimpio($l['Tipo'] ?? null, 5),
        'organismo_codigo' => textoLimpio($comprador['CodigoOrganismo'] ?? null, 20),
        'organismo_nombre' => textoLimpio($comprador['NombreOrganismo'] ?? null, 255),
        'sector' => null,
        'unidad_nombre' => textoLimpio($comprador['NombreUnidad'] ?? null, 255),
        'region' => textoLimpio($comprador['RegionUnidad'] ?? null, 100),
        'comuna' => textoLimpio($comprador['ComunaUnidad'] ?? null, 100),
        'moneda' => textoLimpio($l['Moneda'] ?? null, 5),
        'monto_estimado' => ($m = montoPlausible(decimalONulo($l['MontoEstimado'] ?? null))) ? $m : null,
        'visibilidad_monto' => visibilidadMonto($l['VisibilidadMonto'] ?? null),
        'fecha_publicacion' => fechaONula($fechas['FechaPublicacion'] ?? null),
        'fecha_cierre' => fechaONula($fechas['FechaCierre'] ?? $l['FechaCierre'] ?? null),
        'fecha_adjudicacion' => fechaONula($fechas['FechaAdjudicacion'] ?? null),
        'numero_oferentes' => enteroONulo($l['Adjudicacion']['NumeroOferentes'] ?? null),
        'link' => isset($l['CodigoExterno'])
            ? 'https://www.mercadopublico.cl/Procurement/Modules/RFB/DetailsAcquisition.aspx?idlicitacion=' . rawurlencode((string) $l['CodigoExterno'])
            : null,
    ];

    $items = [];
    foreach (($l['Items']['Listado'] ?? []) as $item) {
        $correlativo = enteroONulo($item['Correlativo'] ?? null);
        if ($correlativo === null) {
            continue;
        }
        // "Categoria" viene como ruta "Rubro1 / Rubro2 / Rubro3".
        $rubros = array_map('trim', explode('/', (string) ($item['Categoria'] ?? '')));
        $items[$correlativo] = [
            'correlativo' => $correlativo,
            'codigo_producto_onu' => textoLimpio($item['CodigoProducto'] ?? null, 20),
            'rubro1' => textoLimpio($rubros[0] ?? null, 255),
            'rubro2' => textoLimpio($rubros[1] ?? null, 255),
            'rubro3' => textoLimpio($rubros[2] ?? null, 255),
            'nombre_producto' => textoLimpio($item['NombreProducto'] ?? null, 500),
            'descripcion' => textoLimpio($item['Descripcion'] ?? null),
            'unidad' => textoLimpio($item['UnidadMedida'] ?? null, 100),
            'cantidad' => decimalONulo($item['Cantidad'] ?? null),
        ];
    }

    return ['licitacion' => $licitacion, 'items' => $items];
}
