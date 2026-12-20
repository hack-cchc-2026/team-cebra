<?php
/**
 * Licitaciones privadas (Fase A): licitaciones por invitación directa, sin ChileCompra. Reutilizan la tabla
 * licitaciones con origen = 'privada' y account_id de la cuenta dueña. Visibilidad: una privada solo la ve su cuenta;
 * las públicas (ChileCompra) siguen visibles para todos.
 *
 *   sqlVisibleLicitaciones(?int $accountId) → [fragmento SQL, parámetros]        · centraliza el filtro
 *   crearLicitacionPrivada · editarLicitacionPrivada                              · gestión desde el panel y la API
 *   licitacionPrivadaPorId · licitacionPrivadaPorCodigo                           · lectura acotada a la cuenta
 *   guardarDocumentoLicitacion · documentosLicitacionPrivada · documentoLicitacionPorId  · carpeta de oferta
 *   rutaDocumentoLicitacion                                                        · ruta en disco (fuera de public/)
 *
 * El contenido de los archivos se guarda en storage/licitaciones_privadas/<account_id>/<sha256>
 * (igual patrón que expediente.php: content-addressed, solo descarga autenticada).
 */

require_once __DIR__ . '/bootstrap.php';

/** Tipos de documento aceptados en la carpeta de la oferta. */
const TIPOS_DOCUMENTO_LICITACION = [
    'bases' => 'Bases',
    'anexo' => 'Anexo',
    'eett' => 'Especificaciones técnicas',
    'planos' => 'Planos',
    'formulario' => 'Formulario',
    'propuesta' => 'Propuesta',
    'otro' => 'Otro',
];

/** Extensión → MIME real posibles (fileinfo). PDF, Word, Excel, imágenes y ZIP. */
const FORMATOS_LICITACION_DOC = [
    'pdf' => ['application/pdf'],
    'doc' => ['application/msword', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xls' => ['application/vnd.ms-excel', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'png' => ['image/png'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'zip' => ['application/zip', 'application/x-zip-compressed'],
];

const MAX_BYTES_LICITACION_DOC = 25 * 1024 * 1024;

/** Estados de publicación de una privada que un ofertante invitado puede ver (nunca borrador ni anulada). */
const ESTADOS_PUB_VISIBLES_INVITADO = ['publicada', 'cerrada', 'adjudicada'];

/**
 * Fragmento WHERE que acota una consulta sobre `licitaciones l` a lo que la cuenta puede ver:
 *   - las públicas de ChileCompra (origen = 'chilecompra'), visibles para todos;
 *   - las privadas de su propia empresa (dueña), en cualquier estado de publicación, incluido borrador/anulada;
 *   - las privadas de OTRA empresa a las que esta cuenta fue invitada (licitacion_invitaciones) y solo cuando están
 *     publicada/cerrada/adjudicada: nunca un borrador ni una anulada ajena.
 * Sin cuenta ($accountId null) solo entran las públicas: ninguna consulta anónima ve privadas de nadie.
 * Centraliza el control de acceso: toda lectura de licitaciones por cuenta debe pasar por aquí (ver Fase 2).
 */
function sqlVisibleLicitaciones(?int $accountId): array
{
    if ($accountId === null) {
        return ["l.origen = 'chilecompra'", []];
    }
    $estados = "'" . implode("','", ESTADOS_PUB_VISIBLES_INVITADO) . "'";
    $sql = "(l.origen = 'chilecompra'"
        . " OR l.account_id = ?"
        . " OR (l.origen = 'privada' AND l.estado_publicacion IN ($estados)"
        . " AND EXISTS (SELECT 1 FROM licitacion_invitaciones li WHERE li.licitacion_id = l.id AND li.ofertante_account_id = ?)))";
    return [$sql, [$accountId, $accountId]];
}

/** Siguiente número correlativo para privadas de esta cuenta, atómico dentro de la transacción. */
function siguienteCorrelativoPrivada(int $accountId): int
{
    $stmt = getDB()->prepare("SELECT codigo_externo FROM licitaciones WHERE account_id = ? AND origen = 'privada'
        ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$accountId]);
    $ultimo = (string) $stmt->fetchColumn();
    if ($ultimo === '' || !preg_match('/^PRIV-\d+-(\d+)$/', $ultimo, $m)) {
        return 1;
    }
    return ((int) $m[1]) + 1;
}

/**
 * Campos editables en una privada. $exigirNombre=false permite validación parcial (p. ej., un intake que
 * todavía no tiene nombre). La API y el panel pasan por aquí para validar.
 */
