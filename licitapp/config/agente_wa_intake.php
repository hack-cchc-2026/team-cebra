<?php
/**
 * Intake de licitaciones privadas por WhatsApp (Fase B). Máquina de estados persistente por (account_id, numero):
 * recolectando_datos → recolectando_archivos → confirmando → creada (o cancelada / expirada).
 *
 *   obtenerIntakeActivo        · lee el intake vivo (o null) y marca expirados como 'expirada'.
 *   abrirIntake                · cancela el previo y arranca uno nuevo en recolectando_datos.
 *   fijarDatosIntake           · mergea campos de metadata_parcial; avanza de estado si ya hay datos mínimos.
 *   registrarDocumentoIntake   · guarda un archivo asociado al intake (dedup por sha256); lo lista como pendiente.
 *   clasificarUltimoDocumento  · cambia el "tipo" del último doc pendiente ("bases", "anexo", ...).
 *   confirmarCrearIntake       · crea la licitación privada reusando Fase A y "materializa" los docs pendientes.
 *   cancelarIntake             · marca cancelada el activo (si existe).
 *
 * El contenido de los archivos se guarda con el patrón content-addressed de Fase A
 * (storage/licitaciones_privadas/<account_id>/<sha256>) para que al confirmar no se recopie nada: solo se
 * inserta la fila en licitacion_documentos apuntando al mismo sha256.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/licitaciones_privadas.php';

const INTAKE_TIMEOUT_MINUTOS = 60;
/** Campos mínimos para pasar de recolectando_datos a recolectando_archivos. */
const INTAKE_DATOS_REQUERIDOS = ['nombre'];

function intakeExpiraAt(): string
{
    return date('Y-m-d H:i:s', time() + INTAKE_TIMEOUT_MINUTOS * 60);
}

