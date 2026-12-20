<?php
/**
 * Alertas por empresa (Etapa 3): nuevas oportunidades sobre el umbral, cierre próximo y cambios relevantes.
 *
 * - Cada suceso es una fila en alertas_eventos con clave única por empresa (nueva:ID, cierre:ID,
 *   cambio:ID:vN): nunca se avisa dos veces lo mismo.
 * - Google Chat: cada corrida del cron agrupa lo pendiente en un mensaje.
 * - Correo: un resumen diario a la hora configurada (sin correo si no hay novedades).
 * - Al activar las alertas se fija una línea base: lo que ya existía no se anuncia como "nuevo".
 * - Se omite lo marcado como no relevante, descartado o perdido.
 * - Agenda de cuentas objetivo (config/agenda_abm.php): una vez al día, a la hora del resumen, dentro del correo y en
 *   un mensaje de Google Chat.
 * - Compra Ágil (config/compra_agil.php): las nuevas sobre el umbral y las marcadas "Cotizar" que cierran en 4 horas.
 *   Cierran en uno o dos días, así que el aviso útil es el de Google Chat; una que ya cerró no se envía.
 */

require_once __DIR__ . '/afinidad.php';
require_once __DIR__ . '/decisiones.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/correo.php';
require_once __DIR__ . '/google_chat.php';
require_once __DIR__ . '/agenda_abm.php';
require_once __DIR__ . '/compra_agil.php';

const CAMPOS_CAMBIO_ALERTA = ['fecha_cierre', 'codigo_estado', 'monto_estimado'];

/** Estados en los que la licitación ya se resolvió: cerrada, desierta o adjudicada (códigos de ESTADOS_LICITACION). */
const ESTADOS_TERMINALES = [6, 7, 8];

/**
 * Diseño aprobado (mockup v3): 4 grupos, cada uno con su color [acento, fondo suave, título]. Mismo orden en
 * correo y Google Chat (lo accionable primero). Puntaje en teal; deltas (cierre/monto) en ámbar/marrón.
 */
const ALERTA_COLORES = [
    'nuevas'     => ['#1b56d6', '#eef3fe', 'Nuevas oportunidades'],
    'cierres'    => ['#d97706', '#fef4e8', 'Cierran pronto'],
    'relevantes' => ['#7c3aed', '#f4effe', 'Cambios relevantes'],
    'resueltos'  => ['#0e9f8f', '#e7f7f4', 'Ya se resolvieron'],
];
const ALERTA_ICONOS = ['nuevas' => 'star', 'cierres' => 'schedule', 'relevantes' => 'sync', 'resueltos' => 'check_circle'];
const COLOR_SCORE = '#0e9f8f';
const COLOR_DELTA = '#b45309';

/** Avatar de la tarjeta de Google Chat: URL pública fija (en local APP_URL no es alcanzable por Google). */
const ALERTA_AVATAR_URL = 'https://i.imgur.com/uzMevDP.png';

function configAlertas(int $accountId): array
{
    $stmt = getDB()->prepare('SELECT * FROM alertas_config WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $c = $stmt->fetch() ?: [
        'account_id' => $accountId, 'email_activo' => 0, 'emails' => null, 'chat_activo' => 0, 'chat_webhook' => null,
        'umbral' => null, 'avisar_nuevas' => 1, 'avisar_cierre_dias' => 3, 'avisar_cambios' => 1, 'avisar_agenda' => 1, 'avisar_compra_agil' => 1,
        'resumen_hora' => 8, 'linea_base_at' => null, 'ca_linea_base_at' => null, 'ultima_revision_at' => null, 'ultimo_resumen_at' => null, 'agenda_chat_at' => null, 'chat_ultimo_ok_at' => null, 'chat_ultimo_error' => null,
        'email_ultimo_ok_at' => null, 'email_ultimo_error' => null,
    ];
    $c['emails'] = decodificarJson($c['emails']);
    $c['chat_configurado'] = !empty($c['chat_webhook']);
    foreach (['email_activo', 'chat_activo', 'avisar_nuevas', 'avisar_cambios', 'avisar_agenda', 'avisar_compra_agil'] as $k) {
        $c[$k] = (bool) $c[$k];
    }
    $c['avisar_cierre_dias'] = (int) $c['avisar_cierre_dias'];
    $c['resumen_hora'] = (int) $c['resumen_hora'];
    return $c;
}

