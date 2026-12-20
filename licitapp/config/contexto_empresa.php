<?php
/**
 * Contexto de la empresa (journey del oferente, paso 2 ampliado; migración 049).
 *
 * El perfil de afinidad (config/afinidad.php) dice QUÉ busca la empresa; el contexto dice QUIÉN ES y QUÉ HA HECHO:
 * historia, hitos, líneas de negocio, obras de referencia, certificaciones, cobertura, tamaño, experiencia por tipo de
 * obra y reconocimientos. Es el insumo del borrador de propuesta comercial (config/propuesta_comercial.php): cada
 * argumento de la propuesta cita una entrada de aquí, y cada entrada cita su FUENTE (título, URL, página, cita textual).
 *
 * Reglas:
 *   · Sin fuente no hay dato: una entrada sin fuente se guarda, pero la propuesta la marca «sin fuente» para revisar.
 *   · Los datos de DEMOSTRACIÓN llevan es_demo = 1 y un lote (lote_demo) para identificarlos y borrarlos en bloque
 *     (borrarLoteDemoContexto / php bin/demo_contexto_empresa.php --borrar). La propuesta y el enlace en vivo avisan
 *     cuando usan datos demo.
 *   · Todo filtra por account_id: una cuenta nunca ve el contexto de otra.
 */

require_once __DIR__ . '/normalizar.php';

const SECCIONES_CONTEXTO = [
    'historia' => 'Historia',
    'hito' => 'Hitos y logros',
    'linea_negocio' => 'Líneas de negocio',
    'obra' => 'Obras de referencia',
    'certificacion' => 'Certificaciones',
    'cobertura' => 'Cobertura geográfica',
    'tamano' => 'Tamaño y capacidad',
    'experiencia' => 'Experiencia por tipo de obra',
    'reconocimiento' => 'Reconocimientos',
];

