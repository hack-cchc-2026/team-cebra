<?php
/**
 * La propuesta comercial en 3 FASES (journey del oferente, incremento 10; migración 052).
 *
 *   Fase 1 — Borrador e iteración con IA. La persona pide cambios («hazla más corta», «refuerza la experiencia en obras
 *            viales») en el panel o por WhatsApp. Cada ronda es una VERSIÓN nueva (append-only) con una nota breve de
 *            qué cambió y por qué (propuesta_rondas); se puede volver a cualquier ronda anterior (crea otra versión).
 *            La IA solo reescribe la REDACCIÓN (título, resumen, propuesta de valor, enfoque, alcance, cierre y el
 *            argumento de cada criterio): costos, evidencia, fuentes y datos de la licitación no los toca, y una ronda
 *            que trae cifras que no están en los datos se rechaza.
 *   Fase 2 — Maqueta base y validación. Una versión sobria y legible (HTML imprimible a PDF) de UNA versión, con el
 *            SHA-256 de su texto. Valida un ADMINISTRADOR de la cuenta (panel o WhatsApp) o el CLIENTE por un enlace de
 *            validación: aprueba u observa. Las observaciones devuelven la propuesta a la Fase 1 (queda registrado).
 *   Fase 3 — Producción final con el KV oficial. Solo con una validación aprobada registrada (quién y cuándo) de la
 *            versión actual. El texto queda CONGELADO: se compara el hash del texto de la versión con el validado y se
 *            verifica que cada párrafo aprobado aparezca íntegro en el PPT y en la página final. Cualquier cambio de
 *            texto exige volver a la Fase 1 o 2 y validar de nuevo.
 *
 * Avanzar es siempre una acción explícita; volver queda registrado (propuesta_fase_eventos + bitácora). El estado de
 * la propuesta (borrador/en_revision/aprobada) se mantiene coherente: Fase 1 = borrador, Fase 2 = en revisión (aprobada
 * cuando se valida), Fase 3 = aprobada. Todo filtra por account_id.
 */

require_once __DIR__ . '/propuesta_enlaces.php';

const FASES_PROPUESTA = [1 => 'Borrador e iteración con IA', 2 => 'Maqueta y validación', 3 => 'Pieza final con KV oficial'];
/** KV oficial que se aplica en la Fase 3 (paleta y logo aprobados: docs/paleta-marca.md). Las cuentas no tienen marca propia cargada. */
const KV_OFICIAL = ['clave' => 'licitadorapp-kv-2026-12', 'nombre' => 'KV oficial Licitadorapp (azul #0067D8, naranja #E64101, logo aprobado)'];
const REDACCION_LIMITES = ['titulo' => 200, 'resumen' => 1400, 'enfoque' => 1400, 'alcance' => 1400, 'cierre' => 700];
const REDACCION_VALOR_MAX = 6;
const REDACCION_VALOR_LARGO = 320;
const ARGUMENTO_LARGO_MAX = 900;
const INSTRUCCION_IA_MAX = 500;
const OBSERVACIONES_MAX = 4000;

/** ¿Está la 052? */
function fasesPropuestaDisponibles(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'propuesta_comercial_flujo'")->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

function exigirFasesDisponibles(): void
{
    if (!fasesPropuestaDisponibles()) {
        throw new InvalidArgumentException('Las fases de la propuesta comercial aún no están activadas (falta aplicar la migración 052).');
    }
}

function nombreFase(int $f): string
{
    return 'Fase ' . $f . ' · ' . (FASES_PROPUESTA[$f] ?? '?');
}

/* ================================================================== texto aprobable y hash */

/** Normaliza para comparar: Unicode NFC si está disponible, espacios colapsados, sin espacios al borde. */
function normalizarTextoComparable(string $t): string
{
    if (class_exists('Normalizer')) {
        $t = Normalizer::normalize($t, Normalizer::FORM_C) ?: $t;
    }
    return trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $t)));
}

/** El texto que se valida y se congela: el borrador en texto (redacción, criterios, costos, condiciones y faltantes). */
function textoAprobable(array $e): string
{
    return normalizarTextoComparable(textoBorradorComercial(asegurarRedaccion($e)));
}

function hashTextoPropuesta(array $e): string
{
    return hash('sha256', textoAprobable($e));
}

/** Párrafos narrativos que deben aparecer ÍNTEGROS en la pieza final (la redacción y el argumento de cada criterio). */
function parrafosAprobados(array $e): array
{
    $r = asegurarRedaccion($e)['redaccion'];
    $p = [$r['titulo'], $r['resumen'], ...$r['propuesta_valor'], $r['enfoque'], $r['alcance'], $r['cierre']];
    foreach ($e['criterios'] as $c) {
        $p[] = (string) $c['argumento'];
    }
    return array_values(array_filter(array_map('normalizarTextoComparable', $p), static fn (string $x): bool => $x !== ''));
}

/* ================================================================== flujo (fase actual) */

function faseDeducida(array $p): int
{
    return in_array($p['estado'], ['en_revision', 'aprobada'], true) ? 2 : 1;
}

/** Fila del flujo, o la deducida del estado si aún no hay fila. */
function flujoPropuesta(int $accountId, array $p): array
{
    $f = null;
    if (fasesPropuestaDisponibles()) {
        $s = getDB()->prepare('SELECT * FROM propuesta_comercial_flujo WHERE propuesta_id = ? AND account_id = ?');
        $s->execute([$p['id'], $accountId]);
        $f = $s->fetch() ?: null;
    }
    $fase = $f ? (int) $f['fase'] : faseDeducida($p);
    $val = $f && $f['validacion_id'] ? validacionPorId($accountId, (int) $f['validacion_id']) : null;
    $fin = $f && $f['final_id'] ? finalPorId($accountId, (int) $f['final_id']) : null;
    return ['registrado' => $f !== null, 'fase' => $fase, 'fase_nombre' => FASES_PROPUESTA[$fase], 'fase_at' => $f['fase_at'] ?? null,
        'version_en_validacion' => $f && $f['version_en_validacion'] !== null ? (int) $f['version_en_validacion'] : null,
        'hash_en_validacion' => $f['hash_en_validacion'] ?? null,
        'validacion' => $val !== null && $val['vigente'] ? $val : null, 'final' => $fin !== null && $fin['vigente'] ? $fin : null];
}

/** Crea la fila del flujo si no existe (con la fase deducida) y la devuelve. */
function asegurarFlujo(int $accountId, array $p): array
{
    exigirFasesDisponibles();
    getDB()->prepare('INSERT IGNORE INTO propuesta_comercial_flujo (propuesta_id, account_id, fase) VALUES (?,?,?)')
        ->execute([$p['id'], $accountId, faseDeducida($p)]);
    return flujoPropuesta($accountId, $p);
}

function guardarFlujo(int $accountId, int $propuestaId, array $campos): void
{
    $sets = [];
    $vals = [];
    foreach ($campos as $k => $v) {
        if (!in_array($k, ['fase', 'version_en_validacion', 'hash_en_validacion', 'validacion_id', 'final_id'], true)) {
            continue;
        }
        $sets[] = $k . ' = ?';
        $vals[] = $v;
    }
    if (isset($campos['fase'])) {
        $sets[] = 'fase_at = NOW()';
    }
    $vals[] = $propuestaId;
    $vals[] = $accountId;
    getDB()->prepare('UPDATE propuesta_comercial_flujo SET ' . implode(', ', $sets) . ' WHERE propuesta_id = ? AND account_id = ?')->execute($vals);
}