function datosLicitacionPrivada(array $d, bool $exigirNombre = true): array
{
    $texto = static fn (string $k, int $max, bool $obligatorio = false): ?string => (($v = trim((string) ($d[$k] ?? ''))) === '')
        ? ($obligatorio ? throw new InvalidArgumentException("Falta el campo $k.") : null)
        : (mb_strlen($v) > $max ? throw new InvalidArgumentException("El campo $k puede tener hasta $max caracteres.") : $v);
    $nombre = $texto('nombre', 500, $exigirNombre);
    $descripcion = $texto('descripcion', 20000);
    $organismo = $texto('organismo_nombre', 255);
    $tipo = $texto('tipo', 5);
    $moneda = $texto('moneda', 5);
    $monto = $d['monto_estimado'] ?? null;
    if ($monto !== null && $monto !== '') {
        if (!is_numeric($monto) || (float) $monto < 0) {
            throw new InvalidArgumentException('El monto estimado debe ser un número positivo.');
        }
        $monto = round((float) $monto, 2);
    } else {
        $monto = null;
    }
    $cierre = $texto('fecha_cierre', 19);
    if ($cierre !== null) {
        $cierre = str_replace('T', ' ', $cierre);
        $ok = false;
        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $fmt) {
            $dt = DateTime::createFromFormat($fmt, $cierre);
            if ($dt && $dt->format(substr($fmt, 1)) === $cierre) {
                $cierre = $dt->format('Y-m-d H:i:s');
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new InvalidArgumentException('Fecha de cierre inválida (AAAA-MM-DD u opcionalmente con hora).');
        }
    }
    return [
        'nombre' => $nombre,
        'descripcion' => $descripcion,
        'organismo_nombre' => $organismo,
        'tipo' => $tipo !== null ? strtoupper($tipo) : null,
        'moneda' => $moneda !== null ? strtoupper($moneda) : 'CLP',
        'monto_estimado' => $monto,
        'fecha_cierre' => $cierre,
    ];
}

function huellaLicitacionPrivada(array $datos): string
{
    $base = [];
    foreach (['codigo_estado', 'fecha_cierre', 'monto_estimado', 'moneda', 'tipo', 'nombre', 'descripcion'] as $campo) {
        $v = $datos[$campo] ?? null;
        $base[$campo] = $v === null ? null : ($campo === 'monto_estimado' ? number_format((float) $v, 2, '.', '') : (string) $v);
    }
    return sha1(json_encode($base, JSON_UNESCAPED_UNICODE));
}

