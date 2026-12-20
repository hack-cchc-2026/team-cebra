<?php
/** Política común: ninguna ruta nueva queda habilitada por el solo hecho de incluir api.php. */
const RUTAS_API = [
    'licitaciones.php' => ['metodo' => 'GET', 'permiso' => 'licitaciones:leer'],
    'licitacion.php' => ['metodo' => 'GET', 'permiso' => 'licitaciones:leer'],
    'oportunidades.php' => ['metodo' => 'GET', 'permiso' => 'oportunidades:leer'],
    'analizar.php' => ['metodo' => 'GET', 'permiso' => 'analisis:leer'],
    'estado.php' => ['metodo' => 'GET', 'permiso' => 'estado:leer'],
    'panorama.php' => ['metodo' => 'GET', 'permiso' => 'mercado:leer'],
    'competencia.php' => ['metodo' => 'GET', 'permiso' => 'mercado:leer'],
    'precios.php' => ['metodo' => 'GET', 'permiso' => 'mercado:leer'],
    'perfil.php' => ['metodo' => 'GET', 'permiso' => 'analisis:leer'],
    'simular_perfil.php' => ['metodo' => 'GET', 'permiso' => 'analisis:leer'],
    'cuentas.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'cuenta.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'agenda.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'seguimiento.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'oferta.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'propuestas.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'auditoria.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'documentos_oferta.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'presupuesto_oferta.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'tareas.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    'propuesta_comercial.php' => ['metodo' => 'GET', 'permiso' => 'cuentas:leer'],
    // Escrituras: solo con una key personal (autorApi) y quedan en la bitácora de la cuenta.
    'registrar_nota.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'completar_oferta.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'item_oferta.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'estado_licitacion.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'tarea.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'viabilidad.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'propuesta.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    'propuesta_comercial_accion.php' => ['metodo' => 'POST', 'permiso' => 'cuentas:escribir'],
    // Licitaciones privadas (Fase A): metadata y carpeta de oferta por cuenta.
    'licitacion_privada.php' => ['metodo' => 'POST', 'permiso' => 'licitaciones_privadas:escribir'],
    'licitacion_documento.php' => ['metodo' => 'POST', 'permiso' => 'licitaciones_privadas:escribir'],
    'licitacion_documentos.php' => ['metodo' => 'GET', 'permiso' => 'licitaciones:leer'],
    'licitacion_documento_contenido.php' => ['metodo' => 'GET', 'permiso' => 'licitaciones:leer'],
];

function protegerPeticionApi(): array
{
    // SCRIPT_FILENAME lo establece el servidor, no un parámetro, cabecera o cuerpo de la petición.
    $archivo = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $directorio = realpath(__DIR__ . '/../public/api/v1');
    $regla = $archivo && dirname($archivo) === $directorio ? (RUTAS_API[basename($archivo)] ?? null) : null;
    if ($regla === null) {
        jsonError(403, 'operacion_no_autorizada', 'La operación no está habilitada para esta API.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $regla['metodo']) {
        header('Allow: ' . $regla['metodo']);
        jsonError(405, 'metodo_no_permitido', 'Método no permitido para esta operación.');
    }
    $cuenta = autenticarApi();
    registrarLlamadaEntrante($cuenta, basename($archivo), $regla['metodo']);
    requerirCuentaApi($cuenta, $cuenta['account_id'], $regla['permiso']);
    return $cuenta;
}

/**
 * Registro de llamadas entrantes (key, persona, operación, status y duración; nunca el cuerpo ni los parámetros),
 * al terminar la respuesta. Se ve en el panel como la actividad de Claude. Guarda 90 días.
 */
function registrarLlamadaEntrante(array $cuenta, string $endpoint, string $metodo): void
{
    $inicio = microtime(true);
    register_shutdown_function(static function () use ($cuenta, $endpoint, $metodo, $inicio): void {
        try {
            $db = getDB();
            $db->prepare('INSERT INTO api_registro (account_id, api_key_id, usuario_id, endpoint, metodo, status, ms) VALUES (?,?,?,?,?,?,?)')
                ->execute([$cuenta['account_id'], $cuenta['key_id'], $cuenta['usuario_id'] ?? null, mb_substr($endpoint, 0, 60), $metodo,
                    (int) (http_response_code() ?: 200), (int) round(1000 * (microtime(true) - $inicio))]);
            if (random_int(1, 200) === 1) {
                $db->exec('DELETE FROM api_registro WHERE created_at < NOW() - INTERVAL 90 DAY');
            }
        } catch (Throwable) {
            // El registro nunca rompe la respuesta (p. ej. si la migración aún no corre).
        }
    });
}
