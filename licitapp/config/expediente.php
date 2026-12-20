<?php
/**
 * Expediente de cuenta (Cuentas objetivo 2.0): el registro de la relación con cada comprador. Contactos del
 * organismo, registros (notas, reuniones, llamadas, correos y debriefs) con sus versiones, documentos y la bitácora
 * de actividad: quién hizo qué, desde el panel o desde Claude. Todo se filtra por empresa y nada se borra: los
 * registros y documentos se anulan con motivo y los contactos se desactivan.
 *
 * $autor = ['usuario_id' => ?int, 'api_key_id' => ?int, 'origen' => 'panel'|'claude'|'sistema'] (ver autorPanel()).
 *
 *   contactosCuenta · guardarContacto · desactivarContacto
 *   crearRegistro · editarRegistro · anularRegistro · registrosCuenta
 *   guardarDocumento · documentosCuenta · documentoPorId · anularDocumento
 *   registrarActividad · actividadCuenta
 *   perfilEvaluacionComprador · licitacionesDeCuenta · bitacoraCuenta
 */

require_once __DIR__ . '/cuentas.php';
require_once __DIR__ . '/documentos_seguridad.php';

const ROLES_CONTACTO = [
    'requirente' => 'Unidad requirente',
    'compras' => 'Abastecimiento y compras',
    'decisor' => 'Decide o aprueba',
    'tecnico' => 'Contraparte técnica',
    'otro' => 'Otro rol',
];
/** Tipos de registro; contacto = es una comunicación con el organismo (no se registra durante la ventana de silencio). */
const TIPOS_REGISTRO = [
    'nota' => ['nombre' => 'Nota interna', 'contacto' => false],
    'reunion' => ['nombre' => 'Reunión', 'contacto' => true],
    'llamada' => ['nombre' => 'Llamada', 'contacto' => true],
    'correo' => ['nombre' => 'Correo', 'contacto' => true],
    'debrief' => ['nombre' => 'Debrief de licitación', 'contacto' => false],
];
const TIPOS_DOCUMENTO = ['presentacion' => 'Presentación', 'propuesta' => 'Propuesta', 'acta' => 'Acta', 'bases' => 'Bases', 'anexo' => 'Anexo', 'otro' => 'Otro'];
/** Formatos aceptados: extensión => tipos MIME que puede reportar fileinfo. */
const FORMATOS_DOCUMENTO = [
    'pdf' => ['application/pdf'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'png' => ['image/png'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
];
const MAX_BYTES_DOCUMENTO = 20 * 1024 * 1024;
const MAX_CUERPO_REGISTRO = 20000;

/** Autor de una acción hecha en el panel por el usuario en sesión. */
function autorPanel(array $usuario): array
{
    return ['usuario_id' => (int) $usuario['id'], 'api_key_id' => null, 'origen' => 'panel'];
}

// registrarActividad(), autorUsuario() y textoActividad() viven en cuentas.php: también las usan sus funciones.

/** Bitácora de la cuenta, lo más reciente primero, con el nombre de quien actuó y de la key de Claude. */
function actividadCuenta(int $accountId, int $cuentaId, int $limite = 100): array
{
    $stmt = getDB()->prepare('SELECT a.*, u.nombre AS usuario, k.nombre AS key_nombre FROM actividad a
        LEFT JOIN usuarios u ON u.id = a.usuario_id AND u.account_id = a.account_id
        LEFT JOIN api_keys k ON k.id = a.api_key_id AND k.account_id = a.account_id
        WHERE a.account_id = ? AND a.cuenta_id = ? ORDER BY a.id DESC LIMIT ' . max(1, $limite));
    $stmt->execute([$accountId, $cuentaId]);
    return $stmt->fetchAll();
}

/** Quién actuó, legible: "Ana Pérez", "Claude (Ana Pérez)" o "Sistema". */
function textoAutor(?string $usuario, string $origen): string
{
    return match ($origen) {
        'claude' => 'Claude' . ($usuario ? " ($usuario)" : ''),
        'sistema' => 'Sistema',
        default => $usuario ?? 'Alguien del equipo',
    };
}

/** Cuenta objetivo activa de la empresa, o error. */
function cuentaActivaOError(int $accountId, int $cuentaId): array
{
    $c = cuentaPorId($accountId, $cuentaId);
    if ($c === null || !$c['activa']) {
        throw new InvalidArgumentException('La cuenta objetivo no existe o está archivada.');
    }
    return $c;
}

/* ------------------------------------------------------------------ contactos */

function contactosCuenta(int $accountId, int $cuentaId, bool $incluirInactivos = false): array
{
    $stmt = getDB()->prepare('SELECT * FROM cuenta_contactos WHERE account_id = ? AND cuenta_id = ?' . ($incluirInactivos ? '' : ' AND activo = 1')
        . ' ORDER BY activo DESC, FIELD(rol, \'decisor\', \'requirente\', \'compras\', \'tecnico\', \'otro\'), nombre');
    $stmt->execute([$accountId, $cuentaId]);
    return array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'cuenta_id' => (int) $c['cuenta_id'], 'activo' => (bool) $c['activo']] + $c, $stmt->fetchAll());
}

function contactoPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM cuenta_contactos WHERE id = ? AND account_id = ?');
    $stmt->execute([$id, $accountId]);
    $c = $stmt->fetch();
    return $c ? ['id' => (int) $c['id'], 'cuenta_id' => (int) $c['cuenta_id'], 'activo' => (bool) $c['activo']] + $c : null;
}

