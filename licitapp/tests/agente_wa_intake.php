<?php
/**
 * Intake de licitaciones privadas por WhatsApp (Fase B): máquina de estados, aislamiento por cuenta,
 * permiso por rol (solo admin), idempotencia por mediaId, timeout y creación final (reusa Fase A).
 *
 * Simula las llamadas de red a /api/v1/agente_wa_intake.php por CLI con _endpoint.php (igual que agente_api.php).
 */

const INTAKE_TOKEN = 'token-intake-prueba';
putenv('AGENTE_WA_TOKEN=' . INTAKE_TOKEN);
putenv('LICITACIONES_PRIVADAS_DIR=' . sys_get_temp_dir() . '/licitapp_tests_intake_' . getmypid());

require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/agente_wa.php';
require_once __DIR__ . '/../config/agente_wa_intake.php';
require_once __DIR__ . '/../config/licitaciones_privadas.php';

limpiarBase();
$db = getDB();

/** Llama el endpoint por CLI vía _agente_servicio.php (fija el AGENTE_WA_TOKEN dentro del subproceso). */
function api(string $ruta, array $opciones = []): array
{
    $peticion = $opciones + ['env_token' => INTAKE_TOKEN, 'token' => INTAKE_TOKEN];
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_agente_servicio.php') . ' ' . escapeshellarg($ruta) . ' '
        . escapeshellarg(json_encode($peticion)));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida', 'mensaje' => (string) $salida]];
}
$get = static fn (array $query): array => api('agente_wa_intake.php', ['metodo' => 'GET', 'get' => $query]);
$post = static fn (array $cuerpo): array => api('agente_wa_intake.php', ['metodo' => 'POST', 'cuerpo' => $cuerpo]);

// Datos: dos cuentas con admin cada una; un miembro en la cuenta A sin permiso de escritura.
$cebra = crearCuentaConPerfil('Cebra', perfilCebra());
$otra = crearCuentaConPerfil('Otra', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana', 'admin');
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto'); // miembro
$zoe = crearUsuario($otra['id'], 'zoe@otra.test', 'Zoe', 'admin');
$db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute(['56911111111', $ana['id']]);
$db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute(['56922222222', $beto['id']]);
$db->prepare('UPDATE usuarios SET whatsapp_phone = ?, whatsapp_activo = 1 WHERE id = ?')->execute(['56933333333', $zoe['id']]);
$numAna = '56911111111';
$numBeto = '56922222222';
$numZoe = '56933333333';

seccion('Autenticación de servicio');
// Sin token: no fijamos 'token' en la petición, así _agente_servicio.php no setea Authorization.
$salidaSinToken = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_agente_servicio.php')
    . ' agente_wa_intake.php ' . escapeshellarg(json_encode(['env_token' => INTAKE_TOKEN, 'metodo' => 'GET',
        'get' => ['accion' => 'estado', 'account_id' => $cebra['id'], 'numero' => $numAna]])));
$r = json_decode((string) $salidaSinToken, true) ?? [];
check(($r['error']['codigo'] ?? '') === 'sin_credenciales', 'sin token -> sin_credenciales');
$r = api('agente_wa_intake.php', ['metodo' => 'GET', 'get' => ['accion' => 'estado', 'account_id' => $cebra['id'], 'numero' => $numAna], 'token' => 'otro']);
check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', 'token distinto -> credenciales_invalidas');

seccion('Aislamiento por número+cuenta');
// El número de Ana con el account_id de Otra: el resolver no coincide -> 404.
$r = $get(['accion' => 'estado', 'account_id' => $otra['id'], 'numero' => $numAna]);
check(($r['error']['codigo'] ?? '') === 'usuario_no_coincide', 'número de la cuenta A pasado con account_id de B -> usuario_no_coincide');
$r = $get(['accion' => 'estado', 'account_id' => $cebra['id'], 'numero' => '56999999999']);
check(($r['error']['codigo'] ?? '') === 'usuario_no_coincide', 'número no registrado -> usuario_no_coincide');

