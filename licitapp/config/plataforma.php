<?php
/**
 * Administración de la plataforma (superadministrador): empresas (cuentas) con su estado, plan y actividad,
 * ajustes globales y registro público de empresas nuevas.
 *
 * Estados de una empresa: activa (entra al panel, la API y los crons), pendiente (se registró sola y espera
 * aprobación) y suspendida (sin acceso; sus datos se conservan). Todo el sistema filtra por estado = 'activa'.
 */

/** Planes: por ahora solo informativos (no limitan funciones); sirven para ordenar la cartera de clientes. */
const PLANES = ['piloto' => 'Piloto', 'prueba' => 'Prueba', 'cliente' => 'Cliente', 'interno' => 'Interno'];
const ESTADOS_EMPRESA = ['activa' => 'Activa', 'pendiente' => 'Pendiente', 'suspendida' => 'Suspendida'];

/** Ajustes globales con su valor por defecto (texto, como se guardan). */
const AJUSTES_PLATAFORMA = [
    'registro_abierto' => '0',      // 1: cualquiera puede crear una empresa desde registro.php
    'registro_aprobacion' => '1',   // 1: la empresa registrada queda pendiente hasta que la plataforma la apruebe
    'registro_plan' => 'prueba',    // plan con que nace una empresa registrada
    'registro_aviso' => '',         // correo que recibe el aviso de cada registro nuevo (vacío = sin aviso)
    // Correo / SMTP: vacío = se usa lo del .env (MAIL_*). Si se configura aquí, tiene prioridad sobre el .env.
    'mail_transport' => '',         // vacío | log | smtp | sendmail | mail
    'smtp_host' => '',
    'smtp_port' => '',              // 1-65535
    'smtp_security' => '',          // vacío | tls | ssl | none
    'smtp_user' => '',
    'smtp_pass' => '',              // SIEMPRE cifrada (enc:v1:…); nunca se guarda ni se muestra en claro
    'mail_from' => '',              // dirección de origen
    'mail_from_name' => '',         // nombre visible del remitente
];

function ajustePlataforma(string $clave): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = getDB()->query('SELECT clave, valor FROM ajustes_plataforma')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return (string) ($cache[$clave] ?? AJUSTES_PLATAFORMA[$clave] ?? '');
}

/** Guarda ajustes conocidos (ignora claves que no existen); valida plan, correos y SMTP. */
function guardarAjustesPlataforma(array $valores, int $usuarioId): void
{
    $guardar = getDB()->prepare('INSERT INTO ajustes_plataforma (clave, valor, usuario_id) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE valor = VALUES(valor), usuario_id = VALUES(usuario_id)');

    foreach (array_intersect_key($valores, AJUSTES_PLATAFORMA) as $clave => $valor) {
        if ($clave === 'smtp_pass') {
            continue; // se trata aparte: cifrada y se conserva si viene vacía (ver más abajo)
        }
        $valor = trim((string) $valor);
        $valor = match ($clave) {
            'registro_abierto', 'registro_aprobacion' => $valor === '1' ? '1' : '0',
            'registro_plan' => isset(PLANES[$valor]) ? $valor : throw new InvalidArgumentException('Plan desconocido.'),
            'registro_aviso', 'mail_from' => $valor === '' || filter_var($valor, FILTER_VALIDATE_EMAIL) ? mb_strtolower($valor)
                : throw new InvalidArgumentException('El correo no es válido.'),
            'mail_transport' => $valor === '' || in_array($valor, ['log', 'smtp', 'sendmail', 'mail'], true) ? $valor
                : throw new InvalidArgumentException('Transporte de correo desconocido.'),
            'smtp_security' => $valor === '' || in_array($valor, ['tls', 'ssl', 'none'], true) ? $valor
                : throw new InvalidArgumentException('Seguridad SMTP desconocida.'),
            'smtp_port' => $valor === '' || (ctype_digit($valor) && (int) $valor >= 1 && (int) $valor <= 65535) ? $valor
                : throw new InvalidArgumentException('El puerto SMTP debe ser un número entre 1 y 65535.'),
            default => $valor,
        };
        $guardar->execute([$clave, $valor, $usuarioId]);
    }

    // Contraseña SMTP: se guarda cifrada y nunca se vuelve a mostrar. Si llega vacía se conserva la guardada;
    // la marca "borrar_smtp_pass" la deja en blanco; un valor nuevo la reemplaza (cifrado).
    if (array_key_exists('smtp_pass', $valores) || !empty($valores['borrar_smtp_pass'])) {
        $nueva = trim((string) ($valores['smtp_pass'] ?? ''));
        if (!empty($valores['borrar_smtp_pass'])) {
            $guardar->execute(['smtp_pass', '', $usuarioId]);
        } elseif ($nueva !== '') {
            require_once __DIR__ . '/crypto.php';
            $guardar->execute(['smtp_pass', (string) cifrarSecreto($nueva), $usuarioId]);
        }
        // vacía y sin "borrar": no se toca la que ya estaba guardada
    }
}

