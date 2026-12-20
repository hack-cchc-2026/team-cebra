<?php
/**
 * Enlace en vivo de una propuesta comercial: GET /propuesta.php?t=<token de 43 caracteres>.
 *
 * Sin sesión y SOLO LECTURA: no hay formularios ni acciones, no enlaza al panel ni a otras licitaciones/documentos, y
 * solo muestra la estructura guardada de la versión ligada al token (config/vistas_propuesta_comercial.php). Si el
 * enlace no existe, expiró o fue revocado, responde 404/410 sin decir de qué cuenta era. noindex, no-store,
 * no-referrer, sin iframes. Cada apertura válida queda registrada (cuándo y cuántas veces) para el oferente.
 *
 * Incremento 10 (fases): muestra en qué fase está la propuesta. Un enlace de VALIDACIÓN (proposito='validacion', Fase 2)
 * pinta la MAQUETA sobria y un único formulario para que el cliente apruebe o deje observaciones (POST a esta misma
 * página, ligado al enlace, la versión y el hash del texto mostrado; una decisión por enlace). En la Fase 3 la versión
 * final se pinta con el KV oficial y el sello de quién validó y cuándo.
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/propuesta_enlaces.php';
require_once __DIR__ . '/../config/vistas_propuesta_comercial.php';
require_once __DIR__ . '/../config/propuesta_fases.php';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$r = resolverEnlacePropuesta($_GET['t'] ?? null);
$esValidacion = $r['estado'] === 'vigente' && ($r['enlace']['proposito'] ?? 'lectura') === 'validacion' && fasesPropuestaDisponibles();
// Solo el enlace de validación acepta un POST (su formulario); el resto sigue siendo de solo lectura.
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; script-src 'self'; base-uri 'none'; form-action " . ($esValidacion ? "'self'" : "'none'") . "; frame-ancestors 'none'");

if (!in_array($metodo, $esValidacion ? ['GET', 'HEAD', 'POST'] : ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: ' . ($esValidacion ? 'GET, HEAD, POST' : 'GET, HEAD'));
    exit;
}

$hoja = $esValidacion ? 'propuesta-maqueta.css' : 'propuesta-vivo.css';
$css = 'assets/' . $hoja . '?v=' . (is_file(__DIR__ . '/assets/' . $hoja) ? filemtime(__DIR__ . '/assets/' . $hoja) : '1');
$logoBlanco = 'assets/licitadorapp-logo-blanco-aprobado-v2.png';
$logoColor = 'assets/licitadorapp-logo-aprobado.png';

$pagina = static function (string $titulo, string $cuerpo) use ($css): void {
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="no-referrer">'
        . '<title>' . e($titulo) . '</title><link rel="stylesheet" href="' . e($css) . '"></head><body class="pc-cuerpo">' . $cuerpo . '</body></html>';
};

if ($r['estado'] !== 'vigente') {
    http_response_code($r['estado'] === 'no_existe' ? 404 : 410);
    $msg = match ($r['estado']) {
        'revocado' => 'Este enlace fue desactivado por quien lo compartió.',
        'expirado' => 'Este enlace caducó. Pide uno nuevo a quien te lo envió.',
        default => 'El enlace no existe o está incompleto.',
    };
    $pagina('Propuesta no disponible', '<main class="pc-estado-enlace"><img src="' . e($logoColor) . '" alt="Licitadorapp" width="2172" height="724"><h1>Propuesta no disponible</h1><p>' . e($msg) . '</p></main>');
    exit;
}

$p = $r['propuesta'];
$v = $r['version'];
$e = $v['estructura'];
$en = $r['enlace'];
$flujo = fasesPropuestaDisponibles() ? flujoPropuesta((int) $en['account_id'], $p) : null;
$hasta = e(date('d-m-Y H:i', strtotime((string) $en['expira_at'])));

if ($esValidacion) {
    // ------------------------------------------------------------ MAQUETA + validación (Fase 2)
    $acc = (int) $en['account_id'];
    $hash = hashTextoPropuesta($e);
    $abierta = $flujo !== null && $flujo['fase'] === 2 && $flujo['version_en_validacion'] === (int) $v['version'] && hash_equals((string) $flujo['hash_en_validacion'], $hash)
        && $flujo['validacion'] === null;
    $previa = validacionDeEnlace($acc, (int) $en['id']);
    $error = null;
    if ($metodo === 'POST') {
        $campo = static fn (string $k, int $max): string => is_string($_POST[$k] ?? null) ? mb_substr(trim($_POST[$k]), 0, $max) : '';
        try {
            if ($previa !== null || !$abierta) {
                throw new InvalidArgumentException('Esta maqueta ya no admite validación (ya se decidió o cambió).');
            }
            if (!hash_equals(claveFormularioValidacion($en, $hash), $campo('clave', 80))) {
                throw new InvalidArgumentException('La maqueta cambió mientras la revisabas. Recarga la página y vuelve a revisarla.');
            }
            if ($campo('revise', 5) !== '1') {
                throw new InvalidArgumentException('Confirma que revisaste contenido, datos, precios y condiciones.');
            }
            $decision = $campo('decision', 20);
            registrarValidacion($acc, $p['id'], $decision === 'aprobada' ? 'aprobada' : ($decision === 'observaciones' ? 'observaciones' : 'x'),
                ['tipo' => 'cliente', 'nombre' => $campo('nombre', 190), 'correo' => $campo('correo', 190), 'observaciones' => $campo('observaciones', OBSERVACIONES_MAX),
                    'enlace_id' => (int) $en['id'], 'ip' => $_SERVER['REMOTE_ADDR'] ?? null], ['usuario_id' => null, 'api_key_id' => null, 'origen' => 'sistema']);
            header('Location: propuesta.php?t=' . rawurlencode((string) $_GET['t']), true, 303);
            exit;
        } catch (InvalidArgumentException $ex) {
            $error = $ex->getMessage();
            http_response_code(422);
        }
    } elseif ($metodo === 'GET') {
        registrarAccesoEnlace($en, $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null);
    }
    $barra = '<div class="pc-barra" role="note"><span>MAQUETA para validar · versión ' . (int) $v['version'] . ' · enlace válido hasta ' . $hasta . '</span>'
        . '<button type="button" data-imprimir>Guardar como PDF</button></div>';
    $html = htmlPropuestaComercial($e, ['version' => (int) $v['version'], 'estado' => 'en_revision', 'aprobada_version' => null, 'publica' => true, 'modo' => 'maqueta',
        'logo_url' => null, 'fase' => nombreFase(2)]);
    $form = '<section class="pv-validar" id="validar" aria-labelledby="pv-titulo"><h2 id="pv-titulo">Validación de la maqueta</h2>';
    if ($previa !== null) {
        $form .= '<p class="pv-ok">' . ($previa['decision'] === 'aprobada' ? 'Validación registrada: <strong>aprobada</strong>' : 'Observaciones registradas')
            . ' por ' . e($previa['validador_nombre']) . ' el ' . e(date('d-m-Y H:i', strtotime($previa['created_at']))) . '. Gracias.'
            . ($previa['decision'] === 'observaciones' ? ' El equipo corregirá la propuesta y te enviará una maqueta nueva.' : '') . '</p>';
    } elseif (!$abierta) {
        $form .= '<p>Esta maqueta ya no está en validación (la propuesta cambió de fase o de versión). Pide a quien te la envió el enlace vigente.</p>';
    } else {
        $form .= '<p>Revisa el contenido, los datos, los precios y las condiciones. Puedes aprobarla o dejar observaciones; las observaciones vuelven al equipo para corregirla. Se admite una sola decisión por enlace.</p>'
            . ($error ? '<p class="pv-error" role="alert">' . e($error) . '</p>' : '')
            . '<form method="post" action="propuesta.php?t=' . e(rawurlencode((string) $_GET['t'])) . '#validar">'
            . '<input type="hidden" name="clave" value="' . e(claveFormularioValidacion($en, $hash)) . '">'
            . '<label for="pv-nombre">Tu nombre</label><input id="pv-nombre" type="text" name="nombre" required minlength="3" maxlength="190" autocomplete="name">'
            . '<label for="pv-correo">Tu correo (opcional)</label><input id="pv-correo" type="email" name="correo" maxlength="190" autocomplete="email">'
            . '<fieldset><legend>Decisión</legend><label class="pv-opcion"><input type="radio" name="decision" value="aprobada" required> Apruebo el contenido, los datos, precios y condiciones de esta versión</label>'
            . '<label class="pv-opcion"><input type="radio" name="decision" value="observaciones"> Tengo observaciones (hay que corregir)</label></fieldset>'
            . '<label for="pv-obs">Observaciones</label><textarea id="pv-obs" name="observaciones" maxlength="' . OBSERVACIONES_MAX . '" placeholder="Qué corregir y dónde (obligatorio si hay observaciones)"></textarea>'
            . '<label class="pv-opcion"><input type="checkbox" name="revise" value="1" required> Revisé contenido, datos, precios y condiciones de la versión ' . (int) $v['version'] . '</label>'
            . '<button type="submit">Registrar mi validación</button></form>';
    }
    $form .= '</section>';
    $pagina('Maqueta para validar ' . $e['licitacion']['codigo'], $barra . '<main>' . $html . '</main>' . $form . '<script src="assets/propuesta-vivo.js"></script>');
    exit;
}

if ($metodo === 'GET') {
    registrarAccesoEnlace($en, $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null);
}
// Fase 3: si el enlace es de la versión final vigente, se pinta con el KV oficial y el sello de validación.
$fin = $flujo['final'] ?? null;
$esFinal = $fin !== null && $fin['version'] === (int) $v['version'] && $flujo['fase'] === 3;
$opciones = ['version' => (int) $v['version'], 'estado' => $p['estado'], 'aprobada_version' => $p['version_aprobada'], 'publica' => true, 'logo_url' => $logoBlanco,
    'fase' => $flujo !== null ? nombreFase($flujo['fase']) : null];
if ($esFinal && ($val = validacionPorId((int) $en['account_id'], $fin['validacion_id'])) !== null) {
    $opciones = opcionesRenderFinal($p, $val, $logoBlanco) + ['fase' => nombreFase(3)];
}
$barra = '<div class="pc-barra" role="note"><span>' . ($esFinal ? 'Versión final' : 'Vista de solo lectura') . ' · versión ' . (int) $v['version'] . ' · enlace válido hasta ' . $hasta . '</span>'
    . '<button type="button" data-imprimir>Guardar como PDF</button></div>';
$html = htmlPropuestaComercial($e, $opciones);
$pagina('Propuesta ' . $e['licitacion']['codigo'] . ' — ' . ($e['empresa']['nombre'] ?? ''), $barra . '<main>' . $html . '</main><script src="assets/propuesta-vivo.js"></script>');
