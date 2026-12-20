<?php
/** Regresiones de autorización: empresa, permisos, rutas futuras y diagnósticos privados. */
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/api_permisos.php';
require_once __DIR__ . '/../config/afinidad.php';
require_once __DIR__ . '/../config/decisiones.php';
require_once __DIR__ . '/../config/cola.php';
require_once __DIR__ . '/../config/web.php';
limpiarBase();

function peticionSegura(string $ruta, ?string $key, array $get = [], string $metodo = 'GET'): array
{
    $arg = codificarJson(['key' => $key, 'get' => $get, 'metodo' => $metodo]);
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_endpoint.php') . ' '
        . escapeshellarg($ruta) . ' ' . escapeshellarg($arg));
    return json_decode((string) $salida, true) ?: ['ok' => false, 'error' => ['codigo' => 'respuesta_invalida']];
}
function comprobarRecurso(string $key, int $cuenta, string $permiso): array
{
    $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_recurso_api.php') . ' '
        . escapeshellarg(codificarJson(['key' => $key, 'account_id' => $cuenta, 'permiso' => $permiso])));
    return json_decode((string) $salida, true) ?: [];
}

$a = crearCuentaConPerfil('Empresa A', perfilCebra());
$b = crearCuentaConPerfil('Empresa B', perfilCebra());
$codigo = '777-7-LE26';
$registro = detalleApi($codigo, 'Servicio de marketing digital y redes sociales', date('Y-m-d', strtotime('+6 days')) . 'T15:00:00');
guardarRegistro(registroDesdeApi($registro['Listado'][0]), 'api', date('Y-m-d H:i:s'));
recalcularAfinidadTodas();
$id = licitacionIdPorCodigo($codigo);
guardarDecision($a['id'], $id, null, ['relevancia' => 'relevante', 'seguimiento' => 'preparando', 'nota' => 'NOTA_PRIVADA_A']);
guardarDecision($b['id'], $id, null, ['relevancia' => 'no_relevante', 'nota' => 'NOTA_PRIVADA_B']);
$limitada = emitirApiKey($a['id'], 'Solo catálogo', ['licitaciones:leer']);
$sinPermisos = emitirApiKey($a['id'], 'Sin acceso', []);

// Las rutas de escritura (POST) necesitan una key personal y un cuerpo; su contenido se prueba en tests/propuestas.php.
$personal = crearUsuario($a['id'], 'claude@a.test', 'Persona A', 'admin');
seccion('Todas las rutas exigen autorización y solo aceptan su método');
foreach (RUTAS_API as $ruta => $regla) {
    $get = ['codigo' => $codigo] + ($ruta === 'simular_perfil.php' ? ['umbral' => '40'] : []); // simular exige al menos un cambio
    $r = peticionSegura($ruta, null, $get, $regla['metodo']);
    check(($r['error']['codigo'] ?? '') === 'sin_credenciales', "$ruta exige clave");
    $r = peticionSegura($ruta, 'lk_inventada', $get, $regla['metodo']);
    check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', "$ruta rechaza clave inventada");
    foreach (array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], [$regla['metodo']]) as $metodo) {
        $r = peticionSegura($ruta, $a['key'], $get, $metodo);
        check(($r['error']['codigo'] ?? '') === 'metodo_no_permitido', "$ruta rechaza $metodo");
    }
    $r = peticionSegura($ruta, $sinPermisos, $get, $regla['metodo']);
    check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', "$ruta deniega claves sin permiso");
    $r = peticionSegura($ruta, $limitada, $get + ['permisos' => PERMISOS_API_LECTURA, 'rol' => 'admin', 'admin' => '1'], $regla['metodo']);
    // Algunos GET por recurso (id) devuelven 400 "id_requerido" al pasar la autorización sin el parámetro esperado.
    $okLecturaRecurso = $regla['permiso'] === 'licitaciones:leer' && $ruta === 'licitacion_documento_contenido.php'
        && ($r['error']['codigo'] ?? '') === 'id_requerido';
    check($regla['permiso'] === 'licitaciones:leer' ? ($r['ok'] || $okLecturaRecurso) : ($r['error']['codigo'] ?? '') === 'permiso_insuficiente',
        "$ruta respeta la clave limitada aunque se envíen permisos y rol falsos");
    if ($regla['metodo'] === 'POST') {
        // Una key de escritura sin persona no se puede emitir: cada escritura debe tener autor.
        try {
            emitirApiKey($a['id'], $ruta, [$regla['permiso']]);
            check(false, "$ruta exige una key personal");
        } catch (InvalidArgumentException) {
            check(true, "$ruta exige una key personal");
        }
        $soloEsta = emitirApiKey($a['id'], $ruta, [$regla['permiso']], $personal['id']);
        $r = peticionSegura($ruta, $soloEsta, [], 'POST');
        check(($r['error']['codigo'] ?? '') === 'cuerpo_invalido', "$ruta llega a validar el cuerpo con el permiso exacto");
        continue;
    }
    $soloEsta = emitirApiKey($a['id'], $ruta, [$regla['permiso']]);
    $r = peticionSegura($ruta, $soloEsta, $get);
    // Algunos GET son por recurso (necesitan id); pasar la autorización y responder 404/400 de dominio es lo esperado.
    $permitidoDominio = match ($ruta) {
        'cuenta.php' => ($r['error']['codigo'] ?? '') === 'cuenta_no_encontrada',
        'licitacion_documento_contenido.php' => ($r['error']['codigo'] ?? '') === 'id_requerido',
        default => false,
    };
    check($r['ok'] || $permitidoDominio, "$ruta funciona con el permiso exacto");
}

