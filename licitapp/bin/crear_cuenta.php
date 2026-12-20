<?php
/**
 * Alta de empresas y API keys mientras no exista el panel web.
 *
 *   php bin/crear_cuenta.php --nombre="Cebra" --perfil=tests/fixtures/perfil_cebra.json
 *       crea la cuenta, guarda el perfil y emite una API key (se muestra UNA vez)
 *   php bin/crear_cuenta.php --cuenta=1 --perfil=perfil.json     actualiza el perfil
 *   php bin/crear_cuenta.php --cuenta=1 --nueva-key[=nombre]      emite otra key
 *   php bin/crear_cuenta.php --cuenta=1 --usuario=ana@cebra.test --nombre-usuario="Ana" [--rol=admin]
 *       crea un usuario del panel; la contraseña inicial se muestra UNA vez
 *   php bin/crear_cuenta.php --revocar-key=PREFIJO                revoca una key
 *   php bin/crear_cuenta.php --restablecer-clave=ana@cebra.test     contraseña nueva para un usuario del panel (se muestra UNA vez)
 *   php bin/crear_cuenta.php --listar                            cuentas
 *   php bin/crear_cuenta.php --listar-usuarios                   usuarios del panel (correo, rol, cuenta)
 *   php bin/crear_cuenta.php --superadmin=ana@cebra.test           da acceso de administrador de la plataforma (página Sistema)
 *   php bin/crear_cuenta.php --quitar-superadmin=ana@cebra.test    lo quita
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/afinidad.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/web.php';
soloCli();

$args = argumentos($argv);
$db = getDB();

function leerPerfil(string $ruta): array
{
    $datos = json_decode((string) @file_get_contents($ruta), true);
    if (!is_array($datos)) {
        fwrite(STDERR, "No se pudo leer el perfil JSON: $ruta\n");
        exit(1);
    }
    return $datos;
}

if (isset($args['listar'])) {
    $filas = $db->query("SELECT a.id, a.nombre, a.estado, p.version AS perfil_v,
            (SELECT COUNT(*) FROM api_keys k WHERE k.account_id = a.id AND k.revoked_at IS NULL) AS keys_activas,
            (SELECT COUNT(*) FROM oportunidades o WHERE o.account_id = a.id) AS oportunidades
        FROM accounts a LEFT JOIN perfiles p ON p.account_id = a.id ORDER BY a.id")->fetchAll();
    foreach ($filas as $f) {
        printf("#%d %-30s %-10s perfil v%s  keys:%d  oportunidades:%d\n", $f['id'], $f['nombre'], $f['estado'],
            $f['perfil_v'] ?? '-', $f['keys_activas'], $f['oportunidades']);
    }
    exit(0);
}

if (isset($args['revocar-key'])) {
    $stmt = $db->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE prefijo = ? AND revoked_at IS NULL');
    $stmt->execute([(string) $args['revocar-key']]);
    echo $stmt->rowCount() ? "Key revocada\n" : "No se encontró una key activa con ese prefijo\n";
    exit(0);
}

// Para quien olvidó su contraseña y no hay otro administrador que la restablezca desde Usuarios.
if (isset($args['restablecer-clave'])) {
    $stmt = $db->prepare('SELECT id, account_id, email FROM usuarios WHERE email = ?');
    $stmt->execute([mb_strtolower(trim((string) $args['restablecer-clave']))]);
    $u = $stmt->fetch();
    if (!$u) {
        fwrite(STDERR, "No hay un usuario del panel con ese correo. Revisa los correos con --listar-usuarios\n");
        exit(1);
    }
    $clave = restablecerClave((int) $u['account_id'], (int) $u['id']);
    // Los intentos fallidos previos no deben bloquear el ingreso con la contraseña nueva.
    $db->prepare('DELETE FROM rate_limits WHERE clave = ?')->execute(['login-email:' . sha1($u['email'])]);
    echo "\nUsuario del panel: {$u['email']}\nContraseña nueva (guárdala ahora, no se vuelve a mostrar):\n  $clave\n";
    exit(0);
}

if (isset($args['listar-usuarios'])) {
    foreach ($db->query('SELECT u.email, u.rol, u.es_superadmin, u.activo, a.nombre AS cuenta FROM usuarios u JOIN accounts a ON a.id = u.account_id ORDER BY a.id, u.id') as $f) {
        printf("%-40s %-8s %-11s %-9s %s\n", $f['email'], $f['rol'], (int) $f['es_superadmin'] ? 'plataforma' : '', (int) $f['activo'] ? 'activo' : 'inactivo', $f['cuenta']);
    }
    exit(0);
}

// Administrador de la plataforma: solo por línea de comandos (nunca desde el panel).
if (isset($args['superadmin']) || isset($args['quitar-superadmin'])) {
    $dar = isset($args['superadmin']);
    $email = mb_strtolower(trim((string) ($dar ? $args['superadmin'] : $args['quitar-superadmin'])));
    $existe = $db->prepare('SELECT COUNT(*) FROM usuarios WHERE email = ?');
    $existe->execute([$email]);
    if (!(int) $existe->fetchColumn()) {
        fwrite(STDERR, "No hay un usuario del panel con ese correo. Revisa los correos con --listar-usuarios\n");
        exit(1);
    }
    $db->prepare('UPDATE usuarios SET es_superadmin = ? WHERE email = ?')->execute([$dar ? 1 : 0, $email]);
    echo $dar ? "Listo: $email ve la página Sistema y puede actualizar los datos de la plataforma.\n" : "Listo: $email ya no es administrador de la plataforma.\n";
    exit(0);
}

if (isset($args['nombre'])) {
    $db->prepare('INSERT INTO accounts (nombre) VALUES (?)')->execute([trim((string) $args['nombre'])]);
    $cuentaId = (int) $db->lastInsertId();
    echo "Cuenta #$cuentaId creada\n";
    $args['nueva-key'] = $args['nueva-key'] ?? true;
} elseif (isset($args['cuenta'])) {
    $cuentaId = (int) $args['cuenta'];
    $existe = $db->prepare('SELECT COUNT(*) FROM accounts WHERE id = ?');
    $existe->execute([$cuentaId]);
    if (!(int) $existe->fetchColumn()) {
        fwrite(STDERR, "La cuenta #$cuentaId no existe\n");
        exit(1);
    }
} else {
    fwrite(STDERR, "Indicar --nombre, --cuenta, --revocar-key, --restablecer-clave, --superadmin, --listar o --listar-usuarios\n");
    exit(1);
}

if (isset($args['perfil'])) {
    guardarPerfil($cuentaId, leerPerfil((string) $args['perfil']));
    echo "Perfil guardado (v" . cargarPerfil($cuentaId)['version'] . ")\n";
    $r = recalcularAfinidadCuenta($cuentaId, true);
    echo "Afinidad calculada: {$r['oportunidades']} oportunidades abiertas ({$r['sobre_umbral']} sobre el umbral)\n";
}

if (isset($args['usuario'])) {
    try {
        $nuevo = crearUsuario($cuentaId, (string) $args['usuario'], (string) ($args['nombre-usuario'] ?? $args['usuario']),
            (string) ($args['rol'] ?? 'admin'));
        echo "\nUsuario del panel: {$nuevo['email']}\nContraseña inicial (guárdala ahora, no se vuelve a mostrar):\n  {$nuevo['clave']}\n";
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}

if (isset($args['nueva-key'])) {
    $nombreKey = is_string($args['nueva-key']) ? $args['nueva-key'] : 'principal';
    $key = emitirApiKey($cuentaId, $nombreKey);
    echo "\nAPI key (guárdala ahora, no se vuelve a mostrar):\n  $key\n\n";
}
