<?php
/**
 * Boletín del sitio comercial (inbound): cualquier persona se suscribe con su correo desde SITIO_URL (public/boletin.php),
 * confirma con el enlace que le llega (doble confirmación: la fecha de confirmación prueba el consentimiento) y se da de
 * baja con un clic. Plataforma > Boletín lista los suscriptores y exporta los confirmados para la herramienta de envío.
 */

require_once __DIR__ . '/contactos.php';

/** Rubros para segmentar el boletín (los mismos de la portada del sitio). */
const RUBROS_BOLETIN = ['agencias' => 'Agencias y medios', 'eventos' => 'Eventos y producción', 'consultoria' => 'Consultoría y capacitación',
    'tecnologia' => 'Tecnología', 'otro' => 'Otro rubro'];
const VISTAS_BOLETIN = ['confirmado' => 'Confirmados', 'pendiente' => 'Sin confirmar', 'baja' => 'Bajas', 'todos' => 'Todos'];
/** Minutos antes de volver a mandar la confirmación al mismo correo. */
const BOLETIN_REENVIO_MINUTOS = 10;

/** Enlaces del suscriptor en el sitio: confirmar la suscripción y darse de baja. */
function enlaceBoletin(string $accion, string $token): string
{
    return (string) urlSitio('boletin') . '?' . http_build_query([$accion => $token]);
}

/**
 * Suscribe un correo (o reactiva una baja) y le envía la confirmación. Lanza InvalidArgumentException con un mensaje
 * para la persona. No revela si el correo ya estaba: a un confirmado no se le reenvía nada y a un pendiente se le
 * reenvía la confirmación como mucho cada BOLETIN_REENVIO_MINUTOS.
 */