/** Nombre de una persona de la cuenta (o null). */
function nombreUsuarioCuenta(int $accountId, ?int $usuarioId): ?string
{
    if (!$usuarioId) {
        return null;
    }
    $s = getDB()->prepare('SELECT nombre FROM usuarios WHERE id = ? AND account_id = ?');
    $s->execute([$usuarioId, $accountId]);
    return ($n = $s->fetchColumn()) !== false ? (string) $n : null;
}

/** ¿Es administrador activo de ESTA cuenta? (validar y producir la pieza final es de administradores). */
function esAdminDeCuenta(int $accountId, ?int $usuarioId): bool
{
    if (!$usuarioId) {
        return false;
    }
    $s = getDB()->prepare('SELECT rol FROM usuarios WHERE id = ? AND account_id = ? AND activo = 1');
    $s->execute([$usuarioId, $accountId]);
    return $s->fetchColumn() === 'admin';
}

function exigirAdminFase(int $accountId, array $autor, string $que): void
{
    if (!esAdminDeCuenta($accountId, $autor['usuario_id'] ?? null)) {
        throw new InvalidArgumentException('Solo un administrador de la cuenta puede ' . $que . '.');
    }
}

/** Registra un cambio de fase (tabla propia + bitácora). $avisar: usuario al que avisar por WhatsApp (opcional). */
function registrarEventoFase(int $accountId, array $p, int $desde, int $hacia, string $tipo, ?string $motivo, array $autor, ?int $avisar = null, ?string $autorNombre = null): int
{
    $autorNombre ??= nombreUsuarioCuenta($accountId, $autor['usuario_id'] ?? null);
    getDB()->prepare('INSERT INTO propuesta_fase_eventos (account_id, propuesta_id, desde, hacia, tipo, version, motivo, autor_usuario_id, autor_nombre, origen, avisar_usuario_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$accountId, $p['id'], $desde, $hacia, $tipo, $p['version_actual'], $motivo !== null ? mb_substr($motivo, 0, 1000) : null,
            $autor['usuario_id'] ?? null, $autorNombre !== null ? mb_substr($autorNombre, 0, 190) : null, $autor['origen'] ?? 'panel', $avisar]);
    $id = (int) getDB()->lastInsertId();
    registrarActividad($accountId, cuentaDeLicitacion($accountId, $p['licitacion_id'])['id'] ?? null, 'propuesta', $p['id'], 'fase', $autor, 'fase',
        'Fase ' . $desde, 'Fase ' . $hacia . ' (' . str_replace('_', ' ', $tipo) . ')', $p['licitacion_id']);
    return $id;
}

function eventosFase(int $accountId, int $propuestaId, int $limite = 40): array
{
    if (!fasesPropuestaDisponibles()) {
        return [];
    }
    $s = getDB()->prepare('SELECT id, desde, hacia, tipo, version, motivo, autor_nombre, origen, created_at FROM propuesta_fase_eventos
        WHERE account_id = ? AND propuesta_id = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limite)));
    $s->execute([$accountId, $propuestaId]);
    return array_map(static fn (array $x): array => ['desde' => (int) $x['desde'], 'hacia' => (int) $x['hacia'], 'version' => $x['version'] !== null ? (int) $x['version'] : null] + $x, $s->fetchAll());
}

/** La propuesta comercial de la licitación (o error claro). */
function propuestaComercialOError(int $accountId, int $licitacionId): array
{
    $p = propuestaComercial($accountId, $licitacionId);
    if ($p === null || $p['version_actual'] < 1) {
        throw new InvalidArgumentException('Aún no hay borrador de propuesta comercial en esta licitación.');
    }
    return $p;
}

/** Cambiar el texto solo se puede en la Fase 1 (en Fase 2/3 el texto está en validación o congelado). */
function exigirFase1(int $accountId, array $p, string $que): void
{
    if (!fasesPropuestaDisponibles()) {
        return;
    }
    $f = flujoPropuesta($accountId, $p)['fase'];
    if ($f !== 1) {
        throw new InvalidArgumentException('No se puede ' . $que . ': la propuesta está en ' . nombreFase($f) . ' y su texto '
            . ($f === 3 ? 'está congelado (es la pieza final validada)' : 'está en validación') . '. Para cambiarlo, vuelve primero a la Fase 1 (queda registrado y habrá que validar de nuevo).');
    }
}

/* ================================================================== Fase 1: rondas con IA */

/** Registra la ronda de una versión (si ya existe, no la duplica). Sin la 052 no hace nada. */
function registrarRondaPropuesta(int $accountId, int $propuestaId, int $version, string $tipo, string $nota, ?string $instruccion, ?int $desde, array $autor): void
{
    if (!fasesPropuestaDisponibles()) {
        return;
    }
    getDB()->prepare('INSERT IGNORE INTO propuesta_rondas (account_id, propuesta_id, version, tipo, instruccion, nota, desde_version, autor_usuario_id, origen) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$accountId, $propuestaId, $version, $tipo, $instruccion !== null ? mb_substr($instruccion, 0, 600) : null, mb_substr($nota, 0, 800), $desde,
            $autor['usuario_id'] ?? null, $autor['origen'] ?? 'panel']);
}