/** Valida y limpia los datos de un contacto (solo datos laborales del funcionario). */
function datosContacto(array $d): array
{
    $texto = static fn (string $k, int $max): ?string => ($v = trim((string) ($d[$k] ?? ''))) === '' ? null
        : (mb_strlen($v) > $max ? throw new InvalidArgumentException("El campo $k puede tener hasta $max caracteres.") : $v);
    $nombre = $texto('nombre', 120) ?? throw new InvalidArgumentException('Escribe el nombre del contacto.');
    $rol = (string) ($d['rol'] ?? 'otro');
    if (!isset(ROLES_CONTACTO[$rol])) {
        throw new InvalidArgumentException('Rol de contacto desconocido.');
    }
    $email = $texto('email', 190);
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('El correo del contacto no es válido.');
    }
    return ['nombre' => $nombre, 'cargo' => $texto('cargo', 150), 'unidad' => $texto('unidad', 190), 'rol' => $rol,
        'email' => $email !== null ? mb_strtolower($email) : null, 'telefono' => $texto('telefono', 40), 'nota' => $texto('nota', 500)];
}

/** Crea ($contactoId null) o actualiza un contacto de la cuenta. Cada campo cambiado queda en la bitácora. */
function guardarContacto(int $accountId, int $cuentaId, array $d, array $autor, ?int $contactoId = null): array
{
    cuentaActivaOError($accountId, $cuentaId);
    $datos = datosContacto($d);
    $db = getDB();
    if ($contactoId === null) {
        $db->prepare('INSERT INTO cuenta_contactos (account_id, cuenta_id, nombre, cargo, unidad, rol, email, telefono, nota, origen, creado_por)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$accountId, $cuentaId, ...array_values($datos), ($autor['origen'] ?? '') === 'claude' ? 'claude' : 'panel',
                $autor['usuario_id'] ?? null]);
        $id = (int) $db->lastInsertId();
        registrarActividad($accountId, $cuentaId, 'contacto', $id, 'creado', $autor, null, null, $datos['nombre']);
        return contactoPorId($accountId, $id);
    }
    $actual = contactoPorId($accountId, $contactoId);
    if ($actual === null || $actual['cuenta_id'] !== $cuentaId) {
        throw new InvalidArgumentException('El contacto no existe.');
    }
    $set = implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($datos)));
    $db->prepare("UPDATE cuenta_contactos SET $set, activo = 1 WHERE id = ? AND account_id = ?")->execute([...array_values($datos), $contactoId, $accountId]);
    foreach ($datos as $campo => $valor) {
        if ($valor !== $actual[$campo]) {
            registrarActividad($accountId, $cuentaId, 'contacto', $contactoId, 'cambio', $autor, $campo, $actual[$campo], $valor);
        }
    }
    return contactoPorId($accountId, $contactoId);
}

function desactivarContacto(int $accountId, int $contactoId, array $autor): void
{
    $c = contactoPorId($accountId, $contactoId) ?? throw new InvalidArgumentException('El contacto no existe.');
    getDB()->prepare('UPDATE cuenta_contactos SET activo = 0 WHERE id = ? AND account_id = ?')->execute([$contactoId, $accountId]);
    registrarActividad($accountId, $c['cuenta_id'], 'contacto', $contactoId, 'desactivado', $autor, null, $c['nombre']);
}

/* ------------------------------------------------------------------ registros */