function suscribirBoletin(array $datos, string $ip, ?string $pagina = null): void
{
    $texto = static fn (string $campo, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($datos[$campo] ?? ''))), 0, $max);
    $email = mb_strtolower($texto('email', 190));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Revisa tu correo electrónico.');
    }
    $rubro = isset(RUBROS_BOLETIN[$datos['rubro'] ?? '']) ? (string) $datos['rubro'] : null;
    $utm = array_map(static fn (string $c): ?string => $texto($c, 100) ?: null, ['utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign']);
    $pagina = $pagina !== null ? mb_substr($pagina, 0, 255) : null;

    $db = getDB();
    $previo = $db->prepare('SELECT * FROM suscriptores WHERE email = ?');
    $previo->execute([$email]);
    $s = $previo->fetch();
    if ($s && $s['estado'] === 'confirmado') {
        return;
    }
    if ($s && $s['estado'] === 'pendiente' && $s['confirmacion_enviada_at'] !== null
        && strtotime($s['confirmacion_enviada_at']) > time() - BOLETIN_REENVIO_MINUTOS * 60) {
        return;
    }
    $token = bin2hex(random_bytes(32));
    if ($s) {
        // Pendiente que vuelve a pedirlo o baja que se reactiva: nuevo token y los datos de esta vez.
        $db->prepare("UPDATE suscriptores SET created_at = IF(estado = 'baja', NOW(), created_at), estado = 'pendiente', token = ?,
            rubro = COALESCE(?, rubro), pagina = ?, utm_source = ?, utm_medium = ?, utm_campaign = ?, ip = ?, confirmado_at = NULL, baja_at = NULL WHERE id = ?")
            ->execute([$token, $rubro, $pagina, $utm['utm_source'], $utm['utm_medium'], $utm['utm_campaign'], $ip, $s['id']]);
    } else {
        $db->prepare('INSERT INTO suscriptores (email, rubro, token, pagina, utm_source, utm_medium, utm_campaign, ip) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$email, $rubro, $token, $pagina, $utm['utm_source'], $utm['utm_medium'], $utm['utm_campaign'], $ip]);
    }

    require_once __DIR__ . '/correo.php';
    $confirmar = enlaceBoletin('confirmar', $token);
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;color:#1f2a44;line-height:1.5">'
        . '<h1 style="color:#0055b3;font-size:22px">Confirma tu suscripción</h1>'
        . '<p>Pediste recibir el boletín de Licitador.app: oportunidades, datos del mercado público y guías para venderle al Estado, una vez por semana.</p>'
        . '<p style="margin:28px 0"><a href="' . e($confirmar) . '" style="background:#2f5bff;color:#fff;padding:12px 22px;border-radius:99px;text-decoration:none;font-weight:bold">Sí, quiero recibirlo</a></p>'
        . '<p style="color:#5b6680;font-size:13px">Si no fuiste tú, ignora este correo: sin tu confirmación no te escribiremos.</p></div>';
    $plano = "Confirma tu suscripción al boletín de Licitador.app:\n$confirmar\n\nSi no fuiste tú, ignora este correo: sin tu confirmación no te escribiremos.";
    $r = enviarCorreo($email, 'Confirma tu suscripción al boletín de Licitador.app', $html, $plano);
    if (!$r['ok']) {
        logMsg('error', 'No se pudo enviar la confirmación del boletín: ' . $r['error']);
        throw new RuntimeException('No se pudo enviar la confirmación.');
    }
    $db->prepare('UPDATE suscriptores SET confirmacion_enviada_at = NOW() WHERE email = ?')->execute([$email]);
}

/** Confirma con el token del correo; true si quedó confirmado (también si ya lo estaba). */
function confirmarBoletin(string $token): bool
{
    $s = suscriptorPorToken($token);
    if ($s === null || $s['estado'] === 'baja') {
        return false;
    }
    if ($s['estado'] === 'pendiente') {
        getDB()->prepare("UPDATE suscriptores SET estado = 'confirmado', confirmado_at = NOW() WHERE id = ?")->execute([$s['id']]);
    }
    return true;
}

/** Baja con el token (el del correo de confirmación o el de cada envío); true si el token existe. */
function bajaBoletin(string $token): bool
{
    $s = suscriptorPorToken($token);
    if ($s === null) {
        return false;
    }
    if ($s['estado'] !== 'baja') {
        getDB()->prepare("UPDATE suscriptores SET estado = 'baja', baja_at = NOW() WHERE id = ?")->execute([$s['id']]);
    }
    return true;
}

function suscriptorPorToken(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $st = getDB()->prepare('SELECT * FROM suscriptores WHERE token = ?');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

function listarSuscriptores(string $vista, string $q = '', int $limite = 200): array
{
    $where = [];
    $params = [];
    if ($vista !== 'todos') {
        $where[] = 'estado = ?';
        $params[] = $vista;
    }
    if ($q !== '') {
        $where[] = '(email LIKE ? OR pagina LIKE ? OR utm_campaign LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $st = getDB()->prepare('SELECT * FROM suscriptores' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limite));
    $st->execute($params);
    return $st->fetchAll();
}

/** Conteos por estado, confirmados en 30 días y de dónde vienen los confirmados (página o campaña). */
function resumenBoletin(): array
{
    $db = getDB();
    $r = ['confirmado' => 0, 'pendiente' => 0, 'baja' => 0];
    foreach ($db->query('SELECT estado, COUNT(*) n FROM suscriptores GROUP BY estado') as $f) {
        $r[$f['estado']] = (int) $f['n'];
    }
    $r['todos'] = array_sum($r);
    $r['ultimos_30'] = (int) $db->query("SELECT COUNT(*) FROM suscriptores WHERE estado = 'confirmado' AND confirmado_at >= NOW() - INTERVAL 30 DAY")->fetchColumn();
    $r['origenes'] = $db->query("SELECT COALESCE(utm_campaign, pagina, 'Sin dato') origen, COUNT(*) n FROM suscriptores WHERE estado = 'confirmado'
        GROUP BY origen ORDER BY n DESC LIMIT 5")->fetchAll();
    return $r;
}

/** CSV de confirmados para importar en la herramienta de envío; incluye el enlace de baja de cada uno. */
function csvBoletin(): string
{
    $f = fopen('php://temp', 'r+');
    fputcsv($f, ['email', 'rubro', 'confirmado_at', 'origen', 'utm_source', 'utm_medium', 'utm_campaign', 'enlace_baja']);
    foreach (getDB()->query("SELECT * FROM suscriptores WHERE estado = 'confirmado' ORDER BY confirmado_at") as $s) {
        // Las UTM las escribe cualquiera en la URL: una celda que empieza con = + - @ se neutraliza para Excel.
        fputcsv($f, array_map(static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v,
            [$s['email'], RUBROS_BOLETIN[$s['rubro']] ?? '', $s['confirmado_at'], $s['pagina'] ?? '', $s['utm_source'] ?? '', $s['utm_medium'] ?? '',
                $s['utm_campaign'] ?? '', enlaceBoletin('baja', $s['token'])]));
    }
    rewind($f);
    return "\xEF\xBB\xBF" . stream_get_contents($f);
}