/** Historial de rondas (una por versión, la más reciente primero). Las versiones sin nota (anteriores a la 052) lo dicen. */
function rondasPropuesta(int $accountId, int $propuestaId): array
{
    $join = fasesPropuestaDisponibles() ? 'LEFT JOIN propuesta_rondas r ON r.propuesta_id = v.propuesta_id AND r.version = v.version AND r.account_id = v.account_id' : '';
    $cols = fasesPropuestaDisponibles() ? 'r.tipo, r.instruccion, r.nota, r.desde_version' : 'NULL AS tipo, NULL AS instruccion, NULL AS nota, NULL AS desde_version';
    $s = getDB()->prepare('SELECT v.version, v.created_at, v.origen, u.nombre AS autor, ' . $cols . ' FROM oferta_propuesta_versiones v
        LEFT JOIN usuarios u ON u.id = v.autor_usuario_id AND u.account_id = v.account_id ' . $join . '
        WHERE v.account_id = ? AND v.propuesta_id = ? ORDER BY v.version DESC');
    $s->execute([$accountId, $propuestaId]);
    return array_map(static fn (array $x): array => ['version' => (int) $x['version'], 'tipo' => $x['tipo'] ?? 'sin_nota', 'instruccion' => $x['instruccion'],
        'nota' => $x['nota'] ?? 'Sin nota: versión guardada antes del control de rondas.', 'desde_version' => $x['desde_version'] !== null ? (int) $x['desde_version'] : null,
        'autor' => $x['autor'], 'origen' => $x['origen'], 'fecha' => $x['created_at']], $s->fetchAll());
}

/** La versión actual con estructura (o error: una versión de texto libre no se itera). */
function versionActualEstructurada(int $accountId, array $p): array
{
    $v = versionComercial($accountId, $p['id'], $p['version_actual']);
    if ($v === null || $v['estructura'] === null) {
        throw new InvalidArgumentException('La versión actual no tiene el borrador estructurado (se guardó a mano como texto). Regenera el borrador para trabajar por fases.');
    }
    $v['estructura'] = asegurarRedaccion($v['estructura']);
    return $v;
}

/** Guarda una versión nueva con la estructura dada (mismo título, contenido recalculado) y devuelve la propuesta. */
function guardarVersionEstructurada(int $accountId, array $p, array $e, string $titulo, array $autor, array $insumos): array
{
    return insertarVersionPropuesta($accountId, $p['licitacion_id'], 'comercial', ['titulo' => mb_substr($titulo, 0, 300), 'contenido' => textoBorradorComercial($e),
        'insumos' => $insumos], $autor, $e);
}

/** Cifras (números) de $nuevo que no aparecen en $corpus. Ignora ordinales cortos 1–9 (enumeraciones). */
function cifrasNoRespaldadas(string $nuevo, string $corpus): array
{
    $norm = static fn (string $n): string => ltrim(preg_replace('/[.,\s]/u', '', $n), '0') ?: '0';
    preg_match_all('/\d[\d.,]*\d|\d/u', $corpus, $m1);
    $conocidas = array_flip(array_map($norm, $m1[0]));
    preg_match_all('/\d[\d.,]*\d|\d/u', $nuevo, $m2);
    $fuera = [];
    foreach ($m2[0] as $n) {
        $k = $norm($n);
        if (strlen($k) === 1 && $k !== '0') {
            continue;
        }
        if (!isset($conocidas[$k])) {
            $fuera[] = $n;
        }
    }
    return array_values(array_unique($fuera));
}

/** Hechos que se le pasan a la IA: lo que SÍ puede usar (sin tokens, RUT ni datos fuera de la propuesta). */
function hechosParaIA(array $e): array
{
    $ev = static fn (array $x): array => array_filter(['titulo' => $x['titulo'], 'detalle' => $x['detalle'] ?? null, 'anio' => $x['anio'] ?? null, 'calza_por' => $x['calza_por'] ?? null]);
    return [
        'empresa' => $e['empresa']['nombre'] ?? null,
        'demo' => (bool) ($e['demo'] ?? false),
        'licitacion' => array_intersect_key($e['licitacion'], array_flip(['codigo', 'nombre', 'organismo', 'region', 'comuna', 'monto_estimado', 'fecha_cierre', 'duracion_meses'])),
        'descripcion' => $e['entendimiento']['descripcion'] ?? null,
        'items' => $e['entendimiento']['items'] ?? [],
        'requisitos' => array_map(static fn (array $r): string => $r['titulo'], $e['entendimiento']['requisitos'] ?? []),
        'experiencia_que_calza' => array_map($ev, $e['experiencia_calza'] ?? []),
        'certificaciones' => array_map($ev, $e['certificaciones_calzan'] ?? []),
        'historia' => array_map($ev, array_merge($e['empresa']['historia'] ?? [], $e['empresa']['lineas_negocio'] ?? [], $e['empresa']['tamano'] ?? [], $e['empresa']['cobertura'] ?? [])),
        'criterios' => array_map(static fn (array $c): array => ['criterio' => $c['criterio'], 'ponderacion' => $c['ponderacion'], 'fuerza' => $c['fuerza'],
            'evidencias' => array_map(static fn (array $x): string => $x['titulo'], $c['evidencias'])], $e['criterios']),
        'propuesta_tecnica' => $e['propuesta_tecnica']['resumen'] ?? null,
        'costos' => array_map(static fn (array $t): array => ['concepto' => $t['concepto'], 'valor' => $t['valor']], array_merge($e['costos']['totales'], $e['costos']['referencias'])),
    ];
}

/**
 * Llama al redactor con IA. Por defecto el servicio local del agente de WhatsApp (que ya tiene el LLM configurado):
 * PROPUESTA_IA_SERVICIO (http://127.0.0.1:8790/propuesta/redactar) con AGENTE_WA_TOKEN. En la base de tests y con
 * PROPUESTA_IA_SERVICIO=simulado responde un redactor determinista (nunca se llama a un LLM real en los tests).
 * Devuelve ['redaccion' => [...], 'argumentos' => [[i, argumento]...], 'nota' => '...'].
 */
function llamarIaRedaccion(array $payload): array
{
    $servicio = (string) env('PROPUESTA_IA_SERVICIO', 'http://127.0.0.1:8790/propuesta/redactar');
    if ($servicio === 'simulado' && str_ends_with((string) env('DB_NAME'), '_test')) {
        return iaRedaccionSimulada($payload);
    }
    if ($servicio === '' || $servicio === '0' || !function_exists('curl_init')) {
        throw new InvalidArgumentException('La IA de redacción no está disponible ahora (servicio desactivado). No se guardó ninguna ronda.');
    }
    $ch = curl_init($servicio);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT_MS => 2000, CURLOPT_NOSIGNAL => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . (string) env('AGENTE_WA_TOKEN', '')],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    $r = curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = is_string($r) ? json_decode($r, true) : null;
    if ($codigo !== 200 || !is_array($j) || empty($j['ok'])) {
        throw new InvalidArgumentException('La IA de redacción no respondió bien' . (is_array($j) && !empty($j['mensaje']) ? ' (' . mb_substr((string) $j['mensaje'], 0, 200) . ')' : ' (HTTP ' . $codigo . ')')
            . '. No se guardó ninguna ronda; inténtalo de nuevo.');
    }
    return $j;
}

/** Redactor determinista SOLO para tests: «corta» deja la primera oración; si no, antepone el foco pedido. */
function iaRedaccionSimulada(array $payload): array
{
    $r = $payload['redaccion'];
    $ins = mb_strtolower((string) $payload['instruccion']);
    if (str_contains($ins, 'inventa')) {
        $r['resumen'] .= ' Ejecutamos 987 obras en 12345 días.';
        return ['ok' => true, 'redaccion' => $r, 'argumentos' => [], 'nota' => 'Agregué cifras.'];
    }
    if (str_contains($ins, 'corta')) {
        foreach (['resumen', 'enfoque', 'alcance'] as $k) {
            $r[$k] = primerasOraciones($r[$k]);
        }
        $r['propuesta_valor'] = array_slice($r['propuesta_valor'], 0, 2);
        return ['ok' => true, 'redaccion' => $r, 'argumentos' => [], 'nota' => 'Acorté el resumen, el enfoque y el alcance a una oración y dejé 2 puntos de valor, porque pediste una versión más corta.'];
    }
    $r['resumen'] = 'Con foco en lo pedido (' . mb_substr((string) $payload['instruccion'], 0, 80) . '): ' . $r['resumen'];
    return ['ok' => true, 'redaccion' => $r, 'argumentos' => [['i' => 0, 'argumento' => 'Argumento reforzado según lo pedido.']], 'nota' => 'Reforcé el resumen y el primer argumento según tu instrucción.'];
}

/** Valida y limpia la respuesta de la IA contra la redacción actual (límites, tipos y cifras respaldadas). */
function redaccionDesdeIA(array $e, array $resp, string $instruccion): array
{
    $actual = $e['redaccion'];
    $nueva = $actual;
    $in = is_array($resp['redaccion'] ?? null) ? $resp['redaccion'] : [];
    foreach (REDACCION_LIMITES as $k => $max) {
        if (isset($in[$k]) && is_string($in[$k]) && trim($in[$k]) !== '') {
            $nueva[$k] = mb_substr(trim($in[$k]), 0, $max);
        }
    }
    if (isset($in['propuesta_valor']) && is_array($in['propuesta_valor'])) {
        $lista = array_values(array_filter(array_map(static fn ($x): string => is_string($x) ? mb_substr(trim($x), 0, REDACCION_VALOR_LARGO) : '', $in['propuesta_valor'])));
        if ($lista) {
            $nueva['propuesta_valor'] = array_slice($lista, 0, REDACCION_VALOR_MAX);
        }
    }
    $criterios = $e['criterios'];
    foreach (is_array($resp['argumentos'] ?? null) ? $resp['argumentos'] : [] as $a) {
        $i = is_array($a) && isset($a['i']) && is_numeric($a['i']) ? (int) $a['i'] : -1;
        $txt = is_array($a) && is_string($a['argumento'] ?? null) ? trim($a['argumento']) : '';
        if (isset($criterios[$i]) && $txt !== '') {
            $criterios[$i]['argumento'] = mb_substr($txt, 0, ARGUMENTO_LARGO_MAX);
        }
    }
    $nota = trim(is_string($resp['nota'] ?? null) ? $resp['nota'] : '');
    // Cifras: todo número del texto nuevo tiene que estar en los datos, en la redacción anterior o en lo que pidió la persona.
    $corpus = json_encode(hechosParaIA($e), JSON_UNESCAPED_UNICODE) . ' ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . ' '
        . json_encode(array_column($e['criterios'], 'argumento'), JSON_UNESCAPED_UNICODE) . ' ' . $instruccion;
    $fuera = cifrasNoRespaldadas(json_encode($nueva, JSON_UNESCAPED_UNICODE) . ' ' . json_encode(array_column($criterios, 'argumento'), JSON_UNESCAPED_UNICODE), $corpus);
    if ($fuera) {
        throw new InvalidArgumentException('La IA propuso cifras que no están en los datos de la propuesta (' . implode(', ', array_slice($fuera, 0, 5))
            . '). No se guardó la ronda: no inventamos datos. Reformula el pedido o agrega el dato con su fuente al contexto de la empresa.');
    }
    if ($nueva === $actual && array_column($criterios, 'argumento') === array_column($e['criterios'], 'argumento')) {
        throw new InvalidArgumentException('La IA no propuso cambios para ese pedido. No se guardó una ronda nueva.');
    }
    return ['redaccion' => $nueva, 'criterios' => $criterios, 'nota' => $nota !== '' ? mb_substr($nota, 0, 600) : 'La IA ajustó la redacción según lo pedido.'];
}