/** Crea una licitación privada para la cuenta. Autor: usuario del panel o key personal (api). */
function crearLicitacionPrivada(int $accountId, array $d, array $autor): array
{
    $datos = datosLicitacionPrivada($d);
    $db = getDB();
    $db->beginTransaction();
    try {
        $n = siguienteCorrelativoPrivada($accountId);
        $codigo = sprintf('PRIV-%d-%d', $accountId, $n);
        $ahora = date('Y-m-d H:i:s');
        $fila = $datos + [
            'account_id' => $accountId,
            'origen' => 'privada',
            'codigo_externo' => $codigo,
            'codigo_estado' => 5, // Publicada / abierta a ofertas
            'estado' => 'Publicada',
            'fecha_publicacion' => $ahora,
            'huella' => huellaLicitacionPrivada($datos),
            'version' => 1,
            'fuente_ultima' => 'privada',
            'ingested_at' => $ahora,
        ];
        $cols = array_keys($fila);
        $sql = 'INSERT INTO licitaciones (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $db->prepare($sql)->execute(array_values($fila));
        $id = (int) $db->lastInsertId();
        $db->prepare('UPDATE licitaciones SET texto_busqueda = ? WHERE id = ?')
            ->execute([mb_substr(trim(($datos['nombre'] ?? '') . ' · ' . ($datos['descripcion'] ?? '') . ' · ' . ($datos['organismo_nombre'] ?? '')), 0, 30000), $id]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return licitacionPrivadaPorId($accountId, $id);
}

/** Edita campos de una privada. Solo la cuenta dueña puede tocarla. */
function editarLicitacionPrivada(int $accountId, int $id, array $d, array $autor): array
{
    $actual = licitacionPrivadaPorId($accountId, $id)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    $datos = datosLicitacionPrivada($d + $actual);
    $db = getDB();
    $set = [];
    $valores = [];
    foreach ($datos as $campo => $valor) {
        $set[] = "$campo = ?";
        $valores[] = $valor;
    }
    $set[] = 'huella = ?';
    $valores[] = huellaLicitacionPrivada($datos);
    $set[] = 'version = version + 1';
    $valores[] = $id;
    $valores[] = $accountId;
    $db->prepare('UPDATE licitaciones SET ' . implode(', ', $set) . " WHERE id = ? AND account_id = ? AND origen = 'privada'")->execute($valores);
    $db->prepare('UPDATE licitaciones SET texto_busqueda = ? WHERE id = ?')
        ->execute([mb_substr(trim(($datos['nombre'] ?? '') . ' · ' . ($datos['descripcion'] ?? '') . ' · ' . ($datos['organismo_nombre'] ?? '')), 0, 30000), $id]);
    return licitacionPrivadaPorId($accountId, $id);
}

function licitacionPrivadaPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare("SELECT * FROM licitaciones WHERE id = ? AND account_id = ? AND origen = 'privada'");
    $stmt->execute([$id, $accountId]);
    $l = $stmt->fetch();
    return $l ? tiparLicitacionPrivada($l) : null;
}

function licitacionPrivadaPorCodigo(int $accountId, string $codigo): ?array
{
    $stmt = getDB()->prepare("SELECT * FROM licitaciones WHERE codigo_externo = ? AND account_id = ? AND origen = 'privada'");
    $stmt->execute([$codigo, $accountId]);
    $l = $stmt->fetch();
    return $l ? tiparLicitacionPrivada($l) : null;
}

/** Listado de las privadas de la cuenta (lo más reciente primero). */
function licitacionesPrivadas(int $accountId, int $limite = 100): array
{
    $stmt = getDB()->prepare("SELECT * FROM licitaciones WHERE account_id = ? AND origen = 'privada'
        ORDER BY ingested_at DESC, id DESC LIMIT " . max(1, $limite));
    $stmt->execute([$accountId]);
    return array_map('tiparLicitacionPrivada', $stmt->fetchAll());
}

function tiparLicitacionPrivada(array $l): array
{
    return [
        'id' => (int) $l['id'],
        'account_id' => (int) $l['account_id'],
        'codigo' => $l['codigo_externo'],
        'nombre' => $l['nombre'],
        'descripcion' => $l['descripcion'],
        'organismo_nombre' => $l['organismo_nombre'],
        'tipo' => $l['tipo'],
        'moneda' => $l['moneda'],
        'monto_estimado' => $l['monto_estimado'] !== null ? (float) $l['monto_estimado'] : null,
        'fecha_publicacion' => $l['fecha_publicacion'],
        'fecha_cierre' => $l['fecha_cierre'],
        'version' => (int) $l['version'],
        'origen' => 'privada',
        'estado_publicacion' => $l['estado_publicacion'] ?? 'borrador',
        'publicada_at' => $l['publicada_at'] ?? null,
        'cerrada_at' => $l['cerrada_at'] ?? null,
        'adjudicada_account_id' => isset($l['adjudicada_account_id']) && $l['adjudicada_account_id'] !== null ? (int) $l['adjudicada_account_id'] : null,
        'adjudicada_at' => $l['adjudicada_at'] ?? null,
        'created_at' => $l['ingested_at'],
    ];
}

/** Estados del ciclo de publicación de una privada, con su rótulo y color de badge para el panel. */
const ESTADOS_PUBLICACION_PRIVADA = [
    'borrador' => ['Borrador', '#64748b'],
    'publicada' => ['Publicada', '#1d7a46'],
    'cerrada' => ['Cerrada', '#92400e'],
    'adjudicada' => ['Adjudicada', '#4b1d87'],
    'anulada' => ['Anulada', '#b42318'],
];

/* ------------------------------------------------------------------ documentos */

function carpetaLicitacionesPrivadas(int $accountId): string
{
    return rtrim((string) env('LICITACIONES_PRIVADAS_DIR', dirname(__DIR__) . '/storage/licitaciones_privadas'), '/') . '/' . $accountId;
}

function rutaDocumentoLicitacion(array $doc): string
{
    return carpetaLicitacionesPrivadas((int) $doc['account_id']) . '/' . $doc['sha256'];
}

/**
 * Guarda un documento en la carpeta de oferta de una privada. Valida que la licitación sea privada de la cuenta,
 * extensión + MIME real, y tope de tamaño. Content-addressed por sha256 (contenido repetido se guarda una sola vez),
 * cada subida queda como fila propia. $origen: panel | whatsapp | claude.
 */
function guardarDocumentoLicitacion(int $accountId, int $licitacionId, string $rutaTemporal, string $nombreOriginal, array $d, array $autor, bool $esSubida = true): array
{
    $priv = licitacionPrivadaPorId($accountId, $licitacionId)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    if ($esSubida && !is_uploaded_file($rutaTemporal)) {
        throw new InvalidArgumentException('No recibimos el archivo. Vuelve a intentarlo.');
    }
    $bytes = (int) @filesize($rutaTemporal);
    if ($bytes <= 0) {
        throw new InvalidArgumentException('El archivo está vacío.');
    }
    if ($bytes > MAX_BYTES_LICITACION_DOC) {
        throw new InvalidArgumentException('El archivo supera los 25 MB.');
    }
    $nombre = trim((string) ($d['nombre'] ?? '')) ?: basename($nombreOriginal);
    $nombre = mb_substr(preg_replace('/[\x00-\x1F\/\\\\]+/u', ' ', $nombre), 0, 200);
    $extension = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($rutaTemporal);
    if (!isset(FORMATOS_LICITACION_DOC[$extension]) || !in_array($mime, FORMATOS_LICITACION_DOC[$extension], true)) {
        throw new InvalidArgumentException('Formato no permitido: PDF, Word, Excel, imágenes o ZIP (hasta 25 MB).');
    }
    $tipo = (string) ($d['tipo'] ?? 'otro');
    if (!isset(TIPOS_DOCUMENTO_LICITACION[$tipo])) {
        throw new InvalidArgumentException('Tipo de documento desconocido.');
    }
    $origen = (string) ($d['origen'] ?? ($autor['origen'] === 'claude' ? 'claude' : 'panel'));
    if (!in_array($origen, ['panel', 'whatsapp', 'claude'], true)) {
        $origen = 'panel';
    }
    $sha = hash_file('sha256', $rutaTemporal);
    $carpeta = carpetaLicitacionesPrivadas($accountId);
    if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true) && !is_dir($carpeta)) {
        throw new RuntimeException('No se pudo preparar la carpeta de documentos.');
    }
    $destino = "$carpeta/$sha";
    if (!is_file($destino)) {
        $ok = $esSubida ? move_uploaded_file($rutaTemporal, $destino) : copy($rutaTemporal, $destino);
        if (!$ok) {
            throw new RuntimeException('No se pudo guardar el archivo.');
        }
        @chmod($destino, 0640);
    }
    // Idempotencia por sha256: si ya existe un documento no anulado con el mismo contenido y licitación, se reutiliza.
    $previo = getDB()->prepare('SELECT id FROM licitacion_documentos WHERE account_id = ? AND licitacion_id = ? AND sha256 = ? AND anulado_at IS NULL LIMIT 1');
    $previo->execute([$accountId, $licitacionId, $sha]);
    $idExistente = $previo->fetchColumn();
    if ($idExistente !== false) {
        return documentoLicitacionPorId($accountId, (int) $idExistente) + ['repetido' => true];
    }
    getDB()->prepare('INSERT INTO licitacion_documentos (account_id, licitacion_id, nombre, tipo, mime, bytes, sha256, origen, numero_whatsapp, subido_por)
        VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$accountId, $licitacionId, $nombre, $tipo, $mime, $bytes, $sha, $origen,
            isset($d['numero_whatsapp']) ? mb_substr((string) $d['numero_whatsapp'], 0, 40) : null,
            $autor['usuario_id'] ?? null]);
    return documentoLicitacionPorId($accountId, (int) getDB()->lastInsertId()) + ['repetido' => false];
}

function documentoLicitacionPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT d.*, u.nombre AS subido_por_nombre FROM licitacion_documentos d
        LEFT JOIN usuarios u ON u.id = d.subido_por AND u.account_id = d.account_id
        WHERE d.id = ? AND d.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $doc = $stmt->fetch();
    return $doc ? [
        'id' => (int) $doc['id'],
        'account_id' => (int) $doc['account_id'],
        'licitacion_id' => (int) $doc['licitacion_id'],
        'nombre' => $doc['nombre'],
        'tipo' => $doc['tipo'],
        'mime' => $doc['mime'],
        'bytes' => (int) $doc['bytes'],
        'sha256' => $doc['sha256'],
        'origen' => $doc['origen'],
        'numero_whatsapp' => $doc['numero_whatsapp'],
        'subido_por' => $doc['subido_por'] !== null ? (int) $doc['subido_por'] : null,
        'subido_por_nombre' => $doc['subido_por_nombre'],
        'anulado' => $doc['anulado_at'] !== null,
        'anulado_at' => $doc['anulado_at'],
        'created_at' => $doc['created_at'],
    ] : null;
}

function documentosLicitacionPrivada(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT id FROM licitacion_documentos WHERE account_id = ? AND licitacion_id = ?
        ORDER BY anulado_at IS NOT NULL, created_at DESC, id DESC');
    $stmt->execute([$accountId, $licitacionId]);
    return array_map(static fn ($id): array => documentoLicitacionPorId($accountId, (int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function anularDocumentoLicitacion(int $accountId, int $id): void
{
    $doc = documentoLicitacionPorId($accountId, $id)
        ?? throw new InvalidArgumentException('El documento no existe.');
    if (!$doc['anulado']) {
        getDB()->prepare('UPDATE licitacion_documentos SET anulado_at = NOW() WHERE id = ? AND account_id = ?')
            ->execute([$id, $accountId]);
    }
}

/* ----------------------------------------------------- ciclo de publicación (Fase 2) */

/**
 * Publica una privada (borrador → publicada): a partir de aquí la ven las cuentas invitadas. Solo la cuenta dueña.
 * Idempotente no: solo transiciona desde borrador para no re-sellar fechas. Devuelve la licitación tipada.
 */
function publicarLicitacionPrivada(int $accountId, int $id): array
{
    $priv = licitacionPrivadaPorId($accountId, $id)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    if ($priv['estado_publicacion'] !== 'borrador') {
        throw new InvalidArgumentException('Solo se puede publicar una licitación en borrador.');
    }
    getDB()->prepare("UPDATE licitaciones SET estado_publicacion = 'publicada', publicada_at = NOW(), codigo_estado = 5, estado = 'Publicada'
        WHERE id = ? AND account_id = ? AND origen = 'privada'")->execute([$id, $accountId]);
    return licitacionPrivadaPorId($accountId, $id);
}

/**
 * Cierra una privada (publicada → cerrada): deja de recibir ofertas. codigo_estado pasa a 6 para que las vistas por
 * SQL_ACTIVA dejen de mostrarla como abierta. Solo la cuenta dueña. Las cuentas invitadas la siguen viendo (solo lectura).
 */
function cerrarLicitacionPrivada(int $accountId, int $id): array
{
    $priv = licitacionPrivadaPorId($accountId, $id)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    if ($priv['estado_publicacion'] !== 'publicada') {
        throw new InvalidArgumentException('Solo se puede cerrar una licitación publicada.');
    }
    getDB()->prepare("UPDATE licitaciones SET estado_publicacion = 'cerrada', cerrada_at = NOW(), codigo_estado = 6, estado = 'Cerrada'
        WHERE id = ? AND account_id = ? AND origen = 'privada'")->execute([$id, $accountId]);
    return licitacionPrivadaPorId($accountId, $id);
}

/* ----------------------------------------------------- invitaciones (Fase 2) */

/** Estados de una invitación, con rótulo para el panel. */
const ESTADOS_INVITACION = [
    'invitada' => 'Invitada',
    'vista' => 'Vista',
    'ofertada' => 'Ofertó',
    'descartada' => 'Descartada',
];

/**
 * Invita a una cuenta ofertante a una privada propia. Solo cuentas con tipo = 'ofertante' y estado activa, distinta
 * de la dueña (MVP: solo cuentas ya en la plataforma). UNIQUE (licitacion_id, ofertante_account_id) evita duplicados:
 * un segundo intento da error claro. No exige que la privada esté publicada (se puede invitar antes de publicar).
 */
function invitarOfertante(int $accountId, int $licitacionId, int $ofertanteAccountId, array $autor): array
{
    $priv = licitacionPrivadaPorId($accountId, $licitacionId)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    if ($ofertanteAccountId === $accountId) {
        throw new InvalidArgumentException('No puedes invitar a tu propia cuenta.');
    }
    $stmt = getDB()->prepare("SELECT tipo, estado FROM accounts WHERE id = ?");
    $stmt->execute([$ofertanteAccountId]);
    $cuenta = $stmt->fetch();
    if (!$cuenta || $cuenta['estado'] !== 'activa') {
        throw new InvalidArgumentException('La cuenta a invitar no existe o no está activa.');
    }
    if ($cuenta['tipo'] !== 'ofertante') {
        throw new InvalidArgumentException('Solo puedes invitar a cuentas ofertantes.');
    }
    try {
        getDB()->prepare('INSERT INTO licitacion_invitaciones (account_id, licitacion_id, ofertante_account_id, invitada_por) VALUES (?,?,?,?)')
            ->execute([$accountId, $licitacionId, $ofertanteAccountId, $autor['usuario_id'] ?? null]);
    } catch (PDOException $e) {
        if ((int) $e->getCode() === 23000) {
            throw new InvalidArgumentException('Esa cuenta ya fue invitada a esta licitación.');
        }
        throw $e;
    }
    return ['id' => (int) getDB()->lastInsertId(), 'ofertante_account_id' => $ofertanteAccountId];
}

/** Invitaciones de una privada propia, con el nombre de la cuenta ofertante y su estado. Solo para la cuenta dueña. */
function invitacionesDeLicitacion(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare("SELECT li.id, li.ofertante_account_id, li.estado, li.created_at, a.nombre AS ofertante_nombre, u.nombre AS invitada_por_nombre
        FROM licitacion_invitaciones li
        JOIN accounts a ON a.id = li.ofertante_account_id
        LEFT JOIN usuarios u ON u.id = li.invitada_por
        WHERE li.account_id = ? AND li.licitacion_id = ?
        ORDER BY a.nombre");
    $stmt->execute([$accountId, $licitacionId]);
    return array_map(static fn (array $f): array => [
        'id' => (int) $f['id'],
        'ofertante_account_id' => (int) $f['ofertante_account_id'],
        'ofertante_nombre' => $f['ofertante_nombre'],
        'estado' => $f['estado'],
        'invitada_por_nombre' => $f['invitada_por_nombre'],
        'created_at' => $f['created_at'],
    ], $stmt->fetchAll());
}

/**
 * Cuentas ofertantes de la plataforma que esta privada todavía puede invitar: activas, tipo ofertante, distintas de
 * la dueña y que no estén ya invitadas. Para el selector de invitación del panel demandante.
 */
function cuentasOfertantesInvitables(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare("SELECT a.id, a.nombre FROM accounts a
        WHERE a.tipo = 'ofertante' AND a.estado = 'activa' AND a.id <> ?
        AND NOT EXISTS (SELECT 1 FROM licitacion_invitaciones li WHERE li.licitacion_id = ? AND li.ofertante_account_id = a.id)
        ORDER BY a.nombre");
    $stmt->execute([$accountId, $licitacionId]);
    return array_map(static fn (array $f): array => ['id' => (int) $f['id'], 'nombre' => $f['nombre']], $stmt->fetchAll());
}

/* ----------------------------------------------------- lado ofertante / lector invitado (Fase 2) */

/**
 * Lee una privada desde el punto de vista de una cuenta que la MIRA (dueña o invitada). Devuelve la licitación tipada
 * más account_id de la dueña y el estado de la invitación de quien mira (null si es la dueña). Centraliza el acceso
 * usando sqlVisibleLicitaciones, así que respeta exactamente la misma regla de borrador/publicada/invitación.
 */
function licitacionPrivadaParaViewer(int $viewerAccountId, int $id): ?array
{
    [$vis, $params] = sqlVisibleLicitaciones($viewerAccountId);
    $stmt = getDB()->prepare("SELECT l.* FROM licitaciones l WHERE l.id = ? AND l.origen = 'privada' AND $vis");
    $stmt->execute([$id, ...$params]);
    $l = $stmt->fetch();
    if (!$l) {
        return null;
    }
    $priv = tiparLicitacionPrivada($l);
    $priv['es_duena'] = (int) $l['account_id'] === $viewerAccountId;
    $priv['invitacion_estado'] = null;
    if (!$priv['es_duena']) {
        $s = getDB()->prepare('SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ?');
        $s->execute([$id, $viewerAccountId]);
        $priv['invitacion_estado'] = $s->fetchColumn() ?: null;
    }
    return $priv;
}

/** Documentos no anulados de una privada que un lector (dueña o invitada) puede ver. Vacío si no tiene acceso. */
function documentosLicitacionParaViewer(int $viewerAccountId, int $licitacionId): array
{
    $priv = licitacionPrivadaParaViewer($viewerAccountId, $licitacionId);
    if ($priv === null) {
        return [];
    }
    // Los documentos se guardan con el account_id de la dueña; la lista va siempre sobre ese dueño.
    $duenaId = $priv['account_id'];
    if ($priv['es_duena']) {
        return documentosLicitacionPrivada($duenaId, $licitacionId);
    }
    // Para una invitada: solo documentos vigentes (no anulados), sin datos internos de quién los subió por WhatsApp.
    $stmt = getDB()->prepare('SELECT id FROM licitacion_documentos WHERE account_id = ? AND licitacion_id = ? AND anulado_at IS NULL
        ORDER BY created_at DESC, id DESC');
    $stmt->execute([$duenaId, $licitacionId]);
    return array_map(static fn ($id): array => documentoLicitacionPorId($duenaId, (int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Documento individual accesible por un lector (dueña o invitada), para la descarga autenticada. */
function documentoLicitacionParaViewer(int $viewerAccountId, int $docId): ?array
{
    $stmt = getDB()->prepare('SELECT account_id, licitacion_id FROM licitacion_documentos WHERE id = ?');
    $stmt->execute([$docId]);
    $meta = $stmt->fetch();
    if (!$meta) {
        return null;
    }
    $priv = licitacionPrivadaParaViewer($viewerAccountId, (int) $meta['licitacion_id']);
    if ($priv === null) {
        return null;
    }
    $doc = documentoLicitacionPorId((int) $meta['account_id'], $docId);
    // Una invitada no puede descargar un documento anulado; la dueña sí lo ve en su panel.
    if ($doc === null || (!$priv['es_duena'] && $doc['anulado'])) {
        return null;
    }
    return $doc;
}

/** Marca la invitación de un ofertante como 'vista' la primera vez que abre la ficha (no pisa 'ofertada'/'descartada'). */
function marcarInvitacionVista(int $ofertanteAccountId, int $licitacionId): void
{
    getDB()->prepare("UPDATE licitacion_invitaciones SET estado = 'vista'
        WHERE licitacion_id = ? AND ofertante_account_id = ? AND estado = 'invitada'")
        ->execute([$licitacionId, $ofertanteAccountId]);
}

/**
 * Privadas publicadas a las que una cuenta ofertante fue invitada (lista del lado ofertante). Solo publicada/cerrada/
 * adjudicada (nunca borradores). Incluye el estado de la invitación y el nombre de la empresa demandante.
 * Fase 3 (enganche): aquí colgará "ofertar" para pasar la invitación a 'ofertada'.
 */
function invitacionesParaOfertante(int $ofertanteAccountId, int $limite = 100): array
{
    $estados = "'" . implode("','", ESTADOS_PUB_VISIBLES_INVITADO) . "'";
    $stmt = getDB()->prepare("SELECT l.*, li.estado AS invitacion_estado, li.created_at AS invitada_at, a.nombre AS demandante_nombre
        FROM licitacion_invitaciones li
        JOIN licitaciones l ON l.id = li.licitacion_id AND l.origen = 'privada'
        JOIN accounts a ON a.id = l.account_id
        WHERE li.ofertante_account_id = ? AND l.estado_publicacion IN ($estados)
        ORDER BY l.publicada_at DESC, li.created_at DESC
        LIMIT " . max(1, $limite));
    $stmt->execute([$ofertanteAccountId]);
    return array_map(static function (array $l): array {
        $priv = tiparLicitacionPrivada($l);
        $priv['invitacion_estado'] = $l['invitacion_estado'];
        $priv['invitada_at'] = $l['invitada_at'];
        $priv['demandante_nombre'] = $l['demandante_nombre'];
        return $priv;
    }, $stmt->fetchAll());
}

/* ----------------------------------------------------- ofertar y adjudicar (Fase 3) */

/** La oferta que una cuenta tiene guardada para una licitación (su propia fila de oferta_datos; nunca la de otra). */
function ofertaDeLaCuenta(int $accountId, int $licitacionId): ?array
{
    $stmt = getDB()->prepare('SELECT account_id, licitacion_id, monto_oferta, resumen, updated_at FROM oferta_datos WHERE account_id = ? AND licitacion_id = ?');
    $stmt->execute([$accountId, $licitacionId]);
    $o = $stmt->fetch();
    return $o ? [
        'ofertante_account_id' => (int) $o['account_id'],
        'licitacion_id' => (int) $o['licitacion_id'],
        'monto_oferta' => $o['monto_oferta'] !== null ? (float) $o['monto_oferta'] : null,
        'resumen' => $o['resumen'],
        'updated_at' => $o['updated_at'],
    ] : null;
}

/**
 * Un ofertante INVITADO envía (o actualiza) su oferta sobre una privada PUBLICADA. Reutiliza oferta_datos
 * (account_id del ofertante + licitacion_id): nunca cruza con las ofertas de otras cuentas. Marca la invitación
 * como 'ofertada' (no pisa 'descartada'). Valida acceso vía sqlVisibleLicitaciones (centralizado).
 */
function ofertarPrivada(int $ofertanteAccountId, int $licitacionId, array $d, array $autor): array
{
    $priv = licitacionPrivadaParaViewer($ofertanteAccountId, $licitacionId);
    if ($priv === null || $priv['es_duena']) {
        throw new InvalidArgumentException('No puedes ofertar en esta licitación.');
    }
    if ($priv['invitacion_estado'] === null || $priv['invitacion_estado'] === 'descartada') {
        throw new InvalidArgumentException('No estás invitado a esta licitación o la invitación fue descartada.');
    }
    if ($priv['estado_publicacion'] !== 'publicada') {
        throw new InvalidArgumentException('Solo puedes ofertar mientras la licitación está publicada.');
    }
    $monto = $d['monto_oferta'] ?? null;
    if ($monto === null || $monto === '' || !is_numeric($monto) || (float) $monto < 0) {
        throw new InvalidArgumentException('Indica el monto de tu oferta (un número positivo).');
    }
    $monto = round((float) $monto, 2);
    $resumen = trim((string) ($d['resumen'] ?? ''));
    if (mb_strlen($resumen) > 20000) {
        throw new InvalidArgumentException('El mensaje puede tener hasta 20.000 caracteres.');
    }
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO oferta_datos (account_id, licitacion_id, monto_oferta, resumen, actualizado_por)
            VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE monto_oferta = VALUES(monto_oferta), resumen = VALUES(resumen), actualizado_por = VALUES(actualizado_por)')
            ->execute([$ofertanteAccountId, $licitacionId, $monto, $resumen !== '' ? $resumen : null, $autor['usuario_id'] ?? null]);
        // Marca la invitación como ofertada (la primera vez sella ofertada_at); no pisa 'descartada'.
        $db->prepare("UPDATE licitacion_invitaciones SET estado = 'ofertada', ofertada_at = COALESCE(ofertada_at, NOW())
            WHERE licitacion_id = ? AND ofertante_account_id = ? AND estado <> 'descartada'")
            ->execute([$licitacionId, $ofertanteAccountId]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ofertaDeLaCuenta($ofertanteAccountId, $licitacionId);
}

/**
 * Ofertas recibidas por el DUEÑO de una privada: una por cada invitación en estado 'ofertada', con el monto y el
 * mensaje que dejó el ofertante en SU oferta_datos. Autorizado solo para la cuenta dueña (lee licitacionPrivadaPorId).
 * Aislamiento: ninguna cuenta que no sea la dueña entra aquí; el ofertante nunca ve las ofertas de otros.
 */
function ofertasRecibidas(int $demandanteAccountId, int $licitacionId): array
{
    if (licitacionPrivadaPorId($demandanteAccountId, $licitacionId) === null) {
        return [];
    }
    $stmt = getDB()->prepare("SELECT li.ofertante_account_id, li.ofertada_at, a.nombre AS ofertante_nombre,
            od.monto_oferta, od.resumen, od.updated_at
        FROM licitacion_invitaciones li
        JOIN accounts a ON a.id = li.ofertante_account_id
        LEFT JOIN oferta_datos od ON od.account_id = li.ofertante_account_id AND od.licitacion_id = li.licitacion_id
        WHERE li.account_id = ? AND li.licitacion_id = ? AND li.estado = 'ofertada'
        ORDER BY od.monto_oferta IS NULL, od.monto_oferta ASC, li.ofertada_at ASC");
    $stmt->execute([$demandanteAccountId, $licitacionId]);
    return array_map(static fn (array $f): array => [
        'ofertante_account_id' => (int) $f['ofertante_account_id'],
        'ofertante_nombre' => $f['ofertante_nombre'],
        'monto_oferta' => $f['monto_oferta'] !== null ? (float) $f['monto_oferta'] : null,
        'resumen' => $f['resumen'],
        'ofertada_at' => $f['ofertada_at'],
        'updated_at' => $f['updated_at'],
    ], $stmt->fetchAll());
}

/**
 * El dueño adjudica la privada a una cuenta ofertante que efectivamente ofertó. Deja estado_publicacion = 'adjudicada',
 * guarda la cuenta ganadora y adjudicada_at. Se puede adjudicar estando publicada o cerrada (no en borrador/anulada).
 */
function adjudicarLicitacionPrivada(int $demandanteAccountId, int $licitacionId, int $ofertanteAccountId): array
{
    $priv = licitacionPrivadaPorId($demandanteAccountId, $licitacionId)
        ?? throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    if (!in_array($priv['estado_publicacion'], ['publicada', 'cerrada'], true)) {
        throw new InvalidArgumentException('Solo se puede adjudicar una licitación publicada o cerrada.');
    }
    $s = getDB()->prepare("SELECT estado FROM licitacion_invitaciones WHERE licitacion_id = ? AND ofertante_account_id = ? AND account_id = ?");
    $s->execute([$licitacionId, $ofertanteAccountId, $demandanteAccountId]);
    if ($s->fetchColumn() !== 'ofertada') {
        throw new InvalidArgumentException('Solo puedes adjudicar a una cuenta que haya enviado su oferta.');
    }
    getDB()->prepare("UPDATE licitaciones SET estado_publicacion = 'adjudicada', adjudicada_account_id = ?, adjudicada_at = NOW(),
            codigo_estado = 8, estado = 'Adjudicada', cerrada_at = COALESCE(cerrada_at, NOW())
        WHERE id = ? AND account_id = ? AND origen = 'privada'")->execute([$ofertanteAccountId, $licitacionId, $demandanteAccountId]);
    return licitacionPrivadaPorId($demandanteAccountId, $licitacionId);
}

/** El dueño descarta la invitación de un ofertante (no la borra; deja traza). No toca ofertas ya enviadas de otros. */
function descartarInvitacionOfertante(int $demandanteAccountId, int $licitacionId, int $ofertanteAccountId): void
{
    if (licitacionPrivadaPorId($demandanteAccountId, $licitacionId) === null) {
        throw new InvalidArgumentException('La licitación privada no existe o no es de esta cuenta.');
    }
    getDB()->prepare("UPDATE licitacion_invitaciones SET estado = 'descartada'
        WHERE account_id = ? AND licitacion_id = ? AND ofertante_account_id = ?")
        ->execute([$demandanteAccountId, $licitacionId, $ofertanteAccountId]);
}