/** Expira (en una sola pasada) los intakes abiertos cuya ventana venció. */
function expirarIntakesVencidos(): int
{
    $stmt = getDB()->prepare("UPDATE agente_wa_intake SET estado = 'expirada'
        WHERE estado IN ('recolectando_datos','recolectando_archivos','confirmando') AND expira_at < NOW()");
    $stmt->execute();
    return $stmt->rowCount();
}

function decodificarMetadata(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $r = json_decode($json, true);
    return is_array($r) ? $r : [];
}

function tiparIntake(array $fila): array
{
    return [
        'id' => (int) $fila['id'],
        'account_id' => (int) $fila['account_id'],
        'numero' => $fila['numero'],
        'estado' => $fila['estado'],
        'licitacion_id' => $fila['licitacion_id'] !== null ? (int) $fila['licitacion_id'] : null,
        'metadata_parcial' => decodificarMetadata($fila['metadata_parcial']),
        'documentos_recibidos' => decodificarMetadata($fila['documentos_recibidos']),
        'iniciado_por' => $fila['iniciado_por'] !== null ? (int) $fila['iniciado_por'] : null,
        'expira_at' => $fila['expira_at'],
        'created_at' => $fila['created_at'],
        'updated_at' => $fila['updated_at'],
    ];
}

/** Intake vivo del par (cuenta, numero) o null. Primero expira los vencidos. */
function obtenerIntakeActivo(int $accountId, string $numero): ?array
{
    expirarIntakesVencidos();
    $stmt = getDB()->prepare("SELECT * FROM agente_wa_intake
        WHERE account_id = ? AND numero = ? AND estado IN ('recolectando_datos','recolectando_archivos','confirmando')
        ORDER BY id DESC LIMIT 1");
    $stmt->execute([$accountId, $numero]);
    $fila = $stmt->fetch();
    return $fila ? tiparIntake($fila) : null;
}

/** Abre un intake nuevo. Cierra cualquier anterior en progreso de ese par. */
function abrirIntake(int $accountId, string $numero, ?int $usuarioId): array
{
    $db = getDB();
    $db->prepare("UPDATE agente_wa_intake SET estado = 'cancelada'
        WHERE account_id = ? AND numero = ? AND estado IN ('recolectando_datos','recolectando_archivos','confirmando')")
        ->execute([$accountId, $numero]);
    $db->prepare('INSERT INTO agente_wa_intake (account_id, numero, estado, iniciado_por, metadata_parcial, documentos_recibidos, expira_at)
        VALUES (?,?,?,?,?,?,?)')
        ->execute([$accountId, $numero, 'recolectando_datos', $usuarioId, json_encode(new stdClass(), JSON_UNESCAPED_UNICODE),
            json_encode([], JSON_UNESCAPED_UNICODE), intakeExpiraAt()]);
    $id = (int) $db->lastInsertId();
    $r = $db->prepare('SELECT * FROM agente_wa_intake WHERE id = ?');
    $r->execute([$id]);
    return tiparIntake($r->fetch());
}

/** Decide si la metadata parcial ya tiene lo mínimo (nombre). */
function intakeMetadataCompleta(array $metadata): bool
{
    foreach (INTAKE_DATOS_REQUERIDOS as $campo) {
        $v = trim((string) ($metadata[$campo] ?? ''));
        if ($v === '') {
            return false;
        }
    }
    return true;
}

/** Fija campos de metadata_parcial (merge) y avanza de estado si ya hay datos mínimos. */
function fijarDatosIntake(int $accountId, string $numero, array $campos): array
{
    $intake = obtenerIntakeActivo($accountId, $numero);
    if ($intake === null) {
        throw new InvalidArgumentException('No hay un intake activo. Primero inicia uno.');
    }
    // Reusa la validación de Fase A pero sin exigir "nombre" (modo parcial): el intake va completando datos
    // en varios turnos. Se validan tipos y largos; "nombre" se exige recién al confirmar.
    $merged = array_merge($intake['metadata_parcial'], array_filter($campos, static fn ($v) => $v !== null && $v !== ''));
    $datosValidados = datosLicitacionPrivada($merged, false);
    $nuevoEstado = $intake['estado'];
    if ($intake['estado'] === 'recolectando_datos' && intakeMetadataCompleta($datosValidados)) {
        $nuevoEstado = 'recolectando_archivos';
    }
    getDB()->prepare('UPDATE agente_wa_intake SET metadata_parcial = ?, estado = ?, expira_at = ? WHERE id = ?')
        ->execute([json_encode($datosValidados, JSON_UNESCAPED_UNICODE), $nuevoEstado, intakeExpiraAt(), $intake['id']]);
    return obtenerIntakeActivo($accountId, $numero);
}

/**
 * Recibe un archivo del agente (ya descargado del qr-worker a $rutaTemporal) y lo guarda como pendiente del
 * intake. Reusa las validaciones de Fase A (mime, 25 MB). Idempotente por mediaId: si llega el mismo id dos
 * veces, se devuelve el descriptor original sin reescribir.
 *
 * $descriptor: [media_id, nombre_original, caption?, tipo?='otro', origen?='whatsapp']
 */
function registrarDocumentoIntake(int $accountId, string $numero, string $rutaTemporal, array $descriptor, ?int $usuarioId): array
{
    $intake = obtenerIntakeActivo($accountId, $numero);
    if ($intake === null) {
        throw new InvalidArgumentException('No hay un intake activo. Primero inicia uno.');
    }
    $mediaId = isset($descriptor['media_id']) ? (string) $descriptor['media_id'] : '';
    if ($mediaId !== '') {
        foreach ($intake['documentos_recibidos'] as $doc) {
            if (($doc['media_id'] ?? '') === $mediaId) {
                return $doc + ['repetido' => true];
            }
        }
    }
    if (!is_file($rutaTemporal)) {
        throw new InvalidArgumentException('No se recibió el archivo.');
    }
    $bytes = (int) @filesize($rutaTemporal);
    if ($bytes <= 0) {
        throw new InvalidArgumentException('El archivo está vacío.');
    }
    if ($bytes > MAX_BYTES_LICITACION_DOC) {
        throw new InvalidArgumentException('El archivo supera los 25 MB.');
    }
    $nombreOriginal = (string) ($descriptor['nombre_original'] ?? 'archivo');
    $extension = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($rutaTemporal);
    if (!isset(FORMATOS_LICITACION_DOC[$extension]) || !in_array($mime, FORMATOS_LICITACION_DOC[$extension], true)) {
        throw new InvalidArgumentException('Formato no permitido: PDF, Word, Excel, imágenes o ZIP (hasta 25 MB).');
    }
    $tipo = (string) ($descriptor['tipo'] ?? 'otro');
    if (!isset(TIPOS_DOCUMENTO_LICITACION[$tipo])) {
        $tipo = 'otro';
    }
    $sha = hash_file('sha256', $rutaTemporal);
    $carpeta = carpetaLicitacionesPrivadas($accountId);
    if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true) && !is_dir($carpeta)) {
        throw new RuntimeException('No se pudo preparar la carpeta de documentos.');
    }
    $destino = "$carpeta/$sha";
    if (!is_file($destino)) {
        if (!copy($rutaTemporal, $destino)) {
            throw new RuntimeException('No se pudo guardar el archivo.');
        }
        @chmod($destino, 0640);
    }
    $doc = [
        'media_id' => $mediaId !== '' ? $mediaId : null,
        'nombre' => mb_substr(preg_replace('/[\x00-\x1F\/\\\\]+/u', ' ', $nombreOriginal), 0, 200),
        'tipo' => $tipo,
        'mime' => $mime,
        'bytes' => $bytes,
        'sha256' => $sha,
        'origen' => 'whatsapp',
        'numero_whatsapp' => $numero,
        'subido_por' => $usuarioId,
        'caption' => isset($descriptor['caption']) ? mb_substr((string) $descriptor['caption'], 0, 500) : null,
        'recibido_at' => date('Y-m-d H:i:s'),
    ];
    $docs = $intake['documentos_recibidos'];
    $docs[] = $doc;
    $nuevoEstado = $intake['estado'];
    if ($intake['estado'] === 'recolectando_datos') {
        $nuevoEstado = 'recolectando_archivos';
    }
    getDB()->prepare('UPDATE agente_wa_intake SET documentos_recibidos = ?, estado = ?, expira_at = ? WHERE id = ?')
        ->execute([json_encode($docs, JSON_UNESCAPED_UNICODE), $nuevoEstado, intakeExpiraAt(), $intake['id']]);
    return $doc + ['repetido' => false];
}

/** Cambia el tipo del último documento pendiente (útil tras "úsalo como bases"). */
function clasificarUltimoDocumento(int $accountId, string $numero, string $tipo): array
{
    if (!isset(TIPOS_DOCUMENTO_LICITACION[$tipo])) {
        throw new InvalidArgumentException('Tipo de documento desconocido.');
    }
    $intake = obtenerIntakeActivo($accountId, $numero);
    if ($intake === null) {
        throw new InvalidArgumentException('No hay un intake activo.');
    }
    $docs = $intake['documentos_recibidos'];
    if (!$docs) {
        throw new InvalidArgumentException('Aún no se recibieron archivos en este intake.');
    }
    $docs[count($docs) - 1]['tipo'] = $tipo;
    getDB()->prepare('UPDATE agente_wa_intake SET documentos_recibidos = ?, expira_at = ? WHERE id = ?')
        ->execute([json_encode($docs, JSON_UNESCAPED_UNICODE), intakeExpiraAt(), $intake['id']]);
    return $docs[count($docs) - 1];
}

/**
 * Confirma y crea la licitación privada: usa crearLicitacionPrivada() de Fase A con la metadata_parcial y
 * materializa los documentos pendientes como filas en licitacion_documentos (el contenido ya está guardado
 * por sha256, no se recopia). Deja el intake en estado "creada" con licitacion_id.
 */
function confirmarCrearIntake(int $accountId, string $numero, array $autor): array
{
    $intake = obtenerIntakeActivo($accountId, $numero);
    if ($intake === null) {
        throw new InvalidArgumentException('No hay un intake activo.');
    }
    if (!intakeMetadataCompleta($intake['metadata_parcial'])) {
        throw new InvalidArgumentException('Faltan datos obligatorios (nombre).');
    }
    // crearLicitacionPrivada ya administra su propia transacción; los inserts de documentos se hacen después
    // (si alguno falla, la licitación queda creada igual; el admin puede reintentar el adjunto puntual).
    $priv = crearLicitacionPrivada($accountId, $intake['metadata_parcial'], $autor);
    $licitacionId = (int) $priv['id'];
    $db = getDB();
    foreach ($intake['documentos_recibidos'] as $doc) {
        // Dedup: si ya existe un documento no anulado con mismo sha256 y licitación, lo saltamos.
        $previo = $db->prepare('SELECT id FROM licitacion_documentos WHERE account_id = ? AND licitacion_id = ? AND sha256 = ? AND anulado_at IS NULL LIMIT 1');
        $previo->execute([$accountId, $licitacionId, $doc['sha256']]);
        if ($previo->fetchColumn() !== false) {
            continue;
        }
        $db->prepare('INSERT INTO licitacion_documentos (account_id, licitacion_id, nombre, tipo, mime, bytes, sha256, origen, numero_whatsapp, subido_por)
            VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$accountId, $licitacionId, $doc['nombre'], $doc['tipo'], $doc['mime'], $doc['bytes'], $doc['sha256'],
                $doc['origen'] ?? 'whatsapp', $doc['numero_whatsapp'] ?? $numero, $doc['subido_por'] ?? $autor['usuario_id'] ?? null]);
    }
    $db->prepare("UPDATE agente_wa_intake SET estado = 'creada', licitacion_id = ? WHERE id = ?")
        ->execute([$licitacionId, $intake['id']]);
    return ['licitacion' => $priv, 'documentos' => documentosLicitacionPrivada($accountId, $licitacionId)];
}

function cancelarIntake(int $accountId, string $numero): bool
{
    $intake = obtenerIntakeActivo($accountId, $numero);
    if ($intake === null) {
        return false;
    }
    getDB()->prepare("UPDATE agente_wa_intake SET estado = 'cancelada' WHERE id = ?")->execute([$intake['id']]);
    return true;
}