/**
 * Fase 1: una ronda con IA. $instruccion: lo que pidió la persona. Crea una versión NUEVA (la anterior queda) con la
 * nota de qué cambió y por qué. Devuelve ['propuesta', 'version', 'ronda' => [version, nota, instruccion]].
 */
function iterarPropuestaConIA(int $accountId, int $licitacionId, string $instruccion, array $autor): array
{
    exigirFasesDisponibles();
    $instruccion = trim(preg_replace('/\s+/u', ' ', $instruccion));
    if (mb_strlen($instruccion) < 3) {
        throw new InvalidArgumentException('Dime qué cambiar (p. ej. «hazla más corta» o «refuerza la experiencia en obras viales»).');
    }
    $instruccion = mb_substr($instruccion, 0, INSTRUCCION_IA_MAX);
    $p = propuestaComercialOError($accountId, $licitacionId);
    exigirFase1($accountId, $p, 'iterar la redacción');
    asegurarFlujo($accountId, $p);
    $v = versionActualEstructurada($accountId, $p);
    $e = $v['estructura'];
    $resp = llamarIaRedaccion([
        'instruccion' => $instruccion,
        'redaccion' => $e['redaccion'],
        'argumentos' => array_map(static fn (int $i, array $c): array => ['i' => $i, 'criterio' => $c['criterio'], 'argumento' => $c['argumento']], array_keys($e['criterios']), $e['criterios']),
        'hechos' => hechosParaIA($e),
        'limites' => REDACCION_LIMITES + ['propuesta_valor' => REDACCION_VALOR_MAX, 'argumento' => ARGUMENTO_LARGO_MAX],
    ]);
    $r = redaccionDesdeIA($e, $resp, $instruccion);
    $e['redaccion'] = $r['redaccion'];
    $e['criterios'] = $r['criterios'];
    $e['ronda'] = ['tipo' => 'ia', 'instruccion' => $instruccion, 'nota' => $r['nota'], 'desde_version' => $v['version']];
    $np = guardarVersionEstructurada($accountId, $p, $e, (string) $v['titulo'], $autor, ['ronda' => 'ia', 'instruccion' => $instruccion, 'desde_version' => $v['version']]);
    registrarRondaPropuesta($accountId, $np['id'], $np['version_actual'], 'ia', $r['nota'], $instruccion, $v['version'], $autor);
    return ['propuesta' => $np, 'version' => versionComercial($accountId, $np['id'], $np['version_actual']),
        'ronda' => ['version' => $np['version_actual'], 'nota' => $r['nota'], 'instruccion' => $instruccion, 'desde_version' => $v['version']]];
}

/** Fase 1: volver al texto de una ronda anterior (crea una versión nueva con esa estructura; nada se borra). */
function restaurarRondaPropuesta(int $accountId, int $licitacionId, int $version, array $autor): array
{
    exigirFasesDisponibles();
    $p = propuestaComercialOError($accountId, $licitacionId);
    exigirFase1($accountId, $p, 'volver a una ronda anterior');
    asegurarFlujo($accountId, $p);
    if ($version === $p['version_actual']) {
        throw new InvalidArgumentException('La ronda ' . $version . ' ya es la actual.');
    }
    $v = versionComercial($accountId, $p['id'], $version);
    if ($v === null || $v['estructura'] === null) {
        throw new InvalidArgumentException('La ronda ' . $version . ' no existe o no tiene el borrador estructurado.');
    }
    $e = asegurarRedaccion($v['estructura']);
    $nota = 'Volví al texto de la ronda ' . $version . ' (se descartan los cambios de las rondas posteriores; siguen en el historial).';
    $e['ronda'] = ['tipo' => 'restaurada', 'nota' => $nota, 'desde_version' => $version];
    $np = guardarVersionEstructurada($accountId, $p, $e, (string) $v['titulo'], $autor, ['ronda' => 'restaurada', 'desde_version' => $version]);
    registrarRondaPropuesta($accountId, $np['id'], $np['version_actual'], 'restaurada', $nota, null, $version, $autor);
    return ['propuesta' => $np, 'version' => versionComercial($accountId, $np['id'], $np['version_actual']), 'ronda' => ['version' => $np['version_actual'], 'nota' => $nota, 'desde_version' => $version]];
}

/* ================================================================== Fase 2: maqueta y validación */

function tiparValidacion(array $x): array
{
    foreach (['id', 'account_id', 'propuesta_id', 'version'] as $k) {
        $x[$k] = (int) $x[$k];
    }
    $x['usuario_id'] = $x['usuario_id'] !== null ? (int) $x['usuario_id'] : null;
    $x['enlace_id'] = $x['enlace_id'] !== null ? (int) $x['enlace_id'] : null;
    $x['vigente'] = (int) $x['vigente'] === 1;
    return $x;
}

function validacionPorId(int $accountId, int $id): ?array
{
    $s = getDB()->prepare('SELECT * FROM propuesta_validaciones WHERE id = ? AND account_id = ?');
    $s->execute([$id, $accountId]);
    return ($x = $s->fetch()) ? tiparValidacion($x) : null;
}

function validacionesDePropuesta(int $accountId, int $propuestaId): array
{
    if (!fasesPropuestaDisponibles()) {
        return [];
    }
    $s = getDB()->prepare('SELECT * FROM propuesta_validaciones WHERE account_id = ? AND propuesta_id = ? ORDER BY id DESC');
    $s->execute([$accountId, $propuestaId]);
    return array_map('tiparValidacion', $s->fetchAll());
}

/** Crea un enlace de VALIDACIÓN (maqueta + formulario) de la versión en validación. Devuelve lo mismo que crearEnlacePropuesta. */
function crearEnlaceValidacion(int $accountId, array $p, int $dias, array $autor): array
{
    $f = flujoPropuesta($accountId, $p);
    if ($f['fase'] !== 2 || $f['version_en_validacion'] === null) {
        throw new InvalidArgumentException('El enlace de validación es de la Fase 2: primero envía la propuesta a validación.');
    }
    $en = crearEnlacePropuesta($accountId, $p['id'], $f['version_en_validacion'], $dias, $autor);
    getDB()->prepare("UPDATE propuesta_enlaces SET proposito = 'validacion' WHERE id = ? AND account_id = ?")->execute([$en['enlace']['id'], $accountId]);
    $en['enlace'] = enlacePorId($accountId, $en['enlace']['id']);
    return $en;
}