seccion('Permiso por rol: solo admin escribe');
$r = $post(['accion' => 'iniciar', 'account_id' => $cebra['id'], 'numero' => $numBeto]);
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'miembro no puede iniciar intake');
$r = $get(['accion' => 'estado', 'account_id' => $cebra['id'], 'numero' => $numBeto]);
check($r['ok'] === true && $r['data']['intake'] === null, 'miembro SÍ puede ver estado (lectura)');

seccion('FSM: iniciar -> fijar_datos -> registrar_documento -> confirmar_crear');
$r = $post(['accion' => 'iniciar', 'account_id' => $cebra['id'], 'numero' => $numAna]);
check($r['ok'] && $r['data']['intake']['estado'] === 'recolectando_datos' && (int) $r['data']['intake']['iniciado_por'] === $ana['id'],
    'iniciar deja estado=recolectando_datos con iniciado_por del admin');
$intakeId = (int) $r['data']['intake']['id'];

// Fijar datos SOLO organismo: nombre todavía falta -> estado se queda en recolectando_datos.
$r = $post(['accion' => 'fijar_datos', 'account_id' => $cebra['id'], 'numero' => $numAna, 'campos' => ['organismo_nombre' => 'Cliente X']]);
check($r['ok'] && $r['data']['intake']['estado'] === 'recolectando_datos' && $r['data']['intake']['metadata_parcial']['organismo_nombre'] === 'Cliente X',
    'fijar_datos sin nombre no avanza de estado pero guarda el organismo');

// Monto inválido: rechazo con 400.
$r = $post(['accion' => 'fijar_datos', 'account_id' => $cebra['id'], 'numero' => $numAna, 'campos' => ['monto_estimado' => 'no-es-un-numero']]);
check(($r['error']['codigo'] ?? '') === 'datos_invalidos', 'monto no numérico -> datos_invalidos');

// Fijar nombre: avanza a recolectando_archivos.
$r = $post(['accion' => 'fijar_datos', 'account_id' => $cebra['id'], 'numero' => $numAna, 'campos' => [
    'nombre' => 'Campaña privada por WA', 'monto_estimado' => 2500000, 'moneda' => 'CLP',
    'fecha_cierre' => date('Y-m-d', strtotime('+10 days')),
]]);
check($r['ok'] && $r['data']['intake']['estado'] === 'recolectando_archivos'
    && $r['data']['intake']['metadata_parcial']['nombre'] === 'Campaña privada por WA'
    && $r['data']['intake']['metadata_parcial']['organismo_nombre'] === 'Cliente X', // persiste del fijar anterior
    'completar nombre -> recolectando_archivos; merge preserva campos previos');

// Simular un documento del qr-worker: creamos un pdf temporal y llamamos a registrarDocumentoIntake directamente
// (el camino multipart por CLI no transporta $_FILES, así que ejercitamos el helper).
$pdfTmp = tempnam(sys_get_temp_dir(), 'intake_pdf_');
file_put_contents($pdfTmp, "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\n%%EOF");
$descriptor = ['media_id' => 'MID-ABC-1', 'nombre_original' => 'bases.pdf', 'caption' => null, 'tipo' => 'otro'];
$doc = registrarDocumentoIntake($cebra['id'], $numAna, $pdfTmp, $descriptor, $ana['id']);
check($doc['sha256'] !== '' && $doc['bytes'] > 0 && empty($doc['repetido']), 'primer documento se guarda con sha256 y bytes');

// Idempotencia por mediaId: reintento del mismo mensaje no duplica.
$doc2 = registrarDocumentoIntake($cebra['id'], $numAna, $pdfTmp, $descriptor, $ana['id']);
check(!empty($doc2['repetido']) && $doc2['sha256'] === $doc['sha256'], 'segundo envío con mismo mediaId se marca repetido');
$intakeActual = obtenerIntakeActivo($cebra['id'], $numAna);
check(count($intakeActual['documentos_recibidos']) === 1, 'solo una fila en documentos_recibidos tras la idempotencia');

// Validación de formato/tamaño por el helper (compartido con Fase A).
$falso = tempnam(sys_get_temp_dir(), 'falso_');
file_put_contents($falso, 'no es un pdf');
$errFormat = false;
try {
    registrarDocumentoIntake($cebra['id'], $numAna, $falso, ['media_id' => 'MID-FAKE', 'nombre_original' => 'falso.pdf'], $ana['id']);
} catch (InvalidArgumentException $e) {
    $errFormat = str_contains($e->getMessage(), 'Formato no permitido');
}
check($errFormat, 'un .pdf con contenido no-pdf se rechaza');