/** ¿Está aplicada la migración 049 (tabla empresa_contexto)? Cacheado por proceso. */
function contextoEmpresaDisponible(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'empresa_contexto'")->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

function tiparEntradaContexto(array $e): array
{
    $e['id'] = (int) $e['id'];
    $e['account_id'] = (int) $e['account_id'];
    $e['anio'] = $e['anio'] !== null ? (int) $e['anio'] : null;
    $e['es_demo'] = (bool) $e['es_demo'];
    $e['orden'] = (int) $e['orden'];
    $e['etiquetas'] = $e['etiquetas'] !== null && $e['etiquetas'] !== '' ? (array) json_decode((string) $e['etiquetas'], true) : [];
    $e['seccion_nombre'] = SECCIONES_CONTEXTO[$e['seccion']] ?? $e['seccion'];
    $e['con_fuente'] = trim((string) ($e['fuente_url'] ?? '')) !== '' || trim((string) ($e['fuente_titulo'] ?? '')) !== '';
    return $e;
}

/** Entradas de contexto de la cuenta (todas o de una sección), por sección, orden y año. [] si falta la 049. */
function contextoEmpresa(int $accountId, ?string $seccion = null): array
{
    if (!contextoEmpresaDisponible()) {
        return [];
    }
    $sql = 'SELECT * FROM empresa_contexto WHERE account_id = ?' . ($seccion !== null ? ' AND seccion = ?' : '')
        . " ORDER BY FIELD(seccion, 'historia','hito','linea_negocio','obra','certificacion','cobertura','tamano','experiencia','reconocimiento'), orden, anio, id";
    $stmt = getDB()->prepare($sql);
    $stmt->execute($seccion !== null ? [$accountId, $seccion] : [$accountId]);
    return array_map('tiparEntradaContexto', $stmt->fetchAll());
}

/** Contexto agrupado por sección: ['historia' => [...], ...] (solo secciones con datos). */
function contextoEmpresaPorSeccion(int $accountId): array
{
    $r = [];
    foreach (contextoEmpresa($accountId) as $e) {
        $r[$e['seccion']][] = $e;
    }
    return $r;
}

function entradaContextoPorId(int $accountId, int $id): ?array
{
    if (!contextoEmpresaDisponible()) {
        return null;
    }
    $stmt = getDB()->prepare('SELECT * FROM empresa_contexto WHERE id = ? AND account_id = ?');
    $stmt->execute([$id, $accountId]);
    $e = $stmt->fetch();
    return $e ? tiparEntradaContexto($e) : null;
}

/**
 * Agrega una entrada de contexto. $d: seccion, titulo, detalle, anio, entidad, etiquetas (array o "a, b"),
 * fuente_titulo, fuente_url (http/https), fuente_pagina, fuente_cita, fuente_fecha (AAAA-MM-DD), es_demo, lote_demo, orden.
 */
function guardarEntradaContexto(int $accountId, array $d, array $autor): array
{
    if (!contextoEmpresaDisponible()) {
        throw new InvalidArgumentException('El contexto de la empresa aún no está activado (falta aplicar la migración 049).');
    }
    $seccion = (string) ($d['seccion'] ?? '');
    if (!isset(SECCIONES_CONTEXTO[$seccion])) {
        throw new InvalidArgumentException('Sección: ' . implode(', ', array_keys(SECCIONES_CONTEXTO)) . '.');
    }
    $titulo = trim((string) ($d['titulo'] ?? ''));
    if ($titulo === '' || mb_strlen($titulo) > 300) {
        throw new InvalidArgumentException('El título es obligatorio (hasta 300 caracteres).');
    }
    $url = trim((string) ($d['fuente_url'] ?? ''));
    if ($url !== '' && (!preg_match('~^https?://~i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false || mb_strlen($url) > 500)) {
        throw new InvalidArgumentException('La URL de la fuente debe ser una dirección http(s) válida.');
    }
    $anio = isset($d['anio']) && $d['anio'] !== '' && $d['anio'] !== null ? (int) $d['anio'] : null;
    if ($anio !== null && ($anio < 1800 || $anio > 2100)) {
        throw new InvalidArgumentException('El año no es válido.');
    }
    $fecha = trim((string) ($d['fuente_fecha'] ?? ''));
    if ($fecha !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        throw new InvalidArgumentException('La fecha de la fuente va como AAAA-MM-DD.');
    }
    $etiquetas = $d['etiquetas'] ?? [];
    if (is_string($etiquetas)) {
        $etiquetas = explode(',', $etiquetas);
    }
    $etiquetas = array_values(array_unique(array_filter(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 60), (array) $etiquetas), static fn (string $t): bool => $t !== '')));
    $corto = static fn (string $k, int $max): ?string => ($v = trim((string) ($d[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;

    getDB()->prepare('INSERT INTO empresa_contexto (account_id, seccion, titulo, detalle, anio, entidad, etiquetas, fuente_titulo, fuente_url, fuente_pagina,
            fuente_cita, fuente_fecha, es_demo, lote_demo, orden, creado_por) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$accountId, $seccion, $titulo, $corto('detalle', 4000), $anio, $corto('entidad', 200), $etiquetas ? codificarJson($etiquetas) : null,
            $corto('fuente_titulo', 300), $url !== '' ? $url : null, $corto('fuente_pagina', 40), $corto('fuente_cita', 4000), $fecha !== '' ? $fecha : null,
            !empty($d['es_demo']) ? 1 : 0, $corto('lote_demo', 60), (int) ($d['orden'] ?? 0), $autor['usuario_id'] ?? null]);
    return entradaContextoPorId($accountId, (int) getDB()->lastInsertId());
}

/** Borra una entrada de contexto de la cuenta. */
function borrarEntradaContexto(int $accountId, int $id): void
{
    if (entradaContextoPorId($accountId, $id) === null) {
        throw new InvalidArgumentException('La entrada no existe.');
    }
    getDB()->prepare('DELETE FROM empresa_contexto WHERE id = ? AND account_id = ?')->execute([$id, $accountId]);
}

/** Borra un lote de datos DEMO (solo filas es_demo = 1). Devuelve cuántas filas borró. $accountId null = todas las cuentas. */
function borrarLoteDemoContexto(string $lote, ?int $accountId = null): int
{
    if (!contextoEmpresaDisponible()) {
        return 0;
    }
    $sql = 'DELETE FROM empresa_contexto WHERE es_demo = 1 AND lote_demo = ?' . ($accountId !== null ? ' AND account_id = ?' : '');
    $stmt = getDB()->prepare($sql);
    $stmt->execute($accountId !== null ? [$lote, $accountId] : [$lote]);
    return $stmt->rowCount();
}

/** ¿La cuenta tiene datos demo en su contexto? */
function contextoTieneDemo(array $entradas): bool
{
    foreach ($entradas as $e) {
        if (!empty($e['es_demo'])) {
            return true;
        }
    }
    return false;
}

/** Texto de cita corto de una entrada: "Título fuente, p. 109 (URL)". */
function citaContexto(array $e): string
{
    $partes = array_filter([$e['fuente_titulo'] ?? null, !empty($e['fuente_pagina']) ? 'p. ' . $e['fuente_pagina'] : null]);
    $s = $partes ? implode(', ', $partes) : 'sin fuente';
    return $s . (!empty($e['fuente_url']) ? ' — ' . $e['fuente_url'] : '');
}

/** Términos normalizados con que una entrada puede calzar con una licitación: etiquetas + título (palabras ≥ 5 letras). */
function terminosEntradaContexto(array $e): array
{
    $t = [];
    foreach ($e['etiquetas'] as $et) {
        $n = normalizarTexto($et);
        if ($n !== '') {
            $t[$n] = true;
        }
    }
    foreach (explode(' ', normalizarTexto($e['titulo'])) as $p) {
        if (mb_strlen($p) >= 5) {
            $t[$p] = true;
        }
    }
    return array_keys($t);
}

/** Forma corta para la API / el agente. */
function contextoParaApi(int $accountId): array
{
    $e = contextoEmpresa($accountId);
    return [
        'disponible' => contextoEmpresaDisponible(),
        'contiene_demo' => contextoTieneDemo($e),
        'entradas' => array_map(static fn (array $x): array => ['id' => $x['id'], 'seccion' => $x['seccion'], 'titulo' => $x['titulo'], 'detalle' => $x['detalle'],
            'anio' => $x['anio'], 'entidad' => $x['entidad'], 'fuente' => citaContexto($x), 'es_demo' => $x['es_demo']], $e),
    ];
}