/**
 * Fase 1 → 2: arma la maqueta de la versión actual para validar (fija versión y hash del texto). Acción explícita.
 * $diasEnlace: si viene, crea además un enlace de validación para el cliente. Devuelve ['propuesta','flujo','enlace'?].
 */
function enviarAValidacion(int $accountId, int $licitacionId, array $autor, ?int $diasEnlace = null): array
{
    exigirFasesDisponibles();
    $p = propuestaComercialOError($accountId, $licitacionId);
    $f = asegurarFlujo($accountId, $p);
    if ($f['fase'] !== 1) {
        throw new InvalidArgumentException('La propuesta ya está en ' . nombreFase($f['fase']) . '.');
    }
    $v = versionActualEstructurada($accountId, $p);
    $hash = hashTextoPropuesta($v['estructura']);
    getDB()->beginTransaction();
    try {
        guardarFlujo($accountId, $p['id'], ['fase' => 2, 'version_en_validacion' => $v['version'], 'hash_en_validacion' => $hash, 'validacion_id' => null, 'final_id' => null]);
        aplicarEstadoPropuesta($accountId, $p, 'en_revision', $autor, false);
        registrarEventoFase($accountId, $p, 1, 2, 'a_validacion', 'Maqueta de la versión ' . $v['version'] . ' enviada a validar (texto ' . substr($hash, 0, 12) . '…).', $autor);
        getDB()->commit();
    } catch (Throwable $e) {
        getDB()->rollBack();
        throw $e;
    }
    $p = propuestaPorId($accountId, $p['id']);
    $r = ['propuesta' => $p, 'flujo' => flujoPropuesta($accountId, $p)];
    if ($diasEnlace !== null) {
        $r['enlace'] = crearEnlaceValidacion($accountId, $p, $diasEnlace, $autor);
    }
    return $r;
}

/**
 * Registra una decisión de validación de la Fase 2. $decision: aprobada | observaciones. $datos: tipo (interno|cliente),
 * nombre, correo, observaciones, enlace_id, ip. Interna: solo administradores de la cuenta. Aprobar fija la versión
 * aprobada (quién y cuándo); observar devuelve a la Fase 1. Verifica que el texto siga siendo el que se mandó a validar.
 */
function registrarValidacion(int $accountId, int $propuestaId, string $decision, array $datos, array $autor): array
{
    exigirFasesDisponibles();
    if (!in_array($decision, ['aprobada', 'observaciones'], true)) {
        throw new InvalidArgumentException('Decisión: aprobada u observaciones.');
    }
    $p = propuestaPorId($accountId, $propuestaId) ?? throw new InvalidArgumentException('La propuesta no existe.');
    $f = asegurarFlujo($accountId, $p);
    if ($f['fase'] !== 2) {
        throw new InvalidArgumentException('Solo se valida en la Fase 2 (la propuesta está en ' . nombreFase($f['fase']) . ').');
    }
    if ($f['validacion'] !== null) {
        throw new InvalidArgumentException('Esta maqueta ya fue validada por ' . $f['validacion']['validador_nombre'] . ' el ' . date('d-m-Y H:i', strtotime($f['validacion']['created_at'])) . '.');
    }
    $tipo = ($datos['tipo'] ?? 'interno') === 'cliente' ? 'cliente' : 'interno';
    if ($tipo === 'interno') {
        exigirAdminFase($accountId, $autor, 'validar la propuesta');
        $nombre = nombreUsuarioCuenta($accountId, $autor['usuario_id']) ?? 'Administrador';
    } else {
        $nombre = trim(preg_replace('/\s+/u', ' ', (string) ($datos['nombre'] ?? '')));
        if (mb_strlen($nombre) < 3) {
            throw new InvalidArgumentException('Escribe tu nombre para registrar la validación.');
        }
    }
    $obs = trim((string) ($datos['observaciones'] ?? ''));
    if ($decision === 'observaciones' && mb_strlen($obs) < 3) {
        throw new InvalidArgumentException('Escribe las observaciones (qué hay que corregir).');
    }
    $correo = trim((string) ($datos['correo'] ?? ''));
    if ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('El correo no es válido.');
    }
    // El texto validado tiene que ser el que se mandó a validar (y la versión actual).
    $v = versionActualEstructurada($accountId, $p);
    $hash = hashTextoPropuesta($v['estructura']);
    if ($v['version'] !== $f['version_en_validacion'] || !hash_equals((string) $f['hash_en_validacion'], $hash)) {
        throw new InvalidArgumentException('La maqueta cambió desde que se envió a validar. Vuelve a la Fase 1 y envíala de nuevo.');
    }
    $clave = (string) env('APP_ENCRYPTION_KEY', '') ?: 'licitapp-enlaces';
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO propuesta_validaciones (account_id, propuesta_id, version, texto_sha256, decision, observaciones, validador_tipo, usuario_id, validador_nombre,
                validador_correo, enlace_id, ip_sha256, origen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId, $p['id'], $v['version'], $hash, $decision, $obs !== '' ? mb_substr($obs, 0, OBSERVACIONES_MAX) : null, $tipo,
                $tipo === 'interno' ? $autor['usuario_id'] : null, mb_substr($nombre, 0, 190), $correo !== '' ? mb_substr($correo, 0, 190) : null,
                $datos['enlace_id'] ?? null, !empty($datos['ip']) ? hash_hmac('sha256', (string) $datos['ip'], $clave) : null, $autor['origen'] ?? 'panel']);
        $vid = (int) $db->lastInsertId();
        // A quién avisar por WhatsApp de una decisión del cliente: a quien creó el enlace de validación.
        $avisar = null;
        if ($tipo === 'cliente' && !empty($datos['enlace_id'])) {
            $avisar = ($en = enlacePorId($accountId, (int) $datos['enlace_id'])) ? $en['creado_por'] : null;
        }
        $autorEvento = $tipo === 'cliente' ? ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'sistema'] : $autor;
        if ($decision === 'aprobada') {
            guardarFlujo($accountId, $p['id'], ['validacion_id' => $vid]);
            // Aprobada por quien validó: interno = el usuario; cliente = sin usuario (el nombre queda en la validación).
            $db->prepare('UPDATE oferta_propuestas SET estado = \'aprobada\', version_aprobada = ?, aprobada_por = ?, aprobada_at = NOW() WHERE id = ? AND account_id = ?')
                ->execute([$v['version'], $tipo === 'interno' ? $autor['usuario_id'] : null, $p['id'], $accountId]);
            registrarEventoFase($accountId, $p, 2, 2, 'validada', 'Validada (' . $tipo . ') por ' . $nombre . ($obs !== '' ? ': ' . $obs : '') . '.', $autorEvento,
                $avisar !== null ? (int) $avisar : null, $nombre);
        } else {
            guardarFlujo($accountId, $p['id'], ['fase' => 1, 'version_en_validacion' => null, 'hash_en_validacion' => null, 'validacion_id' => null]);
            aplicarEstadoPropuesta($accountId, $p, 'borrador', $autorEvento, false);
            registrarEventoFase($accountId, $p, 2, 1, 'observaciones', 'Observaciones de ' . $nombre . ' (' . $tipo . '): ' . $obs, $autorEvento,
                $avisar !== null ? (int) $avisar : null, $nombre);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $p = propuestaPorId($accountId, $p['id']);
    return ['validacion' => validacionPorId($accountId, $vid), 'propuesta' => $p, 'flujo' => flujoPropuesta($accountId, $p)];
}

/** Clave del formulario de validación pública: liga la decisión al enlace, a la versión y al hash que se mostraron. */
function claveFormularioValidacion(array $enlace, string $hash): string
{
    $clave = (string) env('APP_ENCRYPTION_KEY', '') ?: 'licitapp-enlaces';
    return hash_hmac('sha256', 'validacion|' . $enlace['id'] . '|' . $enlace['version'] . '|' . $hash, $clave);
}

