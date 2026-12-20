<?php
/**
 * Inteligencia de mercado (Fase A): licitaciones históricas del rubro de cada cuenta, compradores
 * (organismos), competidores (proveedores), contratos por vencer y precios de referencia.
 * Todo sale del índice local (ZIP mensual de ChileCompra: ofertas y duración del contrato).
 *
 *   calcularMercadoCuenta($id)   marca en mercado_cuenta lo que es del rubro (incremental; cron)
 *   resumenMercado · compradoresRubro · fichaComprador · competidoresRubro · fichaCompetidor
 *   contratosPorVencer · ofertasLicitacion · referenciasPrecio · historialEmpresa
 *
 * "Del rubro" = el tema del perfil aparece en el nombre o en las líneas (misma regla que la afinidad):
 * lo que solo se menciona en la descripción no cuenta, para no inflar el mercado.
 */

require_once __DIR__ . '/afinidad.php';

const COINCIDENCIA_MINIMA_RUBRO = 18;
const MESES_MERCADO = 36;
const LOTE_MERCADO = 400;
/** Fecha estimada de término del contrato: adjudicación + duración. */
const SQL_FIN_CONTRATO = 'DATE_ADD(l.fecha_adjudicacion, INTERVAL ROUND(l.duracion_meses * 30.44) DAY)';
/** Contratos de al menos ~3 meses (lo más corto suele ser una entrega única). */
const DURACION_MINIMA_CONTRATO = 2.9;

/**
 * Tipo de comprador, deducido del nombre del organismo. El sector oficial del ZIP tiene solo 8 valores y mezcla
 * mucho ("Gob. Central, Universidades" junta a Gendarmería con la Universidad de Chile; la API no lo informa).
 * Orden = orden en que se muestran.
 */
const TIPOS_COMPRADOR = [
    'municipio' => 'Municipalidades',
    'corp_municipal' => 'Corporaciones municipales',
    'salud' => 'Hospitales y salud',
    'universidad' => 'Universidades y CFT estatales',
    'educacion' => 'Educación pública (SLEP, JUNJI, JUNAEB)',
    'ministerio' => 'Ministerios y subsecretarías',
    'servicio' => 'Servicios públicos',
    'regional' => 'Gobiernos regionales y delegaciones',
    'defensa' => 'Fuerzas Armadas, policías y Gendarmería',
    'obras' => 'Obras públicas y vivienda',
    'justicia' => 'Justicia, Congreso y autónomos',
    'empresa' => 'Empresas del Estado',
    'fundacion' => 'Fundaciones y corporaciones',
    'otro' => 'Otros',
];

/** Reglas sobre el nombre en mayúsculas y sin tildes; gana la primera que coincide (el orden importa). */
const REGLAS_TIPO_COMPRADOR = [
    'justicia' => '/\b(MINISTERIO PUBLICO|PODER JUDICIAL|ASISTENCIA JUDICIAL|TRIBUNAL(ES)?|CONGRESO|SENADO|CAMARA DE DIPUTADOS|CONTRALORIA|DEFENSORIA PENAL|DEFENSORIA DE LOS DERECHOS|CONSEJO PARA LA TRANSPARENCIA|SERVICIO ELECTORAL|BANCO CENTRAL|INSTITUTO NACIONAL DE DERECHOS HUMANOS|CONSEJO DE DEFENSA DEL ESTADO|CONSEJO FISCAL AUTONOMO)\b/',
    'defensa' => '/\b(ARMADA|EJERCITO|FUERZA AEREA|CARABINEROS|POLICIA DE INVESTIGACIONES|ESTADO MAYOR CONJUNTO|MOVILIZACION\w*|GENDARMERIA|DEFENSA NACIONAL|HOSPITAL MILITAR)\b/',
    'obras' => '/\b(OBRAS PUBLICAS|MOP|SERVIU|VIVIENDA Y URBAN\w*|HIDRAULICA|CONCESIONES)\b/',
    'municipio' => '/^((I|ILUSTRE) )?(MUNICIPALIDAD|MINICIPALIDAD)\b|^(ASOCIACION|JUNTA)\b.*\b(MUNICIPALIDADES|MUNICIPIOS|ALCALDES)\b/',
    'ministerio' => '/^(MINISTERIO|SUBSECRETARIA|SECRETARIA GENERAL|PRESIDENCIA DE LA REPUBLICA)\b/',
    'regional' => '/\b(GOBIERNO REGIONAL|DELEGACION PRESIDENCIAL|GOBERNACION|INTENDENCIA)\b|^CORP\w*\b.*\bREGION(AL)?\b/',
    'universidad' => '/\b(UNIVERSIDAD|CENTRO DE FORMACION TECNICA|CONSEJO DE RECTORES)\b/',
    'educacion' => '/\b(SERVICIO LOCAL DE EDUCACION|SLEP|JARDINES INFANTILES|AUXILIO ESCOLAR|DIRECCION DE EDUCACION PUBLICA|CALIDAD DE LA EDUCACION|SUPERINTENDENCIA DE EDUCACION|CONSEJO NACIONAL DE EDUCACION|DES\w*ROLLO INTEGRAL DE LA NINEZ)\b/',
    'empresa' => '/^EMPRESA\b|\b(METRO S A|CODELCO|ENAP|FERROCARRILES|CORREOS DE CHILE|ZOFRI|POLLA CHILENA|TELEVISION NACIONAL|CASA DE MONEDA|ASMAR|ENAER|FAMAE|BANCO DEL ESTADO|BANCOESTADO)\b/',
    'corp_municipal' => '/^(CORP|CORPORACION|FUND|FUNDACION|ASOCIACION)\b.*\b(MUNIC\w*|COMUNA|COMUNAL)\b|^(CORP|CORPORACION)( DE| DEL| DE LA)? (CULTURA|CULTURAL|DEPORTES?|DESARROLLO|EDUCACION|ECUACION|RECREACION|SOCIAL)\b/',
    'salud' => '/\b(HOSP\w*|PREHOSP\w*|SALUD|CESFAM|CONSULTORIO|SAMU|ONCOLOGIC\w*|TORAX|CANCER|GERIATRI\w*|PSIQUIATRIC\w*|NEUROCIRUGIA|TRAUMATOLOGIC\w*|INSTITUTO NACIONAL DE REHABILITACION)\b/',
    'servicio' => '/^(SERV|SERVICIO|INSTITUTO|SUPERINTENDENCIA|DIRECCION|DIREC|AGENCIA|COMISION|CONSEJO|FONDO|TESORERIA|UNIDAD|OFICINA|CAJA|COMITE|DEFENSORIA|FISCALIA|DEFENSA CIVIL|PARQUE|ACADEMIA|INIA|CENTRO DE INFORMACION)\b|^CORP\w* NACIONAL\b|^CORPORACION DE FOMENTO DE LA PRODUCCION\b/',
    'fundacion' => '/^(FUND|FUNDACION|CORP|CORPORACION|ASOCIACION|CUERPO DE BOMBEROS)\b|\bCENTRO CULTURAL\b/',
];