// Clasificar el último doc -> "bases".
$r = $post(['accion' => 'clasificar_documento', 'account_id' => $cebra['id'], 'numero' => $numAna, 'tipo' => 'bases']);
check($r['ok'] && $r['data']['documento']['tipo'] === 'bases', 'clasificar_documento cambia el tipo del último');

seccion('Aislamiento: Otra cuenta no ve ni toca el intake de Cebra');
$r = $get(['accion' => 'estado', 'account_id' => $otra['id'], 'numero' => $numZoe]);
check($r['ok'] && $r['data']['intake'] === null, 'cuenta B no ve intake (no hay uno suyo)');
// Intentar confirmar con el número de Zoe pero el id de intake de Ana: imposible por diseño (el servicio resuelve
// por número + cuenta). El confirmar_crear lo tiene que lanzar la admin dueña del intake.
$r = $post(['accion' => 'confirmar_crear', 'account_id' => $otra['id'], 'numero' => $numZoe]);
check(($r['error']['codigo'] ?? '') === 'datos_invalidos' && str_contains($r['error']['mensaje'] ?? '', 'intake'),
    'cuenta B confirmando sin intake propio -> datos_invalidos');

seccion('Confirmar y crear: reusa Fase A y materializa documentos');
$r = $post(['accion' => 'confirmar_crear', 'account_id' => $cebra['id'], 'numero' => $numAna]);
check($r['ok'] && preg_match('/^PRIV-' . $cebra['id'] . '-\d+$/', (string) ($r['data']['licitacion']['codigo'] ?? '')),
    'confirmar_crear devuelve la licitación con código PRIV-<account>-<n>');
check(count($r['data']['documentos']) === 1 && $r['data']['documentos'][0]['tipo'] === 'bases'
    && $r['data']['documentos'][0]['origen'] === 'whatsapp',
    'los documentos pendientes se materializan como filas en licitacion_documentos con origen=whatsapp');

// Tras crear, el intake queda en estado creada con licitacion_id; obtenerIntakeActivo devuelve null (no es activo).
$creada = (int) valor("SELECT COUNT(*) FROM agente_wa_intake WHERE id = ? AND estado = 'creada' AND licitacion_id IS NOT NULL", [$intakeId]);
check($creada === 1, 'intake queda en estado creada con licitacion_id');
check(obtenerIntakeActivo($cebra['id'], $numAna) === null, 'ya no hay intake activo tras confirmar');

seccion('Cancelar y arrancar de nuevo: el anterior se cierra');
$r = $post(['accion' => 'iniciar', 'account_id' => $cebra['id'], 'numero' => $numAna]);
$nuevoId = (int) $r['data']['intake']['id'];
check($nuevoId !== $intakeId, 'iniciar un segundo intake trae id distinto');
$r = $post(['accion' => 'cancelar', 'account_id' => $cebra['id'], 'numero' => $numAna]);
check($r['ok'] && $r['data']['cancelado'] === true, 'cancelar devuelve cancelado=true');
check(obtenerIntakeActivo($cebra['id'], $numAna) === null, 'tras cancelar ya no hay intake activo');

seccion('Expiración por timeout');
// Fuerza expira_at al pasado y vuelve a pedir estado: queda 'expirada' y no sale.
$db->prepare('INSERT INTO agente_wa_intake (account_id, numero, estado, metadata_parcial, documentos_recibidos, expira_at) VALUES (?,?,?,?,?,?)')
    ->execute([$cebra['id'], $numAna, 'recolectando_datos', '{}', '[]', date('Y-m-d H:i:s', time() - 3600)]);
check(obtenerIntakeActivo($cebra['id'], $numAna) === null, 'intake vencido no se considera activo');
$expiradas = (int) valor("SELECT COUNT(*) FROM agente_wa_intake WHERE account_id = ? AND numero = ? AND estado = 'expirada'",
    [$cebra['id'], $numAna]);
check($expiradas >= 1, 'intakes vencidos quedan marcados como expirada');

terminar();
