<?php
/**
 * Intake de licitaciones privadas por WhatsApp (Fase B). Token de servicio (AGENTE_WA_TOKEN), como el
 * resolver/alertas. Acotamos TODO al número: el endpoint resuelve el usuario por su whatsapp_phone y rechaza
 * si el account_id del cuerpo no coincide con la cuenta de ese usuario (no se debilita el aislamiento de Fase A).
 *
 * Solo ADMIN (o es_superadmin) puede crear/editar/subir; miembro recibe 403 permiso_insuficiente.
 *
 *   GET  ?accion=estado&account_id=&numero=                                  -> intake activo o null.
 *   POST {accion:'iniciar',             account_id, numero}                   -> abre un nuevo intake.
 *   POST {accion:'fijar_datos',         account_id, numero, campos:{...}}     -> merge metadata_parcial.
 *   POST {accion:'clasificar_documento',account_id, numero, tipo}             -> cambia tipo del último doc.
 *   POST {accion:'cancelar',            account_id, numero}                   -> cancela el intake activo.
 *   POST {accion:'confirmar_crear',     account_id, numero}                   -> crea la privada + docs.
 *   POST multipart {accion:'registrar_documento', account_id, numero, media_id?, nombre?, caption?}
 *        + archivo -> guarda el doc (dedup por mediaId/sha256) y lo asocia al intake.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';
require_once __DIR__ . '/../../../config/agente_wa_intake.php';

registrarManejadorErrores();
autenticarAgenteWa();

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/**
 * Resuelve numero → usuario (+ account_id) y exige que coincida con el account_id del cuerpo. Para acciones
 * de escritura exige rol admin (o es_superadmin). Devuelve el array del resolverUsuarioPorWhatsapp.
 */
function intakeAutorizar(int $accountId, string $numero, bool $esEscritura): array
{
    if ($accountId <= 0) {
        jsonError(400, 'datos_invalidos', 'Indica account_id válido.');
    }
    $resuelto = resolverUsuarioPorWhatsapp($numero);
    if ($resuelto === null || (int) $resuelto['account_id'] !== $accountId) {
        // 404 y no 403: no revelamos si existe otro usuario con ese número en otra cuenta.
        jsonError(404, 'usuario_no_coincide', 'No hay un usuario activo con ese número en esta cuenta.');
    }
    if ($esEscritura) {
        $esAdmin = ($resuelto['usuario']['rol'] ?? '') === 'admin' || !empty($resuelto['usuario']['es_superadmin']);
        if (!$esAdmin) {
            jsonError(403, 'permiso_insuficiente', 'Solo un administrador de la cuenta puede crear o editar licitaciones privadas por WhatsApp.');
        }
    }
    return $resuelto;
}

if ($metodo === 'GET') {
    $accion = parametro('accion') ?? 'estado';
    if ($accion !== 'estado') {
        jsonError(400, 'accion_invalida', 'Acción GET inválida: usa estado.');
    }
    $accountId = (int) (parametro('account_id') ?? 0);
    $numero = normalizarWhatsapp(parametro('numero'));
    if ($numero === null) {
        jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
    }
    intakeAutorizar($accountId, $numero, false);
    jsonOk(['intake' => obtenerIntakeActivo($accountId, $numero)]);
}

if ($metodo !== 'POST') {
    header('Allow: GET, POST');
    jsonError(405, 'metodo_no_permitido', 'Esta operación requiere GET o POST.');
}

// registrar_documento llega como multipart (archivo adjunto); el resto como JSON.
$esMultipart = isset($_FILES['archivo']) || (!empty($_POST['accion']) && $_POST['accion'] === 'registrar_documento');
if ($esMultipart) {
    $d = [
        'accion' => $_POST['accion'] ?? 'registrar_documento',
        'account_id' => (int) ($_POST['account_id'] ?? 0),
        'numero' => (string) ($_POST['numero'] ?? ''),
        'media_id' => $_POST['media_id'] ?? null,
        'nombre' => $_POST['nombre'] ?? null,
        'caption' => $_POST['caption'] ?? null,
        'tipo' => $_POST['tipo'] ?? null,
    ];
} else {
    $d = cuerpoJson();
}

$accion = is_string($d['accion'] ?? null) ? $d['accion'] : '';
$accountId = (int) ($d['account_id'] ?? 0);
$numero = normalizarWhatsapp(isset($d['numero']) ? (string) $d['numero'] : null);
if ($numero === null) {
    jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
}

// Todas las acciones POST son de escritura: requieren admin.
$resuelto = intakeAutorizar($accountId, $numero, true);
$autor = ['usuario_id' => (int) ($resuelto['usuario']['id'] ?? 0), 'api_key_id' => null, 'origen' => 'claude'];

if ($accion === 'iniciar') {
    jsonOk(['intake' => abrirIntake($accountId, $numero, $autor['usuario_id'] ?: null)]);
}

if ($accion === 'fijar_datos') {
    $campos = is_array($d['campos'] ?? null) ? $d['campos'] : [];
    try {
        $intake = fijarDatosIntake($accountId, $numero, $campos);
    } catch (InvalidArgumentException $e) {
        jsonError(400, 'datos_invalidos', $e->getMessage());
    }
    jsonOk(['intake' => $intake]);
}

if ($accion === 'clasificar_documento') {
    $tipo = (string) ($d['tipo'] ?? '');
    try {
        $doc = clasificarUltimoDocumento($accountId, $numero, $tipo);
    } catch (InvalidArgumentException $e) {
        jsonError(400, 'datos_invalidos', $e->getMessage());
    }
    jsonOk(['documento' => $doc, 'intake' => obtenerIntakeActivo($accountId, $numero)]);
}

if ($accion === 'registrar_documento') {
    if (empty($_FILES['archivo']) || ($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        jsonError(400, 'archivo_invalido', 'Adjunta el archivo en el campo "archivo".');
    }
    $descriptor = [
        'media_id' => $d['media_id'] ?? null,
        'nombre_original' => $d['nombre'] ?? $_FILES['archivo']['name'] ?? 'archivo',
        'caption' => $d['caption'] ?? null,
        'tipo' => $d['tipo'] ?? 'otro',
    ];
    try {
        $doc = registrarDocumentoIntake($accountId, $numero, (string) $_FILES['archivo']['tmp_name'], $descriptor, $autor['usuario_id'] ?: null);
    } catch (InvalidArgumentException $e) {
        jsonError(400, 'datos_invalidos', $e->getMessage());
    } catch (RuntimeException $e) {
        jsonError(500, 'error_guardado', $e->getMessage());
    }
    jsonOk(['documento' => $doc, 'intake' => obtenerIntakeActivo($accountId, $numero)]);
}

if ($accion === 'cancelar') {
    jsonOk(['cancelado' => cancelarIntake($accountId, $numero)]);
}

if ($accion === 'confirmar_crear') {
    try {
        $r = confirmarCrearIntake($accountId, $numero, $autor);
    } catch (InvalidArgumentException $e) {
        jsonError(400, 'datos_invalidos', $e->getMessage());
    }
    jsonOk($r);
}

jsonError(400, 'accion_invalida', 'Acción POST inválida.');
