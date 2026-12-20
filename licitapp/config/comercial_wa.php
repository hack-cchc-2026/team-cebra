<?php
/**
 * Flujo comercial por WhatsApp (journey del oferente, incremento 9; migración 050). Lo usa el agente de WhatsApp a
 * través del servicio public/api/v1/agente_wa_comercial.php (token AGENTE_WA_TOKEN). Comparte estados, responsables,
 * tareas y bitácora con el panel: lo que pasa aquí se ve en la web y viceversa.
 *
 * 1. INTERÉS: «vamos por esta» → registrarInteresWa(): deja la licitación en «Interesa» (sin duplicar ni retroceder
 *    estados avanzados; nunca sobre una cerrada) y crea la OFERTA «¿preparo el borrador y te envío el enlace?».
 * 2. PREPARAR Y ENVIAR (con un «sí» explícito, interpretado por el código del agente, nunca por el LLM):
 *    prepararEnvioWa() reutiliza el borrador vigente (sin pisar ediciones) o lo genera, crea un enlace en vivo de solo
 *    lectura con la URL pública HTTPS vigente y devuelve el mensaje; el agente lo envía por el puente y SOLO si el puente
 *    confirma (message_id) llama a confirmarEnvioWa(), que pasa la licitación a «Preparando oferta» y lo registra. Si
 *    falla, falloEnvioWa() la deja como estaba y el reintento reutiliza el mismo borrador, enlace y client_message_id.
 * 3. RESPONSABLE: asignarResponsableWa() asigna a un miembro de la MISMA cuenta (sin adivinar homónimos) y, solo si la
 *    persona lo pidió explícitamente, le avisa por WhatsApp y/o le comparte un enlace PROPIO revocable (destinatario
 *    con número verificado, agente activo y consentimiento vigente). Si solo asigna, se ofrece avisar.
 * Nunca se presenta, aprueba ni envía una oferta al mandante.
 */

require_once __DIR__ . '/agente_wa.php';
require_once __DIR__ . '/decisiones.php';
require_once __DIR__ . '/expediente.php';
require_once __DIR__ . '/ofertas.php';
require_once __DIR__ . '/tareas.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/normalizar.php';
require_once __DIR__ . '/licitaciones_privadas.php';
require_once __DIR__ . '/propuesta_comercial.php';
require_once __DIR__ . '/propuesta_enlaces.php';

/** Una oferta sin respuesta caduca (la conversación siguió o pasó mucho tiempo). */
const ACCION_WA_OFERTA_MINUTOS = 120;
/** Un envío fallido se puede reintentar durante este tiempo. */
const ACCION_WA_REINTENTO_HORAS = 24;
/** Si la persona rechazó la oferta, no se vuelve a ofrecer lo mismo antes de esto (evita preguntas redundantes). */
const ACCION_WA_NO_REOFRECER_HORAS = 24;
const ENLACE_WA_DIAS = 7;

const PREGUNTA_PREPARAR_WA = '¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para revisarlo? Al enviártelo, la licitación pasará a «Preparar oferta».';
const PREGUNTA_ENLACE_WA = '¿Quieres que te envíe el enlace del borrador comercial para revisarlo?';

function comercialWaDisponible(bool $refrescar = false): bool
{
    static $ok = null;
    if ($ok === null || $refrescar) {
        try {
            $ok = (int) getDB()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME IN ('agente_wa_acciones', 'seguimiento_comercial', 'agente_wa_seguimiento_pref', 'agente_wa_seguimiento_avisos')")->fetchColumn() === 4
                && propuestaComercialDisponible() && enlacesPropuestaDisponibles();
        } catch (Throwable) {
            $ok = false;
        }
    }
    return $ok;
}

/** Error de dominio con código y estado HTTP para el servicio: codigo|status|mensaje. */
function errorWa(string $codigo, int $status, string $mensaje): DomainException
{
    return new DomainException($codigo . '|' . $status . '|' . $mensaje);
}

/**
 * La persona que escribe: número activo de la cuenta indicada, cuenta ofertante y consentimiento de WhatsApp vigente.
 * Si $escribe, además debe poder escribir (administrador o superadministrador), como en el resto del agente.
 */
function autorizarComercialWa(int $accountId, string $numero, bool $escribe = true): array
{
    if (!comercialWaDisponible()) {
        throw errorWa('no_disponible', 503, 'El flujo comercial por WhatsApp aún no está activado (falta la migración 050).');
    }
    $r = resolverUsuarioPorWhatsapp($numero);
    if ($accountId <= 0 || $r === null || (int) $r['account_id'] !== $accountId) {
        throw errorWa('usuario_no_coincide', 404, 'No hay un usuario activo con ese número en esta cuenta.');
    }
    if (($r['tipo'] ?? 'ofertante') === 'demandante') {
        throw errorWa('tipo_incorrecto', 403, 'Preparar ofertas es de las cuentas ofertantes.');
    }
    if (!tieneConsentimientoWaVigente($accountId, $numero)) {
        throw errorWa('sin_consentimiento', 403, 'Este número no tiene el consentimiento de WhatsApp vigente: actívalo en el panel (Configuración → Agente de WhatsApp).');
    }
    if ($escribe && ($r['usuario']['rol'] ?? '') !== 'admin' && empty($r['usuario']['es_superadmin'])) {
        throw errorWa('permiso_insuficiente', 403, 'Tu rol es de solo lectura: registrar el interés, preparar la oferta o asignar responsables lo hace un administrador de la cuenta.');
    }
    return $r + ['numero' => $numero];
}

/** Autor para la bitácora: la persona, actuando por medio del agente. */
function autorWa(array $r): array
{
    return ['usuario_id' => (int) $r['usuario']['id'], 'api_key_id' => null, 'origen' => 'claude'];
}

