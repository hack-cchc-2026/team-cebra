<?php
/**
 * Documentos de la carpeta de oferta recibidos por WhatsApp (journey del oferente, incremento 5). Token de servicio
 * (AGENTE_WA_TOKEN), como el resolver y el intake. Todo se acota al NÚMERO: se resuelve su usuario y se exige que sea de
 * la cuenta indicada, con consentimiento vigente, rol admin/superadmin y cuenta ofertante (config/documentos_wa.php).
 *
 *   GET  ?accion=carpetas&account_id=&numero=                     -> carpetas abiertas con sus requisitos.
 *   POST multipart {accion:'inspeccionar', account_id, numero, nombre, caption?} + archivo
 *        -> mismos controles que la subida del panel, SIN guardar; devuelve el archivo y las carpetas para elegir.
 *   POST multipart {accion:'guardar', account_id, numero, nombre, codigo, item_id?, vence?, emitido?, media_id?} + archivo
 *        -> guarda por el pipeline documental (seguridad, texto, validación, checklist, presupuesto) y devuelve el resultado.
 * El agente solo llama a guardar después de que la persona eligió el requisito y CONFIRMÓ.
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';
require_once __DIR__ . '/../../../config/documentos_wa.php';

registrarManejadorErrores();
autenticarAgenteWa();

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/** Autoriza o corta con el código del error (sin revelar usuarios de otras cuentas). */
function documentosWaAutorizar(int $accountId, ?string $numero): array
{
    if ($numero === null) {
        jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
    }
    try {
        return autorizarDocumentoWa($accountId, $numero);
    } catch (DomainException $e) {
        [$codigo, $status, $mensaje] = explode('|', $e->getMessage(), 3);
        jsonError((int) $status, $codigo, $mensaje);
    }
}

if ($metodo === 'GET') {
    if ((parametro('accion') ?? 'carpetas') !== 'carpetas') {
        jsonError(400, 'accion_invalida', 'Acción GET inválida: usa carpetas.');
    }
    $accountId = (int) (parametro('account_id') ?? 0);
    documentosWaAutorizar($accountId, normalizarWhatsapp(parametro('numero')));
    jsonOk(['carpetas' => carpetasParaDocumentoWa($accountId)]);
}

if ($metodo !== 'POST') {
    header('Allow: GET, POST');
    jsonError(405, 'metodo_no_permitido', 'Esta operación requiere GET o POST.');
}

$campo = static fn (string $k): ?string => isset($_POST[$k]) && is_string($_POST[$k]) && trim($_POST[$k]) !== '' ? trim($_POST[$k]) : null;
$accion = $campo('accion') ?? '';
$accountId = (int) ($campo('account_id') ?? 0);
$resuelto = documentosWaAutorizar($accountId, normalizarWhatsapp($campo('numero')));

if (!in_array($accion, ['inspeccionar', 'guardar'], true)) {
    jsonError(400, 'accion_invalida', 'Acción POST inválida: usa inspeccionar o guardar.');
}
$archivo = $_FILES['archivo'] ?? null;
if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $archivo['tmp_name'])) {
    $err = is_array($archivo) ? ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    jsonError(400, 'archivo_invalido', in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        ? 'El archivo supera el tamaño permitido (20 MB).' : 'Adjunta el archivo en el campo "archivo".');
}
$nombre = mb_substr($campo('nombre') ?? (string) $archivo['name'], 0, 255);

try {
    if ($accion === 'inspeccionar') {
        jsonOk(inspeccionarDocumentoWa($accountId, (string) $archivo['tmp_name'], $nombre, $campo('caption')));
    }
    if ($campo('codigo') === null) {
        jsonError(400, 'datos_invalidos', 'Indica el código de la licitación (codigo).');
    }
    jsonOk(guardarDocumentoWa($accountId, $resuelto['usuario'], (string) $archivo['tmp_name'], $nombre, [
        'codigo' => $campo('codigo'), 'item_id' => $campo('item_id'), 'vence' => $campo('vence'), 'emitido' => $campo('emitido'), 'media_id' => $campo('media_id'),
    ]));
} catch (InvalidArgumentException $e) {
    jsonError(400, 'archivo_rechazado', $e->getMessage());
}
