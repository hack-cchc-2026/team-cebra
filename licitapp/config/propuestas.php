<?php
/**
 * Propuestas de oferta versionadas y aprobadas (journey del oferente, paso 15).
 *
 * Cada licitación de la carpeta puede tener hasta tres propuestas —técnica, económica y administrativa—, cada una un
 * objeto con:
 *   · ESTADO del ciclo: borrador → en_revision → aprobada (o descartada en cualquier punto, y de vuelta a borrador).
 *   · VERSIONES sucesivas: cada vez que se guarda contenido queda una versión NUEVA; el historial NO se sobrescribe
 *     (oferta_propuesta_versiones es append-only). La "versión actual" es la última guardada.
 *   · APROBACIÓN explícita del oferente: aprobar fija la versión aprobada, quién la aprobó y cuándo. Editar el
 *     contenido después de aprobar crea una versión nueva y REABRE la propuesta a borrador (la aprobación era de un
 *     contenido concreto; al cambiarlo deja de estar aprobada). La versión aprobada queda igual en el historial.
 *   · TRAZABILIDAD: cada versión guarda autor, fecha, número de versión y los insumos de los que sale el borrador
 *     (JSON libre: p. ej. requisitos, criterios, viabilidad o notas que usó el agente).
 *
 * Se integra con la carpeta del panel y con el agente de WhatsApp (revisar → corregir → aprobar), reutilizando la
 * bitácora (actividad) y el deshacer de config/ofertas.php. Los cambios de estado quedan en la bitácora y se pueden
 * deshacer; las versiones, no: el historial es permanente por diseño.
 */

require_once __DIR__ . '/ofertas.php';

const TIPOS_PROPUESTA = ['tecnica' => 'Propuesta técnica', 'economica' => 'Propuesta económica', 'administrativa' => 'Propuesta administrativa'];
/**
 * Todos los tipos con nombre, incluido el BORRADOR de propuesta comercial (migración 049, config/propuesta_comercial.php).
 * La comercial NO entra en TIPOS_PROPUESTA: los listados, la auditoría y la API de propuestas siguen con las tres del
 * expediente; la comercial tiene su propia sección, su generador y su enlace en vivo.
 */
const NOMBRES_PROPUESTA = TIPOS_PROPUESTA + ['comercial' => 'Propuesta comercial'];
const ESTADOS_PROPUESTA = ['borrador' => 'Borrador', 'en_revision' => 'En revisión', 'aprobada' => 'Aprobada', 'descartada' => 'Descartada'];
/** Aprobar una propuesta es un acto explícito del oferente: por API/WhatsApp exige confirmación. */
const ESTADOS_PROPUESTA_CON_CONFIRMACION = ['aprobada'];
const MAX_CONTENIDO_PROPUESTA = 60000;

/** Normaliza los tipos de una fila de propuesta. */
function tiparPropuesta(array $p): array
{
    foreach (['id', 'account_id', 'licitacion_id', 'version_actual'] as $k) {
        $p[$k] = (int) $p[$k];
    }
    foreach (['version_aprobada', 'aprobada_por', 'creado_por'] as $k) {
        $p[$k] = $p[$k] !== null ? (int) $p[$k] : null;
    }
    return $p;
}

/** Las propuestas de una licitación (una fila por tipo que ya exista), por orden de tipo. */
function propuestasDeOferta(int $accountId, int $licitacionId): array
{
    $stmt = getDB()->prepare('SELECT p.*, u.nombre AS aprobada_por_nombre FROM oferta_propuestas p
        LEFT JOIN usuarios u ON u.id = p.aprobada_por AND u.account_id = p.account_id
        WHERE p.account_id = ? AND p.licitacion_id = ? AND p.tipo <> \'comercial\' ORDER BY FIELD(p.tipo, \'tecnica\', \'economica\', \'administrativa\')');
    $stmt->execute([$accountId, $licitacionId]);
    return array_map('tiparPropuesta', $stmt->fetchAll());
}