seccion('Separación de decisiones y recursos privados');
foreach ([[$a, $b, 'preparando'], [$b, $a, 'descartada']] as [$propia, $ajena, $seguimiento]) {
    $r = peticionSegura('oportunidades.php', $propia['key'], ['account_id' => (string) $ajena['id'], 'cuenta' => 'Otra', 'incluir_descartadas' => '1']);
    check($r['ok'] && $r['data']['resultados'][0]['decision']['seguimiento'] === $seguimiento,
        'misma licitación, decisión de la empresa autenticada ' . $propia['id']);
    check(!str_contains(codificarJson($r), 'NOTA_PRIVADA_'), 'oportunidades no incorpora notas privadas en listados');
    $r = comprobarRecurso($propia['key'], $ajena['id'], 'oportunidades:leer');
    check(($r['error']['codigo'] ?? '') === 'recurso_no_disponible', 'recurso de otra empresa rechazado sin confirmar su existencia');
    check(comprobarRecurso($propia['key'], $propia['id'], 'oportunidades:leer')['ok'], 'recurso propio y permiso correcto autorizado');
}
$r = comprobarRecurso($limitada, $a['id'], 'oportunidades:leer');
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'ser de la empresa no basta si falta permiso');
$r = comprobarRecurso($a['key'], $a['id'], 'seguimiento:escribir');
check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'un permiso futuro de escritura no se concede por defecto');

seccion('Diagnósticos internos nunca llegan al cliente');
$secreto = 'DIAGNOSTICO_INTERNO_NO_PUBLICAR';
getDB()->prepare('INSERT INTO api_llamadas (endpoint, parametro, http_status, error) VALUES (?,?,?,?)')->execute(['detalle', 'codigo=otra-cuenta', 500, $secreto]);
getDB()->prepare('INSERT INTO fuentes_cortes (fuente,url,estado,error,inicio) VALUES (?,?,?,?,NOW())')->execute(['zip:2026-09', 'https://interno.invalid', 'error', $secreto]);
encolarTrabajo('detalle', $codigo, 0, 'usuario', $b['id']);
getDB()->prepare('UPDATE trabajos SET ultimo_error = ? WHERE clave = ?')->execute([$secreto, $codigo]);
getDB()->prepare('DELETE FROM oportunidades WHERE account_id = ?')->execute([$b['id']]);
foreach ([[$a, 1], [$b, 0]] as [$propia, $total]) {
    $r = peticionSegura('estado.php', $propia['key'], ['codigo' => $codigo, 'account_id' => (string) ($propia['id'] === $a['id'] ? $b['id'] : $a['id']), 'admin' => '1', 'diagnostico' => '1']);
    check($r['ok'] && $r['data']['oportunidades_cuenta']['total'] === $total, 'estado cuenta exclusivamente las oportunidades propias');
    check(array_keys($r['data']) === ['indice', 'oportunidades_cuenta', 'licitacion'], 'estado publica únicamente el contrato permitido');
    check(array_keys($r['data']['licitacion']) === ['codigo', 'indexada', 'estado', 'frescura', 'cambios_registrados'], 'ficha de estado no revela trabajos de otra empresa');
    $json = codificarJson($r);
    foreach ([$secreto, 'api_oficial', 'ticket_configurado', 'cuota_hoy', 'errores_recientes', 'cola_detalles', 'en_cola', 'ultimo_error', 'cortes_recientes'] as $prohibido) {
        check(!str_contains($json, $prohibido), "no expone $prohibido");
    }
}
$diagnostico = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/estado_sistema.php'));
$datos = json_decode((string) $diagnostico, true);
check(isset($datos['api_oficial']['cuota_hoy']) && str_contains((string) $diagnostico, $secreto), 'el operador conserva los diagnósticos mediante CLI');