/** ¿Ya decidió alguien por este enlace? (un enlace de validación admite una sola decisión). */
function validacionDeEnlace(int $accountId, int $enlaceId): ?array
{
    $s = getDB()->prepare('SELECT * FROM propuesta_validaciones WHERE account_id = ? AND enlace_id = ? ORDER BY id DESC LIMIT 1');
    $s->execute([$accountId, $enlaceId]);
    return ($x = $s->fetch()) ? tiparValidacion($x) : null;
}

/* ================================================================== Fase 3: pieza final con KV */

function tiparFinal(array $x): array
{
    foreach (['id', 'account_id', 'propuesta_id', 'version', 'validacion_id'] as $k) {
        $x[$k] = (int) $x[$k];
    }
    $x['vigente'] = (int) $x['vigente'] === 1;
    $x['verificacion'] = $x['verificacion'] ? json_decode((string) $x['verificacion'], true) : null;
    return $x;
}

function finalPorId(int $accountId, int $id): ?array
{
    $s = getDB()->prepare('SELECT * FROM propuesta_finales WHERE id = ? AND account_id = ?');
    $s->execute([$id, $accountId]);
    return ($x = $s->fetch()) ? tiparFinal($x) : null;
}

/** Todo el texto de un .pptx (párrafos de todas las láminas), para comparar con el texto aprobado. */
function textoDePptx(string $bin): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'pptx');
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    $txt = [];
    if ($zip->open($tmp) === true) {
        for ($i = 1; ($xml = $zip->getFromName('ppt/slides/slide' . $i . '.xml')) !== false; $i++) {
            preg_match_all('~<a:p>(.*?)</a:p>~s', $xml, $ps);
            foreach ($ps[1] as $par) {
                preg_match_all('~<a:t>(.*?)</a:t>~s', $par, $ts);
                $txt[] = html_entity_decode(implode('', $ts[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        $zip->close();
    }
    @unlink($tmp);
    return normalizarTextoComparable(implode("\n", $txt));
}

/** Texto visible de un HTML (para comparar la página final con el texto aprobado). */
function textoDeHtml(string $html): string
{
    $t = html_entity_decode(strip_tags(preg_replace('~<(br|/p|/li|/h\d|/div|/section)[^>]*>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return normalizarTextoComparable($t);
}

/**
 * Verifica que la pieza final no altere el texto aprobado: (1) hash del texto de la versión = hash validado; (2) cada
 * párrafo aprobado aparece ÍNTEGRO en el PPT final y en la página final. Devuelve ['ok', 'hash_final', 'faltan_pptx', 'faltan_html'].
 */
function verificarTextoFinal(array $e, string $hashAprobado, int $version, array $opcionesRender): array
{
    require_once __DIR__ . '/web.php'; // e() del render HTML (la API no carga web.php; no tiene efectos al incluirlo)
    require_once __DIR__ . '/pptx_propuesta.php';
    require_once __DIR__ . '/vistas_propuesta_comercial.php';
    $hashFinal = hashTextoPropuesta($e);
    $pptx = textoDePptx(pptxPropuestaComercial($e, $opcionesRender));
    $html = textoDeHtml(htmlPropuestaComercial($e, $opcionesRender));
    $faltanP = [];
    $faltanH = [];
    foreach (parrafosAprobados($e) as $par) {
        $plano = normalizarTextoComparable(str_replace("\n", ' ', $par));
        if (!str_contains(str_replace("\n", ' ', $pptx), $plano)) {
            $faltanP[] = mb_strimwidth($plano, 0, 90, '…');
        }
        if (!str_contains(str_replace("\n", ' ', $html), $plano)) {
            $faltanH[] = mb_strimwidth($plano, 0, 90, '…');
        }
    }
    return ['ok' => hash_equals($hashAprobado, $hashFinal) && !$faltanP && !$faltanH, 'hash_aprobado' => $hashAprobado, 'hash_final' => $hashFinal,
        'hash_igual' => hash_equals($hashAprobado, $hashFinal), 'version' => $version, 'parrafos' => count(parrafosAprobados($e)), 'faltan_pptx' => $faltanP, 'faltan_html' => $faltanH];
}

/** Opciones de render de la pieza final (KV oficial, sello de versión final con quién validó y cuándo). */
function opcionesRenderFinal(array $p, array $val, ?string $logoUrl = null): array
{
    return ['version' => $val['version'], 'estado' => 'aprobada', 'aprobada_version' => $val['version'], 'publica' => true, 'modo' => 'final', 'logo_url' => $logoUrl,
        'validada' => 'Validada por ' . $val['validador_nombre'] . ' (' . $val['validador_tipo'] . ') el ' . date('d-m-Y H:i', strtotime((string) $val['created_at']))];
}

/**
 * Fase 2 → 3: produce la pieza final con el KV oficial. Exige una validación APROBADA registrada de la versión actual y
 * que el texto sea idéntico al validado; si no, no avanza. Solo administradores. Devuelve ['final','propuesta','flujo'].
 */
function producirPiezaFinal(int $accountId, int $licitacionId, array $autor, ?int $avisar = null): array
{
    exigirFasesDisponibles();
    exigirAdminFase($accountId, $autor, 'producir la pieza final');
    $p = propuestaComercialOError($accountId, $licitacionId);
    $f = asegurarFlujo($accountId, $p);
    if ($f['fase'] === 3 && $f['final'] !== null) {
        throw new InvalidArgumentException('La pieza final ya está lista (versión ' . $f['final']['version'] . ').');
    }
    if ($f['fase'] !== 2 || $f['validacion'] === null || $f['validacion']['decision'] !== 'aprobada') {
        throw new InvalidArgumentException('Aún no se puede producir la pieza final: falta una validación APROBADA registrada de la maqueta (Fase 2). '
            . ($f['fase'] === 1 ? 'Primero envía la propuesta a validación.' : 'Valídala en el panel, por WhatsApp o pídesela al cliente con el enlace de validación.'));
    }
    $val = $f['validacion'];
    $v = versionActualEstructurada($accountId, $p);
    if ($v['version'] !== $val['version']) {
        throw new InvalidArgumentException('La versión actual (v' . $v['version'] . ') no es la validada (v' . $val['version'] . '). Hay que reabrir la validación.');
    }
    $ver = verificarTextoFinal($v['estructura'], $val['texto_sha256'], $v['version'], opcionesRenderFinal($p, $val));
    if (!$ver['ok']) {
        throw new InvalidArgumentException('El texto final no es idéntico al aprobado' . ($ver['hash_igual'] ? ' (la pieza final cortaría ' . (count($ver['faltan_pptx']) + count($ver['faltan_html'])) . ' párrafo(s))' : ' (el hash cambió)')
            . '. No se produjo la pieza: vuelve a la Fase 1 o 2 y valida de nuevo.');
    }
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE propuesta_finales SET vigente = 0 WHERE account_id = ? AND propuesta_id = ?')->execute([$accountId, $p['id']]);
        $db->prepare('INSERT INTO propuesta_finales (account_id, propuesta_id, version, validacion_id, hash_aprobado, hash_final, kv, verificacion, creado_por, origen) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId, $p['id'], $v['version'], $val['id'], $val['texto_sha256'], $ver['hash_final'], KV_OFICIAL['clave'], codificarJson($ver), $autor['usuario_id'] ?? null, $autor['origen'] ?? 'panel']);
        $fid = (int) $db->lastInsertId();
        guardarFlujo($accountId, $p['id'], ['fase' => 3, 'final_id' => $fid]);
        // Por si la aprobación se limpió por otra vía: la final siempre es la versión validada.
        if ($p['estado'] !== 'aprobada' || $p['version_aprobada'] !== $v['version']) {
            $db->prepare('UPDATE oferta_propuestas SET estado = \'aprobada\', version_aprobada = ?, aprobada_at = COALESCE(aprobada_at, NOW()) WHERE id = ? AND account_id = ?')
                ->execute([$v['version'], $p['id'], $accountId]);
        }
        // Avisar a quien mandó la maqueta a validar por enlace, si no es quien produjo la final (el que la produce ya lo sabe).
        if ($avisar === null) {
            $s = $db->prepare("SELECT creado_por FROM propuesta_enlaces WHERE account_id = ? AND propuesta_id = ? AND proposito = 'validacion' ORDER BY id DESC LIMIT 1");
            $s->execute([$accountId, $p['id']]);
            $c = $s->fetchColumn();
            $avisar = $c !== false && $c !== null && (int) $c !== (int) ($autor['usuario_id'] ?? 0) ? (int) $c : null;
        }
        registrarEventoFase($accountId, $p, 2, 3, 'final', 'Pieza final con ' . KV_OFICIAL['nombre'] . ' de la versión ' . $v['version'] . '; texto idéntico al aprobado (' . substr($ver['hash_final'], 0, 12) . '…).',
            $autor, $avisar);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $p = propuestaPorId($accountId, $p['id']);
    return ['final' => finalPorId($accountId, $fid), 'propuesta' => $p, 'flujo' => flujoPropuesta($accountId, $p)];
}

/** Vuelve a una fase anterior (acción explícita con motivo; queda registrada). Invalida la validación y la pieza final. */
function volverAFase(int $accountId, int $licitacionId, int $hacia, string $motivo, array $autor): array
{
    exigirFasesDisponibles();
    $p = propuestaComercialOError($accountId, $licitacionId);
    $f = asegurarFlujo($accountId, $p);
    $motivo = trim(preg_replace('/\s+/u', ' ', $motivo));
    if (!in_array($hacia, [1, 2], true) || $hacia >= $f['fase']) {
        throw new InvalidArgumentException('Desde ' . nombreFase($f['fase']) . ' solo se puede volver a una fase anterior.');
    }
    if (mb_strlen($motivo) < 3) {
        throw new InvalidArgumentException('Indica por qué vuelves a la Fase ' . $hacia . ' (queda registrado).');
    }
    if ($f['fase'] === 3) {
        exigirAdminFase($accountId, $autor, 'reabrir la pieza final');
    }
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE propuesta_validaciones SET vigente = 0 WHERE account_id = ? AND propuesta_id = ?')->execute([$accountId, $p['id']]);
        $db->prepare('UPDATE propuesta_finales SET vigente = 0 WHERE account_id = ? AND propuesta_id = ?')->execute([$accountId, $p['id']]);
        if ($hacia === 1) {
            guardarFlujo($accountId, $p['id'], ['fase' => 1, 'version_en_validacion' => null, 'hash_en_validacion' => null, 'validacion_id' => null, 'final_id' => null]);
            aplicarEstadoPropuesta($accountId, $p, 'borrador', $autor, false);
        } else {
            $v = versionActualEstructurada($accountId, $p);
            guardarFlujo($accountId, $p['id'], ['fase' => 2, 'version_en_validacion' => $v['version'], 'hash_en_validacion' => hashTextoPropuesta($v['estructura']), 'validacion_id' => null, 'final_id' => null]);
            aplicarEstadoPropuesta($accountId, $p, 'borrador', $autor, false); // limpia la aprobación…
            aplicarEstadoPropuesta($accountId, propuestaPorId($accountId, $p['id']), 'en_revision', $autor, false); // …y queda en revisión
        }
        registrarEventoFase($accountId, $p, $f['fase'], $hacia, 'retroceso', $motivo, $autor);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    $p = propuestaPorId($accountId, $p['id']);
    return ['propuesta' => $p, 'flujo' => flujoPropuesta($accountId, $p)];
}

/**
 * Compatibilidad con el ciclo de estados del incremento 8 (botones «Pedir revisión», «Aprobar», «Volver a borrador»):
 * con la 052 se traducen a fases para que estado y fase no se separen. Descartar sigue igual (y vuelve a la Fase 1).
 */
function cambiarEstadoComercial(int $accountId, int $licitacionId, string $estado, array $autor): array
{
    $p = propuestaComercialOError($accountId, $licitacionId);
    if (!fasesPropuestaDisponibles()) {
        return cambiarEstadoPropuesta($accountId, $p['id'], $estado, $autor, true);
    }
    $f = asegurarFlujo($accountId, $p);
    switch ($estado) {
        case 'en_revision':
            if ($f['fase'] === 1) {
                return enviarAValidacion($accountId, $licitacionId, $autor)['propuesta'];
            }
            break;
        case 'aprobada':
            if ($f['fase'] === 1) {
                throw new InvalidArgumentException('Antes de aprobar, envía la propuesta a validación (Fase 2): se valida sobre la maqueta de una versión concreta.');
            }
            return registrarValidacion($accountId, $p['id'], 'aprobada', ['tipo' => 'interno'], $autor)['propuesta'];
        case 'borrador':
            if ($f['fase'] > 1) {
                return volverAFase($accountId, $licitacionId, 1, 'Vuelta a borrador desde el ciclo de estados.', $autor)['propuesta'];
            }
            break;
        case 'descartada':
            $np = cambiarEstadoPropuesta($accountId, $p['id'], 'descartada', $autor, true);
            if ($f['fase'] > 1) {
                getDB()->prepare('UPDATE propuesta_validaciones SET vigente = 0 WHERE account_id = ? AND propuesta_id = ?')->execute([$accountId, $p['id']]);
                getDB()->prepare('UPDATE propuesta_finales SET vigente = 0 WHERE account_id = ? AND propuesta_id = ?')->execute([$accountId, $p['id']]);
                guardarFlujo($accountId, $p['id'], ['fase' => 1, 'version_en_validacion' => null, 'hash_en_validacion' => null, 'validacion_id' => null, 'final_id' => null]);
                registrarEventoFase($accountId, $p, $f['fase'], 1, 'descartada', 'Propuesta descartada.', $autor);
            }
            return $np;
    }
    return cambiarEstadoPropuesta($accountId, $p['id'], $estado, $autor, true);
}

/* ================================================================== API / agente */

/** Qué sigue, en una frase, según la fase. */
function siguientePasoFase(array $f): string
{
    return match (true) {
        $f['fase'] === 1 => 'Iterar la redacción con IA (pide cambios) y, cuando el contenido esté listo, enviarla a validación (Fase 2).',
        $f['fase'] === 2 && $f['validacion'] === null => 'Esperar la validación de la maqueta (un administrador o el cliente por el enlace de validación). Si hay observaciones, vuelve a la Fase 1.',
        $f['fase'] === 2 => 'Validada: producir la pieza final con el KV oficial (Fase 3).',
        default => 'Pieza final lista: compártela con un enlace en vivo o descárgala en PPT. Cualquier cambio de texto exige volver a validar.',
    };
}

/** Fase, rondas, validaciones y pieza final como los ve el agente / la API. */
function fasePropuestaParaApi(int $accountId, int $licitacionId): array
{
    if (!fasesPropuestaDisponibles()) {
        return ['disponible' => false, 'mensaje' => 'Las fases de la propuesta comercial no están activadas (falta la migración 052).'];
    }
    $p = propuestaComercial($accountId, $licitacionId);
    if ($p === null || $p['version_actual'] < 1) {
        return ['disponible' => true, 'propuesta' => null, 'mensaje' => 'Aún no hay borrador comercial.'];
    }
    $f = flujoPropuesta($accountId, $p);
    $v = versionComercial($accountId, $p['id'], $p['version_actual']);
    $red = $v && $v['estructura'] ? asegurarRedaccion($v['estructura'])['redaccion'] : null;
    return [
        'disponible' => true,
        'fase' => $f['fase'], 'fase_nombre' => nombreFase($f['fase']), 'desde' => $f['fase_at'], 'estado' => $p['estado'],
        'version_actual' => $p['version_actual'], 'version_en_validacion' => $f['version_en_validacion'],
        'validacion' => $f['validacion'] ? ['decision' => $f['validacion']['decision'], 'por' => $f['validacion']['validador_nombre'], 'tipo' => $f['validacion']['validador_tipo'],
            'cuando' => $f['validacion']['created_at'], 'version' => $f['validacion']['version'], 'texto_sha256' => $f['validacion']['texto_sha256']] : null,
        'pieza_final' => $f['final'] ? ['version' => $f['final']['version'], 'kv' => KV_OFICIAL['nombre'], 'cuando' => $f['final']['created_at'], 'texto_identico_al_aprobado' => $f['final']['hash_final'] === $f['final']['hash_aprobado']] : null,
        'siguiente_paso' => siguientePasoFase($f),
        'redaccion' => $red,
        'rondas' => array_slice(array_map(static fn (array $r): array => ['ronda' => $r['version'], 'nota' => $r['nota'], 'pedido' => $r['instruccion'], 'por' => $r['autor'], 'fecha' => $r['fecha']],
            rondasPropuesta($accountId, $p['id'])), 0, 8),
        'ultimas_observaciones' => array_values(array_map(static fn (array $x): array => ['por' => $x['validador_nombre'], 'tipo' => $x['validador_tipo'], 'observaciones' => $x['observaciones'], 'version' => $x['version'], 'cuando' => $x['created_at']],
            array_slice(array_filter(validacionesDePropuesta($accountId, $p['id']), static fn (array $x): bool => $x['decision'] === 'observaciones'), 0, 3))),
        'eventos' => array_slice(array_map(static fn (array $x): array => ['de' => $x['desde'], 'a' => $x['hacia'], 'tipo' => $x['tipo'], 'motivo' => $x['motivo'], 'por' => $x['autor_nombre'], 'cuando' => $x['created_at']],
            eventosFase($accountId, $p['id'])), 0, 8),
    ];
}

/* ================================================================== avisos por WhatsApp (los envía el agente) */

/** Mensaje del aviso de un evento de fase (con el enlace si corresponde). */
function textoAvisoFase(array $ev, array $l, ?string $url): string
{
    $nombre = '«' . mb_strimwidth(tituloLegibleBorrador((string) $l['nombre']), 0, 70, '…') . '» (' . $l['codigo_externo'] . ')';
    return match ($ev['tipo']) {
        'validada' => '✅ ' . $ev['autor_nombre'] . ' validó la maqueta de la propuesta comercial de ' . $nombre . ' (versión ' . $ev['version'] . '). Ya puedes producir la pieza final con el KV oficial: dime «produce la pieza final».',
        'observaciones' => '📝 ' . $ev['autor_nombre'] . ' dejó observaciones en la maqueta de ' . $nombre . ': «' . mb_strimwidth(preg_replace('/^Observaciones de [^:]+: /u', '', (string) $ev['motivo']), 0, 400, '…')
            . '». La propuesta volvió a la Fase 1 para corregirla.',
        'final' => '🎨 La pieza final de la propuesta comercial de ' . $nombre . ' está lista (versión ' . $ev['version'] . ', KV oficial, texto idéntico al aprobado)' . ($url ? ":\n" . $url : '.')
            . ($url ? "\nSolo lectura; caduca en " . ENLACE_DIAS_DEFECTO . ' días y la puedes revocar en el panel.' : ''),
        default => 'La propuesta comercial de ' . $nombre . ' cambió de fase.',
    };
}

/**
 * Avisos de fase pendientes de enviar (todas las cuentas): decisiones del cliente y piezas finales. Solo a personas con
 * número, agente activo y consentimiento vigente. La pieza final lleva un enlace en vivo creado UNA vez (token cifrado)
 * con la URL pública vigente; sin URL pública el aviso espera al próximo ciclo.
 */
function revisarAvisosFase(int $limite = 20): array
{
    if (!fasesPropuestaDisponibles()) {
        return [];
    }
    require_once __DIR__ . '/comercial_wa.php';
    $s = getDB()->query('SELECT e.*, p.licitacion_id FROM propuesta_fase_eventos e JOIN oferta_propuestas p ON p.id = e.propuesta_id AND p.account_id = e.account_id
        WHERE e.avisar_usuario_id IS NOT NULL AND e.avisado_at IS NULL AND e.aviso_intentos < 10 AND e.created_at > NOW() - INTERVAL 7 DAY ORDER BY e.id LIMIT ' . max(1, min(100, $limite)));
    $r = [];
    foreach ($s->fetchAll() as $ev) {
        $acc = (int) $ev['account_id'];
        $u = getDB()->prepare('SELECT id, nombre, whatsapp_phone, whatsapp_activo FROM usuarios WHERE id = ? AND account_id = ? AND activo = 1');
        $u->execute([(int) $ev['avisar_usuario_id'], $acc]);
        $dest = $u->fetch();
        [$ok, $numero] = $dest ? contactableWa($acc, $dest) : [false, null];
        if (!$ok) {
            getDB()->prepare('UPDATE propuesta_fase_eventos SET aviso_intentos = 10 WHERE id = ?')->execute([$ev['id']]); // no contactable: no se insiste
            continue;
        }
        $l = licitacionDeOferta($acc, (string) getDB()->query('SELECT codigo_externo FROM licitaciones WHERE id = ' . (int) $ev['licitacion_id'])->fetchColumn());
        $url = null;
        if ($ev['tipo'] === 'final') {
            if ($ev['enlace_token']) {
                $token = descifrarSecreto($ev['enlace_token']);
                $base = urlPublicaBase();
                $url = $token && $base !== '' ? $base . '/propuesta.php?t=' . $token : null;
            } else {
                try {
                    $en = crearEnlacePropuesta($acc, (int) $ev['propuesta_id'], (int) $ev['version'], ENLACE_DIAS_DEFECTO,
                        ['usuario_id' => (int) $ev['avisar_usuario_id'], 'api_key_id' => null, 'origen' => 'sistema']);
                    getDB()->prepare('UPDATE propuesta_fase_eventos SET enlace_id = ?, enlace_token = ? WHERE id = ?')->execute([$en['enlace']['id'], cifrarSecreto($en['token']), $ev['id']]);
                    $url = $en['url'];
                } catch (InvalidArgumentException) {
                    $url = null;
                }
            }
            if ($url === null || !esUrlPublica(explode('/propuesta.php', $url)[0])) {
                continue; // sin URL pública: se reintenta en el próximo ciclo (nunca se envía localhost)
            }
        }
        $r[] = ['evento_id' => (int) $ev['id'], 'account_id' => $acc, 'usuario_id' => (int) $dest['id'], 'numero' => $numero,
            'mensaje' => textoAvisoFase($ev, $l, $url), 'client_message_id' => 'fase-' . $ev['id']];
    }
    return $r;
}

/** El puente confirmó (ok) o falló el aviso de fase. */
function confirmarAvisoFase(int $eventoId, bool $ok): void
{
    getDB()->prepare($ok ? 'UPDATE propuesta_fase_eventos SET avisado_at = NOW() WHERE id = ? AND avisado_at IS NULL'
        : 'UPDATE propuesta_fase_eventos SET aviso_intentos = aviso_intentos + 1 WHERE id = ?')->execute([$eventoId]);
}