/** Una propuesta por id (de la cuenta), o null. */
function propuestaPorId(int $accountId, int $id): ?array
{
    $stmt = getDB()->prepare('SELECT p.*, u.nombre AS aprobada_por_nombre FROM oferta_propuestas p
        LEFT JOIN usuarios u ON u.id = p.aprobada_por AND u.account_id = p.account_id WHERE p.id = ? AND p.account_id = ?');
    $stmt->execute([$id, $accountId]);
    $p = $stmt->fetch();
    return $p ? tiparPropuesta($p) : null;
}

/** La propuesta de un tipo para una licitación, o null si aún no existe. */
function propuestaPorTipo(int $accountId, int $licitacionId, string $tipo): ?array
{
    $stmt = getDB()->prepare('SELECT p.*, u.nombre AS aprobada_por_nombre FROM oferta_propuestas p
        LEFT JOIN usuarios u ON u.id = p.aprobada_por AND u.account_id = p.account_id
        WHERE p.account_id = ? AND p.licitacion_id = ? AND p.tipo = ?');
    $stmt->execute([$accountId, $licitacionId, $tipo]);
    $p = $stmt->fetch();
    return $p ? tiparPropuesta($p) : null;
}

/** Historial de versiones de una propuesta, de la más reciente a la más antigua. */
function versionesPropuesta(int $accountId, int $propuestaId): array
{
    $stmt = getDB()->prepare('SELECT v.*, u.nombre AS autor FROM oferta_propuesta_versiones v
        LEFT JOIN usuarios u ON u.id = v.autor_usuario_id AND u.account_id = v.account_id
        WHERE v.account_id = ? AND v.propuesta_id = ? ORDER BY v.version DESC');
    $stmt->execute([$accountId, $propuestaId]);
    return array_map(static function (array $v): array {
        $v['id'] = (int) $v['id'];
        $v['version'] = (int) $v['version'];
        $v['insumos'] = $v['insumos'] !== null && $v['insumos'] !== '' ? decodificarJson($v['insumos']) : null;
        return $v;
    }, $stmt->fetchAll());
}

/** Una versión concreta (contenido completo) de una propuesta. */
function versionPropuesta(int $accountId, int $propuestaId, int $version): ?array
{
    $stmt = getDB()->prepare('SELECT v.*, u.nombre AS autor FROM oferta_propuesta_versiones v
        LEFT JOIN usuarios u ON u.id = v.autor_usuario_id AND u.account_id = v.account_id
        WHERE v.account_id = ? AND v.propuesta_id = ? AND v.version = ?');
    $stmt->execute([$accountId, $propuestaId, $version]);
    $v = $stmt->fetch();
    if (!$v) {
        return null;
    }
    $v['id'] = (int) $v['id'];
    $v['version'] = (int) $v['version'];
    $v['insumos'] = $v['insumos'] !== null && $v['insumos'] !== '' ? decodificarJson($v['insumos']) : null;
    return $v;
}

/** Valida y limpia el tipo de propuesta, o lanza. */
function tipoPropuestaValido(mixed $tipo): string
{
    $t = (string) $tipo;
    return isset(TIPOS_PROPUESTA[$t]) ? $t : throw new InvalidArgumentException('Tipo de propuesta: tecnica, economica o administrativa.');
}

/**
 * Guarda una VERSIÓN nueva de una propuesta (crea la propuesta si es la primera). El contenido no se sobrescribe:
 * cada llamada agrega una versión al historial y sube version_actual. Deja la propuesta en 'borrador' (si estaba
 * aprobada, la reabre: el contenido cambió). $datos: titulo (opcional), contenido, insumos (array|string, opcional,
 * para trazabilidad de dónde sale el borrador). Devuelve la propuesta con su versión nueva.
 */
function guardarVersionPropuesta(int $accountId, int $licitacionId, string $tipo, array $datos, array $autor): array
{
    return insertarVersionPropuesta($accountId, $licitacionId, tipoPropuestaValido($tipo), $datos, $autor);
}

/**
 * Núcleo de guardarVersionPropuesta, compartido con el borrador comercial (que pasa $estructura: el borrador
 * estructurado del que salen el PPT y el enlace en vivo; columna de la migración 049).
 */
function insertarVersionPropuesta(int $accountId, int $licitacionId, string $tipo, array $datos, array $autor, ?array $estructura = null): array
{
    if (!isset(NOMBRES_PROPUESTA[$tipo])) {
        throw new InvalidArgumentException('Tipo de propuesta desconocido.');
    }
    $titulo = trim((string) ($datos['titulo'] ?? ''));
    if (mb_strlen($titulo) > 300) {
        throw new InvalidArgumentException('El título de la propuesta puede tener hasta 300 caracteres.');
    }
    $contenido = (string) ($datos['contenido'] ?? '');
    if (mb_strlen($contenido) > MAX_CONTENIDO_PROPUESTA) {
        throw new InvalidArgumentException('La propuesta puede tener hasta ' . number_format(MAX_CONTENIDO_PROPUESTA, 0, ',', '.') . ' caracteres.');
    }
    if (trim($contenido) === '' && $titulo === '') {
        throw new InvalidArgumentException('La propuesta necesita un título o contenido.');
    }
    $insumos = $datos['insumos'] ?? null;
    if ($insumos !== null && !is_array($insumos)) {
        // Permite JSON ya serializado o un texto libre (se guarda como {"nota": …}).
        $decodificado = is_string($insumos) ? json_decode($insumos, true) : null;
        $insumos = is_array($decodificado) ? $decodificado : ['nota' => mb_substr((string) $insumos, 0, 2000)];
    }

    $db = getDB();
    $cuentaId = cuentaDeLicitacion($accountId, $licitacionId)['id'] ?? null;
    $db->beginTransaction();
    try {
        asegurarSeguimiento($accountId, $licitacionId, $autor);
        $prop = propuestaPorTipo($accountId, $licitacionId, $tipo);
        if ($prop === null) {
            $db->prepare('INSERT INTO oferta_propuestas (account_id, licitacion_id, tipo, estado, version_actual, creado_por) VALUES (?,?,?,\'borrador\',0,?)')
                ->execute([$accountId, $licitacionId, $tipo, $autor['usuario_id'] ?? null]);
            $propId = (int) $db->lastInsertId();
            registrarActividad($accountId, $cuentaId, 'propuesta', $propId, 'creado', $autor, 'tipo', null, NOMBRES_PROPUESTA[$tipo], $licitacionId);
        } else {
            $propId = $prop['id'];
        }
        $version = (int) (propuestaPorId($accountId, $propId)['version_actual']) + 1;
        $columnaEstructura = $estructura !== null ? ', estructura' : '';
        $valores = [$accountId, $propId, $version, $titulo !== '' ? $titulo : null, $contenido !== '' ? $contenido : null,
            $insumos !== null ? codificarJson($insumos) : null, $autor['usuario_id'] ?? null, $autor['api_key_id'] ?? null, $autor['origen'] ?? 'panel'];
        if ($estructura !== null) {
            $valores[] = codificarJson($estructura);
        }
        $db->prepare('INSERT INTO oferta_propuesta_versiones (account_id, propuesta_id, version, titulo, contenido, estado_al_crear, insumos,
                autor_usuario_id, autor_api_key_id, origen' . $columnaEstructura . ') VALUES (?,?,?,?,?,\'borrador\',?,?,?,?' . ($estructura !== null ? ',?' : '') . ')')
            ->execute($valores);
        // Nueva versión: sube version_actual, vuelve a borrador y limpia la aprobación (el contenido aprobado cambió).
        $db->prepare('UPDATE oferta_propuestas SET version_actual = ?, estado = \'borrador\', version_aprobada = NULL, aprobada_por = NULL, aprobada_at = NULL
            WHERE id = ? AND account_id = ?')->execute([$version, $propId, $accountId]);
        registrarActividad($accountId, $cuentaId, 'propuesta', $propId, 'version', $autor, 'version', $version > 1 ? (string) ($version - 1) : null, (string) $version, $licitacionId);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return propuestaPorId($accountId, $propId);
}

/** Solo las transiciones de estado válidas (evita saltos sin sentido). */
function transicionPropuestaValida(string $desde, string $hacia): bool
{
    if ($desde === $hacia) {
        return false;
    }
    return match ($hacia) {
        'en_revision' => in_array($desde, ['borrador', 'descartada'], true),
        'aprobada' => $desde === 'en_revision',
        'borrador' => in_array($desde, ['en_revision', 'aprobada', 'descartada'], true),
        'descartada' => in_array($desde, ['borrador', 'en_revision', 'aprobada'], true),
        default => false,
    };
}

/**
 * Cambia el estado de una propuesta. Aprobar cierra el ciclo: exige $confirmado (el agente pregunta antes) y que haya
 * al menos una versión; fija la versión aprobada, quién aprobó y cuándo. Reabrir a 'borrador' o descartar limpia la
 * aprobación. Queda en la bitácora (se puede deshacer). Devuelve la propuesta.
 */
function cambiarEstadoPropuesta(int $accountId, int $propuestaId, string $estado, array $autor, bool $confirmado = false): array
{
    if (!isset(ESTADOS_PROPUESTA[$estado])) {
        throw new InvalidArgumentException('Estado de propuesta: borrador, en_revision, aprobada o descartada.');
    }
    $prop = propuestaPorId($accountId, $propuestaId) ?? throw new InvalidArgumentException('La propuesta no existe.');
    if (!transicionPropuestaValida($prop['estado'], $estado)) {
        throw new InvalidArgumentException('No se puede pasar de «' . ESTADOS_PROPUESTA[$prop['estado']] . '» a «' . ESTADOS_PROPUESTA[$estado] . '».');
    }
    if ($estado === 'aprobada') {
        if ($prop['version_actual'] < 1) {
            throw new InvalidArgumentException('No hay una versión que aprobar: guarda primero el contenido de la propuesta.');
        }
        if (!$confirmado) {
            throw new InvalidArgumentException('Aprobar la ' . mb_strtolower(NOMBRES_PROPUESTA[$prop['tipo']]) . ' necesita la confirmación explícita de la persona: pregúntale y vuelve a intentarlo con confirmado.');
        }
    }
    aplicarEstadoPropuesta($accountId, $prop, $estado, $autor, true);
    return propuestaPorId($accountId, $propuestaId);
}

/**
 * Aplica el estado a la propuesta y los campos de aprobación, y lo deja en la bitácora si $registrar. Separado de
 * cambiarEstadoPropuesta para que el deshacer pueda restaurar un estado sin reexigir la confirmación.
 */
function aplicarEstadoPropuesta(int $accountId, array $prop, string $estado, array $autor, bool $registrar): void
{
    $anterior = $prop['estado'];
    if ($estado === 'aprobada') {
        getDB()->prepare('UPDATE oferta_propuestas SET estado = \'aprobada\', version_aprobada = version_actual, aprobada_por = ?, aprobada_at = NOW()
            WHERE id = ? AND account_id = ?')->execute([$autor['usuario_id'] ?? null, $prop['id'], $accountId]);
    } elseif (in_array($estado, ['borrador', 'descartada'], true)) {
        getDB()->prepare('UPDATE oferta_propuestas SET estado = ?, version_aprobada = NULL, aprobada_por = NULL, aprobada_at = NULL WHERE id = ? AND account_id = ?')
            ->execute([$estado, $prop['id'], $accountId]);
    } else {
        getDB()->prepare('UPDATE oferta_propuestas SET estado = ? WHERE id = ? AND account_id = ?')->execute([$estado, $prop['id'], $accountId]);
    }
    if ($registrar && $anterior !== $estado) {
        $cuentaId = cuentaDeLicitacion($accountId, $prop['licitacion_id'])['id'] ?? null;
        registrarActividad($accountId, $cuentaId, 'propuesta', $prop['id'], 'cambio', $autor, 'estado', $anterior, $estado, $prop['licitacion_id']);
    }
}

/**
 * Propuestas de una licitación como las ve el agente/MCP (con su versión actual resumida; $conContenido incluye el
 * texto de la versión actual y el historial de versiones). No expone otras cuentas: filtra por $accountId.
 */
function propuestasParaApi(int $accountId, int $licitacionId, bool $conContenido = false): array
{
    $salida = [];
    foreach (propuestasDeOferta($accountId, $licitacionId) as $p) {
        $fila = [
            'id' => $p['id'],
            'tipo' => $p['tipo'],
            'tipo_nombre' => TIPOS_PROPUESTA[$p['tipo']],
            'estado' => $p['estado'],
            'estado_nombre' => ESTADOS_PROPUESTA[$p['estado']],
            'version_actual' => $p['version_actual'],
            'version_aprobada' => $p['version_aprobada'],
            'aprobada_por' => $p['aprobada_por_nombre'] ?? null,
            'aprobada_at' => $p['aprobada_at'],
        ];
        if ($conContenido) {
            $actual = $p['version_actual'] > 0 ? versionPropuesta($accountId, $p['id'], $p['version_actual']) : null;
            $fila['contenido'] = $actual['contenido'] ?? null;
            $fila['titulo'] = $actual['titulo'] ?? null;
            $fila['insumos'] = $actual['insumos'] ?? null;
            $fila['historial'] = array_map(static fn (array $v): array => ['version' => $v['version'], 'titulo' => $v['titulo'],
                'autor' => $v['autor'], 'origen' => $v['origen'], 'fecha' => $v['created_at']], versionesPropuesta($accountId, $p['id']));
        }
        $salida[] = $fila;
    }
    return $salida;
}