seccion('Permisos dañados, suspensión y revocación');
$corrupta = emitirApiKey($a['id']);
foreach (['no-es-json', '{"estado:leer":true}', '["*"]', '["estado:leer","admin"]', 'null'] as $permisos) {
    getDB()->prepare('UPDATE api_keys SET permisos = ? WHERE hash = ?')->execute([$permisos, hash('sha256', $corrupta)]);
    $r = peticionSegura('estado.php', $corrupta);
    check(($r['error']['codigo'] ?? '') === 'permiso_insuficiente', 'permisos inválidos fallan sin conceder acceso: ' . $permisos);
}
$rechazada = false;
try { emitirApiKey($a['id'], 'Escalada', ['estado:leer', 'admin']); } catch (InvalidArgumentException) { $rechazada = true; }
check($rechazada, 'no permite emitir permisos no registrados');
getDB()->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE hash = ?')->execute([hash('sha256', $a['key'])]);
getDB()->prepare("UPDATE accounts SET estado = 'suspendida' WHERE id = ?")->execute([$b['id']]);
foreach (RUTAS_API as $ruta => $regla) {
    $r = peticionSegura($ruta, $a['key'], ['codigo' => $codigo], $regla['metodo']);
    check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', "$ruta rechaza clave revocada");
    $r = peticionSegura($ruta, $b['key'], ['codigo' => $codigo], $regla['metodo']);
    check(($r['error']['codigo'] ?? '') === 'credenciales_invalidas', "$ruta rechaza empresa suspendida");
}

seccion('Una ruta futura falla cerrada');
$archivo = __DIR__ . '/../public/api/v1/_prueba_futura.php';
if (file_exists($archivo)) throw new RuntimeException('Ya existe el archivo de prueba temporal');
try {
    file_put_contents($archivo, '<?php require __DIR__ . "/../../../config/api.php"; echo "OPERACION_EJECUTADA";');
    $r = peticionSegura('_prueba_futura.php', $limitada);
    check(($r['error']['codigo'] ?? '') === 'operacion_no_autorizada', 'incluir api.php bloquea operaciones no registradas');
} finally { unlink($archivo); }
// Endpoints de servicio del agente de WhatsApp: NO usan el modelo de api key por empresa (la resolución es
// cruzada entre cuentas), sino el token de servicio AGENTE_WA_TOKEN. Se exige igual que fallen cerrados:
// deben llamar a autenticarAgenteWa() antes de exponer nada.
const RUTAS_SERVICIO_AGENTE_WA = ['agente_wa_alertas.php', 'agente_wa_conversacion.php', 'agente_wa_documentos.php', 'agente_wa_intake.php', 'agente_wa_mercado.php', 'agente_wa_resolver.php', 'agente_wa_comercial.php'];

// Una nueva ruta exige una decisión explícita en la política y el arranque protegido.
$rutas = array_map('basename', glob(__DIR__ . '/../public/api/v1/*.php'));
$rutasPorCuenta = array_values(array_diff($rutas, RUTAS_SERVICIO_AGENTE_WA));
$registradas = array_keys(RUTAS_API);
sort($rutasPorCuenta); sort($registradas);
check($rutasPorCuenta === $registradas, 'todas las rutas desplegadas tienen una política explícita');
foreach ($rutasPorCuenta as $ruta) {
    $fuente = file_get_contents(__DIR__ . '/../public/api/v1/' . $ruta);
    check(str_contains($fuente, "require __DIR__ . '/../../../config/api.php';"), "$ruta conserva el arranque de seguridad compartido");
}
foreach (RUTAS_SERVICIO_AGENTE_WA as $ruta) {
    $fuente = @file_get_contents(__DIR__ . '/../public/api/v1/' . $ruta);
    check(is_string($fuente) && str_contains($fuente, 'autenticarAgenteWa()'), "$ruta exige el token de servicio del agente");
}
terminar();