/** "2026-10-16", "2026-10-16 10:30", "2026-10-16T10:30" → DATETIME; vacío → ahora. No acepta fechas futuras más allá de hoy. */
function fechaRegistro(mixed $valor): string
{
    $valor = trim(str_replace('T', ' ', (string) $valor));
    if ($valor === '') {
        return date('Y-m-d H:i:s');
    }
    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i', '!Y-m-d'] as $formato) {
        $d = DateTime::createFromFormat($formato, $valor);
        if ($d && $d->format(substr($formato, 1)) === $valor) {
            $fecha = $d->format('Y-m-d H:i:s');
            if ($fecha < '2000-01-01' || $fecha > date('Y-m-d 23:59:59')) {
                throw new InvalidArgumentException('La fecha del registro debe ser de hoy o anterior.');
            }
            return $fecha;
        }
    }
    throw new InvalidArgumentException('La fecha del registro no es válida (AAAA-MM-DD y, opcional, HH:MM).');
}

/**
 * Asistentes de una reunión: ids de contactos de la cuenta y/o nombres sueltos (hasta 20). Devuelve
 * [['contacto_id' => ?int, 'nombre' => string]].
 */
function asistentesRegistro(int $accountId, int $cuentaId, mixed $valor): array
{
    $lista = is_array($valor) ? $valor : array_filter(array_map('trim', explode(',', (string) $valor)));
    $contactos = array_column(contactosCuenta($accountId, $cuentaId, true), null, 'id');
    $r = [];
    foreach (array_slice(array_values($lista), 0, 20) as $a) {
        $id = is_array($a) ? (int) ($a['contacto_id'] ?? 0) : (ctype_digit((string) $a) ? (int) $a : 0);
        if ($id > 0) {
            if (!isset($contactos[$id])) {
                throw new InvalidArgumentException('Un asistente no es contacto de esta cuenta.');
            }
            $r[] = ['contacto_id' => $id, 'nombre' => $contactos[$id]['nombre']];
            continue;
        }
        $nombre = trim((string) (is_array($a) ? ($a['nombre'] ?? '') : $a));
        if ($nombre !== '') {
            $r[] = ['contacto_id' => null, 'nombre' => mb_substr($nombre, 0, 120)];
        }
    }
    return $r;
}

/**
 * Licitaciones en curso del organismo que ya estaban publicadas en $fecha: un contacto en ese momento ocurrió dentro
 * de la ventana de silencio (art. 35 ter). Un registro de antes de la publicación sí se puede documentar.
 */
function silencioEn(int $accountId, array $cuenta, string $fecha): array
{
    $silencio = ventanasSilencio($accountId, [$cuenta['organismo_codigo']])[$cuenta['organismo_codigo']] ?? [];
    return array_values(array_filter($silencio, static fn (array $l): bool => ($l['fecha_publicacion'] ?? '0000') <= $fecha));
}

/**
 * Resuelve el código externo a un id de licitación visible para la cuenta: públicas de ChileCompra o privadas de
 * la propia cuenta. Una privada de otra cuenta se trata como "no existe" para no revelar su existencia.
 */
function idLicitacionPorCodigo(?string $codigo, ?int $accountId = null): ?int
{
    $codigo = trim((string) $codigo);
    if ($codigo === '') {
        return null;
    }
    require_once __DIR__ . '/licitaciones_privadas.php';
    [$visibilidad, $paramsVis] = sqlVisibleLicitaciones($accountId);
    $stmt = getDB()->prepare('SELECT id FROM licitaciones l WHERE l.codigo_externo = ? AND ' . $visibilidad);
    $stmt->execute(array_merge([$codigo], $paramsVis));
    $id = $stmt->fetchColumn();
    return $id === false ? throw new InvalidArgumentException("La licitación $codigo no está en el índice.") : (int) $id;
}

/**
 * Nuevo registro del expediente. $d: tipo, titulo, cuerpo, ocurrido_at, asistentes, es_lobby, referencia_lobby,
 * licitacion (código), idempotencia (para reintentos de la API). Un contacto con el organismo no se registra si
 * ocurrió durante la ventana de silencio. Un contacto hecho con una cuenta "Identificada" la pasa a "Primer contacto".
 */
