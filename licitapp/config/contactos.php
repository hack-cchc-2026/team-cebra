<?php
/**
 * Contactos del sitio comercial (lista de acceso anticipado, demo o consulta): los recibe public/contacto.php desde
 * SITIO_URL, se guardan en la tabla contactos, avisan por correo al responsable de Registro y ajustes, y el administrador de la
 * plataforma los atiende en Plataforma > Contactos (nota, atendido, crear la empresa con sus datos).
 */

require_once __DIR__ . '/plataforma.php';

/** 'cotizacion' queda solo para los contactos antiguos: el sitio ya no ofrece planes con precio. */
const INTERESES_CONTACTO = ['acceso' => 'Acceso anticipado', 'demo' => 'Agendar una demo', 'cotizacion' => 'Cotizar un plan', 'consulta' => 'Otra consulta'];

/** Correos gratuitos o personales: el acceso anticipado es solo con correo de empresa. */
const DOMINIOS_CORREO_PERSONAL = ['gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.cl', 'hotmail.es', 'outlook.com', 'outlook.cl', 'outlook.es',
    'live.com', 'live.cl', 'msn.com', 'yahoo.com', 'yahoo.es', 'yahoo.cl', 'ymail.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com',
    'protonmail.com', 'proton.me', 'gmx.com', 'mail.com', 'zoho.com', 'yandex.com', 'tutanota.com'];
const VISTAS_CONTACTOS = ['pendientes' => 'Pendientes', 'acceso' => 'Lista de acceso', 'atendidos' => 'Atendidos', 'todos' => 'Todos'];

/** URL del sitio comercial (SITIO_URL, sin barra final) con una ruta; null si no está configurado. */
function urlSitio(string $ruta = ''): ?string
{
    $base = rtrim((string) env('SITIO_URL', ''), '/');
    return $base === '' ? null : $base . ($ruta !== '' ? '/' . ltrim($ruta, '/') : '');
}

/**
 * true si la petición viene del sitio comercial: el host de Origin (o, si falta, de Referer) es el de SITIO_URL.
 * Frena formularios armados en otros sitios que publiquen contra contacto.php.
 */
function vieneDelSitio(): bool
{
    $sitio = urlSitio();
    $origen = (string) ($_SERVER['HTTP_ORIGIN'] ?? '') ?: (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($sitio === null || $origen === '' || $origen === 'null') {
        return false;
    }
    $a = parse_url($sitio);
    $b = parse_url($origen);
    return isset($a['host'], $b['host']) && strcasecmp($a['host'], $b['host']) === 0
        && ($a['scheme'] ?? 'https') === ($b['scheme'] ?? '') && ($a['port'] ?? null) === ($b['port'] ?? null);
}

/** true si el correo es de un dominio de empresa (no de un servicio de correo gratuito). */
function esCorreoCorporativo(string $email): bool
{
    $dominio = mb_strtolower(substr(strrchr($email, '@') ?: '', 1));
    return $dominio !== '' && !in_array($dominio, DOMINIOS_CORREO_PERSONAL, true);
}

/**
 * Valida y guarda un contacto; avisa al responsable. Lanza InvalidArgumentException con un mensaje para la persona.
 * La lista de acceso anticipado pide solo un correo corporativo (nombre y empresa son opcionales; sin empresa se usa el
 * dominio) y no duplica: si el correo ya está en la lista pendiente, devuelve ese contacto sin volver a avisar.
 */
function registrarContacto(array $datos, string $ip, ?string $pagina = null): int
{
    $texto = static fn (string $campo, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($datos[$campo] ?? ''))), 0, $max);
    $c = [
        'nombre' => $texto('nombre', 120),
        'empresa' => $texto('empresa', 190),
        'email' => mb_strtolower($texto('email', 190)),
        'telefono' => $texto('telefono', 40),
        'rubro' => $texto('rubro', 190),
        'mensaje' => mb_substr(trim((string) ($datos['mensaje'] ?? '')), 0, 2000),
        'interes' => isset(INTERESES_CONTACTO[$datos['interes'] ?? '']) ? (string) $datos['interes'] : 'demo',
    ];
    if ($c['interes'] === 'acceso') {
        if (!filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Revisa tu correo electrónico.');
        }
        if (!esCorreoCorporativo($c['email'])) {
            throw new InvalidArgumentException('Usa el correo de tu empresa: el acceso anticipado es solo para correos corporativos.');
        }
        $previo = getDB()->prepare("SELECT id FROM contactos WHERE email = ? AND interes = 'acceso' AND atendido_at IS NULL LIMIT 1");
        $previo->execute([$c['email']]);
        if ($id = $previo->fetchColumn()) {
            return (int) $id;
        }
        $c['empresa'] = $c['empresa'] !== '' ? $c['empresa'] : substr(strrchr($c['email'], '@'), 1);
    } elseif (mb_strlen($c['nombre']) < 2) {
        throw new InvalidArgumentException('Escribe tu nombre.');
    }
    if (mb_strlen($c['empresa']) < 2) {
        throw new InvalidArgumentException('Escribe el nombre de tu empresa.');
    }
    if (!filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Revisa tu correo electrónico.');
    }
    if ($c['telefono'] !== '' && !preg_match('/^[0-9+()\s.-]{6,40}$/', $c['telefono'])) {
        throw new InvalidArgumentException('Revisa el teléfono (solo números, espacios y +).');
    }
    getDB()->prepare('INSERT INTO contactos (nombre, empresa, email, telefono, rubro, mensaje, interes, pagina, ip) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$c['nombre'], $c['empresa'], $c['email'], $c['telefono'] ?: null, $c['rubro'] ?: null, $c['mensaje'] ?: null, $c['interes'],
            $pagina !== null ? mb_substr($pagina, 0, 255) : null, $ip]);
    $id = (int) getDB()->lastInsertId();

    $aviso = ajustePlataforma('registro_aviso');
    if ($aviso !== '') {
        require_once __DIR__ . '/correo.php';
        $lineas = ['Interés' => INTERESES_CONTACTO[$c['interes']], 'Nombre' => $c['nombre'], 'Empresa' => $c['empresa'], 'Correo' => $c['email'],
            'Teléfono' => $c['telefono'] ?: '—', 'Rubro' => $c['rubro'] ?: '—', 'Mensaje' => $c['mensaje'] ?: '—'];
        $textoPlano = implode("\n", array_map(static fn ($k, $v): string => "$k: $v", array_keys($lineas), $lineas)) . "\n\nAtiéndelo en Plataforma > Contactos.";
        $html = '<p>Nuevo contacto desde el sitio:</p><ul>' . implode('', array_map(static fn ($k, $v): string => '<li><strong>' . e($k) . ':</strong> ' . nl2br(e($v)) . '</li>',
            array_keys($lineas), $lineas)) . '</ul><p>Atiéndelo en Plataforma &gt; Contactos.</p>';
        try {
            enviarCorreo($aviso, 'Licitador.app: ' . mb_strtolower(INTERESES_CONTACTO[$c['interes']]) . ' de ' . $c['empresa'], $html, $textoPlano);
        } catch (Throwable $e) {
            logMsg('error', 'No se pudo avisar el contacto: ' . $e->getMessage());
        }
    }
    return $id;
}