/** Si el nombre no dice nada, el sector oficial (cuando viene) decide. */
const TIPO_POR_SECTOR = [
    'municipalidades' => 'municipio', 'salud' => 'salud', 'ffaa' => 'defensa', 'obras publicas' => 'obras',
    'legislativo y judicial' => 'justicia', 'gob central universidades' => 'servicio',
];

function desdeMercado(): string
{
    return date('Y-m-d', strtotime('-' . MESES_MERCADO . ' months'));
}

function tipoComprador(?string $nombre, ?string $sector = null): string
{
    $n = strtoupper(normalizarTexto($nombre));
    foreach (REGLAS_TIPO_COMPRADOR as $tipo => $regla) {
        if ($n !== '' && preg_match($regla, $n)) {
            return $tipo;
        }
    }
    return TIPO_POR_SECTOR[normalizarTexto($sector)] ?? 'otro';
}

/** Códigos de los organismos del mercado de la cuenta que son de ese tipo. */
function organismosDeTipo(int $accountId, string $tipo): array
{
    $stmt = getDB()->prepare("SELECT l.organismo_codigo, MAX(l.organismo_nombre) AS nombre, MAX(NULLIF(l.sector, 'NA')) AS sector
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
        WHERE m.account_id = ? AND l.organismo_codigo IS NOT NULL GROUP BY l.organismo_codigo");
    $stmt->execute([$accountId]);
    $codigos = [];
    foreach ($stmt->fetchAll() as $o) {
        if (tipoComprador($o['nombre'], $o['sector']) === $tipo) {
            $codigos[] = (string) $o['organismo_codigo'];
        }
    }
    return $codigos;
}

/** Condición SQL "l.organismo_codigo IN (…)" para un tipo de comprador ("1 = 0" si no hay ninguno). */
function condicionTipoComprador(int $accountId, string $tipo, array &$params): string
{
    $codigos = organismosDeTipo($accountId, $tipo);
    if (!$codigos) {
        return ' AND 1 = 0';
    }
    array_push($params, ...$codigos);
    return ' AND l.organismo_codigo IN (' . implode(',', array_fill(0, count($codigos), '?')) . ')';
}

/* ------------------------------------------------------------------ cálculo del mercado de la cuenta */

/** Consulta FULLTEXT (modo booleano, cualquiera de los términos) para preseleccionar candidatas. */
function consultaRubroBooleana(array $perfil): ?string
{
    $partes = [];
    foreach ($perfil['servicios'] as $termino) {
        $limpio = trim(preg_replace('/["+\-<>()~*@]+/u', ' ', (string) $termino));
        $limpio = preg_replace('/\s+/u', ' ', $limpio);
        if (mb_strlen($limpio) < 3) {
            continue;
        }
        $partes[] = str_contains($limpio, ' ') ? '"' . $limpio . '"' : $limpio;
    }
    return $partes ? implode(' ', array_unique($partes)) : null;
}

/**
 * Marca las licitaciones del rubro de la cuenta. Si el perfil no cambió, solo revisa las licitaciones
 * nuevas desde la última vez; si cambió (o $todo), recalcula todo.
 */
function calcularMercadoCuenta(int $accountId, bool $todo = false): array
{
    $db = getDB();
    $perfil = cargarPerfil($accountId);
    if ($perfil === null) {
        return ['account_id' => $accountId, 'sin_perfil' => true];
    }
    $estado = $db->prepare('SELECT * FROM mercado_calculos WHERE account_id = ?');
    $estado->execute([$accountId]);
    $estado = $estado->fetch() ?: null;
    $incremental = !$todo && $estado && (int) $estado['perfil_version'] === $perfil['version'];
    $desde = $incremental ? (int) $estado['hasta_licitacion_id'] : 0;
    if (!$incremental) {
        $db->prepare('DELETE FROM mercado_cuenta WHERE account_id = ?')->execute([$accountId]);
    }
    // El mercado se construye solo con el índice público de ChileCompra: las privadas no entran.
    $hasta = (int) $db->query("SELECT COALESCE(MAX(id), 0) FROM licitaciones WHERE origen = 'chilecompra'")->fetchColumn();
    $stats = ['account_id' => $accountId, 'incremental' => $incremental, 'candidatas' => 0, 'del_rubro' => 0];

    $consulta = consultaRubroBooleana($perfil);
    if ($consulta !== null && $hasta > $desde) {
        $stmt = $db->prepare("SELECT id FROM licitaciones WHERE origen = 'chilecompra' AND id > ? AND id <= ? AND MATCH(texto_busqueda) AGAINST (? IN BOOLEAN MODE)");
        $stmt->execute([$desde, $hasta, $consulta]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stats['candidatas'] = count($ids);
        foreach (array_chunk($ids, LOTE_MERCADO) as $lote) {
            $filas = $db->prepare("SELECT * FROM licitaciones WHERE origen = 'chilecompra' AND id IN (" . implode(',', array_fill(0, count($lote), '?')) . ")");
            $filas->execute($lote);
            $items = itemsPorLicitacion($lote);
            $valores = [];
            foreach ($filas->fetchAll() as $l) {
                $r = calcularAfinidad($perfil, $l, $items[(int) $l['id']] ?? []);
                $puntos = (int) ($r['desglose']['servicios']['puntos'] ?? 0);
                // $r['descartada'] ya aplica las exclusiones del perfil (misma regla que la afinidad), así que un
                // término excluido ("construcción", etc.) nunca entra al mercado.
                // Además de superar el umbral de puntos, exigimos una señal FUERTE de rubro para no arrastrar
                // falsos positivos de otro rubro que comparten una sola palabra genérica en una línea (p. ej. una
                // licitación de salud con "aseo hospitalario" o "autoclaves" colándose en un perfil de construcción):
                //   - el tema aparece en el NOMBRE de la licitación, o
                //   - coincide en 2 o más líneas distintas, o
                //   - coincide en una línea Y además calza un código UNSPSC del perfil.
                $coinc = $r['desglose']['servicios']['coincidencias'] ?? [];
                $enLineas = $coinc['lineas'] ?? [];
                $fuerte = !empty($coinc['nombre'])
                    || count($enLineas) >= 2
                    || (!empty($enLineas) && !empty($coinc['rubros']));
                if (!$r['descartada'] && $puntos >= COINCIDENCIA_MINIMA_RUBRO && $fuerte) {
                    array_push($valores, $accountId, (int) $l['id'], $puntos);
                }
            }
            if ($valores) {
                $db->prepare('INSERT IGNORE INTO mercado_cuenta (account_id, licitacion_id, coincidencia) VALUES '
                    . implode(',', array_fill(0, count($valores) / 3, '(?,?,?)')))->execute($valores);
                $stats['del_rubro'] += count($valores) / 3;
            }
        }
    }
    $total = $db->prepare('SELECT COUNT(*) FROM mercado_cuenta WHERE account_id = ?');
    $total->execute([$accountId]);
    $db->prepare('INSERT INTO mercado_calculos (account_id, perfil_version, hasta_licitacion_id, licitaciones, calculado_at) VALUES (?,?,?,?,NOW())
        ON DUPLICATE KEY UPDATE perfil_version = VALUES(perfil_version), hasta_licitacion_id = VALUES(hasta_licitacion_id),
            licitaciones = VALUES(licitaciones), calculado_at = NOW()')
        ->execute([$accountId, $perfil['version'], $hasta, (int) $total->fetchColumn()]);
    return $stats;
}

function calcularMercadoTodas(bool $todo = false): array
{
    $cuentas = getDB()->query("SELECT a.id FROM accounts a JOIN perfiles p ON p.account_id = a.id WHERE a.estado = 'activa'")
        ->fetchAll(PDO::FETCH_COLUMN);
    return array_map(static fn ($id): array => calcularMercadoCuenta((int) $id, $todo), $cuentas);
}

/** Estado del cálculo para mostrar en el panel: null si nunca se calculó. */
function estadoMercado(int $accountId): ?array
{
    $stmt = getDB()->prepare('SELECT c.*, p.version AS perfil_actual FROM mercado_calculos c JOIN perfiles p ON p.account_id = c.account_id WHERE c.account_id = ?');
    $stmt->execute([$accountId]);
    $e = $stmt->fetch();
    if (!$e) {
        return null;
    }
    $e['desactualizado'] = (int) $e['perfil_version'] !== (int) $e['perfil_actual'];
    return $e;
}

/* ------------------------------------------------------------------ RUT de la empresa */

function guardarRutEmpresa(int $accountId, ?string $rut): ?string
{
    $rut = trim((string) $rut);
    $normal = $rut === '' ? null : normalizarRut($rut);
    if ($rut !== '' && ($normal === null || !rutValido($normal))) {
        throw new InvalidArgumentException('El RUT no es válido (revisa el dígito verificador)');
    }
    getDB()->prepare('UPDATE perfiles SET rut_empresa = ? WHERE account_id = ?')->execute([$normal, $accountId]);
    return $normal;
}

/** Dígito verificador (módulo 11). */
function rutValido(string $rut): bool
{
    if (!preg_match('/^(\d{1,9})-([\dK])$/', $rut, $m)) {
        return false;
    }
    $suma = 0;
    $factor = 2;
    for ($i = strlen($m[1]) - 1; $i >= 0; $i--) {
        $suma += (int) $m[1][$i] * $factor;
        $factor = $factor === 7 ? 2 : $factor + 1;
    }
    $dv = 11 - ($suma % 11);
    return $m[2] === ($dv === 11 ? '0' : ($dv === 10 ? 'K' : (string) $dv));
}

/** Id del proveedor de la empresa (por su RUT), si alguna vez ofertó. */
function proveedorDeCuenta(int $accountId): ?array
{
    $stmt = getDB()->prepare('SELECT p.rut_empresa, pr.id, COALESCE(pr.nombre, pr.razon_social) AS nombre FROM perfiles p LEFT JOIN proveedores pr ON pr.rut = p.rut_empresa WHERE p.account_id = ?');
    $stmt->execute([$accountId]);
    $f = $stmt->fetch();
    if (!$f || !$f['rut_empresa']) {
        return null;
    }
    return ['rut' => $f['rut_empresa'], 'id' => $f['id'] !== null ? (int) $f['id'] : null, 'nombre' => $f['nombre']];
}

/**
 * Nombre para mostrar: el comercial (con el que se conoce a la empresa, p. ej. "ENTEL CHILE S.A.") y, si es distinto,
 * la razón social para la línea secundaria. Usar con nombrePropio() al presentarlo.
 */
function nombresProveedor(?string $nombre, ?string $razonSocial): array
{
    $nombre = trim((string) $nombre);
    $razon = trim((string) $razonSocial);
    $principal = $nombre !== '' ? $nombre : $razon;
    $simple = static fn (string $t): string => preg_replace('/[^a-z0-9]+/', '', normalizarTexto($t));
    return [$principal, $razon !== '' && $simple($razon) !== $simple($principal) ? $razon : null];
}

/* ------------------------------------------------------------------ consultas */

/** FROM + WHERE común: licitaciones del rubro de la cuenta en la ventana de análisis. */
function baseMercado(array $f = []): array
{
    $sql = 'FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id WHERE m.account_id = ? AND l.fecha_publicacion >= ?';
    $params = [$f['account_id'], desdeMercado()];
    if (!empty($f['region'])) {
        require_once __DIR__ . '/geo_chile.php';
        [$condicion, $paramsRegion] = geoCondicionRegion('l.region', $f['region']);
        $sql .= " AND $condicion";
        array_push($params, ...$paramsRegion);
    }
    if (!empty($f['sector'])) {
        $sql .= ' AND l.sector = ?';
        $params[] = $f['sector'];
    }
    if (!empty($f['organismo'])) {
        $sql .= ' AND l.organismo_codigo = ?';
        $params[] = $f['organismo'];
    }
    if (!empty($f['tipo'])) {
        $sql .= condicionTipoComprador((int) $f['account_id'], $f['tipo'], $params);
    }
    return [$sql, $params];
}

function resumenMercado(int $accountId): array
{
    [$base, $params] = baseMercado(['account_id' => $accountId]);
    $stmt = getDB()->prepare("SELECT COUNT(*) AS licitaciones, COALESCE(SUM(" . SQL_ADJUDICADA . "), 0) AS adjudicadas,
            COALESCE(SUM(" . SQL_DESIERTA_REVOCADA . "), 0) AS desiertas, COALESCE(SUM(l.monto_adjudicado_clp), 0) AS monto,
            COUNT(DISTINCT l.organismo_codigo) AS compradores, AVG(NULLIF(l.numero_oferentes, 0)) AS oferentes $base");
    $stmt->execute($params);
    $r = $stmt->fetch();
    $prov = getDB()->prepare('SELECT COUNT(DISTINCT o.proveedor_id) FROM ofertas o JOIN mercado_cuenta m ON m.licitacion_id = o.licitacion_id
        JOIN licitaciones l ON l.id = o.licitacion_id WHERE m.account_id = ? AND l.fecha_publicacion >= ?');
    $prov->execute([$accountId, desdeMercado()]);
    return [
        'licitaciones' => (int) $r['licitaciones'], 'adjudicadas' => (int) $r['adjudicadas'], 'desiertas' => (int) $r['desiertas'],
        'monto' => (float) $r['monto'], 'compradores' => (int) $r['compradores'], 'proveedores' => (int) $prov->fetchColumn(),
        'oferentes' => $r['oferentes'] !== null ? round((float) $r['oferentes'], 1) : null,
    ];
}

/** Compradores con poca competencia: al menos este número de licitaciones con oferentes conocidos... */
const MIN_LICITACIONES_POCA_COMPETENCIA = 3;
/** ...y un promedio de oferentes hasta este valor, o al menos este % de licitaciones con un solo oferente. */
const MAX_OFERENTES_POCA_COMPETENCIA = 2.5;
const PCT_UN_OFERENTE_POCA_COMPETENCIA = 40;

/** Vistas rápidas de Compradores (además de "Todos"): cada una es una condición sobre las cifras del comprador. */
const VISTAS_COMPRADORES = ['poca' => 'Poca competencia', 'por_vencer' => 'Con contratos por vencer', 'abiertas' => 'Con licitaciones abiertas'];

/**
 * Cifras por comprador de Compradores, sus vistas y sus conteos (con alias, para el HAVING): competencia, licitaciones
 * abiertas y contratos del rubro que terminan en los próximos 12 meses.
 */
function sqlCifrasComprador(): string
{
    return 'SUM(l.numero_oferentes > 0) AS con_oferentes, SUM(l.numero_oferentes = 1) AS un_oferente, AVG(NULLIF(l.numero_oferentes, 0)) AS oferentes,
        SUM(' . SQL_ACTIVA . ') AS abiertas,
        SUM(' . SQL_ADJUDICADA . ' AND l.duracion_meses >= ' . DURACION_MINIMA_CONTRATO . ' AND ' . SQL_FIN_CONTRATO . ' BETWEEN NOW() AND NOW() + INTERVAL 12 MONTH) AS por_vencer';
}

/** Condición de una vista sobre las columnas de sqlCifrasComprador(). Poca competencia = la misma regla de Dónde competir. */
function condicionVistaComprador(string $vista): ?string
{
    return match ($vista) {
        'poca' => 'con_oferentes >= ' . MIN_LICITACIONES_POCA_COMPETENCIA . ' AND (oferentes <= ' . MAX_OFERENTES_POCA_COMPETENCIA
            . ' OR 100 * un_oferente / con_oferentes >= ' . PCT_UN_OFERENTE_POCA_COMPETENCIA . ')',
        'por_vencer' => 'por_vencer > 0',
        'abiertas' => 'abiertas > 0',
        default => null,
    };
}

/** Base de Compradores: la del mercado de la cuenta más la búsqueda por nombre del organismo. */
function baseCompradores(int $accountId, array $f): array
{
    [$base, $params] = baseMercado(['account_id' => $accountId] + $f);
    if (!empty($f['q'])) {
        $base .= ' AND l.organismo_nombre LIKE ?';
        $params[] = '%' . $f['q'] . '%';
    }
    return [$base . ' AND l.organismo_codigo IS NOT NULL', $params];
}

/** Organismos que compran lo del rubro, con gasto adjudicado, competencia y contratos por vencer. $f['vista']: clave de VISTAS_COMPRADORES. */
function compradoresRubro(int $accountId, array $f, int $limite, int $offset): array
{
    [$base, $params] = baseCompradores($accountId, $f);
    $condicion = condicionVistaComprador((string) ($f['vista'] ?? ''));
    $having = $condicion !== null ? " HAVING $condicion" : '';
    $orden = match ($f['orden'] ?? '') {
        'licitaciones' => 'licitaciones DESC, monto DESC',
        'por_vencer' => 'por_vencer DESC, monto DESC',
        'competencia' => 'oferentes IS NULL, oferentes ASC, monto DESC',
        default => 'monto DESC, licitaciones DESC',
    };
    $sql = "SELECT l.organismo_codigo AS codigo, MAX(l.organismo_nombre) AS nombre, MAX(NULLIF(l.sector, 'NA')) AS sector, COUNT(*) AS licitaciones,
            SUM(" . SQL_ADJUDICADA . ") AS adjudicadas, SUM(" . SQL_DESIERTA_REVOCADA . ") AS desiertas,
            COALESCE(SUM(l.monto_adjudicado_clp), 0) AS monto, MAX(l.fecha_publicacion) AS ultima, MAX(l.reclamos_organismo) AS reclamos, " . sqlCifrasComprador() . "
        $base GROUP BY l.organismo_codigo$having ORDER BY $orden LIMIT " . max(1, $limite) . ' OFFSET ' . max(0, $offset);
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    $filas = $stmt->fetchAll();
    $total = getDB()->prepare($condicion === null ? "SELECT COUNT(DISTINCT l.organismo_codigo) $base"
        : 'SELECT COUNT(*) FROM (SELECT ' . sqlCifrasComprador() . " $base GROUP BY l.organismo_codigo$having) t");
    $total->execute($params);
    return ['filas' => array_map('tiparComprador', $filas), 'total' => (int) $total->fetchColumn()];
}

/** Cuántos compradores hay en "Todos" y en cada vista rápida, con los mismos filtros (búsqueda, región y tipo). */
function conteosVistasCompradores(int $accountId, array $f): array
{
    [$base, $params] = baseCompradores($accountId, $f);
    $sumas = '';
    foreach (array_keys(VISTAS_COMPRADORES) as $vista) {
        $sumas .= ', COALESCE(SUM(' . condicionVistaComprador($vista) . "), 0) AS $vista";
    }
    $stmt = getDB()->prepare("SELECT COUNT(*) AS todos$sumas FROM (SELECT " . sqlCifrasComprador() . " $base GROUP BY l.organismo_codigo) t");
    $stmt->execute($params);
    return array_map('intval', $stmt->fetch());
}

function tiparComprador(array $c): array
{
    foreach (['licitaciones', 'adjudicadas', 'desiertas', 'abiertas', 'por_vencer'] as $k) {
        $c[$k] = (int) ($c[$k] ?? 0);
    }
    $c['monto'] = (float) $c['monto'];
    $c['oferentes'] = $c['oferentes'] !== null ? round((float) $c['oferentes'], 1) : null;
    $c['reclamos'] = $c['reclamos'] !== null ? (int) $c['reclamos'] : null;
    $c['tipo'] = tipoComprador($c['nombre'], $c['sector']);
    return $c;
}

/** Ficha 360 de un organismo para la cuenta. Null si el organismo no existe en el índice. */
function fichaComprador(int $accountId, string $codigo): ?array
{
    $db = getDB();
    $general = $db->prepare("SELECT MAX(organismo_nombre) AS nombre, MAX(NULLIF(sector, 'NA')) AS sector, MAX(reclamos_organismo) AS reclamos,
            COUNT(*) AS licitaciones_total FROM licitaciones WHERE origen = 'chilecompra' AND organismo_codigo = ? AND fecha_publicacion >= ?");
    $general->execute([$codigo, desdeMercado()]);
    $g = $general->fetch();
    if (!$g || $g['nombre'] === null) {
        return null;
    }
    $rubro = compradoresRubro($accountId, ['organismo' => $codigo], 1, 0)['filas'][0] ?? null;
    [$base, $params] = baseMercado(['account_id' => $accountId, 'organismo' => $codigo]);

    $unidades = $db->prepare("SELECT unidad_nombre, region, COUNT(*) AS n FROM licitaciones WHERE origen = 'chilecompra' AND organismo_codigo = ? AND fecha_publicacion >= ?
        GROUP BY unidad_nombre, region ORDER BY n DESC LIMIT 6");
    $unidades->execute([$codigo, desdeMercado()]);

    $porAnio = $db->prepare("SELECT YEAR(COALESCE(l.fecha_adjudicacion, l.fecha_publicacion)) AS anio, COUNT(*) AS n,
            COALESCE(SUM(l.monto_adjudicado_clp), 0) AS monto $base GROUP BY anio ORDER BY anio");
    $porAnio->execute($params);

    $porMes = $db->prepare("SELECT MONTH(l.fecha_publicacion) AS mes, COUNT(*) AS n $base GROUP BY mes");
    $porMes->execute($params);
    $meses = array_fill(1, 12, 0);
    foreach ($porMes->fetchAll() as $m) {
        $meses[(int) $m['mes']] = (int) $m['n'];
    }

    $proveedores = $db->prepare('SELECT p.id, p.rut, COALESCE(p.nombre, p.razon_social) AS nombre, COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas,
            COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id
        JOIN proveedores p ON p.id = o.proveedor_id
        WHERE m.account_id = ? AND l.fecha_publicacion >= ? AND l.organismo_codigo = ?
        GROUP BY p.id ORDER BY monto DESC, ganadas DESC, ofertas DESC LIMIT 10');
    $proveedores->execute([$accountId, desdeMercado(), $codigo]);

    $recientes = $db->prepare("SELECT l.codigo_externo, l.nombre, l.estado, l.codigo_estado, l.fecha_publicacion, l.fecha_adjudicacion,
            l.monto_adjudicado_clp, l.numero_oferentes, " . SQL_ACTIVA . " AS activa,
            (SELECT COALESCE(p.nombre, p.razon_social) FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id WHERE o.licitacion_id = l.id AND o.lineas_ganadas > 0
                ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS ganador
        $base ORDER BY l.fecha_publicacion DESC LIMIT 12");
    $recientes->execute($params);

    $abiertas = $db->prepare('SELECT l.codigo_externo, l.nombre, l.fecha_cierre, o.score FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        WHERE o.account_id = ? AND l.organismo_codigo = ? AND o.descartada = 0 AND ' . SQL_ACTIVA . ' ORDER BY o.score DESC LIMIT 8');
    $abiertas->execute([$accountId, $codigo]);

    return [
        'codigo' => $codigo,
        'nombre' => $g['nombre'],
        'sector' => $g['sector'],
        'tipo' => tipoComprador($g['nombre'], $g['sector']),
        'reclamos' => $g['reclamos'] !== null ? (int) $g['reclamos'] : null,
        'licitaciones_total' => (int) $g['licitaciones_total'],
        'rubro' => $rubro,
        'unidades' => $unidades->fetchAll(),
        'por_anio' => $porAnio->fetchAll(),
        'por_mes' => $meses,
        'proveedores' => $proveedores->fetchAll(),
        'recientes' => $recientes->fetchAll(),
        'por_vencer' => contratosPorVencer($accountId, ['organismo' => $codigo, 'meses' => 18], 10, 0)['filas'],
        'abiertas' => $abiertas->fetchAll(),
        'tu_historial' => historialEmpresa($accountId, ['organismo' => $codigo]),
    ];
}

/** Proveedores que compiten en el rubro: participación, adjudicaciones y monto ganado. */
function competidoresRubro(int $accountId, array $f, int $limite, int $offset): array
{
    $where = 'm.account_id = ? AND l.fecha_publicacion >= ?';
    $params = [$accountId, desdeMercado()];
    $desde = 'FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id
        JOIN proveedores p ON p.id = o.proveedor_id';
    if (!empty($f['seguidos'])) {
        // El proveedor sigue visible aunque cambie el perfil o sus ofertas salgan del período de análisis.
        $desde = 'FROM competidores_seguidos s JOIN proveedores p ON p.id = s.proveedor_id
            LEFT JOIN (ofertas o JOIN licitaciones l ON l.id = o.licitacion_id
                JOIN mercado_cuenta m ON m.licitacion_id = l.id AND m.account_id = ? AND l.fecha_publicacion >= ?)
            ON o.proveedor_id = p.id';
        $where = 's.account_id = ?';
        $params[] = $accountId;
    }
    if (!empty($f['region'])) {
        require_once __DIR__ . '/geo_chile.php';
        [$condicion, $paramsRegion] = geoCondicionRegion('l.region', $f['region']);
        $where .= " AND $condicion";
        array_push($params, ...$paramsRegion);
    }
    if (!empty($f['tipo'])) {
        $where .= condicionTipoComprador($accountId, $f['tipo'], $params);
    }
    if (!empty($f['q'])) {
        $where .= ' AND (p.nombre LIKE ? OR p.razon_social LIKE ? OR p.rut LIKE ?)';
        array_push($params, '%' . $f['q'] . '%', '%' . $f['q'] . '%', '%' . $f['q'] . '%');
    }
    $orden = match ($f['orden'] ?? '') {
        'ganadas' => 'ganadas DESC, monto DESC',
        'ofertas' => 'ofertas DESC, ganadas DESC',
        'tasa' => '(SUM(o.lineas_ganadas > 0) / NULLIF(COUNT(o.licitacion_id), 0)) DESC, ganadas DESC',
        default => 'monto DESC, ganadas DESC',
    };
    $desde .= " WHERE $where";
    $having = ($f['orden'] ?? '') === 'tasa' ? ' HAVING ofertas >= 3' : '';
    $stmt = getDB()->prepare("SELECT p.id, p.rut, COALESCE(p.nombre, p.razon_social) AS nombre, MAX(p.razon_social) AS razon_social, COUNT(o.licitacion_id) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas,
            COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto,
            COUNT(DISTINCT CASE WHEN o.lineas_ganadas > 0 THEN l.organismo_codigo END) AS compradores,
            MAX(CASE WHEN o.lineas_ganadas > 0 THEN l.fecha_adjudicacion END) AS ultima
        $desde GROUP BY p.id$having ORDER BY $orden, p.id ASC LIMIT " . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    $total = getDB()->prepare("SELECT COUNT(*) FROM (SELECT p.id, COUNT(o.licitacion_id) AS ofertas $desde GROUP BY p.id$having) t");
    $total->execute($params);
    $filas = array_map(static function (array $c): array {
        [$c['nombre'], $c['razon_social']] = nombresProveedor($c['nombre'], $c['razon_social']);
        $c['ofertas'] = (int) $c['ofertas'];
        $c['ganadas'] = (int) $c['ganadas'];
        $c['monto'] = (float) $c['monto'];
        $c['compradores'] = (int) $c['compradores'];
        $c['tasa'] = $c['ofertas'] ? (int) round(100 * $c['ganadas'] / $c['ofertas']) : 0;
        return $c;
    }, $stmt->fetchAll());
    return ['filas' => $filas, 'total' => (int) $total->fetchColumn()];
}

/** Ficha de un competidor: en tu rubro, dónde gana, contra quién y a qué precio. */
function fichaCompetidor(int $accountId, int $proveedorId, string $orden = 'recientes'): ?array
{
    $db = getDB();
    $p = $db->prepare('SELECT * FROM proveedores WHERE id = ?');
    $p->execute([$proveedorId]);
    $p = $p->fetch();
    if (!$p) {
        return null;
    }
    $total = $db->prepare('SELECT COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto
        FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ?');
    $total->execute([$proveedorId, desdeMercado()]);
    $rubro = competidoresRubro($accountId, ['q' => $p['rut']], 1, 0)['filas'][0] ?? null;

    $compradores = $db->prepare('SELECT l.organismo_codigo AS codigo, MAX(l.organismo_nombre) AS nombre, COUNT(*) AS ofertas,
            SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id AND o.proveedor_id = ?
        WHERE m.account_id = ? AND l.fecha_publicacion >= ? GROUP BY l.organismo_codigo ORDER BY ganadas DESC, monto DESC LIMIT 10');
    $compradores->execute([$proveedorId, $accountId, desdeMercado()]);

    $ordenSql = match ($orden) {
        'monto' => 'o.total_ofertado_clp DESC, l.fecha_publicacion DESC, l.id DESC',
        'ganadas' => '(o.lineas_ganadas > 0) DESC, l.fecha_publicacion DESC, l.id DESC',
        default => 'l.fecha_publicacion DESC, l.id DESC',
    };
    $participaciones = $db->prepare('SELECT l.codigo_externo, l.nombre, l.organismo_codigo, l.organismo_nombre, l.fecha_publicacion,
            l.numero_oferentes, o.total_ofertado_clp, o.total_adjudicado_clp, o.lineas_ganadas > 0 AS gano,
            (SELECT MAX(o2.total_adjudicado_clp) FROM ofertas o2 WHERE o2.licitacion_id = l.id AND o2.lineas_ganadas > 0) AS monto_ganador
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id JOIN ofertas o ON o.licitacion_id = l.id AND o.proveedor_id = ?
        WHERE m.account_id = ? AND l.fecha_publicacion >= ? ORDER BY ' . $ordenSql . ' LIMIT 15');
    $participaciones->execute([$proveedorId, $accountId, desdeMercado()]);

    $t = $total->fetch();
    return [
        'proveedor' => $p,
        'total' => ['ofertas' => (int) $t['ofertas'], 'ganadas' => (int) $t['ganadas'], 'monto' => (float) $t['monto']],
        'rubro' => $rubro,
        'compradores' => $compradores->fetchAll(),
        'participaciones' => $participaciones->fetchAll(),
        'contra_ti' => enfrentamientos($accountId, $proveedorId),
    ];
}

/** Licitaciones donde tu empresa y el competidor ofertaron juntos (requiere el RUT de la empresa). */
function enfrentamientos(int $accountId, int $proveedorId): ?array
{
    $tu = proveedorDeCuenta($accountId);
    if ($tu === null || $tu['id'] === null || $tu['id'] === $proveedorId) {
        return null;
    }
    $stmt = getDB()->prepare('SELECT COUNT(*) AS veces, SUM(a.lineas_ganadas > 0) AS ganaste, SUM(b.lineas_ganadas > 0) AS gano
        FROM ofertas a JOIN ofertas b ON b.licitacion_id = a.licitacion_id AND b.proveedor_id = ?
        JOIN licitaciones l ON l.id = a.licitacion_id WHERE a.proveedor_id = ? AND l.fecha_publicacion >= ?');
    $stmt->execute([$proveedorId, $tu['id'], desdeMercado()]);
    $r = $stmt->fetch();
    return ['veces' => (int) $r['veces'], 'ganaste' => (int) $r['ganaste'], 'gano' => (int) $r['gano']];
}

/**
 * Contratos del rubro que terminan pronto (re-licitación probable). Fin estimado = adjudicación + duración.
 * Filtros: meses (horizonte, por defecto 12), region, organismo, organismos (lista), q. Incluye los vencidos hace hasta 2 meses.
 */
function contratosPorVencer(int $accountId, array $f, int $limite, int $offset): array
{
    [$base, $params] = baseMercado(['account_id' => $accountId] + array_intersect_key($f, array_flip(['region', 'organismo', 'tipo'])));
    // La ventana de análisis se mide por publicación; un contrato largo puede venir de antes.
    $base = str_replace('l.fecha_publicacion >= ?', 'l.fecha_publicacion >= ? - INTERVAL 24 MONTH', $base);
    $meses = max(1, min(24, (int) ($f['meses'] ?? 12)));
    // Por defecto la ventana incluye los vencidos hace hasta 2 meses (re-licitación probable); con ocultar_vencidos
    // solo los que, según la estimación, siguen vigentes.
    $limiteInferior = !empty($f['ocultar_vencidos']) ? 'NOW()' : 'NOW() - INTERVAL 2 MONTH';
    $base .= ' AND ' . SQL_ADJUDICADA . ' AND l.fecha_adjudicacion IS NOT NULL AND l.fecha_adjudicacion <= NOW()
        AND l.duracion_meses >= ' . DURACION_MINIMA_CONTRATO . ' AND ' . SQL_FIN_CONTRATO . ' BETWEEN ' . $limiteInferior . ' AND NOW() + INTERVAL ' . $meses . ' MONTH';
    if (!empty($f['q'])) {
        $base .= ' AND (l.nombre LIKE ? OR l.organismo_nombre LIKE ?)';
        array_push($params, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
    }
    // Solo estos organismos (p. ej. las cuentas objetivo); una lista vacía no deja ninguno.
    if (isset($f['organismos'])) {
        $base .= $f['organismos'] ? ' AND l.organismo_codigo IN (' . implode(',', array_fill(0, count($f['organismos']), '?')) . ')' : ' AND 1 = 0';
        array_push($params, ...array_map('strval', array_values($f['organismos'])));
    }
    // Primero la página (orden por fin estimado) y después su detalle: las subconsultas por fila (ganador y posible
    // re-licitación) calculadas sobre todos los contratos del horizonte tomaban cerca de un segundo.
    $orden = getDB()->prepare('SELECT l.id ' . $base . ' ORDER BY ' . SQL_FIN_CONTRATO . ' ASC, l.monto_adjudicado_clp DESC, l.id LIMIT '
        . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $orden->execute($params);
    $ids = array_map('intval', $orden->fetchAll(PDO::FETCH_COLUMN));
    $filas = [];
    if ($ids) {
        $stmt = getDB()->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_codigo, l.organismo_nombre, l.region, l.fecha_adjudicacion,
                l.duracion_meses, l.monto_adjudicado_clp, l.numero_oferentes, ' . SQL_FIN_CONTRATO . " AS fin,
                (SELECT p.id FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id WHERE o.licitacion_id = l.id AND o.lineas_ganadas > 0
                    ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS ganador_id,
                (SELECT COALESCE(p.nombre, p.razon_social) FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id WHERE o.licitacion_id = l.id AND o.lineas_ganadas > 0
                    ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS ganador,
                (SELECT l2.codigo_externo FROM mercado_cuenta m2 JOIN licitaciones l2 ON l2.id = m2.licitacion_id
                    WHERE m2.account_id = ? AND l2.organismo_codigo = l.organismo_codigo AND l2.id <> l.id
                      AND l2.fecha_publicacion > l.fecha_adjudicacion AND l2.fecha_publicacion >= " . SQL_FIN_CONTRATO . ' - INTERVAL 6 MONTH
                    ORDER BY l2.fecha_publicacion DESC LIMIT 1) AS posible_relicitacion
            FROM licitaciones l WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$accountId, ...$ids]);
        $porId = array_column($stmt->fetchAll(), null, 'id');
        $filas = array_values(array_filter(array_map(static fn (int $id): ?array => $porId[$id] ?? null, $ids)));
    }
    $total = getDB()->prepare("SELECT COUNT(*), COALESCE(SUM(l.monto_adjudicado_clp), 0) $base");
    $total->execute($params);
    [$n, $monto] = $total->fetch(PDO::FETCH_NUM);
    return ['filas' => $filas, 'total' => (int) $n, 'monto' => (float) $monto, 'meses' => $meses];
}

/** Ofertas recibidas por una licitación: quién ofertó, cuánto y quién ganó. */
function ofertasLicitacion(int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT p.id, p.rut, COALESCE(p.nombre, p.razon_social) AS nombre, o.lineas_ofertadas, o.lineas_ganadas, o.total_ofertado_clp, o.total_adjudicado_clp,
            o.rechazada, o.moneda FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id
        WHERE o.licitacion_id = ? ORDER BY o.lineas_ganadas > 0 DESC, o.total_adjudicado_clp DESC, o.total_ofertado_clp ASC');
    $stmt->execute([$licitacionId]);
    return $stmt->fetchAll();
}

/**
 * Palabras con contenido de un nombre, en singular ("materiales" → "material", "radiales" → "radial"): sin tildes, sin
 * números, sin palabras vacías y sin las del trámite ("segundo llamado"), que son raras y pesarían como si fueran el tema.
 */
function palabrasNombre(string $nombre): array
{
    static $vacias = ['del', 'las', 'los', 'para', 'por', 'con', 'sin', 'una', 'unos', 'unas', 'sus', 'que', 'segun', 'entre',
        'primer', 'primero', 'segundo', 'tercer', 'tercero', 'cuarto', 'llamado', 'nuevo', 'nueva', 'licitacion', 'publica', 'privada',
        'readjudicada', 'readjudicacion', 'convocatoria'];
    $palabras = [];
    foreach (explode(' ', normalizarTexto($nombre)) as $w) {
        if (strlen($w) < 3 || ctype_digit($w) || in_array($w, $vacias, true)) {
            continue;
        }
        if (strlen($w) > 5 && str_ends_with($w, 'es') && in_array($w[-3], ['l', 'n', 'r', 'd', 'z'], true)) {
            $w = substr($w, 0, -2);
        } elseif (strlen($w) > 4 && str_ends_with($w, 's')) {
            $w = substr($w, 0, -1);
        }
        $palabras[$w] = true;
    }
    return array_keys($palabras);
}

/** Parecida = similitud de nombres de al menos 0,33 (coseno con pesos) y no menos de la mitad de la más parecida. */
const SIMILITUD_MINIMA_PRECIO = 0.33;
/** Montos menores no sirven de referencia (suelen ser precios unitarios o errores de digitación, como $1). */
const MONTO_MINIMO_REFERENCIA = 100000;

/**
 * Precios de referencia: licitaciones adjudicadas del mercado de la cuenta (36 meses) con nombre parecido, primero las
 * del mismo comprador, y el rango típico (percentiles 25–75) cuando hay al menos 3. La similitud se calcula en PHP sobre
 * el mercado de la cuenta (miles de filas), con más peso para las palabras poco frecuentes: buscar en todo el índice con
 * FULLTEXT tardaba de 2 a 12 segundos con nombres comunes. Sin mercado calculado no hay referencias.
 */
function referenciasPrecio(int $accountId, array $l, int $limite = 6): array
{
    $vacio = ['filas' => [], 'n' => 0, 'p25' => null, 'mediana' => null, 'p75' => null, 'en_rubro' => true];
    $buscadas = palabrasNombre((string) ($l['nombre'] ?? ''));
    if (!$buscadas) {
        return $vacio;
    }
    $db = getDB();
    $stmt = $db->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_nombre, l.organismo_codigo, l.fecha_adjudicacion, l.monto_adjudicado_clp,
            l.numero_oferentes FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
        WHERE m.account_id = ? AND ' . SQL_ADJUDICADA . ' AND l.monto_adjudicado_clp >= ' . MONTO_MINIMO_REFERENCIA . ' AND l.id <> ? AND l.fecha_publicacion >= ?');
    $stmt->execute([$accountId, (int) ($l['_id'] ?? $l['id'] ?? 0), desdeMercado()]);
    $candidatas = $stmt->fetchAll();
    if (!$candidatas) {
        return $vacio;
    }
    // Peso de cada palabra según cuántas candidatas la tienen: "servicio" o "contratación" casi no suman.
    $docs = [];
    $frecuencia = [];
    foreach ($candidatas as $i => $c) {
        $docs[$i] = palabrasNombre((string) $c['nombre']);
        foreach ($docs[$i] as $w) {
            $frecuencia[$w] = ($frecuencia[$w] ?? 0) + 1;
        }
    }
    $total = count($candidatas);
    $peso = static fn (string $w): float => log(($total + 1) / (($frecuencia[$w] ?? 0) + 1)) + 1;
    $norma = static fn (array $palabras): float => sqrt(array_sum(array_map(static fn (string $w): float => $peso($w) ** 2, $palabras)));
    // Coseno con pesos: no castiga a un nombre largo por traer más detalle que el otro.
    $buscadasSet = array_flip($buscadas);
    $normaBuscada = $norma($buscadas);
    $similitud = [];
    foreach ($docs as $i => $palabras) {
        $comun = 0.0;
        foreach ($palabras as $w) {
            $comun += isset($buscadasSet[$w]) ? $peso($w) ** 2 : 0;
        }
        if ($comun > 0) {
            $similitud[$i] = $comun / ($normaBuscada * $norma($palabras));
        }
    }
    arsort($similitud);
    $minima = max(SIMILITUD_MINIMA_PRECIO, ((float) reset($similitud)) / 2);
    $parecidas = [];
    foreach (array_slice($similitud, 0, 60, true) as $i => $sim) {
        if ($sim >= $minima) {
            $parecidas[] = $candidatas[$i] + ['relevancia' => round($sim, 3)];
        }
    }
    $montos = array_map(static fn ($f): float => (float) $f['monto_adjudicado_clp'], $parecidas);
    sort($montos);
    // Primero las del mismo comprador; dentro de cada grupo, la más parecida.
    $organismo = (string) ($l['organismo_codigo'] ?? '');
    usort($parecidas, static fn (array $a, array $b): int => [$b['organismo_codigo'] === $organismo, $b['relevancia']] <=> [$a['organismo_codigo'] === $organismo, $a['relevancia']]);
    $filas = array_slice($parecidas, 0, $limite);
    if ($filas) {
        $ids = array_map(static fn ($f): int => (int) $f['id'], $filas);
        $ganadores = $db->prepare('SELECT l.id, (SELECT COALESCE(p.nombre, p.razon_social) FROM ofertas o JOIN proveedores p ON p.id = o.proveedor_id
                WHERE o.licitacion_id = l.id AND o.lineas_ganadas > 0 ORDER BY o.total_adjudicado_clp DESC LIMIT 1) AS ganador
            FROM licitaciones l WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $ganadores->execute($ids);
        $ganador = array_column($ganadores->fetchAll(), 'ganador', 'id');
        foreach ($filas as &$f) {
            $f['ganador'] = $ganador[$f['id']] ?? null;
        }
        unset($f);
    }
    $percentil = static function (array $v, float $p): ?float {
        if (!$v) {
            return null;
        }
        $pos = ($p / 100) * (count($v) - 1);
        $bajo = (int) floor($pos);
        return $v[$bajo] + ($v[min(count($v) - 1, $bajo + 1)] - $v[$bajo]) * ($pos - $bajo);
    };
    return [
        'filas' => $filas,
        'n' => count($montos),
        'p25' => count($montos) >= 3 ? $percentil($montos, 25) : null,
        'mediana' => count($montos) >= 3 ? $percentil($montos, 50) : null,
        'p75' => count($montos) >= 3 ? $percentil($montos, 75) : null,
        'en_rubro' => true,
    ];
}

/** Historial real de la empresa (por su RUT) en la ventana: ofertas, adjudicaciones y monto. Null sin RUT. */
function historialEmpresa(int $accountId, array $f = []): ?array
{
    $tu = proveedorDeCuenta($accountId);
    if ($tu === null) {
        return null;
    }
    if ($tu['id'] === null) {
        return ['rut' => $tu['rut'], 'ofertas' => 0, 'ganadas' => 0, 'monto' => 0.0, 'ultima' => null];
    }
    $sql = 'SELECT COUNT(*) AS ofertas, SUM(o.lineas_ganadas > 0) AS ganadas, COALESCE(SUM(o.total_adjudicado_clp), 0) AS monto,
            MAX(l.fecha_publicacion) AS ultima FROM ofertas o JOIN licitaciones l ON l.id = o.licitacion_id
        WHERE o.proveedor_id = ? AND l.fecha_publicacion >= ?';
    $params = [$tu['id'], desdeMercado()];
    if (!empty($f['organismo'])) {
        $sql .= ' AND l.organismo_codigo = ?';
        $params[] = $f['organismo'];
    }
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    $r = $stmt->fetch();
    return ['rut' => $tu['rut'], 'nombre' => $tu['nombre'], 'ofertas' => (int) $r['ofertas'], 'ganadas' => (int) $r['ganadas'],
        'monto' => (float) $r['monto'], 'ultima' => $r['ultima']];
}

/** Regiones y tipos de comprador (con cuántos organismos) presentes en el mercado de la cuenta, para los filtros. */
function opcionesMercado(int $accountId): array
{
    $stmt = getDB()->prepare("SELECT l.region, l.organismo_codigo, MAX(l.organismo_nombre) AS nombre, MAX(NULLIF(l.sector, 'NA')) AS sector
        FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
        WHERE m.account_id = ? AND l.fecha_publicacion >= ? GROUP BY l.region, l.organismo_codigo");
    $stmt->execute([$accountId, desdeMercado()]);
    $regiones = [];
    $organismos = [];
    foreach ($stmt->fetchAll() as $f) {
        if ($f['region']) {
            $regiones[$f['region']] = true;
        }
        if ($f['organismo_codigo'] !== null) {
            $organismos[$f['organismo_codigo']] ??= tipoComprador($f['nombre'], $f['sector']);
        }
    }
    $cuantos = array_count_values($organismos);
    $tipos = array_filter(array_map(static fn (string $t): int => $cuantos[$t] ?? 0, array_combine(array_keys(TIPOS_COMPRADOR), array_keys(TIPOS_COMPRADOR))));
    // Solo regiones del catálogo oficial, una por región (sin "Extranjero"), de norte a sur.
    require_once __DIR__ . '/geo_chile.php';
    return ['regiones' => geoRegionesOficiales(array_keys($regiones)), 'tipos' => $tipos];
}