function crearRegistro(int $accountId, int $cuentaId, array $d, array $autor): array
{
    $cuenta = cuentaActivaOError($accountId, $cuentaId);
    $db = getDB();
    $idem = mb_substr(trim((string) ($d['idempotencia'] ?? '')), 0, 80);
    if ($idem !== '') {
        $previo = $db->prepare('SELECT id FROM cuenta_registros WHERE account_id = ? AND idempotencia = ?');
        $previo->execute([$accountId, $idem]);
        if (($id = $previo->fetchColumn()) !== false) {
            return registroPorId($accountId, (int) $id) + ['repetido' => true, 'paso_a_contacto' => false];
        }
    }
    $tipo = (string) ($d['tipo'] ?? 'nota');
    if (!isset(TIPOS_REGISTRO[$tipo])) {
        throw new InvalidArgumentException('Tipo de registro desconocido.');
    }
    $titulo = trim((string) ($d['titulo'] ?? '')) ?: TIPOS_REGISTRO[$tipo]['nombre'];
    $cuerpo = trim((string) ($d['cuerpo'] ?? ''));
    if (mb_strlen($titulo) > 200 || mb_strlen($cuerpo) > MAX_CUERPO_REGISTRO) {
        throw new InvalidArgumentException('El título puede tener hasta 200 caracteres y el texto hasta 20.000.');
    }
    $fecha = fechaRegistro($d['ocurrido_at'] ?? '');
    $contacto = TIPOS_REGISTRO[$tipo]['contacto'];
    if ($contacto && ($s = silencioEn($accountId, $cuenta, $fecha))) {
        throw new InvalidArgumentException(mensajeSilencio($s) . ' Si fue una pregunta por el foro, regístrala como nota interna.');
    }
    $asistentes = asistentesRegistro($accountId, $cuentaId, $d['asistentes'] ?? []);
    $lobby = !empty($d['es_lobby']) && $contacto;
    $referencia = $lobby ? mb_substr(trim((string) ($d['referencia_lobby'] ?? '')), 0, 100) : '';
    $db->prepare('INSERT INTO cuenta_registros (account_id, cuenta_id, licitacion_id, tipo, titulo, cuerpo, ocurrido_at, asistentes, es_lobby, referencia_lobby,
            autor_usuario_id, autor_api_key_id, origen, idempotencia) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$accountId, $cuentaId, idLicitacionPorCodigo($d['licitacion'] ?? null, $accountId), $tipo, $titulo, $cuerpo !== '' ? $cuerpo : null, $fecha,
            $asistentes ? json_encode($asistentes, JSON_UNESCAPED_UNICODE) : null, (int) $lobby, $referencia !== '' ? $referencia : null,
            $autor['usuario_id'] ?? null, $autor['api_key_id'] ?? null, $autor['origen'] ?? 'panel', $idem !== '' ? $idem : null]);
    $id = (int) $db->lastInsertId();
    registrarActividad($accountId, $cuentaId, 'registro', $id, 'creado', $autor, 'tipo', null, $tipo . ': ' . $titulo);
    return registroPorId($accountId, $id) + ['repetido' => false,
        'paso_a_contacto' => $contacto && marcarPrimerContacto($accountId, $cuenta, $autor['usuario_id'] ?? null)];
}

function tiparRegistro(array $r): array
{
    foreach (['id', 'account_id', 'cuenta_id'] as $k) {
        $r[$k] = (int) $r[$k];
    }
    $r['asistentes'] = $r['asistentes'] ? (json_decode((string) $r['asistentes'], true) ?: []) : [];
    $r['es_lobby'] = (bool) $r['es_lobby'];
    $r['anulado'] = $r['anulado_at'] !== null;
    return $r;
}

function registroPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT r.*, u.nombre AS autor, l.codigo_externo AS licitacion_codigo,
            (SELECT COUNT(*) FROM cuenta_registros_versiones v WHERE v.registro_id = r.id) AS versiones
        FROM cuenta_registros r LEFT JOIN usuarios u ON u.id = r.autor_usuario_id AND u.account_id = r.account_id
        LEFT JOIN licitaciones l ON l.id = r.licitacion_id WHERE r.id = ? AND r.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $r = $stmt->fetch();
    return $r ? tiparRegistro($r) : null;
}