function listarContactos(string $vista, string $q = '', int $limite = 100): array
{
    $sql = 'SELECT c.*, u.nombre AS atendido_por_nombre, a.nombre AS empresa_creada FROM contactos c
        LEFT JOIN usuarios u ON u.id = c.atendido_por LEFT JOIN accounts a ON a.id = c.account_id WHERE 1 = 1';
    $params = [];
    if ($vista === 'pendientes') {
        $sql .= ' AND c.atendido_at IS NULL';
    } elseif ($vista === 'acceso') {
        $sql .= " AND c.interes = 'acceso' AND c.atendido_at IS NULL";
    } elseif ($vista === 'atendidos') {
        $sql .= ' AND c.atendido_at IS NOT NULL';
    }
    if ($q !== '') {
        $sql .= ' AND (c.nombre LIKE ? OR c.empresa LIKE ? OR c.email LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $stmt = getDB()->prepare($sql . ' ORDER BY c.atendido_at IS NULL DESC, c.created_at DESC LIMIT ' . max(1, $limite));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Conteos por vista (pendientes, atendidos, todos) y recibidos en 30 días. */
function conteosContactos(): array
{
    $r = getDB()->query('SELECT SUM(atendido_at IS NULL) AS pendientes, SUM(interes = \'acceso\' AND atendido_at IS NULL) AS acceso, SUM(atendido_at IS NOT NULL) AS atendidos, COUNT(*) AS todos,
        SUM(created_at >= NOW() - INTERVAL 30 DAY) AS ultimos_30 FROM contactos')->fetch();
    return array_map('intval', $r ?: []);
}

function contactoPorId(int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM contactos WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Marca un contacto como atendido (o lo reabre) y guarda la nota. */
function atenderContacto(int $id, array $actor, bool $atendido, string $nota): void
{
    if (contactoPorId($id) === null) {
        throw new InvalidArgumentException('Ese contacto no existe.');
    }
    getDB()->prepare('UPDATE contactos SET atendido_at = ' . ($atendido ? 'COALESCE(atendido_at, NOW())' : 'NULL') . ', atendido_por = ?, nota = ? WHERE id = ?')
        ->execute([$atendido ? (int) $actor['id'] : null, mb_substr(trim($nota), 0, 2000) ?: null, $id]);
}

/**
 * Crea la empresa del contacto (plan de prueba, activa) con su primer usuario administrador y deja el contacto
 * atendido y enlazado. Devuelve lo de crearEmpresa (con la contraseña inicial, que se muestra una vez).
 */
function crearEmpresaDesdeContacto(int $id, array $actor): array
{
    $c = contactoPorId($id);
    if ($c === null) {
        throw new InvalidArgumentException('Ese contacto no existe.');
    }
    if ($c['account_id'] !== null) {
        throw new InvalidArgumentException('Ya se creó una empresa para este contacto.');
    }
    // En la lista de acceso el nombre es opcional: se usa la parte local del correo hasta que la persona lo cambie.
    $r = crearEmpresa($c['empresa'], 'prueba', $c['nombre'] !== '' ? $c['nombre'] : strstr($c['email'], '@', true), $c['email']);
    getDB()->prepare('UPDATE contactos SET account_id = ?, atendido_at = COALESCE(atendido_at, NOW()), atendido_por = ? WHERE id = ?')
        ->execute([$r['id'], (int) $actor['id'], $id]);
    return $r;
}