/** Licitación visible para la cuenta (pública o privada propia/invitada) con su decisión y si ya cerró. */
function licitacionWa(int $accountId, string $codigo): array
{
    [$vis, $params] = sqlVisibleLicitaciones($accountId);
    $stmt = getDB()->prepare('SELECT l.id, l.codigo_externo, l.nombre, l.organismo_nombre, l.fecha_cierre, l.monto_estimado, l.moneda, l.estado,
            COALESCE(d.seguimiento, \'nueva\') AS seguimiento, d.responsable_id, u.nombre AS responsable
        FROM licitaciones l LEFT JOIN decisiones d ON d.account_id = ? AND d.licitacion_id = l.id
        LEFT JOIN usuarios u ON u.id = d.responsable_id AND u.account_id = d.account_id
        WHERE l.codigo_externo = ? AND ' . $vis . ' LIMIT 1');
    $stmt->execute(array_merge([$accountId, strtoupper(trim($codigo))], $params));
    $l = $stmt->fetch();
    if (!$l) {
        throw errorWa('no_encontrada', 404, 'No encuentro la licitación ' . trim($codigo) . ' entre las que puedes ver.');
    }
    $l['id'] = (int) $l['id'];
    $l['responsable_id'] = $l['responsable_id'] !== null ? (int) $l['responsable_id'] : null;
    $l['cerrada'] = $l['fecha_cierre'] !== null && strtotime((string) $l['fecha_cierre']) < time();
    return $l;
}

function licitacionWaPorId(int $accountId, int $id): array
{
    $c = getDB()->prepare('SELECT codigo_externo FROM licitaciones WHERE id = ?');
    $c->execute([$id]);
    return licitacionWa($accountId, (string) $c->fetchColumn());
}

/** Nombre de la etapa como se le habla a la persona («Interesado», «Preparar oferta»…). */
function etapaWa(string $s): string
{
    return match ($s) {
        'interesa' => 'Interesado',
        'preparando' => 'Preparar oferta',
        default => SEGUIMIENTO[$s] ?? $s,
    };
}

function fichaWa(array $l): array
{
    return ['codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'], 'organismo' => $l['organismo_nombre'], 'cierre' => $l['fecha_cierre'],
        'seguimiento' => $l['seguimiento'], 'seguimiento_nombre' => SEGUIMIENTO[$l['seguimiento']] ?? $l['seguimiento'], 'responsable' => $l['responsable']];
}

function nombreCortoWa(array $l): string
{
    $n = (string) $l['nombre'];
    $n = $n !== '' && mb_strtoupper($n) === $n ? mb_strtoupper(mb_substr(mb_strtolower($n), 0, 1)) . mb_substr(mb_strtolower($n), 1) : $n;
    return '«' . mb_strimwidth($n, 0, 90, '…') . '» (' . $l['codigo_externo'] . ')';
}

function fechaWa(?string $f, bool $hora = true): string
{
    return $f ? date($hora ? 'd-m-Y H:i' : 'd-m-Y', strtotime($f)) : 'sin fecha';
}

/* ================================================================== acciones (ofertas del agente) */

function tiparAccionWa(array $a): array
{
    foreach (['id', 'account_id', 'usuario_id', 'licitacion_id', 'intentos'] as $k) {
        $a[$k] = (int) $a[$k];
    }
    foreach (['destinatario_id', 'propuesta_id', 'version', 'enlace_id'] as $k) {
        $a[$k] = $a[$k] !== null ? (int) $a[$k] : null;
    }
    $a['datos'] = $a['datos'] ? (json_decode((string) $a['datos'], true) ?: []) : [];
    return $a;
}

function accionWaPorId(int $accountId, int $id): ?array
{
    $s = getDB()->prepare('SELECT * FROM agente_wa_acciones WHERE id = ? AND account_id = ?');
    $s->execute([$id, $accountId]);
    $a = $s->fetch();
    return $a ? tiparAccionWa($a) : null;
}

function guardarDatosAccionWa(int $id, array $datos): void
{
    getDB()->prepare('UPDATE agente_wa_acciones SET datos = ? WHERE id = ?')->execute([json_encode($datos, JSON_UNESCAPED_UNICODE), $id]);
}

/** Marca como expiradas las ofertas vencidas (de cualquier conversación) y los envíos fallidos fuera de plazo. */
function caducarAccionesWa(): void
{
    getDB()->exec("UPDATE agente_wa_acciones SET estado = 'expirada', error = COALESCE(error, 'caducó') WHERE estado IN ('ofrecida','fallida') AND expira_at < NOW()");
    // Un envío que quedó «en curso» más de 10 minutos (el agente se cayó a mitad) se puede reintentar.
    getDB()->exec("UPDATE agente_wa_acciones SET estado = 'fallida', error = 'interrumpido', expira_at = GREATEST(expira_at, NOW() + INTERVAL 1 HOUR)
        WHERE estado = 'en_curso' AND updated_at < NOW() - INTERVAL 10 MINUTE");
}

/**
 * Lo pendiente de ESTA conversación (cuenta + número + persona): la oferta vigente o el envío fallido reintentable.
 * Devuelve la acción más reciente o null.
 */
function accionPendienteWa(int $accountId, string $numero): ?array
{
    if (!comercialWaDisponible()) {
        return null;
    }
    caducarAccionesWa();
    $r = resolverUsuarioPorWhatsapp($numero);
    if ($r === null || (int) $r['account_id'] !== $accountId) {
        return null;
    }
    $s = getDB()->prepare("SELECT * FROM agente_wa_acciones WHERE account_id = ? AND numero = ? AND usuario_id = ?
        AND estado IN ('ofrecida','fallida','en_curso') ORDER BY id DESC LIMIT 1");
    $s->execute([$accountId, $numero, $r['usuario']['id']]);
    $a = $s->fetch();
    return $a ? tiparAccionWa($a) : null;
}

/** La conversación siguió con otro tema: la oferta abierta ya no se responde con un «sí» suelto. */
function expirarOfertasWa(int $accountId, string $numero, ?int $excepto = null): int
{
    if (!comercialWaDisponible()) {
        return 0;
    }
    $s = getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'expirada', error = 'la conversación siguió con otro tema'
        WHERE account_id = ? AND numero = ? AND estado = 'ofrecida'" . ($excepto ? ' AND id <> ?' : ''));
    $s->execute($excepto ? [$accountId, $numero, $excepto] : [$accountId, $numero]);
    return $s->rowCount();
}

/** Crea (o reutiliza, si ya está vigente) una oferta en la conversación. */
function ofrecerAccionWa(array $r, array $l, string $tipo, array $datos = [], ?int $destinatarioId = null, ?string $destinoNumero = null): array
{
    $accountId = (int) $r['account_id'];
    $s = getDB()->prepare("SELECT * FROM agente_wa_acciones WHERE account_id = ? AND numero = ? AND usuario_id = ? AND licitacion_id = ? AND tipo = ?
        AND estado = 'ofrecida' AND expira_at > NOW() ORDER BY id DESC LIMIT 1");
    $s->execute([$accountId, $r['numero'], $r['usuario']['id'], $l['id'], $tipo]);
    if ($a = $s->fetch()) {
        getDB()->prepare('UPDATE agente_wa_acciones SET expira_at = NOW() + INTERVAL ' . ACCION_WA_OFERTA_MINUTOS . ' MINUTE, datos = ? WHERE id = ?')
            ->execute([json_encode($datos, JSON_UNESCAPED_UNICODE), $a['id']]);
        expirarOfertasWa($accountId, $r['numero'], (int) $a['id']);
        return accionWaPorId($accountId, (int) $a['id']);
    }
    // Una sola oferta abierta por conversación: la nueva reemplaza a la anterior (el «sí» es para lo último preguntado).
    expirarOfertasWa($accountId, $r['numero']);
    getDB()->prepare('INSERT INTO agente_wa_acciones (account_id, usuario_id, numero, licitacion_id, tipo, estado, destinatario_id, destino_numero, datos, expira_at)
        VALUES (?,?,?,?,?,\'ofrecida\',?,?,?, NOW() + INTERVAL ' . ACCION_WA_OFERTA_MINUTOS . ' MINUTE)')
        ->execute([$accountId, $r['usuario']['id'], $r['numero'], $l['id'], $tipo, $destinatarioId, $destinoNumero, json_encode($datos, JSON_UNESCAPED_UNICODE)]);
    return accionWaPorId($accountId, (int) getDB()->lastInsertId());
}

/** ¿La persona rechazó hace poco esta misma oferta? (para no volver a preguntarle). */
function rechazadaRecienteWa(int $accountId, int $usuarioId, int $licitacionId, string $tipo): bool
{
    $s = getDB()->prepare("SELECT 1 FROM agente_wa_acciones WHERE account_id = ? AND usuario_id = ? AND licitacion_id = ? AND tipo = ? AND estado = 'rechazada'
        AND updated_at > NOW() - INTERVAL " . ACCION_WA_NO_REOFRECER_HORAS . ' HOUR LIMIT 1');
    $s->execute([$accountId, $usuarioId, $licitacionId, $tipo]);
    return (bool) $s->fetchColumn();
}

/** Toma la acción para ejecutarla (evita dobles ejecuciones concurrentes). Debe ser de esta conversación y persona. */
function tomarAccionWa(array $r, int $accionId, array $tipos): array
{
    caducarAccionesWa();
    $a = accionWaPorId((int) $r['account_id'], $accionId);
    if ($a === null || $a['numero'] !== $r['numero'] || $a['usuario_id'] !== (int) $r['usuario']['id'] || !in_array($a['tipo'], $tipos, true)) {
        throw errorWa('accion_no_encontrada', 404, 'No tengo pendiente esa acción en esta conversación.');
    }
    if ($a['estado'] === 'en_curso') {
        throw errorWa('en_curso', 409, 'Ya lo estoy haciendo; dame un momento.');
    }
    if (!in_array($a['estado'], ['ofrecida', 'fallida'], true)) {
        throw errorWa('accion_cerrada', 409, match ($a['estado']) {
            'completada' => 'Eso ya quedó hecho.',
            'rechazada' => 'Esa propuesta la descartaste.',
            default => 'Esa propuesta caducó: pídemelo de nuevo.',
        });
    }
    $u = getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'en_curso', intentos = intentos + 1, error = NULL WHERE id = ? AND estado IN ('ofrecida','fallida')");
    $u->execute([$a['id']]);
    if ($u->rowCount() !== 1) {
        throw errorWa('en_curso', 409, 'Ya lo estoy haciendo; dame un momento.');
    }
    return accionWaPorId((int) $r['account_id'], $a['id']);
}

/** Deja la acción fallida y reintentable (conserva borrador, enlace y lo ya hecho). */
function marcarFallidaWa(int $accountId, int $id, string $error): void
{
    getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'fallida', error = ?, expira_at = GREATEST(expira_at, NOW() + INTERVAL " . ACCION_WA_REINTENTO_HORAS . ' HOUR)
        WHERE id = ? AND account_id = ?')->execute([mb_substr($error, 0, 500), $id, $accountId]);
}

function rechazarAccionWa(int $accountId, string $numero, int $accionId): array
{
    $r = autorizarComercialWa($accountId, $numero, false);
    $a = accionWaPorId($accountId, $accionId);
    if ($a === null || $a['numero'] !== $numero || $a['usuario_id'] !== (int) $r['usuario']['id'] || !in_array($a['estado'], ['ofrecida', 'fallida'], true)) {
        throw errorWa('accion_no_encontrada', 404, 'No tengo nada pendiente que cancelar.');
    }
    getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'rechazada' WHERE id = ?")->execute([$a['id']]);
    $l = licitacionWaPorId($accountId, $a['licitacion_id']);
    $texto = match ($a['tipo']) {
        'preparar_enviar' => 'Listo, no preparo nada por ahora. ' . nombreCortoWa($l) . ' sigue en «' . etapaWa($l['seguimiento']) . '».',
        default => 'Listo, no le escribo. La asignación queda igual y se ve en el panel.',
    };
    return ['texto' => $texto, 'licitacion' => fichaWa($l)];
}

/* ================================================================== 1. interés */

/**
 * «Vamos por esta»: registra o recupera la licitación como «Interesa» y ofrece preparar el borrador. Nunca retrocede un
 * estado avanzado ni actúa sobre una licitación cerrada. Devuelve el texto a decir y la oferta (o null).
 */
function registrarInteresWa(int $accountId, string $numero, string $codigo): array
{
    $r = autorizarComercialWa($accountId, $numero);
    $l = licitacionWa($accountId, $codigo);
    if ($l['cerrada']) {
        throw errorWa('cerrada', 409, nombreCortoWa($l) . ' ya cerró (' . fechaWa($l['fecha_cierre']) . '): no la registro ni preparo oferta.');
    }
    $antes = $l['seguimiento'];
    $resultado = match ($antes) {
        'nueva' => 'registrada',
        'descartada' => 'reactivada',
        'interesa' => 'ya_estaba',
        'preparando' => 'ya_preparando',
        default => 'avanzada',
    };
    if (in_array($antes, ['nueva', 'descartada'], true)) {
        cambiarEstadoLicitacion($accountId, $l['id'], 'interesa', autorWa($r));
        $l = licitacionWa($accountId, $codigo);
    }
    $texto = match ($resultado) {
        'registrada' => 'Listo: registré ' . nombreCortoWa($l) . ' como «Interesado» en tu seguimiento (ya se ve en el panel).',
        'reactivada' => 'Listo: estaba descartada y la volví a dejar como «Interesado»: ' . nombreCortoWa($l) . '.',
        'ya_estaba' => nombreCortoWa($l) . ' ya estaba como «Interesado» en tu seguimiento; no cambié nada.',
        'ya_preparando' => nombreCortoWa($l) . ' ya está en «Preparando oferta»; la dejo así.',
        default => nombreCortoWa($l) . ' ya está en «' . SEGUIMIENTO[$antes] . '»; no la retrocedo.',
    };
    $oferta = null;
    if ($l['seguimiento'] === 'interesa' || $l['seguimiento'] === 'preparando') {
        $tieneBorrador = ($p = propuestaComercial($accountId, $l['id'])) !== null && $p['version_actual'] > 0;
        $enviadoAntes = enlaceYaEnviadoWa($accountId, (int) $r['usuario']['id'], $l['id']);
        if (!rechazadaRecienteWa($accountId, (int) $r['usuario']['id'], $l['id'], 'preparar_enviar') && !($l['seguimiento'] === 'preparando' && $enviadoAntes)) {
            $a = ofrecerAccionWa($r, $l, 'preparar_enviar', ['tenia_borrador' => $tieneBorrador]);
            $pregunta = $l['seguimiento'] === 'interesa' ? PREGUNTA_PREPARAR_WA : PREGUNTA_ENLACE_WA;
            $oferta = ['accion_id' => $a['id'], 'pregunta' => $pregunta];
        }
    }
    return ['resultado' => $resultado, 'estado_antes' => $antes, 'licitacion' => fichaWa($l), 'texto' => $texto . ($oferta ? ' ' . $oferta['pregunta'] : ''),
        'oferta' => $oferta];
}

function enlaceYaEnviadoWa(int $accountId, int $usuarioId, int $licitacionId): bool
{
    $s = getDB()->prepare("SELECT 1 FROM agente_wa_acciones WHERE account_id = ? AND usuario_id = ? AND licitacion_id = ? AND tipo = 'preparar_enviar' AND estado = 'completada' LIMIT 1");
    $s->execute([$accountId, $usuarioId, $licitacionId]);
    return (bool) $s->fetchColumn();
}

/* ================================================================== 2. preparar y enviar */

/**
 * URL pública HTTPS vigente para el enlace en vivo (la del túnel cuando corre en este Mac). Verifica que responda
 * (una petición sin token debe dar 404): si no, no se crea ni envía nada. Se puede desactivar la verificación de red en
 * tests con ENLACE_WA_VERIFICAR=0.
 */
function urlPublicaVigenteWa(): string
{
    $base = urlPublicaBase();
    if (!preg_match('~^https://[^\s/]+~i', $base)) {
        throw errorWa('sin_url_publica', 503, 'No hay una URL pública HTTPS vigente para el enlace (el túnel no está publicado). No envié nada; inténtalo en un rato.');
    }
    if ((string) env('ENLACE_WA_VERIFICAR', '1') !== '0') {
        $ch = curl_init($base . '/propuesta.php');
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
        curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!in_array($codigo, [200, 404, 410], true)) {
            throw errorWa('sin_url_publica', 503, 'La URL pública del enlace no responde ahora (código ' . $codigo . '). No envié nada; inténtalo en un rato.');
        }
    }
    return $base;
}

/** Borrador vigente con estructura, o uno nuevo si no hay. Nunca pisa una versión editada a mano. */
function borradorParaEnviarWa(int $accountId, array $l, array $autor): array
{
    $p = propuestaComercial($accountId, $l['id']);
    if ($p !== null && $p['version_actual'] > 0) {
        $v = versionComercial($accountId, $p['id'], $p['version_actual']);
        if ($v === null || $v['estructura'] === null) {
            throw errorWa('borrador_editado', 409, 'El borrador vigente de ' . $l['codigo_externo'] . ' se editó a mano como texto y no lo voy a reemplazar. Compártelo desde el panel o genera uno nuevo ahí.');
        }
        return ['propuesta' => $p, 'version' => $v, 'generado' => false];
    }
    $g = generarBorradorComercial($accountId, $l['id'], $autor, 'whatsapp');
    return ['propuesta' => $g['propuesta'], 'version' => $g['version'], 'generado' => true];
}

/**
 * Enlace de la acción: el mismo si ya se creó (reintento) y sigue vigente; si no, uno nuevo ligado a la versión.
 * El token se guarda cifrado en la acción solo para poder reenviar el MISMO enlace.
 */
function enlaceDeAccionWa(int $accountId, array $a, int $propuestaId, int $version, array $autor): array
{
    if ($a['enlace_id'] !== null && $a['enlace_token']) {
        $e = enlacePorId($accountId, $a['enlace_id']);
        $token = descifrarSecreto($a['enlace_token']);
        if ($e !== null && $e['vigente'] && $token !== null && tokenEnlaceValido($token) && hash_equals($e['token_sha256'], hash('sha256', $token))) {
            return ['enlace' => $e, 'url' => urlEnlacePropuesta($token), 'nuevo' => false];
        }
    }
    $n = crearEnlacePropuesta($accountId, $propuestaId, $version, ENLACE_WA_DIAS, $autor + ['origen' => 'claude']);
    getDB()->prepare('UPDATE agente_wa_acciones SET enlace_id = ?, enlace_token = ?, propuesta_id = ?, version = ? WHERE id = ?')
        ->execute([$n['enlace']['id'], cifrarSecreto($n['token']), $propuestaId, $version, $a['id']]);
    return ['enlace' => $n['enlace'], 'url' => $n['url'], 'nuevo' => true];
}

/**
 * Fase 1 del «sí»: prepara borrador y enlace y devuelve el mensaje a enviar por el puente al chat del solicitante.
 * No cambia el estado de la licitación (eso pasa recién en confirmarEnvioWa).
 */
function prepararEnvioWa(int $accountId, string $numero, int $accionId): array
{
    $r = autorizarComercialWa($accountId, $numero);
    $a = tomarAccionWa($r, $accionId, ['preparar_enviar']);
    try {
        $l = licitacionWaPorId($accountId, $a['licitacion_id']);
        if ($l['cerrada']) {
            throw errorWa('cerrada', 409, nombreCortoWa($l) . ' ya cerró: no preparo nada.');
        }
        if (!in_array($l['seguimiento'], ['nueva', 'interesa', 'preparando'], true)) {
            throw errorWa('estado_avanzado', 409, nombreCortoWa($l) . ' está en «' . SEGUIMIENTO[$l['seguimiento']] . '»: no preparo nada.');
        }
        $base = urlPublicaVigenteWa();
        $b = borradorParaEnviarWa($accountId, $l, autorWa($r));
        $en = enlaceDeAccionWa($accountId, $a, $b['propuesta']['id'], (int) $b['version']['version'], autorWa($r));
        if (!str_starts_with($en['url'], $base)) {
            // La URL pública cambió (túnel reiniciado): el enlace guardado apunta a otra base. Se rehace con la vigente.
            revocarEnlacePropuesta($accountId, $en['enlace']['id'], autorWa($r));
            $a = accionWaPorId($accountId, $a['id']);
            $a['enlace_id'] = null;
            $en = enlaceDeAccionWa($accountId, $a, $b['propuesta']['id'], (int) $b['version']['version'], autorWa($r));
        }
        $datos = $a['datos'] + ['generado' => $b['generado']];
        guardarDatosAccionWa($a['id'], $datos);
        $e = $b['version']['estructura'];
        $aprobada = $b['propuesta']['estado'] === 'aprobada' && $b['propuesta']['version_aprobada'] === (int) $b['version']['version'];
        $mensaje = '📄 Borrador de propuesta comercial y costos de ' . nombreCortoWa($l) . ' — versión ' . (int) $b['version']['version']
            . ($aprobada ? ' (aprobada)' : ' (BORRADOR sin aprobar)') . ":\n" . $en['url']
            . "\nSolo lectura, válido hasta " . fechaWa((string) $en['enlace']['expira_at']) . '. Revisa cifras y argumentos: cada dato dice de dónde sale; lo que falta aparece como «Dato faltante».'
            . (!empty($e['demo']) ? ' Ojo: el perfil de la empresa es ficticio, de demostración.' : '')
            . ' Nada se presenta ni se envía al mandante desde aquí.';
        return ['accion_id' => $a['id'], 'destino' => $numero, 'mensaje' => $mensaje,
            // Mismo id en cada reintento con el mismo enlace: el puente no duplica el mensaje si ya lo había enviado.
            'client_message_id' => 'prop-' . $a['id'] . '-' . $en['enlace']['id'],
            'borrador' => ['generado' => $b['generado'], 'version' => (int) $b['version']['version'], 'estado' => $b['propuesta']['estado']],
            'licitacion' => fichaWa($l)];
    } catch (Throwable $e) {
        marcarFallidaWa($accountId, $a['id'], $e instanceof DomainException ? (explode('|', $e->getMessage(), 3)[2] ?? $e->getMessage()) : $e->getMessage());
        throw $e;
    }
}

/** Fase 2: el puente confirmó el envío. Pasa a «Preparando oferta» (si estaba en Interesa), lo registra y lo comunica. */
function confirmarEnvioWa(int $accountId, string $numero, int $accionId, string $mensajeId): array
{
    $r = autorizarComercialWa($accountId, $numero);
    $a = accionWaPorId($accountId, $accionId);
    if ($a === null || $a['numero'] !== $numero || $a['usuario_id'] !== (int) $r['usuario']['id'] || $a['tipo'] !== 'preparar_enviar') {
        throw errorWa('accion_no_encontrada', 404, 'No tengo pendiente esa acción en esta conversación.');
    }
    if (trim($mensajeId) === '') {
        throw errorWa('sin_confirmacion', 400, 'Falta el identificador del mensaje que confirmó el puente.');
    }
    $l = licitacionWaPorId($accountId, $a['licitacion_id']);
    if ($a['estado'] === 'completada') {
        return ['texto' => 'Ya te había enviado el enlace de ' . nombreCortoWa($l) . '. Está en «' . SEGUIMIENTO[$l['seguimiento']] . '».', 'licitacion' => fichaWa($l), 'repetido' => true];
    }
    if ($a['estado'] !== 'en_curso') {
        throw errorWa('accion_cerrada', 409, 'Esa acción no estaba en curso.');
    }
    $antes = $l['seguimiento'];
    getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'completada', mensaje_id = ?, enviado_at = NOW(), error = NULL WHERE id = ? AND estado = 'en_curso'")
        ->execute([mb_substr($mensajeId, 0, 120), $a['id']]);
    $autor = autorWa($r);
    registrarActividad($accountId, cuentaDeLicitacion($accountId, $l['id'])['id'] ?? null, 'enlace', $a['enlace_id'], 'enviado_wa', $autor, null, null,
        'v' . $a['version'] . ' por WhatsApp', $l['id']);
    $cambio = false;
    if (in_array($antes, ['nueva', 'interesa'], true)) {
        cambiarEstadoLicitacion($accountId, $l['id'], 'preparando', $autor);
        $cambio = true;
        $l = licitacionWaPorId($accountId, $l['id']);
    }
    $texto = 'Te envié el enlace del borrador de ' . nombreCortoWa($l) . '.'
        . ($cambio ? ' La licitación pasó a «Preparar oferta» (ya se ve así en el panel).' : ' Sigue en «' . SEGUIMIENTO[$l['seguimiento']] . '».')
        . ' El borrador está sin aprobar: revísalo y apruébalo en el panel cuando esté listo.';
    return ['texto' => $texto, 'cambio_estado' => $cambio, 'estado_antes' => $antes, 'licitacion' => fichaWa($l), 'repetido' => false];
}

/** El puente rechazó o no confirmó el envío: queda reintentable, sin cambiar el estado ni anunciar éxito. */
function falloEnvioWa(int $accountId, string $numero, int $accionId, string $error): array
{
    $r = autorizarComercialWa($accountId, $numero, false);
    $a = accionWaPorId($accountId, $accionId);
    if ($a === null || $a['numero'] !== $numero || $a['usuario_id'] !== (int) $r['usuario']['id']) {
        throw errorWa('accion_no_encontrada', 404, 'No tengo pendiente esa acción en esta conversación.');
    }
    if ($a['estado'] === 'en_curso') {
        marcarFallidaWa($accountId, $a['id'], 'envío: ' . $error);
    }
    $l = licitacionWaPorId($accountId, $a['licitacion_id']);
    $texto = $a['tipo'] === 'preparar_enviar'
        ? 'No pude enviarte el enlace por WhatsApp (el envío falló). ' . nombreCortoWa($l) . ' sigue en «' . etapaWa($l['seguimiento']) . '» y el borrador quedó guardado. Responde «reintentar» para volver a intentarlo.'
        : textoAvisoWa(accionWaPorId($accountId, $a['id']), $l, false);
    return ['texto' => $texto, 'licitacion' => fichaWa($l)];
}

/* ================================================================== 3. responsable */

/** Miembros activos de la cuenta cuyo nombre contiene TODAS las palabras buscadas. Sin coincidencias aproximadas. */
function miembrosCoincidentesWa(int $accountId, string $persona): array
{
    $q = array_values(array_filter(explode(' ', normalizarTexto($persona)), static fn (string $p): bool => mb_strlen($p) >= 2));
    if (!$q) {
        return [];
    }
    $s = getDB()->prepare('SELECT id, nombre, email, rol, whatsapp_phone, whatsapp_activo FROM usuarios WHERE account_id = ? AND activo = 1 ORDER BY nombre');
    $s->execute([$accountId]);
    $r = [];
    foreach ($s->fetchAll() as $u) {
        $palabras = explode(' ', normalizarTexto((string) $u['nombre']));
        if (count(array_intersect($q, $palabras)) === count($q)) {
            $r[] = $u;
        }
    }
    return $r;
}

/** ¿Se le puede escribir por WhatsApp a este miembro? (número propio, agente activo y consentimiento vigente). */
function contactableWa(int $accountId, array $u): array
{
    $numero = normalizarWhatsapp($u['whatsapp_phone'] ?? null);
    if ($numero === null) {
        return [false, 'no tiene un número de WhatsApp registrado en Licitapp (lo agrega en su perfil o un administrador en Equipo)'];
    }
    if ((int) ($u['whatsapp_activo'] ?? 0) !== 1) {
        return [false, 'tiene el agente de WhatsApp desactivado (se activa en Configuración → Agente de WhatsApp)'];
    }
    if (!tieneConsentimientoWaVigente($accountId, $numero)) {
        return [false, 'no ha dado su consentimiento para recibir mensajes por WhatsApp (debe aceptarlo desde su cuenta)'];
    }
    return [true, $numero];
}

/**
 * Asigna (o reasigna) el responsable. $pedido: avisar (bool), compartir (bool), ya verificados contra lo que la persona
 * escribió. Si pidió avisar/compartir, devuelve los mensajes a enviar; si no, ofrece hacerlo en una sola pregunta.
 */
function asignarResponsableWa(int $accountId, string $numero, string $codigo, string $persona, array $pedido): array
{
    $r = autorizarComercialWa($accountId, $numero);
    $l = licitacionWa($accountId, $codigo);
    if ($l['cerrada']) {
        throw errorWa('cerrada', 409, nombreCortoWa($l) . ' ya cerró: no le asigno responsable.');
    }
    $cands = miembrosCoincidentesWa($accountId, $persona);
    if (count($cands) === 0) {
        throw errorWa('persona_no_encontrada', 404, 'No encuentro a «' . trim($persona) . '» entre los miembros activos de tu cuenta. Dime su nombre completo como aparece en el panel.');
    }
    if (count($cands) > 1) {
        return ['resultado' => 'ambiguo', 'candidatos' => array_map(static fn (array $u): string => $u['nombre'], $cands),
            'texto' => 'Hay ' . count($cands) . ' personas que coinciden con «' . trim($persona) . '»: ' . implode(', ', array_map(static fn (array $u): string => $u['nombre'], $cands))
                . '. ¿A cuál se la asigno? Dime el nombre completo.', 'licitacion' => fichaWa($l)];
    }
    $dest = $cands[0];
    $destId = (int) $dest['id'];
    $autor = autorWa($r);
    $antesId = $l['responsable_id'];
    if (!empty($pedido['solo_responsable']) && $antesId !== $destId) {
        // «Mándale el borrador a Ana» sin pedir asignarla: no se cambia el responsable por inferencia.
        throw errorWa('no_es_responsable', 409, $dest['nombre'] . ' no es responsable de ' . nombreCortoWa($l) . ($l['responsable'] ? ' (lo es ' . $l['responsable'] . ')' : '')
            . '. Si quieres, dime «asígnasela a ' . $dest['nombre'] . '» y le aviso.');
    }
    if ($antesId !== $destId) {
        guardarDecision($accountId, $l['id'], (int) $r['usuario']['id'], ['responsable_id' => $destId]);
        registrarActividad($accountId, cuentaDeLicitacion($accountId, $l['id'])['id'] ?? null, 'licitacion', $l['id'], 'responsable', $autor, 'responsable_id',
            $l['responsable'] ?? 'sin responsable', $dest['nombre'], $l['id']);
        // Las tareas de seguimiento pendientes de esa licitación pasan a la nueva persona.
        getDB()->prepare("UPDATE tareas SET responsable_id = ? WHERE account_id = ? AND licitacion_id = ? AND estado = 'pendiente' AND tipo = 'seguimiento' AND idempotencia LIKE 'seg-%'")
            ->execute([$destId, $accountId, $l['id']]);
        $l = licitacionWa($accountId, $codigo);
    }
    $asignacion = match (true) {
        $antesId === $destId => $dest['nombre'] . ' ya era responsable de ' . nombreCortoWa($l) . '.',
        $antesId !== null => 'Listo: reasigné ' . nombreCortoWa($l) . ' a ' . $dest['nombre'] . '; ya se ve en el panel.',
        default => 'Listo: ' . $dest['nombre'] . ' quedó como responsable de ' . nombreCortoWa($l) . '; ya se ve en el panel.',
    };
    $esUnoMismo = $destId === (int) $r['usuario']['id'];
    [$puede, $numeroDest] = contactableWa($accountId, $dest);
    $mensajePedido = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) ($pedido['mensaje'] ?? '')), 0, 300));
    $avisar = !empty($pedido['avisar']) || $mensajePedido !== '';
    $compartir = !empty($pedido['compartir']);
    $base = ['resultado' => $antesId === $destId ? 'ya_asignado' : 'asignado', 'responsable' => $dest['nombre'], 'licitacion' => fichaWa($l)];
    if ($esUnoMismo) {
        return $base + ['texto' => $asignacion . ($avisar || $compartir ? ' Como eres tú, no te mando aviso aparte.' : ''), 'envio' => null, 'oferta' => null];
    }
    if (!$avisar && !$compartir) {
        if (!$puede) {
            return $base + ['texto' => $asignacion . ' No puedo avisarle por WhatsApp porque ' . $dest['nombre'] . ' ' . $numeroDest . '.', 'envio' => null, 'oferta' => null];
        }
        $a = ofrecerAccionWa($r, $l, 'avisar_responsable', ['avisar' => true, 'compartir' => true], $destId, $numeroDest);
        $pregunta = '¿Quieres que le avise a ' . $dest['nombre'] . ' por WhatsApp y le comparta el enlace del borrador? (Responde «sí», «solo avísale» o «no».)';
        return $base + ['texto' => $asignacion . ' ' . $pregunta, 'envio' => null, 'oferta' => ['accion_id' => $a['id'], 'pregunta' => $pregunta]];
    }
    if (!$puede) {
        return $base + ['texto' => $asignacion . ' Pero no le pude avisar ni mandarle el enlace porque ' . $dest['nombre'] . ' ' . $numeroDest . '. No le envié nada; la asignación sí quedó hecha.', 'envio' => null, 'oferta' => null];
    }
    // Instrucción explícita: se ejecuta ya (acción en curso directa, sin oferta intermedia).
    expirarOfertasWa($accountId, $numero);
    getDB()->prepare("INSERT INTO agente_wa_acciones (account_id, usuario_id, numero, licitacion_id, tipo, estado, destinatario_id, destino_numero, datos, intentos, expira_at)
        VALUES (?,?,?,?, 'avisar_responsable', 'en_curso', ?,?,?, 1, NOW() + INTERVAL " . ACCION_WA_REINTENTO_HORAS . ' HOUR)')
        ->execute([$accountId, $r['usuario']['id'], $numero, $l['id'], $destId, $numeroDest, json_encode(['avisar' => $avisar, 'compartir' => $compartir, 'mensaje' => $mensajePedido], JSON_UNESCAPED_UNICODE)]);
    $a = accionWaPorId($accountId, (int) getDB()->lastInsertId());
    $m = mensajeAvisoWa($r, $a, $l, $dest);
    $m['texto'] = $m['texto'] !== null ? $asignacion . ' ' . $m['texto'] : null;
    return $base + ['texto_asignacion' => $asignacion] + $m;
}

/** Responde a la oferta «¿le aviso y le comparto?»: modo 'todo' (sí) o 'solo_aviso'. Devuelve el mensaje a enviar. */
function ejecutarAvisoWa(int $accountId, string $numero, int $accionId, string $modo): array
{
    $r = autorizarComercialWa($accountId, $numero);
    $a = tomarAccionWa($r, $accionId, ['avisar_responsable']);
    try {
        $l = licitacionWaPorId($accountId, $a['licitacion_id']);
        if ($a['estado'] === 'en_curso' && $a['intentos'] === 1 && !isset($a['datos']['partes'])) {
            $a['datos'] = ['avisar' => true, 'compartir' => $modo !== 'solo_aviso'];
            guardarDatosAccionWa($a['id'], $a['datos']);
        }
        $s = getDB()->prepare('SELECT id, nombre, whatsapp_phone, whatsapp_activo FROM usuarios WHERE id = ? AND account_id = ? AND activo = 1');
        $s->execute([$a['destinatario_id'], $accountId]);
        $dest = $s->fetch() ?: throw errorWa('persona_no_encontrada', 404, 'La persona ya no está activa en tu cuenta: no le envío nada.');
        [$puede, $numeroDest] = contactableWa($accountId, $dest);
        if (!$puede) {
            throw errorWa('no_contactable', 409, 'No le puedo escribir a ' . $dest['nombre'] . ' por WhatsApp: ' . $numeroDest . '.');
        }
        return mensajeAvisoWa($r, $a, $l, $dest);
    } catch (Throwable $e) {
        marcarFallidaWa($accountId, $a['id'], $e instanceof DomainException ? (explode('|', $e->getMessage(), 3)[2] ?? '') : $e->getMessage());
        throw $e;
    }
}

/**
 * Arma el mensaje para el responsable con lo pedido (aviso y/o enlace propio). Si se pidió compartir y no hay borrador,
 * el aviso sale igual y el enlace queda pendiente (no se genera un borrador sin la decisión de la persona).
 */
function mensajeAvisoWa(array $r, array $a, array $l, array $dest): array
{
    $accountId = (int) $r['account_id'];
    $datos = $a['datos'];
    $partes = $datos['partes'] ?? [];
    $quien = $r['usuario']['nombre'];
    $lineas = [];
    if (!empty($datos['avisar'])) {
        $lineas[] = '👋 Hola ' . explode(' ', (string) $dest['nombre'])[0] . ': ' . $quien . ' te asignó como responsable de ' . nombreCortoWa($l)
            . ', cierre ' . fechaWa($l['fecha_cierre']) . '. Estado: «' . SEGUIMIENTO[$l['seguimiento']] . '». La ves en Licitapp → Seguimiento.'
            . (trim((string) ($datos['mensaje'] ?? '')) !== '' ? "\n💬 Mensaje de " . $quien . ': «' . trim((string) $datos['mensaje']) . '»' : '');
        $partes['aviso'] = 'por_enviar';
    }
    if (!empty($datos['compartir'])) {
        $p = propuestaComercial($accountId, $l['id']);
        $v = $p && $p['version_actual'] > 0 ? versionComercial($accountId, $p['id'], $p['version_actual']) : null;
        if ($v === null || $v['estructura'] === null) {
            $partes['enlace'] = 'pendiente_borrador';
        } else {
            $base = urlPublicaVigenteWa();
            $en = enlaceDeAccionWa($accountId, $a, $p['id'], (int) $v['version'], autorWa($r));
            if (!str_starts_with($en['url'], $base)) {
                revocarEnlacePropuesta($accountId, $en['enlace']['id'], autorWa($r));
                $a2 = accionWaPorId($accountId, $a['id']);
                $a2['enlace_id'] = null;
                $en = enlaceDeAccionWa($accountId, $a2, $p['id'], (int) $v['version'], autorWa($r));
            }
            $lineas[] = '📄 ' . (empty($datos['avisar']) ? $quien . ' te comparte el ' : 'Te comparte el ') . 'borrador de propuesta comercial (v' . (int) $v['version']
                . ', sin aprobar, solo lectura, válido hasta ' . fechaWa((string) $en['enlace']['expira_at']) . "):\n" . $en['url'];
            $partes['enlace'] = 'por_enviar';
            $a = accionWaPorId($accountId, $a['id']);
        }
    }
    $datos['partes'] = $partes;
    guardarDatosAccionWa($a['id'], $datos);
    if (!$lineas) {
        // Solo se pidió el enlace y no hay borrador: nada que enviar; la asignación ya quedó.
        getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'completada' WHERE id = ?")->execute([$a['id']]);
        return ['envio' => null, 'oferta' => null, 'texto' => textoAvisoWa(accionWaPorId($accountId, $a['id']), $l, true)];
    }
    return ['envio' => ['accion_id' => $a['id'], 'destino' => normalizarWhatsapp($dest['whatsapp_phone']), 'mensaje' => implode("\n\n", $lineas),
        'client_message_id' => 'resp-' . $a['id'] . '-' . ($a['enlace_id'] ?? 0) . '-' . substr(hash('sha256', implode('|', array_keys(array_filter($partes, static fn ($x) => $x === 'por_enviar')))), 0, 8),
        'destinatario' => $dest['nombre']], 'oferta' => null, 'texto' => null];
}

/** Texto para quien pidió el aviso, según cómo terminó cada parte. */
function textoAvisoWa(array $a, array $l, bool $ok): string
{
    $s = getDB()->prepare('SELECT nombre FROM usuarios WHERE id = ?');
    $s->execute([$a['destinatario_id']]);
    $nombre = (string) $s->fetchColumn();
    $p = $a['datos']['partes'] ?? [];
    $hecho = [];
    if (($p['aviso'] ?? '') === 'enviado') {
        $hecho[] = 'le avisé a ' . $nombre;
    }
    if (($p['enlace'] ?? '') === 'enviado') {
        $hecho[] = 'le compartí su propio enlace del borrador (revocable desde el panel)';
    }
    $t = $hecho ? ucfirst(implode(' y ', $hecho)) . ' por WhatsApp.' : '';
    if (($p['enlace'] ?? '') === 'pendiente_borrador') {
        $t .= ' Aún no hay borrador de ' . $l['codigo_externo'] . ', así que no le envié enlace; cuando lo prepares, pídeme «mándale el borrador a ' . $nombre . '».';
    }
    if (!$ok) {
        $t = 'No pude enviarle el mensaje a ' . $nombre . ' (el envío falló). La asignación quedó hecha. Responde «reintentar» para volver a intentarlo.';
    }
    return trim($t);
}

function confirmarAvisoWa(int $accountId, string $numero, int $accionId, string $mensajeId): array
{
    $r = autorizarComercialWa($accountId, $numero, false);
    $a = accionWaPorId($accountId, $accionId);
    if ($a === null || $a['numero'] !== $numero || $a['usuario_id'] !== (int) $r['usuario']['id'] || $a['tipo'] !== 'avisar_responsable') {
        throw errorWa('accion_no_encontrada', 404, 'No tengo pendiente esa acción en esta conversación.');
    }
    $l = licitacionWaPorId($accountId, $a['licitacion_id']);
    if ($a['estado'] === 'completada') {
        return ['texto' => textoAvisoWa($a, $l, true), 'repetido' => true];
    }
    $datos = $a['datos'];
    foreach ($datos['partes'] ?? [] as $k => $v) {
        if ($v === 'por_enviar') {
            $datos['partes'][$k] = 'enviado';
        }
    }
    getDB()->prepare("UPDATE agente_wa_acciones SET estado = 'completada', mensaje_id = ?, enviado_at = NOW(), datos = ?, error = NULL WHERE id = ?")
        ->execute([mb_substr($mensajeId, 0, 120), json_encode($datos, JSON_UNESCAPED_UNICODE), $a['id']]);
    $a = accionWaPorId($accountId, $a['id']);
    registrarActividad($accountId, cuentaDeLicitacion($accountId, $l['id'])['id'] ?? null, 'licitacion', $l['id'], 'aviso_wa', autorWa($r), null, null,
        implode(' y ', array_keys(array_filter($datos['partes'] ?? [], static fn ($x) => $x === 'enviado'))) . ' a ' . valorNombreUsuarioWa((int) $a['destinatario_id']), $l['id']);
    return ['texto' => textoAvisoWa($a, $l, true), 'repetido' => false];
}

/** Reintento de un envío fallido de esta conversación (mismo borrador, mismo enlace, mismo client_message_id). */
function reintentarAccionWa(int $accountId, string $numero, int $accionId): array
{
    $a = accionWaPorId($accountId, $accionId);
    if ($a === null) {
        throw errorWa('accion_no_encontrada', 404, 'No tengo nada pendiente que reintentar.');
    }
    return $a['tipo'] === 'preparar_enviar' ? ['tipo' => 'preparar_enviar'] + prepararEnvioWa($accountId, $numero, $accionId)
        : ['tipo' => 'avisar_responsable'] + ejecutarAvisoWa($accountId, $numero, $accionId, ($a['datos']['compartir'] ?? true) ? 'todo' : 'solo_aviso');
}

/* ================================================================== 4. seguimiento comercial */

/** Próximas acciones posibles: peso base de prioridad, texto del paso y por qué importa. La primera que aplica manda. */
const PASOS_SEGUIMIENTO = [
    'analizar_bases' => [40, 'Analizar las bases (requisitos, criterios y fechas)', 'sin bases analizadas no se sabe qué piden'],
    'excluyente' => [50, 'Resolver los requisitos excluyentes pendientes', 'un excluyente sin cumplir deja la oferta fuera'],
    'tarea_atrasada' => [45, 'Ponerse al día con las tareas atrasadas', 'hay compromisos vencidos'],
    'sin_responsable' => [35, 'Asignar un responsable', 'nadie la tiene a cargo'],
    'borrador' => [35, 'Preparar el borrador comercial y de costos', 'aún no hay propuesta comercial'],
    'revisar_borrador' => [30, 'Revisar y aprobar el borrador comercial', 'el borrador sigue sin aprobar'],
    'monto' => [25, 'Definir el monto de la oferta', 'no hay monto de oferta registrado'],
    'riesgos' => [20, 'Revisar los riesgos altos pendientes', 'hay riesgos altos sin resolver'],
    'presentar' => [30, 'Presentar la oferta en Mercado Público antes del cierre (lo hace una persona)', 'todo lo demás está listo'],
];

/** Licitaciones en curso (Interesa / Preparando, abiertas) de la cuenta, con todas las señales para priorizar. */
function evaluarSeguimientoWa(int $accountId, ?int $usuarioId = null): array
{
    $s = getDB()->prepare("SELECT l.id, l.codigo_externo, l.nombre, l.organismo_nombre, l.fecha_cierre, d.seguimiento, d.responsable_id, u.nombre AS responsable,
            o.score, o.faltantes, od.monto_oferta
        FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id
        LEFT JOIN usuarios u ON u.id = d.responsable_id AND u.account_id = d.account_id
        LEFT JOIN oportunidades o ON o.account_id = d.account_id AND o.licitacion_id = d.licitacion_id
        LEFT JOIN oferta_datos od ON od.account_id = d.account_id AND od.licitacion_id = d.licitacion_id
        WHERE d.account_id = ? AND d.seguimiento IN ('interesa','preparando') AND (l.fecha_cierre IS NULL OR l.fecha_cierre > NOW())"
        . ($usuarioId ? ' AND (d.responsable_id = ? OR d.responsable_id IS NULL)' : ''));
    $s->execute($usuarioId ? [$accountId, $usuarioId] : [$accountId]);
    $r = [];
    foreach ($s->fetchAll() as $f) {
        $r[] = senalesSeguimientoWa($accountId, $f);
    }
    usort($r, static fn (array $a, array $b): int => [$b['prioridad'], $a['horas'] ?? PHP_INT_MAX] <=> [$a['prioridad'], $b['horas'] ?? PHP_INT_MAX]);
    return $r;
}

function senalesSeguimientoWa(int $accountId, array $f): array
{
    $id = (int) $f['id'];
    $items = itemsOferta($accountId, $id);
    $res = resumenOferta($items);
    $t = getDB()->prepare("SELECT id, titulo, fecha, tipo FROM tareas WHERE account_id = ? AND licitacion_id = ? AND estado = 'pendiente' ORDER BY fecha IS NULL, fecha");
    $t->execute([$accountId, $id]);
    $tareas = $t->fetchAll();
    $hoy = date('Y-m-d');
    // Las tareas de seguimiento que crea este mismo flujo no cuentan como «atrasadas» (serían su propia causa).
    $atrasadas = array_values(array_filter($tareas, static fn (array $x): bool => $x['fecha'] !== null && $x['fecha'] < $hoy && $x['tipo'] !== 'seguimiento'));
    $p = propuestaComercial($accountId, $id);
    $tieneBorrador = $p !== null && $p['version_actual'] > 0;
    $aprobado = $tieneBorrador && $p['estado'] === 'aprobada';
    $horas = $f['fecha_cierre'] ? (int) floor((strtotime((string) $f['fecha_cierre']) - time()) / 3600) : null;
    $clave = match (true) {
        $res['requisitos'] + $res['criterios'] === 0 => 'analizar_bases',
        $res['excluyentes_pendientes'] > 0 => 'excluyente',
        count($atrasadas) > 0 => 'tarea_atrasada',
        $f['responsable_id'] === null => 'sin_responsable',
        !$tieneBorrador => 'borrador',
        !$aprobado => 'revisar_borrador',
        $f['monto_oferta'] === null => 'monto',
        $res['riesgos_altos'] > 0 => 'riesgos',
        default => 'presentar',
    };
    [$peso, $accion, $motivo] = PASOS_SEGUIMIENTO[$clave];
    $accion = match ($clave) {
        'excluyente' => 'Resolver ' . $res['excluyentes_pendientes'] . ' requisito' . ($res['excluyentes_pendientes'] === 1 ? '' : 's') . ' excluyente' . ($res['excluyentes_pendientes'] === 1 ? '' : 's') . ' pendiente' . ($res['excluyentes_pendientes'] === 1 ? '' : 's'),
        'tarea_atrasada' => 'Ponerse al día: «' . mb_strimwidth((string) $atrasadas[0]['titulo'], 0, 80, '…') . '»' . (count($atrasadas) > 1 ? ' y ' . (count($atrasadas) - 1) . ' más' : ''),
        'revisar_borrador' => 'Revisar y aprobar el borrador comercial (v' . $p['version_actual'] . ')',
        'riesgos' => 'Revisar ' . $res['riesgos_altos'] . ' riesgo' . ($res['riesgos_altos'] === 1 ? '' : 's') . ' alto' . ($res['riesgos_altos'] === 1 ? '' : 's') . ' pendiente' . ($res['riesgos_altos'] === 1 ? '' : 's'),
        default => $accion,
    };
    $urgencia = $horas === null ? 0 : ($horas <= 48 ? 40 : ($horas <= 120 ? 20 : ($horas <= 240 ? 5 : 0)));
    $score = $f['score'] !== null ? (int) $f['score'] : null;
    $prioridad = $peso + $urgencia + (int) round(($score ?? 0) / 10);
    $porque = [];
    if ($horas !== null) {
        $porque[] = 'cierra ' . ($horas < 24 ? 'en ' . max(1, $horas) . ' h' : 'en ' . (int) ceil($horas / 24) . ' días') . ' (' . fechaWa((string) $f['fecha_cierre']) . ')';
    }
    $porque[] = $motivo;
    if ($score !== null) {
        $porque[] = 'ajuste al perfil ' . $score . '/100';
    }
    // Fecha de la próxima acción: mañana si es urgente, en 3 días si no, y nunca después de la víspera del cierre.
    $fecha = date('Y-m-d', strtotime($urgencia >= 20 ? '+1 day' : '+3 days'));
    if ($f['fecha_cierre']) {
        $fecha = max($hoy, min($fecha, date('Y-m-d', strtotime((string) $f['fecha_cierre'] . ' -1 day'))));
    }
    return ['licitacion_id' => $id, 'codigo' => $f['codigo_externo'], 'nombre' => $f['nombre'], 'organismo' => $f['organismo_nombre'], 'cierre' => $f['fecha_cierre'],
        'horas' => $horas, 'seguimiento' => $f['seguimiento'], 'seguimiento_nombre' => SEGUIMIENTO[$f['seguimiento']], 'responsable_id' => $f['responsable_id'] !== null ? (int) $f['responsable_id'] : null,
        'responsable' => $f['responsable'], 'afinidad' => $score, 'clave' => $clave, 'proxima_accion' => $accion, 'proxima_fecha' => $fecha, 'prioridad' => $prioridad,
        'porque' => implode('; ', $porque), 'excluyentes_pendientes' => $res['excluyentes_pendientes'], 'riesgos_altos' => $res['riesgos_altos'],
        'tareas_pendientes' => count($tareas), 'tareas_atrasadas' => array_map(static fn (array $x): int => (int) $x['id'], $atrasadas),
        'borrador' => $tieneBorrador ? ($aprobado ? 'aprobado' : 'sin aprobar') : 'no hay'];
}

/**
 * Registra la próxima acción de cada licitación en seguimiento_comercial y mantiene UNA tarea de seguimiento pendiente
 * por licitación (tipo «seguimiento», la ve el panel en Tareas). $crear: si no existe, se crea (cuando la persona pidió
 * el seguimiento); si es false, solo se mantienen las que ya existen (el agente en segundo plano no crea tareas solo).
 * Si el paso cambió (hubo avance), la tarea anterior se cierra como hecha y nace la del paso nuevo; si se acercó el
 * cierre, se adelanta la fecha; si la licitación cerró o avanzó, la tarea se cancela. Nunca reabre una tarea que la
 * persona cerró para el mismo paso.
 */
function aplicarSeguimientoWa(int $accountId, array $items, bool $crear, array $autor, bool $completo = true): array
{
    $db = getDB();
    $hechos = ['creadas' => 0, 'cerradas' => 0, 'reprogramadas' => 0, 'canceladas' => 0];
    $sistema = ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'sistema'];
    $vigentes = [];
    foreach ($items as $it) {
        $lic = $it['licitacion_id'];
        $vigentes[] = $lic;
        $idem = 'seg-' . $lic . '-' . $it['clave'];
        $q = $db->prepare("SELECT id, idempotencia, fecha FROM tareas WHERE account_id = ? AND licitacion_id = ? AND tipo = 'seguimiento' AND estado = 'pendiente' AND idempotencia LIKE 'seg-%'");
        $q->execute([$accountId, $lic]);
        $pendientes = $q->fetchAll();
        $tareaId = null;
        foreach ($pendientes as $p) {
            if ($p['idempotencia'] === $idem) {
                $tareaId = (int) $p['id'];
                if ($p['fecha'] === null || $it['proxima_fecha'] < $p['fecha']) {
                    actualizarTarea($accountId, $tareaId, ['fecha' => $it['proxima_fecha']], $sistema);
                    $hechos['reprogramadas']++;
                }
            } else {
                actualizarTarea($accountId, (int) $p['id'], ['estado' => 'hecha', 'resultado' => 'Avanzó; ahora toca: ' . $it['proxima_accion']], $sistema);
                $hechos['cerradas']++;
            }
        }
        if ($tareaId === null && ($crear || $pendientes)) {
            $t = crearTarea($accountId, ['titulo' => mb_strimwidth($it['proxima_accion'] . ' — ' . $it['codigo'], 0, 200, '…'),
                'detalle' => mb_strimwidth('Seguimiento comercial: ' . $it['porque'] . '.', 0, 1000, '…'), 'fecha' => $it['proxima_fecha'],
                'responsable_id' => $it['responsable_id'], 'licitacion_id' => $lic, 'tipo' => 'seguimiento', 'idempotencia' => $idem], $autor);
            if (empty($t['repetida'])) {
                $hechos['creadas']++;
                $tareaId = (int) $t['id'];
            }
        }
        $db->prepare('INSERT INTO seguimiento_comercial (account_id, licitacion_id, prioridad, motivo, proxima_clave, proxima_accion, proxima_fecha, tarea_id)
            VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE prioridad = VALUES(prioridad), motivo = VALUES(motivo), proxima_clave = VALUES(proxima_clave),
            proxima_accion = VALUES(proxima_accion), proxima_fecha = VALUES(proxima_fecha), tarea_id = COALESCE(VALUES(tarea_id), tarea_id)')
            ->execute([$accountId, $lic, $it['prioridad'], mb_substr($it['porque'], 0, 500), $it['clave'], mb_substr($it['proxima_accion'], 0, 200), $it['proxima_fecha'], $tareaId]);
    }
    if (!$completo) {
        return $hechos;
    }
    // Licitaciones que salieron del seguimiento (cerraron, se presentaron, se descartaron): su tarea ya no corre.
    $q = $db->prepare("SELECT t.id, t.licitacion_id, COALESCE(d.seguimiento, 'nueva') AS seguimiento FROM tareas t LEFT JOIN decisiones d ON d.account_id = t.account_id AND d.licitacion_id = t.licitacion_id
        WHERE t.account_id = ? AND t.tipo = 'seguimiento' AND t.estado = 'pendiente' AND t.idempotencia LIKE 'seg-%'");
    $q->execute([$accountId]);
    foreach ($q->fetchAll() as $t) {
        if (!in_array((int) $t['licitacion_id'], $vigentes, true)) {
            actualizarTarea($accountId, (int) $t['id'], ['estado' => 'cancelada', 'resultado' => 'La licitación ya no está en preparación (' . (SEGUIMIENTO[$t['seguimiento']] ?? $t['seguimiento']) . ' o cerrada).'], $sistema);
            $hechos['canceladas']++;
        }
    }
    return $hechos;
}

function textoSeguimientoWa(array $items, int $max = 5): string
{
    $lineas = [];
    foreach (array_slice($items, 0, $max) as $i => $it) {
        $lineas[] = ($i + 1) . '. ' . nombreCortoWa(['nombre' => $it['nombre'], 'codigo_externo' => $it['codigo']]) . ' — ' . $it['seguimiento_nombre']
            . ($it['responsable'] ? ', a cargo de ' . $it['responsable'] : ', sin responsable') . ".\n   Próximo paso: " . $it['proxima_accion']
            . ' (para el ' . fechaWa($it['proxima_fecha'], false) . ").\n   Por qué: " . $it['porque'] . '.';
    }
    return implode("\n", $lineas);
}

/** «¿Cómo vamos con las licitaciones?»: prioriza, explica y (si $aplicar y puede escribir) registra próximas acciones. */
function seguimientoComercialWa(int $accountId, string $numero, bool $aplicar, ?string $codigo = null, bool $soloMias = false): array
{
    $r = autorizarComercialWa($accountId, $numero, false);
    $puede = ($r['usuario']['rol'] ?? '') === 'admin' || !empty($r['usuario']['es_superadmin']);
    $items = evaluarSeguimientoWa($accountId, $soloMias ? (int) $r['usuario']['id'] : null);
    if ($codigo !== null && trim($codigo) !== '') {
        $l = licitacionWa($accountId, $codigo);
        if ($l['cerrada']) {
            return ['items' => [], 'aplicado' => null, 'texto' => nombreCortoWa($l) . ' ya cerró (' . fechaWa($l['fecha_cierre']) . '): no le hago seguimiento.'];
        }
        $items = array_values(array_filter($items, static fn (array $it): bool => $it['licitacion_id'] === $l['id']));
        if (!$items) {
            return ['items' => [], 'aplicado' => null, 'texto' => nombreCortoWa($l) . ' está en «' . SEGUIMIENTO[$l['seguimiento']] . '»: el seguimiento comercial es para las que están en Interesa o Preparando oferta.'];
        }
    }
    if (!$items) {
        return ['items' => [], 'aplicado' => null, 'texto' => 'No tienes licitaciones abiertas en «Interesa» ni en «Preparando oferta». Cuando te interese una, dime «vamos por esta».'];
    }
    $aplicado = null;
    if ($aplicar && $puede) {
        // Crea/actualiza las pedidas y después mantiene todas las de la cuenta (cierra las que salieron del seguimiento).
        $aplicado = aplicarSeguimientoWa($accountId, $items, true, autorWa($r), false);
        $resto = aplicarSeguimientoWa($accountId, evaluarSeguimientoWa($accountId), false, autorWa($r));
        $aplicado['canceladas'] = $resto['canceladas'];
    }
    $texto = ($codigo ? 'Seguimiento de ' : 'Seguimiento comercial (' . count($items) . ' en curso, por prioridad):') . "\n" . textoSeguimientoWa($items);
    if ($aplicado !== null) {
        $partes = [];
        if ($aplicado['creadas']) {
            $partes[] = $aplicado['creadas'] . ' tarea' . ($aplicado['creadas'] === 1 ? '' : 's') . ' nueva' . ($aplicado['creadas'] === 1 ? '' : 's');
        }
        if ($aplicado['cerradas']) {
            $partes[] = $aplicado['cerradas'] . ' cerrada' . ($aplicado['cerradas'] === 1 ? '' : 's') . ' por avance';
        }
        if ($aplicado['reprogramadas']) {
            $partes[] = $aplicado['reprogramadas'] . ' adelantada' . ($aplicado['reprogramadas'] === 1 ? '' : 's') . ' por el cierre';
        }
        $texto .= "\n\nRegistré la próxima acción de cada una en Tareas del panel" . ($partes ? ' (' . implode(', ', $partes) . ')' : ' (ya estaban al día)') . '.';
    } elseif ($aplicar && !$puede) {
        $texto .= "\n\nTu rol es de solo lectura: no registré tareas.";
    }
    return ['items' => $items, 'aplicado' => $aplicado, 'texto' => $texto];
}

/* ------------------------------------------------------------------ preferencias y avisos proactivos */

function preferenciasSeguimientoDe(int $accountId, int $usuarioId): array
{
    $s = getDB()->prepare('SELECT * FROM agente_wa_seguimiento_pref WHERE account_id = ? AND usuario_id = ?');
    $s->execute([$accountId, $usuarioId]);
    $p = $s->fetch() ?: ['proactivo' => 1, 'hora_desde' => 9, 'hora_hasta' => 19, 'base_at' => null, 'ultimo_resumen_at' => null];
    return ['proactivo' => (bool) $p['proactivo'], 'hora_desde' => (int) $p['hora_desde'], 'hora_hasta' => (int) $p['hora_hasta'],
        'base_at' => $p['base_at'], 'ultimo_resumen_at' => $p['ultimo_resumen_at']];
}

/** La persona ajusta sus avisos de seguimiento: activar/pausar y horario (horas de Chile). */
function preferenciasSeguimientoWa(int $accountId, string $numero, ?bool $proactivo, ?int $desde, ?int $hasta): array
{
    $r = autorizarComercialWa($accountId, $numero, false);
    $uid = (int) $r['usuario']['id'];
    $p = preferenciasSeguimientoDe($accountId, $uid);
    $p['proactivo'] = $proactivo ?? $p['proactivo'];
    if ($desde !== null || $hasta !== null) {
        $d = $desde ?? $p['hora_desde'];
        $h = $hasta ?? $p['hora_hasta'];
        if ($d < 0 || $d > 23 || $h < 1 || $h > 24 || $d >= $h) {
            throw errorWa('horario_invalido', 400, 'El horario va de 0 a 24 h y el inicio debe ser antes del fin (por ejemplo, de 9 a 19).');
        }
        [$p['hora_desde'], $p['hora_hasta']] = [$d, $h];
    }
    getDB()->prepare('INSERT INTO agente_wa_seguimiento_pref (account_id, usuario_id, proactivo, hora_desde, hora_hasta) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE proactivo = VALUES(proactivo), hora_desde = VALUES(hora_desde), hora_hasta = VALUES(hora_hasta)')
        ->execute([$accountId, $uid, (int) $p['proactivo'], $p['hora_desde'], $p['hora_hasta']]);
    return ['preferencias' => $p, 'texto' => $p['proactivo']
        ? 'Listo: te aviso del seguimiento comercial (máximo un resumen al día, solo con novedades) entre las ' . $p['hora_desde'] . ':00 y las ' . $p['hora_hasta'] . ':00.'
        : 'Listo: pausé los avisos de seguimiento comercial. Igual puedes preguntarme «¿cómo vamos?» cuando quieras.'];
}

/** Huellas (lo que ya se avisó) de una licitación en seguimiento: el paso actual, el cierre cercano y tareas atrasadas. */
function huellasSeguimientoWa(array $it): array
{
    $h = [$it['licitacion_id'] . ':' . $it['clave']];
    if ($it['horas'] !== null && $it['horas'] <= 48) {
        $h[] = $it['licitacion_id'] . ':cierre48';
    }
    if ($it['horas'] !== null && $it['horas'] <= 24) {
        $h[] = $it['licitacion_id'] . ':cierre24';
    }
    foreach ($it['tareas_atrasadas'] as $t) {
        $h[] = $it['licitacion_id'] . ':tarea:' . $t;
    }
    return $h;
}

/**
 * Ronda del agente en segundo plano: por cada persona con agente activo, consentimiento y avisos activados, dentro de
 * su horario, arma UN resumen con lo NUEVO (paso que cambió, cierre a ≤48/24 h, tarea atrasada). La primera vez solo
 * toma la línea base (no avisa lo que ya existía). Mantiene las tareas de seguimiento que ya existen. No envía: devuelve
 * los mensajes; el agente confirma con confirmarSeguimientoWa() solo si el puente los entregó.
 */
function revisarSeguimientoWa(?DateTimeImmutable $ahora = null): array
{
    if (!comercialWaDisponible()) {
        return [];
    }
    $ahora ??= new DateTimeImmutable('now', new DateTimeZone('America/Santiago'));
    $hora = (int) $ahora->format('G');
    $db = getDB();
    $usuarios = $db->query("SELECT u.id, u.account_id, u.nombre, u.whatsapp_phone FROM usuarios u JOIN accounts a ON a.id = u.account_id
        WHERE u.activo = 1 AND u.whatsapp_activo = 1 AND u.whatsapp_phone IS NOT NULL AND a.estado = 'activa' AND COALESCE(a.tipo, 'ofertante') <> 'demandante'")->fetchAll();
    $mantenidas = [];
    $salida = [];
    foreach ($usuarios as $u) {
        $acc = (int) $u['account_id'];
        $uid = (int) $u['id'];
        $numero = normalizarWhatsapp($u['whatsapp_phone']);
        if ($numero === null || !tieneConsentimientoWaVigente($acc, $numero)) {
            continue;
        }
        if (!isset($mantenidas[$acc])) {
            try {
                aplicarSeguimientoWa($acc, evaluarSeguimientoWa($acc), false, ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'sistema']);
            } catch (Throwable $e) {
                logMsg('error', 'Seguimiento comercial: ' . $e->getMessage(), ['account_id' => $acc]);
            }
            $mantenidas[$acc] = true;
        }
        $pref = preferenciasSeguimientoDe($acc, $uid);
        if (!$pref['proactivo']) {
            continue;
        }
        $items = evaluarSeguimientoWa($acc, $uid);
        $ya = $db->prepare('SELECT huella FROM agente_wa_seguimiento_avisos WHERE account_id = ? AND usuario_id = ?');
        $ya->execute([$acc, $uid]);
        $vistas = array_flip($ya->fetchAll(PDO::FETCH_COLUMN));
        $nuevas = [];
        $conNovedad = [];
        foreach ($items as $it) {
            $hs = array_values(array_filter(huellasSeguimientoWa($it), static fn (string $h): bool => !isset($vistas[$h])));
            if ($hs) {
                $nuevas[$it['licitacion_id']] = $hs;
                $conNovedad[] = $it;
            }
        }
        if ($pref['base_at'] === null) {
            // Primera vez: línea base, sin avisos retroactivos.
            confirmarHuellasWa($acc, $uid, $nuevas, 'base');
            $db->prepare('INSERT INTO agente_wa_seguimiento_pref (account_id, usuario_id, base_at) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE base_at = NOW()')->execute([$acc, $uid]);
            continue;
        }
        if (!$conNovedad || $hora < $pref['hora_desde'] || $hora >= $pref['hora_hasta']) {
            continue;
        }
        $urgente = (bool) array_filter(array_merge(...array_values($nuevas)), static fn (string $h): bool => str_ends_with($h, ':cierre24'));
        $hoy = $ahora->format('Y-m-d');
        if ($pref['ultimo_resumen_at'] !== null && substr((string) $pref['ultimo_resumen_at'], 0, 10) === $hoy && !$urgente) {
            continue;
        }
        $mensaje = '📌 Seguimiento comercial — ' . count($conNovedad) . ' licitación' . (count($conNovedad) === 1 ? '' : 'es') . " con novedades:\n"
            . textoSeguimientoWa($conNovedad, 4)
            . "\n\nDime «seguimiento» para ver todo y registrar las próximas acciones, o «pausa los avisos de seguimiento».";
        $salida[] = ['account_id' => $acc, 'usuario_id' => $uid, 'numero' => $numero, 'mensaje' => $mensaje, 'huellas' => $nuevas,
            'client_message_id' => 'seg-' . $acc . '-' . $uid . '-' . substr(hash('sha256', json_encode($nuevas)), 0, 12)];
    }
    return $salida;
}

/** Guarda lo avisado (o la línea base). $huellas: [licitacion_id => [huella…]]. */
function confirmarHuellasWa(int $accountId, int $usuarioId, array $huellas, string $origen = 'aviso'): void
{
    $ins = getDB()->prepare('INSERT IGNORE INTO agente_wa_seguimiento_avisos (account_id, usuario_id, huella, licitacion_id, origen) VALUES (?,?,?,?,?)');
    foreach ($huellas as $lic => $hs) {
        foreach ((array) $hs as $h) {
            $ins->execute([$accountId, $usuarioId, mb_substr((string) $h, 0, 120), (int) $lic, $origen]);
        }
    }
}

/** El puente entregó el resumen: queda registrado para no repetirlo. */
function confirmarSeguimientoWa(int $accountId, int $usuarioId, array $huellas): void
{
    confirmarHuellasWa($accountId, $usuarioId, $huellas);
    getDB()->prepare('INSERT INTO agente_wa_seguimiento_pref (account_id, usuario_id, ultimo_resumen_at) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE ultimo_resumen_at = NOW()')
        ->execute([$accountId, $usuarioId]);
}

function valorNombreUsuarioWa(int $id): string
{
    $s = getDB()->prepare('SELECT nombre FROM usuarios WHERE id = ?');
    $s->execute([$id]);
    return (string) $s->fetchColumn();
}

/**
 * «Reintentar» sobre un enlace que salió con una URL no pública (p. ej. localhost): el token sigue valiendo, así que se
 * reenvía el MISMO enlace (sin crear otro) con la URL pública vigente. Solo enlaces vigentes de esta cuenta.
 */
function repararEnlaceWa(int $accountId, string $numero, string $token): array
{
    autorizarComercialWa($accountId, $numero, false);
    if (!tokenEnlaceValido($token)) {
        throw errorWa('enlace_invalido', 400, 'Ese enlace no es válido.');
    }
    $s = getDB()->prepare('SELECT id FROM propuesta_enlaces WHERE account_id = ? AND token_sha256 = ?');
    $s->execute([$accountId, hash('sha256', $token)]);
    $e = ($id = $s->fetchColumn()) !== false ? enlacePorId($accountId, (int) $id) : null;
    if ($e === null) {
        throw errorWa('enlace_no_encontrado', 404, 'No encuentro ese enlace en tu cuenta.');
    }
    if (!$e['vigente']) {
        throw errorWa('enlace_no_vigente', 409, 'Ese enlace está ' . $e['estado'] . ': pídeme uno nuevo.');
    }
    $base = urlPublicaVigenteWa();
    $p = getDB()->prepare('SELECT l.codigo_externo, l.nombre FROM oferta_propuestas p JOIN licitaciones l ON l.id = p.licitacion_id WHERE p.id = ? AND p.account_id = ?');
    $p->execute([$e['propuesta_id'], $accountId]);
    $l = $p->fetch() ?: ['codigo_externo' => '', 'nombre' => ''];
    $url = $base . '/propuesta.php?t=' . $token;
    return ['url' => $url, 'enlace_id' => $e['id'], 'client_message_id' => 'fix-' . $e['id'] . '-' . substr(hash('sha256', $base), 0, 10),
        'mensaje' => '🔗 Enlace corregido del borrador de propuesta comercial' . ($l['codigo_externo'] ? ' de ' . nombreCortoWa($l) : '') . " (v" . $e['version']
            . ", solo lectura, válido hasta " . fechaWa((string) $e['expira_at']) . "):\n" . $url . "\nEl anterior apuntaba a una dirección interna y no abría desde el teléfono."];
}