/** Registros de la cuenta, lo más reciente primero (los anulados, al final de su fecha y marcados). */
function registrosCuenta(int $accountId, int $cuentaId, int $limite = 200): array
{
    $stmt = getDB()->prepare('SELECT r.*, u.nombre AS autor, l.codigo_externo AS licitacion_codigo,
            (SELECT COUNT(*) FROM cuenta_registros_versiones v WHERE v.registro_id = r.id) AS versiones
        FROM cuenta_registros r LEFT JOIN usuarios u ON u.id = r.autor_usuario_id AND u.account_id = r.account_id
        LEFT JOIN licitaciones l ON l.id = r.licitacion_id
        WHERE r.account_id = ? AND r.cuenta_id = ? ORDER BY r.ocurrido_at DESC, r.id DESC LIMIT ' . max(1, $limite));
    $stmt->execute([$accountId, $cuentaId]);
    return array_map('tiparRegistro', $stmt->fetchAll());
}

/** Edita título, texto, fecha y asistentes; la versión anterior queda guardada y el cambio, en la bitácora. */
function editarRegistro(int $accountId, int $registroId, array $d, array $autor): array
{
    $r = registroPorId($accountId, $registroId) ?? throw new InvalidArgumentException('El registro no existe.');
    if ($r['anulado']) {
        throw new InvalidArgumentException('Un registro anulado no se edita.');
    }
    $titulo = trim((string) ($d['titulo'] ?? $r['titulo'])) ?: $r['titulo'];
    $cuerpo = trim((string) ($d['cuerpo'] ?? (string) $r['cuerpo']));
    if (mb_strlen($titulo) > 200 || mb_strlen($cuerpo) > MAX_CUERPO_REGISTRO) {
        throw new InvalidArgumentException('El título puede tener hasta 200 caracteres y el texto hasta 20.000.');
    }
    $fecha = array_key_exists('ocurrido_at', $d) ? fechaRegistro($d['ocurrido_at']) : $r['ocurrido_at'];
    $cuenta = cuentaPorId($accountId, $r['cuenta_id']);
    if (TIPOS_REGISTRO[$r['tipo']]['contacto'] && $fecha !== $r['ocurrido_at'] && ($s = silencioEn($accountId, $cuenta, $fecha))) {
        throw new InvalidArgumentException(mensajeSilencio($s));
    }
    $asistentes = array_key_exists('asistentes', $d) ? asistentesRegistro($accountId, $r['cuenta_id'], $d['asistentes']) : $r['asistentes'];
    $db = getDB();
    $db->prepare('INSERT INTO cuenta_registros_versiones (registro_id, titulo, cuerpo, ocurrido_at, asistentes, usuario_id) VALUES (?,?,?,?,?,?)')
        ->execute([$registroId, $r['titulo'], $r['cuerpo'], $r['ocurrido_at'], $r['asistentes'] ? json_encode($r['asistentes'], JSON_UNESCAPED_UNICODE) : null,
            $autor['usuario_id'] ?? null]);
    $db->prepare('UPDATE cuenta_registros SET titulo = ?, cuerpo = ?, ocurrido_at = ?, asistentes = ? WHERE id = ? AND account_id = ?')
        ->execute([$titulo, $cuerpo !== '' ? $cuerpo : null, $fecha, $asistentes ? json_encode($asistentes, JSON_UNESCAPED_UNICODE) : null, $registroId, $accountId]);
    registrarActividad($accountId, $r['cuenta_id'], 'registro', $registroId, 'editado', $autor, 'titulo', $r['titulo'], $titulo);
    return registroPorId($accountId, $registroId);
}

function anularRegistro(int $accountId, int $registroId, string $motivo, array $autor): array
{
    $r = registroPorId($accountId, $registroId) ?? throw new InvalidArgumentException('El registro no existe.');
    $motivo = trim($motivo);
    if ($motivo === '' || mb_strlen($motivo) > 300) {
        throw new InvalidArgumentException('Indica por qué se anula (hasta 300 caracteres): queda en la bitácora.');
    }
    if (!$r['anulado']) {
        getDB()->prepare('UPDATE cuenta_registros SET anulado_at = NOW(), anulado_motivo = ? WHERE id = ? AND account_id = ?')->execute([$motivo, $registroId, $accountId]);
        registrarActividad($accountId, $r['cuenta_id'], 'registro', $registroId, 'anulado', $autor, 'motivo', $r['titulo'], $motivo);
    }
    return registroPorId($accountId, $registroId);
}

/* ------------------------------------------------------------------ documentos */

/** Carpeta de los documentos de una empresa (fuera de public/; EXPEDIENTES_DIR la cambia); se crea al guardar el primero. */
function carpetaDocumentos(int $accountId): string
{
    return rtrim((string) env('EXPEDIENTES_DIR', dirname(__DIR__) . '/storage/expedientes'), '/') . '/' . $accountId;
}

function rutaDocumento(array $doc): string
{
    return carpetaDocumentos((int) $doc['account_id']) . '/' . $doc['sha256'];
}

/**
 * Guarda un documento en el expediente. $rutaTemporal: el archivo subido ($esSubida, se exige is_uploaded_file) o uno
 * local (tests y procesos internos). Valida extensión, tipo real (fileinfo) y tamaño; el contenido se guarda una vez
 * por empresa (sha256) y cada subida queda como fila propia. $d: tipo, nombre, licitacion (código), registro_id.
 * Sin cuenta ($cuentaId null) es un documento de una licitación (su carpeta de oferta): exige la licitación y, si su
 * comprador es cuenta objetivo, queda también en el expediente de la cuenta.
 */
function guardarDocumento(int $accountId, ?int $cuentaId, string $rutaTemporal, string $nombreOriginal, array $d, array $autor, bool $esSubida = true): array
{
    $licitacionId = idLicitacionPorCodigo($d['licitacion'] ?? null, $accountId);
    if ($cuentaId !== null) {
        cuentaActivaOError($accountId, $cuentaId);
    } elseif ($licitacionId === null) {
        throw new InvalidArgumentException('El documento debe ser de una cuenta o de una licitación.');
    } else {
        $cuentaId = cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null;
    }
    if ($esSubida && !is_uploaded_file($rutaTemporal)) {
        throw new InvalidArgumentException('No recibimos el archivo. Vuelve a intentarlo.');
    }
    ['bytes' => $bytes, 'original' => $original, 'mime' => $mime, 'avisos' => $avisosArchivo] = validarArchivoEntrante($rutaTemporal, $nombreOriginal);
    $nombre = sanearNombreArchivo(trim((string) ($d['nombre'] ?? '')) ?: $original);
    $inspeccion = ['avisos' => $avisosArchivo];
    $tipo = (string) ($d['tipo'] ?? 'otro');
    if (!isset(TIPOS_DOCUMENTO[$tipo])) {
        throw new InvalidArgumentException('Tipo de documento desconocido.');
    }
    $registroId = (int) ($d['registro_id'] ?? 0) ?: null;
    if ($registroId !== null && (registroPorId($accountId, $registroId)['cuenta_id'] ?? null) !== $cuentaId) {
        throw new InvalidArgumentException('El registro no es de esta cuenta.');
    }
    $sha = hash_file('sha256', $rutaTemporal);
    $carpeta = carpetaDocumentos($accountId);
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
    $db = getDB();
    $fila = ['account_id' => $accountId, 'cuenta_id' => $cuentaId, 'licitacion_id' => $licitacionId, 'registro_id' => $registroId, 'nombre' => $nombre,
        'tipo' => $tipo, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => $sha, 'subido_por' => $autor['usuario_id'] ?? null];
    if (columnasDocumento044()) {
        // Migración 044: nombre original y lo declarado por el oferente (vencimiento/emisión), que la validación contrasta.
        $fila += ['nombre_original' => $original, 'vence_declarado' => $d['vence_declarado'] ?? null, 'emitido_declarado' => $d['emitido_declarado'] ?? null];
    }
    $db->prepare('INSERT INTO cuenta_documentos (' . implode(', ', array_keys($fila)) . ') VALUES (' . implode(', ', array_fill(0, count($fila), '?')) . ')')
        ->execute(array_values($fila));
    $id = (int) $db->lastInsertId();
    registrarActividad($accountId, $cuentaId, 'documento', $id, 'subido', $autor, 'nombre', null, $nombre, $licitacionId);
    return documentoPorId($accountId, $id) + ['avisos' => $inspeccion['avisos']];
}

/**
 * Controles de un archivo entrante, ANTES de guardarlo (los usa la subida del panel y la recepción por WhatsApp):
 * tamaño, nombre saneado, extensión coherente con el tipo real (fileinfo) y contenido (ejecutables, macros, JavaScript en
 * PDF, objetos externos, DDE, bombas de descompresión). Lanza InvalidArgumentException con el motivo. Devuelve
 * ['bytes','original','extension','mime','sha256','avisos'].
 */
function validarArchivoEntrante(string $ruta, string $nombreOriginal): array
{
    $bytes = (int) @filesize($ruta);
    if ($bytes <= 0) {
        throw new InvalidArgumentException('El archivo está vacío.');
    }
    if ($bytes > MAX_BYTES_DOCUMENTO) {
        throw new InvalidArgumentException('El archivo supera los 20 MB.');
    }
    // Nombre saneado (sin rutas, controles ni reservados): el archivo se guarda por sha256, nunca por su nombre.
    $original = sanearNombreArchivo($nombreOriginal, 255);
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($ruta);
    if (!isset(FORMATOS_DOCUMENTO[$extension]) || !in_array($mime, FORMATOS_DOCUMENTO[$extension], true)) {
        throw new InvalidArgumentException('Formato no permitido: sube PDF, Word (.docx), Excel (.xlsx), PNG o JPG.');
    }
    // Contenido: rechaza ejecutables, macros, JavaScript en PDF, objetos externos, DDE y bombas de descompresión.
    $inspeccion = inspeccionarArchivo($ruta, $extension);
    return ['bytes' => $bytes, 'original' => $original, 'extension' => $extension, 'mime' => $mime, 'sha256' => hash_file('sha256', $ruta), 'avisos' => $inspeccion['avisos']];
}

/** ¿cuenta_documentos ya tiene las columnas de la migración 044? (cacheado por proceso). */
function columnasDocumento044(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuenta_documentos' AND COLUMN_NAME = 'vence_declarado'")->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

function documentoPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT d.*, u.nombre AS subido_por_nombre, l.codigo_externo AS licitacion_codigo FROM cuenta_documentos d
        LEFT JOIN usuarios u ON u.id = d.subido_por AND u.account_id = d.account_id LEFT JOIN licitaciones l ON l.id = d.licitacion_id
        WHERE d.id = ? AND d.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $doc = $stmt->fetch();
    return $doc ? ['id' => (int) $doc['id'], 'account_id' => (int) $doc['account_id'], 'cuenta_id' => $doc['cuenta_id'] !== null ? (int) $doc['cuenta_id'] : null,
        'licitacion_id' => $doc['licitacion_id'] !== null ? (int) $doc['licitacion_id'] : null, 'bytes' => (int) $doc['bytes'],
        'anulado' => $doc['anulado_at'] !== null] + $doc : null;
}

/** Documentos de la carpeta de oferta de una licitación. */
function documentosLicitacion(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT id FROM cuenta_documentos WHERE account_id = ? AND licitacion_id = ? ORDER BY anulado_at IS NOT NULL, created_at DESC, id DESC');
    $stmt->execute([$accountId, $licitacionId]);
    return array_map(static fn ($id): array => documentoPorId($accountId, (int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Cuenta objetivo activa del comprador de una licitación, o null. */
function cuentaDeLicitacion(int $accountId, int $licitacionId): ?array
{
    $org = getDB()->prepare('SELECT organismo_codigo FROM licitaciones WHERE id = ?');
    $org->execute([$licitacionId]);
    $c = cuentaPorOrganismo($accountId, (string) $org->fetchColumn());
    return $c && $c['activa'] ? $c : null;
}

function documentosCuenta(int $accountId, int $cuentaId): array
{
    $stmt = getDB()->prepare('SELECT id FROM cuenta_documentos WHERE account_id = ? AND cuenta_id = ? ORDER BY anulado_at IS NOT NULL, created_at DESC, id DESC');
    $stmt->execute([$accountId, $cuentaId]);
    return array_map(static fn ($id): array => documentoPorId($accountId, (int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Retira un documento del expediente (deja de descargarse); el archivo y la fila se conservan para la auditoría. */
function anularDocumento(int $accountId, int $id, array $autor): void
{
    $doc = documentoPorId($accountId, $id) ?? throw new InvalidArgumentException('El documento no existe.');
    if (!$doc['anulado']) {
        getDB()->prepare('UPDATE cuenta_documentos SET anulado_at = NOW() WHERE id = ? AND account_id = ?')->execute([$id, $accountId]);
        registrarActividad($accountId, $doc['cuenta_id'], 'documento', $id, 'retirado', $autor, 'nombre', $doc['nombre'], null, $doc['licitacion_id']);
    }
}

/* ------------------------------------------------------------------ brief del comprador */

/** Familias de criterios de evaluación: clave => [nombre, patrón sobre el texto normalizado (sin tildes, minúsculas)]. */
const FAMILIAS_CRITERIO = [
    'precio' => ['Precio u oferta económica', '/precio|economic|valor|costo|tarifa/'],
    'tecnica' => ['Propuesta técnica y calidad', '/tecnic|calidad|propuesta|metodolog|plan de trabajo|creativ/'],
    'experiencia' => ['Experiencia del oferente', '/experiencia|trayectoria|referencia|antiguedad/'],
    'plazo' => ['Plazo de entrega', '/plazo|tiempo de (entrega|respuesta|ejecucion)|entrega/'],
    'integridad' => ['Programa de integridad', '/integridad|compliance|etic/'],
    'formales' => ['Requisitos formales', '/formal|antecedentes|requisitos/'],
    'sustentabilidad' => ['Sustentabilidad e inclusión', '/sustentab|ambient|genero|inclusion|local|mipyme|pyme|empleo/'],
    'servicio' => ['Garantía y servicio', '/garantia|post ?venta|servicio|soporte/'],
];

/** Familias presentes en el texto de criterios de una licitación ("A ; B ; C"). */
function familiasCriterios(string $criterios): array
{
    $r = [];
    foreach (array_filter(array_map('trim', explode(';', $criterios))) as $c) {
        $t = normalizarTexto($c);
        foreach (FAMILIAS_CRITERIO as $clave => [, $patron]) {
            if (preg_match($patron, $t)) {
                $r[$clave] = true;
                break;
            }
        }
    }
    return array_keys($r);
}

/**
 * Cómo evalúa este comprador, con los criterios publicados de sus licitaciones de la ventana de análisis: en qué
 * porcentaje de ellas aparece cada familia (precio, técnica, experiencia, integridad…). Usa las de tu rubro; si son
 * menos de 5, todas las del organismo. Los pesos no vienen en los datos abiertos: hay que leerlos en las bases.
 */
function perfilEvaluacionComprador(int $accountId, string $codigo): array
{
    $db = getDB();
    $rubro = $db->prepare("SELECT l.criterios_evaluacion FROM mercado_cuenta m JOIN licitaciones l ON l.id = m.licitacion_id
        WHERE m.account_id = ? AND l.organismo_codigo = ? AND l.fecha_publicacion >= ? AND l.criterios_evaluacion IS NOT NULL AND l.criterios_evaluacion <> ''");
    $rubro->execute([$accountId, $codigo, desdeMercado()]);
    $filas = $rubro->fetchAll(PDO::FETCH_COLUMN);
    $alcance = 'rubro';
    if (count($filas) < 5) {
        $todas = $db->prepare("SELECT criterios_evaluacion FROM licitaciones WHERE origen = 'chilecompra' AND organismo_codigo = ? AND fecha_publicacion >= ?
            AND criterios_evaluacion IS NOT NULL AND criterios_evaluacion <> '' ORDER BY fecha_publicacion DESC LIMIT 500");
        $todas->execute([$codigo, desdeMercado()]);
        $filas = $todas->fetchAll(PDO::FETCH_COLUMN);
        $alcance = 'todas';
    }
    $conteo = array_fill_keys(array_keys(FAMILIAS_CRITERIO), 0);
    foreach ($filas as $criterios) {
        foreach (familiasCriterios((string) $criterios) as $f) {
            $conteo[$f]++;
        }
    }
    $n = count($filas);
    $familias = [];
    foreach ($conteo as $clave => $veces) {
        if ($veces > 0) {
            $familias[$clave] = ['nombre' => FAMILIAS_CRITERIO[$clave][0], 'veces' => $veces, 'pct' => (int) round(100 * $veces / $n)];
        }
    }
    uasort($familias, static fn (array $a, array $b): int => $b['veces'] <=> $a['veces']);
    return ['licitaciones' => $n, 'alcance' => $alcance, 'familias' => $familias];
}

/* ------------------------------------------------------------------ licitaciones y bitácora de la cuenta */

/** Licitaciones de ese organismo que la empresa sigue en Seguimiento (cualquier etapa salvo descartada), lo más reciente primero. */
function licitacionesDeCuenta(int $accountId, string $codigo, int $limite = 50): array
{
    $stmt = getDB()->prepare("SELECT l.id, l.codigo_externo, l.nombre, l.fecha_cierre, l.monto_estimado, l.moneda, d.seguimiento, d.updated_at, u.nombre AS responsable
        FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id LEFT JOIN usuarios u ON u.id = d.responsable_id AND u.account_id = d.account_id
        WHERE d.account_id = ? AND l.organismo_codigo = ? AND d.seguimiento IN ('interesa', 'preparando', 'postulada', 'ganada', 'perdida')
        ORDER BY FIELD(d.seguimiento, 'preparando', 'postulada', 'interesa', 'ganada', 'perdida'), d.updated_at DESC LIMIT " . max(1, $limite));
    $stmt->execute([$accountId, $codigo]);
    return $stmt->fetchAll();
}

/**
 * Bitácora del expediente: la línea de tiempo de la cuenta (tareas, etapas, publicaciones y adjudicaciones) más los
 * registros y los documentos, lo más reciente primero. $tipos acota a ciertas clases de evento.
 */
function bitacoraCuenta(int $accountId, array $cuenta, array $tareas, array $tipos = [], int $limite = 80): array
{
    $eventos = lineaTiempoCuenta($accountId, $cuenta, $tareas, 200);
    foreach (registrosCuenta($accountId, $cuenta['id']) as $r) {
        $eventos[] = ['fecha' => $r['ocurrido_at'], 'tipo' => 'registro', 'titulo' => $r['titulo'], 'detalle' => $r['cuerpo'], 'codigo' => $r['licitacion_codigo'], 'registro' => $r];
    }
    foreach (documentosCuenta($accountId, $cuenta['id']) as $doc) {
        $eventos[] = ['fecha' => $doc['created_at'], 'tipo' => 'documento', 'titulo' => $doc['nombre'], 'detalle' => null, 'codigo' => $doc['licitacion_codigo'], 'documento' => $doc];
    }
    if ($tipos) {
        $eventos = array_filter($eventos, static fn (array $e): bool => in_array($e['tipo'], $tipos, true));
    }
    usort($eventos, static fn (array $a, array $b): int => strcmp((string) $b['fecha'], (string) $a['fecha']));
    return array_slice($eventos, 0, $limite);
}