/**
 * Empresas con lo que la plataforma necesita para administrarlas: usuarios, administradores, último acceso,
 * perfil, actividad (seguimiento y cuentas objetivo) y API keys. Filtros: q (nombre o correo), estado.
 */
function listarEmpresas(array $f = []): array
{
    $sql = "SELECT a.*,
            (SELECT COUNT(*) FROM usuarios u WHERE u.account_id = a.id AND u.activo = 1) AS usuarios,
            (SELECT GROUP_CONCAT(u.email ORDER BY u.id SEPARATOR ', ') FROM usuarios u WHERE u.account_id = a.id AND u.rol = 'admin' AND u.activo = 1) AS admins,
            (SELECT MAX(u.ultimo_login_at) FROM usuarios u WHERE u.account_id = a.id) AS ultimo_acceso,
            (SELECT COUNT(*) FROM perfiles p WHERE p.account_id = a.id) AS con_perfil,
            (SELECT COUNT(*) FROM decisiones d WHERE d.account_id = a.id AND d.seguimiento IN ('interesa', 'preparando', 'postulada', 'ganada', 'perdida')) AS seguimiento,
            (SELECT COUNT(*) FROM cuentas_objetivo c WHERE c.account_id = a.id AND c.archivada_at IS NULL) AS cuentas_objetivo,
            (SELECT COUNT(*) FROM api_keys k WHERE k.account_id = a.id AND k.revoked_at IS NULL) AS api_keys
        FROM accounts a WHERE 1 = 1";
    $params = [];
    if (!empty($f['estado']) && isset(ESTADOS_EMPRESA[$f['estado']])) {
        $sql .= ' AND a.estado = ?';
        $params[] = $f['estado'];
    }
    if (($f['q'] ?? '') !== '') {
        $sql .= ' AND (a.nombre LIKE ? OR EXISTS (SELECT 1 FROM usuarios u WHERE u.account_id = a.id AND u.email LIKE ?))';
        $params[] = '%' . $f['q'] . '%';
        $params[] = '%' . $f['q'] . '%';
    }
    $stmt = getDB()->prepare($sql . " ORDER BY a.estado = 'pendiente' DESC, a.created_at DESC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Totales para el resumen de Empresas. */
function resumenEmpresas(): array
{
    $db = getDB();
    $r = array_merge(array_fill_keys(array_keys(ESTADOS_EMPRESA), 0), $db->query('SELECT estado, COUNT(*) FROM accounts GROUP BY estado')->fetchAll(PDO::FETCH_KEY_PAIR));
    return array_map('intval', $r) + [
        'total' => (int) array_sum($r),
        'usuarios' => (int) $db->query("SELECT COUNT(*) FROM usuarios u JOIN accounts a ON a.id = u.account_id WHERE u.activo = 1 AND a.estado = 'activa'")->fetchColumn(),
        'registradas_30d' => (int) $db->query("SELECT COUNT(*) FROM accounts WHERE origen = 'registro' AND created_at >= NOW() - INTERVAL 30 DAY")->fetchColumn(),
        'activas_7d' => (int) $db->query('SELECT COUNT(DISTINCT account_id) FROM usuarios WHERE ultimo_login_at >= NOW() - INTERVAL 7 DAY')->fetchColumn(),
    ];
}

function empresaPorId(int $id): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM accounts WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/**
 * Crea una empresa con su primer usuario (administrador). Sin contraseña, se genera una (se devuelve una vez).
 * Todo o nada: si el correo ya existe, no queda una empresa huérfana.
 */
function crearEmpresa(string $nombre, string $plan, string $nombreUsuario, string $email, ?string $clave = null,
    string $estado = 'activa', string $origen = 'plataforma', string $tipo = 'ofertante', ?string $whatsapp = null): array
{
    $nombre = trim($nombre);
    if ($nombre === '' || mb_strlen($nombre) > 190) {
        throw new InvalidArgumentException('Escribe el nombre de la empresa (hasta 190 caracteres).');
    }
    if (!isset(PLANES[$plan])) {
        throw new InvalidArgumentException('Plan desconocido.');
    }
    if (!in_array($tipo, ['ofertante', 'demandante'], true)) {
        throw new InvalidArgumentException('Tipo de cuenta desconocido.');
    }
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO accounts (nombre, estado, plan, origen, tipo, estado_at) VALUES (?, ?, ?, ?, ?, NOW())')
            ->execute([$nombre, $estado, $plan, $origen, $tipo]);
        $id = (int) $db->lastInsertId();
        $usuario = crearUsuario($id, $email, $nombreUsuario, 'admin', $clave);
        // Si llega un WhatsApp (ya normalizado por quien llama), lo ata al primer admin y enciende el agente.
        // El índice único uq_whatsapp_phone (sql/031) rechaza un número repetido: se traduce a un error claro
        // y la transacción deshace también la cuenta recién creada.
        if ($whatsapp !== null && $whatsapp !== '') {
            try {
                $db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')
                    ->execute([$whatsapp, $usuario['id']]);
            } catch (PDOException $e) {
                throw new InvalidArgumentException('Ese número de WhatsApp ya está registrado por otra persona. Usa otro o déjalo en blanco.');
            }
            // Consentimiento explícito de WhatsApp (journey, paso 2): al dejar el número y encender el agente, la
            // persona dio su opt-in; se registra con fecha y origen para probarlo (Ley 21.719). config/agente_wa.php.
            require_once __DIR__ . '/agente_wa.php';
            registrarConsentimientoWa($id, (int) $usuario['id'], $whatsapp, 'opt_in',
                $origen === 'registro' ? 'registro' : 'plataforma', CONSENTIMIENTO_WA_VERSION, (int) $usuario['id']);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return ['id' => $id, 'usuario' => $usuario];
}

/**
 * Cambia el estado de una empresa (aprobar = pasar a activa). No se puede suspender la empresa de quien lo hace:
 * se quedaría sin acceso a la plataforma.
 */
function cambiarEstadoEmpresa(int $id, string $estado, array $actor): void
{
    if (!isset(ESTADOS_EMPRESA[$estado])) {
        throw new InvalidArgumentException('Estado desconocido.');
    }
    if ($id === (int) $actor['account_id'] && $estado !== 'activa') {
        throw new InvalidArgumentException('No puedes suspender tu propia empresa: perderías el acceso a la plataforma.');
    }
    $stmt = getDB()->prepare('UPDATE accounts SET estado = ?, estado_at = NOW() WHERE id = ?');
    $stmt->execute([$estado, $id]);
    if ($stmt->rowCount() === 0 && empresaPorId($id) === null) {
        throw new InvalidArgumentException('La empresa no existe.');
    }
}

function cambiarPlanEmpresa(int $id, string $plan, ?string $nota = null): void
{
    if (!isset(PLANES[$plan])) {
        throw new InvalidArgumentException('Plan desconocido.');
    }
    if ($nota !== null && mb_strlen($nota) > 500) {
        throw new InvalidArgumentException('La nota puede tener hasta 500 caracteres.');
    }
    getDB()->prepare('UPDATE accounts SET plan = ?, nota = ? WHERE id = ?')->execute([$plan, $nota !== null && trim($nota) !== '' ? trim($nota) : null, $id]);
}

/**
 * Registro público de una empresa nueva (registro.php). Respeta los ajustes: si está cerrado, lanza; con
 * aprobación, la empresa queda pendiente. Exige aceptar los términos y la política de privacidad (se guarda la fecha
 * en el usuario). Avisa por correo al responsable configurado.
 */
function registrarEmpresa(string $empresa, string $nombre, string $email, string $clave, bool $aceptaTerminos = false,
    string $tipo = 'ofertante', ?string $whatsapp = null): array
{
    if (ajustePlataforma('registro_abierto') !== '1') {
        throw new InvalidArgumentException('El registro de empresas no está disponible.');
    }
    if (!$aceptaTerminos) {
        throw new InvalidArgumentException('Para crear la cuenta debes aceptar los términos y la política de privacidad.');
    }
    if (mb_strlen($clave) < 10) {
        throw new InvalidArgumentException('La contraseña debe tener al menos 10 caracteres.');
    }
    if (trim($nombre) === '') {
        throw new InvalidArgumentException('Escribe tu nombre.');
    }
    if (!in_array($tipo, ['ofertante', 'demandante'], true)) {
        throw new InvalidArgumentException('Elige si tu empresa busca licitaciones (ofertante) o las publica (demandante).');
    }
    // WhatsApp opcional: si viene, se normaliza a E.164 solo dígitos (misma función del agente, config/agente_wa.php).
    // Un texto que no parece número se rechaza con un mensaje claro en vez de guardarse a medias.
    $numero = null;
    if ($whatsapp !== null && trim($whatsapp) !== '') {
        require_once __DIR__ . '/agente_wa.php';
        $numero = normalizarWhatsapp($whatsapp);
        if ($numero === null) {
            throw new InvalidArgumentException('El WhatsApp no parece válido. Escríbelo con el código de país, por ejemplo +56 9 1234 5678, o déjalo en blanco.');
        }
    }
    $pendiente = ajustePlataforma('registro_aprobacion') === '1';
    $r = crearEmpresa($empresa, ajustePlataforma('registro_plan'), $nombre, $email, $clave, $pendiente ? 'pendiente' : 'activa', 'registro', $tipo, $numero);
    getDB()->prepare('UPDATE usuarios SET terminos_aceptados_at = NOW() WHERE id = ?')->execute([$r['usuario']['id']]);
    $aviso = ajustePlataforma('registro_aviso');
    if ($aviso !== '') {
        require_once __DIR__ . '/correo.php';
        $texto = 'Nueva empresa registrada: ' . trim($empresa) . ' (' . mb_strtolower(trim($email)) . ').'
            . ($pendiente ? ' Está pendiente de aprobación en Plataforma > Empresas.' : ' Ya tiene acceso.');
        try {
            enviarCorreo($aviso, 'Licitador.app: nueva empresa registrada', '<p>' . e($texto) . '</p>', $texto);
        } catch (Throwable $e) {
            logMsg('error', 'No se pudo avisar el registro: ' . $e->getMessage());
        }
    }
    return $r + ['pendiente' => $pendiente];
}

/**
 * Empresas por aprobar en el menú de Administración.
 */
function pendientesPlataforma(): array
{
    $db = getDB();
    return [
        'empresas' => (int) $db->query("SELECT COUNT(*) FROM accounts WHERE estado = 'pendiente'")->fetchColumn(),
    ];
}