function guardarConfigAlertas(int $accountId, array $d): void
{
    $actual = configAlertas($accountId);
    $emails = [];
    foreach (preg_split('/[\s,;]+/', (string) ($d['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Correo inválido: $email");
        }
        $emails[] = mb_strtolower($email);
    }
    $emails = array_slice(array_values(array_unique($emails)), 0, 10);

    $webhook = getDB()->prepare('SELECT chat_webhook FROM alertas_config WHERE account_id = ?');
    $webhook->execute([$accountId]);
    $webhookGuardado = $webhook->fetchColumn() ?: null;
    $nuevoWebhook = trim((string) ($d['chat_webhook'] ?? ''));
    if (!empty($d['borrar_webhook'])) {
        $webhookGuardado = null;
    } elseif ($nuevoWebhook !== '') {
        if (!chatUrlValida($nuevoWebhook)) {
            throw new InvalidArgumentException('El webhook debe ser una URL https://chat.googleapis.com/v1/spaces/…');
        }
        $webhookGuardado = cifrarSecreto($nuevoWebhook);
    }

    $emailActivo = !empty($d['email_activo']) && $emails;
    $chatActivo = !empty($d['chat_activo']) && $webhookGuardado !== null;
    $umbral = isset($d['umbral']) && $d['umbral'] !== '' ? max(0, min(100, (int) $d['umbral'])) : null;

    getDB()->prepare('INSERT INTO alertas_config (account_id, email_activo, emails, chat_activo, chat_webhook, umbral, avisar_nuevas,
            avisar_cierre_dias, avisar_cambios, avisar_agenda, avisar_compra_agil, resumen_hora)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE email_activo = VALUES(email_activo), emails = VALUES(emails), chat_activo = VALUES(chat_activo),
            chat_webhook = VALUES(chat_webhook), umbral = VALUES(umbral), avisar_nuevas = VALUES(avisar_nuevas),
            avisar_cierre_dias = VALUES(avisar_cierre_dias), avisar_cambios = VALUES(avisar_cambios), avisar_agenda = VALUES(avisar_agenda),
            avisar_compra_agil = VALUES(avisar_compra_agil), resumen_hora = VALUES(resumen_hora)')
        ->execute([$accountId, $emailActivo ? 1 : 0, codificarJson($emails), $chatActivo ? 1 : 0, $webhookGuardado, $umbral,
            !empty($d['avisar_nuevas']) ? 1 : 0, max(0, min(14, (int) ($d['avisar_cierre_dias'] ?? 3))),
            !empty($d['avisar_cambios']) ? 1 : 0, !empty($d['avisar_agenda']) ? 1 : 0, !empty($d['avisar_compra_agil']) ? 1 : 0,
            max(0, min(23, (int) ($d['resumen_hora'] ?? 8)))]);

    if ($actual['linea_base_at'] === null && ($emailActivo || $chatActivo)) {
        establecerLineaBase($accountId);
    }
}

function umbralAlertas(array $config, ?array $perfil): int
{
    return $config['umbral'] !== null ? (int) $config['umbral'] : (int) ($perfil['umbral'] ?? 50);
}

/** Registra como ya avisadas las oportunidades existentes al activar, para no inundar el primer día. */
function establecerLineaBase(int $accountId): int
{
    $db = getDB();
    $db->prepare('UPDATE alertas_config SET linea_base_at = NOW() WHERE account_id = ?')->execute([$accountId]);
    $umbral = umbralAlertas(configAlertas($accountId), cargarPerfil($accountId));
    $stmt = $db->prepare("INSERT IGNORE INTO alertas_eventos (account_id, licitacion_id, tipo, clave, chat_estado, email_estado)
        SELECT o.account_id, o.licitacion_id, 'nueva', CONCAT('nueva:', o.licitacion_id), 'omitido', 'omitido'
        FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        WHERE o.account_id = ? AND o.descartada = 0 AND o.score >= ? AND " . SQL_ACTIVA);
    $stmt->execute([$accountId, $umbral]);
    return $stmt->rowCount();
}

/** Condición SQL: la empresa no la descartó (d = decisiones). */
const SQL_NO_DESCARTADA = "(d.relevancia IS NULL OR d.relevancia <> 'no_relevante') AND COALESCE(d.seguimiento, 'nueva') NOT IN ('descartada', 'perdida')";

function generarEventosAlertas(int $accountId): array
{
    $c = configAlertas($accountId);
    $stats = ['nuevas' => 0, 'cierre_proximo' => 0, 'cambio' => 0, 'ca_nueva' => 0, 'ca_cierre' => 0];
    if ($c['linea_base_at'] === null) {
        return $stats; // nunca se activaron
    }
    $db = getDB();
    $umbral = umbralAlertas($c, cargarPerfil($accountId));
    $estadoChat = $c['chat_activo'] ? 'pendiente' : 'omitido';
    $estadoEmail = $c['email_activo'] ? 'pendiente' : 'omitido';
    $insertar = $db->prepare('INSERT IGNORE INTO alertas_eventos (account_id, licitacion_id, tipo, clave, detalle, chat_estado, email_estado)
        VALUES (?,?,?,?,?,?,?)');
    $agregar = static function (int $licitacionId, string $tipo, string $clave, array $detalle) use ($insertar, $accountId, $estadoChat, $estadoEmail, &$stats): void {
        $insertar->execute([$accountId, $licitacionId, $tipo, $clave, codificarJson($detalle), $estadoChat, $estadoEmail]);
        $stats[$tipo === 'nueva' ? 'nuevas' : $tipo] += $insertar->rowCount();
    };
    $base = 'FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
        WHERE o.account_id = ? AND o.descartada = 0 AND ' . SQL_ACTIVA . ' AND ' . SQL_NO_DESCARTADA;

    if ($c['avisar_nuevas']) {
        $stmt = $db->prepare("SELECT o.licitacion_id, o.score $base AND o.score >= ?");
        $stmt->execute([$accountId, $umbral]);
        foreach ($stmt->fetchAll() as $f) {
            $agregar((int) $f['licitacion_id'], 'nueva', 'nueva:' . $f['licitacion_id'], ['score' => (int) $f['score']]);
        }
    }

    if ($c['avisar_cierre_dias'] > 0) {
        // Seguidas: interesa/preparando, o sobre el umbral sin decisión en contra.
        $stmt = $db->prepare("SELECT o.licitacion_id, o.score, l.fecha_cierre $base
            AND (d.seguimiento IN ('interesa', 'preparando') OR (o.score >= ? AND COALESCE(d.seguimiento, 'nueva') = 'nueva'))
            AND l.fecha_cierre BETWEEN NOW() AND NOW() + INTERVAL ? DAY");
        $stmt->execute([$accountId, $umbral, $c['avisar_cierre_dias']]);
        foreach ($stmt->fetchAll() as $f) {
            $agregar((int) $f['licitacion_id'], 'cierre_proximo', 'cierre:' . $f['licitacion_id'],
                ['score' => (int) $f['score'], 'fecha_cierre' => $f['fecha_cierre']]);
        }
    }

    if ($c['avisar_cambios']) {
        $stmt = $db->prepare("SELECT v.licitacion_id, v.version, v.cambios, o.score
            FROM licitacion_versiones v
            JOIN oportunidades o ON o.licitacion_id = v.licitacion_id AND o.account_id = ?
            LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
            WHERE v.created_at >= ? AND o.descartada = 0 AND " . SQL_NO_DESCARTADA . "
              AND (d.seguimiento IN ('interesa', 'preparando', 'postulada') OR o.score >= ?)");
        $stmt->execute([$accountId, $c['linea_base_at'], $umbral]);
        foreach ($stmt->fetchAll() as $f) {
            $cambios = array_intersect_key(decodificarJson($f['cambios']), array_flip(CAMPOS_CAMBIO_ALERTA));
            if ($cambios) {
                $agregar((int) $f['licitacion_id'], 'cambio', "cambio:{$f['licitacion_id']}:v{$f['version']}",
                    ['score' => (int) $f['score'], 'cambios' => $cambios]);
            }
        }
    }

    if ($c['avisar_compra_agil']) {
        $stats = array_merge($stats, generarEventosCompraAgil($accountId, $c, $umbral, $estadoChat, $estadoEmail));
    }
    $db->prepare('UPDATE alertas_config SET ultima_revision_at = NOW() WHERE account_id = ?')->execute([$accountId]);
    return $stats;
}

/** Cada cuántos minutos corre bin/enviar_alertas.php en producción (cron). */
const MINUTOS_REVISION_ALERTAS = 15;

/** ¿Se están revisando las alertas? ['clase' => ''|alerta|mal, 'texto' => …] para mostrar en el panel. */
function estadoRevisionAlertas(array $c, ?int $ahora = null): array
{
    $ahora ??= time();
    if ($c['ultima_revision_at'] === null) {
        return ['clase' => 'alerta', 'texto' => 'Aún no se ha hecho ninguna revisión.'];
    }
    $minutos = (int) floor(($ahora - strtotime($c['ultima_revision_at'])) / 60);
    $hace = $minutos < 1 ? 'recién' : ($minutos < 60 ? "hace $minutos min" : ($minutos < 2880 ? 'hace ' . intdiv($minutos, 60) . ' h' : 'hace ' . intdiv($minutos, 1440) . ' días'));
    if ($minutos > 3 * MINUTOS_REVISION_ALERTAS) {
        return ['clase' => 'mal', 'texto' => "Última revisión $hace: las revisiones automáticas no están corriendo."];
    }
    return ['clase' => '', 'texto' => "Última revisión $hace; la siguiente, en unos " . max(1, MINUTOS_REVISION_ALERTAS - $minutos) . ' min.'];
}

/**
 * Avisos de cierre que vienen (aún no enviados): lo que sigues o lo que está sobre el umbral sin decisión,
 * con cierre en los próximos días. 'cuando' = cierre menos la anticipación; si ya pasó, sale en la próxima revisión.
 */
function proximosAvisos(int $accountId, int $dias = 14, int $limite = 6): array
{
    $c = configAlertas($accountId);
    if ($c['avisar_cierre_dias'] <= 0) {
        return [];
    }
    $stmt = getDB()->prepare("SELECT l.codigo_externo, l.nombre, l.fecha_cierre, d.seguimiento
        FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
        LEFT JOIN alertas_eventos e ON e.account_id = o.account_id AND e.clave = CONCAT('cierre:', o.licitacion_id)
        WHERE o.account_id = ? AND o.descartada = 0 AND " . SQL_ACTIVA . ' AND ' . SQL_NO_DESCARTADA . "
          AND (d.seguimiento IN ('interesa', 'preparando') OR (o.score >= ? AND COALESCE(d.seguimiento, 'nueva') = 'nueva'))
          AND l.fecha_cierre BETWEEN NOW() AND NOW() + INTERVAL ? DAY AND e.id IS NULL
        ORDER BY l.fecha_cierre LIMIT " . max(1, $limite));
    $stmt->execute([$accountId, umbralAlertas($c, cargarPerfil($accountId)), $dias + $c['avisar_cierre_dias']]);
    return array_map(static function (array $f) use ($c): array {
        $cuando = strtotime($f['fecha_cierre']) - $c['avisar_cierre_dias'] * 86400;
        return $f + ['cuando' => max(time(), $cuando), 'en_proxima_revision' => $cuando <= time()];
    }, $stmt->fetchAll());
}

/** Eventos generados que esperan envío: ['chat' => n, 'email' => n]. */
function pendientesEnvio(int $accountId): array
{
    $stmt = getDB()->prepare("SELECT SUM(chat_estado = 'pendiente') AS chat, SUM(email_estado = 'pendiente') AS email FROM alertas_eventos WHERE account_id = ?");
    $stmt->execute([$accountId]);
    $f = $stmt->fetch();
    return ['chat' => (int) $f['chat'], 'email' => (int) $f['email']];
}

/* ------------------------------------------------------------------ mensajes */

/** Enlace al panel (o a la ficha oficial si no hay APP_URL) de la licitación o Compra Ágil de un evento. */
function enlaceLicitacion(array $l): string
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    if (!empty($l['compra_agil_id'])) {
        return $base !== '' ? $base . '/panel/compra_agil_ficha.php?codigo=' . rawurlencode($l['codigo_externo']) : enlaceFichaCompraAgil($l['codigo_externo']);
    }
    return $base !== '' ? $base . '/panel/licitacion.php?codigo=' . rawurlencode($l['codigo_externo']) : (string) ($l['link'] ?? '');
}

function describirCambio(string $campo, array $valores): string
{
    [$antes, $despues] = $valores + [null, null];
    return match ($campo) {
        'fecha_cierre' => 'cierre ' . ($antes ? date('d-m H:i', strtotime($antes)) : '—') . ' → ' . ($despues ? date('d-m H:i', strtotime($despues)) : '—'),
        'codigo_estado' => 'estado ' . (ESTADOS_LICITACION[(int) $antes] ?? $antes) . ' → ' . (ESTADOS_LICITACION[(int) $despues] ?? $despues),
        'monto_estimado' => 'monto ' . ($antes ?? '—') . ' → ' . ($despues ?? '—'),
        default => $campo,
    };
}

/**
 * Eventos con los datos de su licitación o Compra Ágil, ordenados por urgencia: cierres, cambios, nuevas.
 * Una Compra Ágil que ya cerró se marca como omitida en ese canal en vez de avisarse tarde.
 */
function eventosConDatos(int $accountId, string $canal, int $limite = 50): array
{
    $columna = $canal === 'chat' ? 'chat_estado' : 'email_estado';
    getDB()->prepare("UPDATE alertas_eventos e JOIN compras_agiles c ON c.id = e.compra_agil_id SET e.$columna = 'omitido'
        WHERE e.account_id = ? AND e.$columna = 'pendiente' AND c.fecha_cierre < NOW()")->execute([$accountId]);
    $stmt = getDB()->prepare("SELECT e.id, e.tipo, e.detalle, e.created_at, e.compra_agil_id,
            COALESCE(l.codigo_externo, c.codigo) AS codigo_externo, COALESCE(l.nombre, c.nombre) AS nombre,
            COALESCE(l.organismo_nombre, c.organismo_nombre) AS organismo_nombre, COALESCE(l.region, c.region) AS region,
            COALESCE(l.fecha_cierre, c.fecha_cierre) AS fecha_cierre, l.link, COALESCE(l.monto_estimado, c.monto_clp) AS monto_estimado,
            IF(c.id IS NULL, l.moneda, 'CLP') AS moneda, l.tipo AS tipo_licitacion, c.convocatoria
        FROM alertas_eventos e
        LEFT JOIN licitaciones l ON l.id = e.licitacion_id
        LEFT JOIN compras_agiles c ON c.id = e.compra_agil_id
        WHERE e.account_id = ? AND e.$columna = 'pendiente' AND (l.id IS NOT NULL OR c.id IS NOT NULL)
        ORDER BY FIELD(e.tipo, 'ca_cierre', 'cierre_proximo', 'cambio', 'ca_nueva', 'nueva'), e.id LIMIT $limite");
    $stmt->execute([$accountId]);
    return array_map(static function (array $e): array {
        $e['detalle'] = decodificarJson($e['detalle']);
        return $e;
    }, $stmt->fetchAll());
}

/** Fecha para un aviso: día y hora, o solo el día si no se conoce la hora (las del ZIP mensual traen 00:00). */
function fechaAviso(?string $fecha): string
{
    return $fecha === null ? '—' : date(str_ends_with($fecha, ' 00:00:00') ? 'd-m' : 'd-m H:i', strtotime($fecha));
}

/* --- Alertas diferenciadas por color (mockup v3): compartido por correo (HTML) y Google Chat (cardsV2). --- */

/** URL absoluta de un asset público (APP_URL + ruta). Vacío si no hay APP_URL (p. ej. en local). */
function urlAsset(string $ruta): string
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    return $base !== '' ? $base . '/' . ltrim($ruta, '/') : '';
}

/** Avatar aprobado (robot con casco), para el encabezado de correo y Chat. Vacío si no hay APP_URL. */
function avatarAlertas(): string
{
    return urlAsset('assets/img/avatar-licitadorapp.png');
}

/** Monto en pesos con separador de miles, o '' si no hay. */
function montoFmt(?string $monto): string
{
    return $monto !== null ? '$' . number_format((float) $monto, 0, ',', '.') : '';
}

/** Estado terminal en plural si hay más de uno (Adjudicada → Adjudicadas). */
function estadoPlural(string $estado, int $n): string
{
    return $n === 1 ? $estado : $estado . 's';
}

/**
 * ¿El cambio es solo "pasó a estado terminal" (adjudicada/cerrada/desierta), sin novedad accionable?
 * Devuelve el nombre del nuevo estado si lo es, o null si hay algo que todavía importa (cambió el cierre o el monto).
 */
function cambioEsResuelto(array $cambios): ?string
{
    if (isset($cambios['fecha_cierre']) || isset($cambios['monto_estimado']) || !isset($cambios['codigo_estado'])) {
        return null;
    }
    $despues = (int) ($cambios['codigo_estado'][1] ?? 0);
    return in_array($despues, ESTADOS_TERMINALES, true) ? (ESTADOS_LICITACION[$despues] ?? 'Resuelta') : null;
}

/**
 * Reparte los eventos en los 4 grupos del diseño. Los cambios se separan en "relevantes" (cierre/monto/estado no
 * terminal, uno a uno) y "resueltos" (estados terminales, agrupados por estado). Devuelve:
 *   ['nuevas'=>[], 'cierres'=>[], 'relevantes'=>[], 'resueltos'=>[estado => [eventos]]]
 */
function particionarAlertas(array $eventos): array
{
    $p = ['nuevas' => [], 'cierres' => [], 'relevantes' => [], 'resueltos' => []];
    foreach ($eventos as $e) {
        switch ($e['tipo']) {
            case 'nueva':
            case 'ca_nueva':
                $p['nuevas'][] = $e;
                break;
            case 'cierre_proximo':
            case 'ca_cierre':
                $p['cierres'][] = $e;
                break;
            case 'cambio':
                $estado = cambioEsResuelto($e['detalle']['cambios'] ?? []);
                if ($estado !== null) {
                    $p['resueltos'][$estado][] = $e;
                } else {
                    $p['relevantes'][] = $e;
                }
                break;
        }
    }
    return $p;
}

/* --- Google Chat: tarjeta cardsV2 con un color por grupo (vía <font color>) e iconos de material. --- */

/** Título como enlace HTML para widgets de texto de Chat (soportan <a href>, <b>, <font color>). */
function tituloAnchorChat(array $e, int $ancho = 90): string
{
    $titulo = e2(mb_strimwidth($e['nombre'], 0, $ancho, '…'));
    $enlace = enlaceLicitacion($e);
    return $enlace ? '<a href="' . e2($enlace) . '">' . $titulo . '</a>' : $titulo;
}

/**
 * Título coloreado del grupo + contador, como textParagraph. En cardsV2 el header de sección se pinta en gris fijo,
 * así que el color aprobado del grupo se logra aquí con <font color>.
 */
function tituloGrupoChat(string $grupo, int $n): array
{
    [$color, , $titulo] = ALERTA_COLORES[$grupo];
    return ['textParagraph' => ['text' => '<font color="' . $color . '"><b>' . e2($titulo) . '</b></font> <font color="#6b7280">(' . $n . ')</font>']];
}

/** Un item (oportunidad) como decoratedText: icono del grupo, organismo arriba, título enlazado y meta. */
function itemCardChat(array $e, string $grupo): array
{
    $ca = in_array($e['tipo'], ['ca_nueva', 'ca_cierre'], true);
    $texto = tituloAnchorChat($e, 110);

    $top = $ca ? 'Compra Ágil' : '';
    if ($e['organismo_nombre']) {
        $top = ($top !== '' ? $top . ' · ' : '') . $e['organismo_nombre'];
    }

    $bottom = [];
    if ($grupo === 'relevantes') {
        $cambios = $e['detalle']['cambios'] ?? [];
        $desc = implode('; ', array_map('describirCambio', array_keys($cambios), $cambios));
        if ($desc !== '') {
            $texto .= ' · <font color="' . COLOR_DELTA . '">' . e2($desc) . '</font>';
        }
    } else {
        if (isset($e['detalle']['score'])) {
            $texto .= ' · <font color="' . COLOR_SCORE . '">' . (int) $e['detalle']['score'] . ' pts</font>';
        }
        if ($e['fecha_cierre']) {
            $bottom[] = 'cierra ' . fechaAviso($e['fecha_cierre']);
        }
        if ($ca && $e['monto_estimado'] !== null) {
            $bottom[] = montoFmt($e['monto_estimado']);
        }
        if ($grupo === 'cierres' && $ca) {
            $bottom[] = 'marcada para cotizar';
        }
        if ($e['tipo'] === 'ca_nueva' && (int) ($e['convocatoria'] ?? 1) === 2) {
            $bottom[] = '2.º llamado';
        }
    }

    $dt = ['startIcon' => ['materialIcon' => ['name' => ALERTA_ICONOS[$grupo]]], 'text' => $texto, 'wrapText' => true];
    if ($top !== '') {
        $dt['topLabel'] = $top; // topLabel/bottomLabel son texto plano (sin formato), por eso van sin escapar.
    }
    if ($bottom) {
        $dt['bottomLabel'] = implode(' · ', $bottom);
    }
    return ['decoratedText' => $dt];
}

/** Widget divider de cardsV2 (objeto vacío {}, no array, para que el JSON sea válido). */
function dividerChat(): array
{
    return ['divider' => (object) []];
}

/** Un buttonList con un botón que abre una URL. Destacado = relleno con el azul de marca (#1b3fd6). */
function botonChat(string $texto, string $url, bool $destacado = false): array
{
    $boton = ['text' => $texto, 'onClick' => ['openLink' => ['url' => $url]]];
    if ($destacado) {
        // Color de marca (0..1). cardsV2 soporta color en el botón; si un cliente lo ignora, se ve relleno por defecto.
        $boton['color'] = ['red' => 0.106, 'green' => 0.247, 'blue' => 0.839, 'alpha' => 1];
    }
    return ['buttonList' => ['buttons' => [$boton]]];
}

function mensajeChat(string $cuenta, array $eventos, int $restantes): array
{
    $total = count($eventos);
    $part = particionarAlertas($eventos);
    $presupuesto = 15; // oportunidades listadas una a una; el resto va a "…y N más".
    $omitidos = 0;
    $sections = [];
    $urlPanel = urlAsset('panel/oportunidades.php'); // vacío si no hay APP_URL (local): sin botones.

    // Añade una sección poniendo un divider como primer widget salvo en la primera (separa grupos sin color).
    $agregar = static function (array $widgets) use (&$sections): void {
        if ($sections) {
            array_unshift($widgets, dividerChat());
        }
        $sections[] = ['widgets' => $widgets];
    };

    // Grupos accionables (uno a uno), en orden de prioridad.
    foreach (['nuevas', 'cierres', 'relevantes'] as $grupo) {
        $items = $part[$grupo];
        if (!$items) {
            continue;
        }
        $slice = array_slice($items, 0, max(0, $presupuesto));
        $omitidos += count($items) - count($slice);
        $presupuesto -= count($slice);
        if (!$slice) {
            continue;
        }
        $widgets = [tituloGrupoChat($grupo, count($items))];
        foreach ($slice as $e) {
            $widgets[] = itemCardChat($e, $grupo);
        }
        $agregar($widgets);
    }

    // Ya se resolvieron: condensados por estado. Si son muchos (>8), solo el conteo por estado + botón al panel.
    $totalRes = array_sum(array_map('count', $part['resueltos']));
    if ($totalRes > 0) {
        $widgets = [tituloGrupoChat('resueltos', $totalRes)];
        if ($totalRes > 8) {
            $conteos = [];
            foreach ($part['resueltos'] as $estado => $lista) {
                $conteos[] = e2(estadoPlural($estado, count($lista))) . ' (' . count($lista) . ')';
            }
            $widgets[] = ['textParagraph' => ['text' => '<font color="' . ALERTA_COLORES['resueltos'][0] . '">'
                . implode(' · ', $conteos) . '</font>']];
            if ($urlPanel !== '') {
                $widgets[] = botonChat('Ver resueltas en el panel', $urlPanel);
            }
        } else {
            foreach ($part['resueltos'] as $estado => $lista) {
                $enlaces = implode(', ', array_map('tituloAnchorChat', $lista));
                $widgets[] = ['textParagraph' => ['text' => '<font color="' . ALERTA_COLORES['resueltos'][0] . '"><b>'
                    . e2(estadoPlural($estado, count($lista))) . ' (' . count($lista) . ')</b></font>: ' . $enlaces]];
            }
        }
        $agregar($widgets);
    }

    // Pie: "…y N más" y la nota de fuente.
    $extra = $omitidos + $restantes;
    $pie = [];
    if ($extra > 0) {
        $pie[] = ['textParagraph' => ['text' => '<font color="#9aa3b2">…y ' . $extra . ' más en el panel.</font>']];
    }
    $pie[] = ['textParagraph' => ['text' => '<font color="#9aa3b2">Fuente: Dirección ChileCompra. '
        . 'El puntaje mide afinidad, no probabilidad de adjudicación.</font>']];
    $agregar($pie);

    // Botón destacado al panel (solo si hay APP_URL).
    if ($urlPanel !== '') {
        $agregar([botonChat('Ver todas en el panel', $urlPanel, true)]);
    }

    $header = ['title' => 'Licitador.app', 'subtitle' => $total . ' alerta' . ($total === 1 ? '' : 's') . " para $cuenta",
        'imageUrl' => ALERTA_AVATAR_URL, 'imageType' => 'CIRCLE'];

    return ['cardsV2' => [['cardId' => 'alertas-licitadorapp', 'card' => ['header' => $header, 'sections' => $sections]]]];
}

/** Título de una oportunidad como enlace azul para el correo (estilos inline). */
function tituloEnlaceEmail(array $e, bool $negrita = true): string
{
    $nombre = e2(mb_strimwidth($e['nombre'], 0, 140, '…'));
    $enlace = enlaceLicitacion($e);
    $estilo = 'color:#1b56d6;text-decoration:none' . ($negrita ? ';font-weight:bold' : '');
    return $enlace ? '<a href="' . e2($enlace) . '" style="' . $estilo . '">' . $nombre . '</a>' : '<strong>' . $nombre . '</strong>';
}

/** Meta de un evento para el correo (texto gris con score en teal y delta en ámbar), como partes ya en HTML. */
function metaEmail(array $e, string $grupo): string
{
    $ca = in_array($e['tipo'], ['ca_nueva', 'ca_cierre'], true);
    $partes = [];
    if ($grupo === 'relevantes') {
        $cambios = $e['detalle']['cambios'] ?? [];
        $desc = implode('; ', array_map('describirCambio', array_keys($cambios), $cambios));
        if ($desc !== '') {
            $partes[] = '<span style="color:' . COLOR_DELTA . '">' . e2($desc) . '</span>';
        }
    }
    if ($ca) {
        $partes[] = 'Compra Ágil';
    }
    if ($e['organismo_nombre']) {
        $partes[] = e2($e['organismo_nombre']);
    }
    if ($grupo !== 'relevantes' && isset($e['detalle']['score'])) {
        $partes[] = '<span style="color:' . COLOR_SCORE . ';font-weight:bold">' . (int) $e['detalle']['score'] . ' pts</span>';
    }
    if ($grupo !== 'relevantes' && $e['fecha_cierre']) {
        $partes[] = 'cierra ' . e2(fechaAviso($e['fecha_cierre']));
    }
    if ($ca && $e['monto_estimado'] !== null) {
        $partes[] = e2(montoFmt($e['monto_estimado']));
    }
    if ($grupo === 'cierres' && $ca) {
        $partes[] = 'marcada para cotizar';
    }
    if ($e['tipo'] === 'ca_nueva' && (int) ($e['convocatoria'] ?? 1) === 2) {
        $partes[] = '2.º llamado';
    }
    return implode(' · ', $partes);
}

/** Una sección de grupo para el correo: borde izquierdo de color, fondo suave, título de color y badge contador. */
function seccionEmail(string $grupo, int $n, string $filas): string
{
    [$color, $fondo, $titulo] = ALERTA_COLORES[$grupo];
    return '<tr><td style="padding:14px 24px 0">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-left:4px solid ' . $color
        . ';background:' . $fondo . ';border-radius:0 8px 8px 0"><tr><td style="padding:12px 16px">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-bottom:6px"><tr>'
        . '<td valign="middle"><span style="font-size:15px;font-weight:bold;color:' . $color . '">' . e2($titulo) . '</span></td>'
        . '<td valign="middle" style="padding-left:8px"><span style="display:inline-block;background:' . $color
        . ';color:#ffffff;font-size:11px;font-weight:bold;padding:2px 8px;border-radius:10px">' . $n . '</span></td>'
        . '</tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $filas . '</table>'
        . '</td></tr></table></td></tr>';
}

function htmlResumen(string $cuenta, array $eventos, ?array $agenda = null): string
{
    $part = particionarAlertas($eventos);
    $avatar = avatarAlertas();
    $n = count($eventos);

    $html = '<div style="margin:0;padding:0;background:#f4f6fb">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fb;padding:24px 0">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:640px;max-width:640px;background:#ffffff;'
        . 'border-radius:12px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#172033">'
        // Encabezado con avatar (URL absoluta), título y subtítulo.
        . '<tr><td style="padding:22px 24px;background:#0f1b33">'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($avatar !== '' ? '<td valign="middle" style="padding-right:12px"><img src="' . e2($avatar)
            . '" width="40" height="40" alt="Licitador.app" style="display:block;width:40px;height:40px;border-radius:50%"></td>' : '')
        . '<td valign="middle"><div style="font-size:18px;font-weight:bold;color:#ffffff">Licitador.app</div>'
        . '<div style="font-size:13px;color:#aeb9d4">' . $n . ' alerta' . ($n === 1 ? '' : 's') . ' para ' . e2($cuenta) . '</div>'
        . '</td></tr></table></td></tr>';

    if ($agenda !== null && !agendaVacia($agenda)) {
        $html .= '<tr><td style="padding:18px 24px 0">' . htmlAgenda($agenda) . '</td></tr>';
    }
    if (!$eventos) {
        $html .= '<tr><td style="padding:18px 24px;color:#5b6678;font-size:14px">Sin licitaciones nuevas desde el último resumen.</td></tr>';
    }

    // Grupos accionables (uno a uno).
    foreach (['nuevas', 'cierres', 'relevantes'] as $grupo) {
        if (!$part[$grupo]) {
            continue;
        }
        $filas = '';
        foreach ($part[$grupo] as $e) {
            $meta = metaEmail($e, $grupo);
            $filas .= '<tr><td style="padding:6px 0;font-size:14px;line-height:1.4">' . tituloEnlaceEmail($e)
                . ($meta !== '' ? '<br><span style="color:#5b6678;font-size:13px">' . $meta . '</span>' : '') . '</td></tr>';
        }
        $html .= seccionEmail($grupo, count($part[$grupo]), $filas);
    }

    // Ya se resolvieron: condensado, una línea por estado con los títulos enlazados.
    $totalRes = array_sum(array_map('count', $part['resueltos']));
    if ($totalRes > 0) {
        $filas = '';
        foreach ($part['resueltos'] as $estado => $lista) {
            $enlaces = implode(', ', array_map(static fn (array $e): string => tituloEnlaceEmail($e, false), $lista));
            $filas .= '<tr><td style="padding:6px 0;font-size:14px;line-height:1.4">'
                . '<b style="color:' . ALERTA_COLORES['resueltos'][0] . '">' . e2(estadoPlural($estado, count($lista)))
                . ' (' . count($lista) . ')</b>: <span style="color:#5b6678">' . $enlaces . '</span></td></tr>';
        }
        $html .= seccionEmail('resueltos', $totalRes, $filas);
    }

    return $html . '<tr><td style="padding:18px 24px 24px;border-top:1px solid #eef1f6">'
        . '<p style="margin:0;color:#8a94a6;font-size:12px;line-height:1.5">Fuente: Dirección ChileCompra – Mercado Público. '
        . 'El puntaje mide afinidad con tu perfil, no probabilidad de adjudicación. Revisa las bases antes de ofertar.</p>'
        . '</td></tr></table></td></tr></table></div>';
}

function e2(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------------ envío */

function nombreCuenta(int $accountId): string
{
    $stmt = getDB()->prepare('SELECT nombre FROM accounts WHERE id = ?');
    $stmt->execute([$accountId]);
    return (string) $stmt->fetchColumn();
}

function enviarChatPendientes(int $accountId): array
{
    $c = configAlertas($accountId);
    $db = getDB();
    if (!$c['chat_activo'] || !$c['chat_configurado']) {
        return ['enviados' => 0];
    }
    // Lo que lleva más de 3 días sin poder enviarse ya no es una alerta útil.
    $db->prepare("UPDATE alertas_eventos SET chat_estado = 'error' WHERE account_id = ? AND chat_estado = 'pendiente' AND created_at < NOW() - INTERVAL 3 DAY")
        ->execute([$accountId]);
    $eventos = eventosConDatos($accountId, 'chat', 30);
    if (!$eventos) {
        return ['enviados' => 0];
    }
    $total = $db->prepare("SELECT COUNT(*) FROM alertas_eventos WHERE account_id = ? AND chat_estado = 'pendiente'");
    $total->execute([$accountId]);
    $restantes = max(0, (int) $total->fetchColumn() - count($eventos));
    $stmt = $db->prepare('SELECT chat_webhook FROM alertas_config WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $r = enviarChat((string) descifrarSecreto($stmt->fetchColumn() ?: null), mensajeChat(nombreCuenta($accountId), $eventos, $restantes));
    if ($r['ok']) {
        $ids = array_column($eventos, 'id');
        $db->prepare("UPDATE alertas_eventos SET chat_estado = 'enviado', chat_enviado_at = NOW() WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute($ids);
        $db->prepare('UPDATE alertas_config SET chat_ultimo_ok_at = NOW(), chat_ultimo_error = NULL WHERE account_id = ?')->execute([$accountId]);
        return ['enviados' => count($ids)];
    }
    $db->prepare('UPDATE alertas_config SET chat_ultimo_error = ? WHERE account_id = ?')->execute([mb_substr($r['error'], 0, 400), $accountId]);
    logMsg('warning', 'Alerta de Google Chat no enviada', ['cuenta' => $accountId, 'error' => $r['error']]);
    return ['enviados' => 0, 'error' => $r['error']];
}

function resumenEmailVencido(array $c): bool
{
    $hoyALaHora = strtotime(date('Y-m-d') . sprintf(' %02d:00:00', $c['resumen_hora']));
    return time() >= $hoyALaHora && ($c['ultimo_resumen_at'] === null || strtotime($c['ultimo_resumen_at']) < $hoyALaHora);
}

function enviarResumenEmail(int $accountId, bool $forzar = false): array
{
    $c = configAlertas($accountId);
    $db = getDB();
    if (!$c['email_activo'] || !$c['emails'] || (!$forzar && !resumenEmailVencido($c))) {
        return ['enviados' => 0];
    }
    $eventos = eventosConDatos($accountId, 'email', 200);
    $agenda = $c['avisar_agenda'] ? agendaDiaria($accountId) : null;
    $db->prepare('UPDATE alertas_config SET ultimo_resumen_at = NOW() WHERE account_id = ?')->execute([$accountId]);
    if (!$eventos && ($agenda === null || agendaVacia($agenda))) {
        return ['enviados' => 0, 'sin_novedades' => true];
    }
    $cuenta = nombreCuenta($accountId);
    $asunto = $eventos ? "Licitador.app: " . count($eventos) . ' novedad' . (count($eventos) === 1 ? '' : 'es') . " para $cuenta"
        : "Licitador.app: tu agenda de cuentas objetivo para $cuenta";
    $html = htmlResumen($cuenta, $eventos, $agenda);
    $errores = [];
    foreach ($c['emails'] as $email) {
        $r = enviarCorreo($email, $asunto, $html);
        if (!$r['ok']) {
            $errores[] = "$email: {$r['error']}";
        }
    }
    if (count($errores) === count($c['emails'])) {
        $db->prepare('UPDATE alertas_config SET email_ultimo_error = ? WHERE account_id = ?')->execute([mb_substr(implode('; ', $errores), 0, 400), $accountId]);
        logMsg('warning', 'Resumen de alertas por correo no enviado', ['cuenta' => $accountId, 'errores' => $errores]);
        return ['enviados' => 0, 'error' => implode('; ', $errores)];
    }
    $ids = array_column($eventos, 'id');
    if ($ids) {
        $db->prepare("UPDATE alertas_eventos SET email_estado = 'enviado', email_enviado_at = NOW() WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
            ->execute($ids);
    }
    $db->prepare('UPDATE alertas_config SET email_ultimo_ok_at = NOW(), email_ultimo_error = ? WHERE account_id = ?')
        ->execute([$errores ? mb_substr(implode('; ', $errores), 0, 400) : null, $accountId]);
    return ['enviados' => count($ids), 'destinatarios' => count($c['emails']) - count($errores)];
}

/** La agenda de Google Chat sale una vez al día, a la hora del resumen. */
function agendaChatVencida(array $c): bool
{
    $hoyALaHora = strtotime(date('Y-m-d') . sprintf(' %02d:00:00', $c['resumen_hora']));
    return time() >= $hoyALaHora && ($c['agenda_chat_at'] === null || strtotime($c['agenda_chat_at']) < $hoyALaHora);
}

function enviarAgendaChat(int $accountId, bool $forzar = false): array
{
    $c = configAlertas($accountId);
    if (!$c['chat_activo'] || !$c['chat_configurado'] || !$c['avisar_agenda'] || (!$forzar && !agendaChatVencida($c))) {
        return ['enviados' => 0];
    }
    $db = getDB();
    $db->prepare('UPDATE alertas_config SET agenda_chat_at = NOW() WHERE account_id = ?')->execute([$accountId]);
    $agenda = agendaDiaria($accountId);
    if (agendaVacia($agenda)) {
        return ['enviados' => 0, 'sin_novedades' => true];
    }
    $stmt = $db->prepare('SELECT chat_webhook FROM alertas_config WHERE account_id = ?');
    $stmt->execute([$accountId]);
    $r = enviarChat((string) descifrarSecreto($stmt->fetchColumn() ?: null), mensajeChatAgenda(nombreCuenta($accountId), $agenda));
    if ($r['ok']) {
        $db->prepare('UPDATE alertas_config SET chat_ultimo_ok_at = NOW(), chat_ultimo_error = NULL WHERE account_id = ?')->execute([$accountId]);
        return ['enviados' => 1];
    }
    $db->prepare('UPDATE alertas_config SET chat_ultimo_error = ? WHERE account_id = ?')->execute([mb_substr($r['error'], 0, 400), $accountId]);
    logMsg('warning', 'Agenda de Google Chat no enviada', ['cuenta' => $accountId, 'error' => $r['error']]);
    return ['enviados' => 0, 'error' => $r['error']];
}

function procesarAlertasCuenta(int $accountId): array
{
    return [
        'account_id' => $accountId,
        'eventos' => generarEventosAlertas($accountId),
        'chat' => enviarChatPendientes($accountId),
        'agenda' => enviarAgendaChat($accountId),
        'email' => enviarResumenEmail($accountId),
    ];
}

function procesarAlertasTodas(): array
{
    $cuentas = getDB()->query("SELECT c.account_id FROM alertas_config c JOIN accounts a ON a.id = c.account_id
        WHERE a.estado = 'activa' AND (c.email_activo = 1 OR c.chat_activo = 1)")->fetchAll(PDO::FETCH_COLUMN);
    return array_map(static fn ($id): array => procesarAlertasCuenta((int) $id), $cuentas);
}

/** Mensaje de prueba por un canal, con la configuración guardada. */
function enviarPruebaAlertas(int $accountId, string $canal): array
{
    $c = configAlertas($accountId);
    $cuenta = nombreCuenta($accountId);
    if ($canal === 'chat') {
        $stmt = getDB()->prepare('SELECT chat_webhook FROM alertas_config WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $url = descifrarSecreto($stmt->fetchColumn() ?: null);
        return $url ? enviarChat($url, ['text' => "*Licitador.app* · Prueba de alertas para $cuenta: este espacio recibirá las oportunidades nuevas, cierres próximos y cambios."])
            : ['ok' => false, 'error' => 'No hay webhook guardado'];
    }
    if (!$c['emails']) {
        return ['ok' => false, 'error' => 'No hay correos configurados'];
    }
    $html = '<div style="font-family:Arial,sans-serif"><h2>Prueba de alertas Licitador.app</h2><p>Este correo recibirá el resumen diario de oportunidades de '
        . e2($cuenta) . ' a las ' . sprintf('%02d:00', $c['resumen_hora']) . ' h.</p></div>';
    $r = ['ok' => false, 'error' => ''];
    foreach ($c['emails'] as $email) {
        $r = enviarCorreo($email, 'Licitador.app: prueba de alertas', $html);
        if (!$r['ok']) {
            return $r;
        }
    }
    return $r;
}
