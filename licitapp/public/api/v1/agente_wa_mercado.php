<?php
/**
 * Mercado de licitaciones privadas por WhatsApp (Fase 4): acciones del agente según el TIPO de la cuenta.
 * Token de servicio (AGENTE_WA_TOKEN), mismo patrón que el resolver/intake: se resuelve el usuario por su número
 * y se rechaza si el account_id del cuerpo/query no coincide con la cuenta de ese número (no se debilita el
 * aislamiento de api-key). Además se exige el TIPO correcto de la cuenta y rol admin para las escrituras.
 *
 * AISLAMIENTO (reusa las comprobaciones centralizadas de config/licitaciones_privadas.php):
 *   - DEMANDANTE: solo ve/opera SUS privadas (licitacionPrivadaPorId acota por account_id dueño) y las ofertas
 *     recibidas de ellas (ofertasRecibidas valida propiedad).
 *   - OFERTANTE: solo ve las privadas publicadas a las que fue INVITADO (sqlVisibleLicitaciones) y solo su propia
 *     oferta (oferta_datos acotado por account_id). Nunca ve ofertas de otros ofertantes.
 *
 * Acciones DEMANDANTE (tipo = 'demandante'):
 *   GET  ?accion=mis_privadas        account_id, numero
 *   GET  ?accion=invitables          account_id, numero, licitacion_id
 *   GET  ?accion=ofertas_recibidas   account_id, numero, licitacion_id
 *   POST {accion:'publicar',  account_id, numero, licitacion_id}
 *   POST {accion:'cerrar',    account_id, numero, licitacion_id}
 *   POST {accion:'invitar',   account_id, numero, licitacion_id, ofertante_account_id}
 *   POST {accion:'adjudicar', account_id, numero, licitacion_id, ofertante_account_id}
 *
 * Acciones OFERTANTE (tipo = 'ofertante'):
 *   GET  ?accion=mis_invitaciones    account_id, numero
 *   GET  ?accion=ver_invitacion      account_id, numero, licitacion_id   (marca la invitación 'vista')
 *   POST {accion:'ofertar',   account_id, numero, licitacion_id, monto_oferta, resumen?}
 */

require __DIR__ . '/../../../config/bootstrap.php';
require __DIR__ . '/../../../config/http.php';
require __DIR__ . '/../../../config/api_auth.php';
require __DIR__ . '/../../../config/agente_wa.php';
require_once __DIR__ . '/../../../config/licitaciones_privadas.php';

registrarManejadorErrores();
autenticarAgenteWa();

/**
 * Resuelve numero → usuario (+ account_id, tipo, rol) y exige: que el account_id coincida con el del número, que la
 * cuenta sea del $tipoRequerido, y (si $esEscritura) que el usuario sea admin. Devuelve el array del resolver.
 */
function mercadoAutorizar(int $accountId, string $numero, string $tipoRequerido, bool $esEscritura): array
{
    if ($accountId <= 0) {
        jsonError(400, 'datos_invalidos', 'Indica account_id válido.');
    }
    $resuelto = resolverUsuarioPorWhatsapp($numero);
    if ($resuelto === null || (int) $resuelto['account_id'] !== $accountId) {
        // 404 y no 403: no revelamos si existe otro usuario con ese número en otra cuenta.
        jsonError(404, 'usuario_no_coincide', 'No hay un usuario activo con ese número en esta cuenta.');
    }
    if (($resuelto['tipo'] ?? 'ofertante') !== $tipoRequerido) {
        $msg = $tipoRequerido === 'demandante'
            ? 'Esta acción es para cuentas demandantes (que publican licitaciones privadas). Tu cuenta es ofertante.'
            : 'Esta acción es para cuentas ofertantes (que ofertan en licitaciones). Tu cuenta es demandante.';
        jsonError(403, 'tipo_incorrecto', $msg);
    }
    if ($esEscritura) {
        $esAdmin = ($resuelto['usuario']['rol'] ?? '') === 'admin' || !empty($resuelto['usuario']['es_superadmin']);
        if (!$esAdmin) {
            jsonError(403, 'permiso_insuficiente', 'Solo un administrador de la cuenta puede realizar esta acción por WhatsApp.');
        }
    }
    return $resuelto;
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$d = $metodo === 'POST' ? cuerpoJson() : [];
$accion = is_string($d['accion'] ?? null) ? $d['accion'] : (parametro('accion') ?? '');
$accountId = (int) ($d['account_id'] ?? parametro('account_id') ?? 0);
$numero = normalizarWhatsapp(isset($d['numero']) ? (string) $d['numero'] : parametro('numero'));
if ($numero === null) {
    jsonError(400, 'numero_invalido', 'Indicar numero en formato E.164 (solo dígitos, 8 a 15).');
}
$licId = (int) ($d['licitacion_id'] ?? parametro('licitacion_id') ?? 0);

$autor = static fn (array $resuelto): array => ['usuario_id' => (int) ($resuelto['usuario']['id'] ?? 0), 'api_key_id' => null, 'origen' => 'claude'];

try {
    switch ($accion) {
        // ---------------------------------------------------- DEMANDANTE (lectura)
        case 'mis_privadas':
            mercadoAutorizar($accountId, $numero, 'demandante', false);
            jsonOk(['privadas' => licitacionesPrivadas($accountId)]);

        case 'invitables':
            mercadoAutorizar($accountId, $numero, 'demandante', false);
            jsonOk(['invitables' => cuentasOfertantesInvitables($accountId, $licId)]);

        case 'ofertas_recibidas':
            mercadoAutorizar($accountId, $numero, 'demandante', false);
            jsonOk([
                'licitacion' => licitacionPrivadaPorId($accountId, $licId),
                'invitaciones' => invitacionesDeLicitacion($accountId, $licId),
                'ofertas' => ofertasRecibidas($accountId, $licId),
            ]);

        // ---------------------------------------------------- DEMANDANTE (escritura, admin)
        case 'publicar':
            mercadoAutorizar($accountId, $numero, 'demandante', true);
            jsonOk(['licitacion' => publicarLicitacionPrivada($accountId, $licId)]);

        case 'cerrar':
            mercadoAutorizar($accountId, $numero, 'demandante', true);
            jsonOk(['licitacion' => cerrarLicitacionPrivada($accountId, $licId)]);

        case 'invitar':
            $r = mercadoAutorizar($accountId, $numero, 'demandante', true);
            $of = (int) ($d['ofertante_account_id'] ?? 0);
            jsonOk(['invitacion' => invitarOfertante($accountId, $licId, $of, $autor($r))]);

        case 'adjudicar':
            mercadoAutorizar($accountId, $numero, 'demandante', true);
            $of = (int) ($d['ofertante_account_id'] ?? 0);
            jsonOk(['licitacion' => adjudicarLicitacionPrivada($accountId, $licId, $of)]);

        // ---------------------------------------------------- OFERTANTE (lectura)
        case 'mis_invitaciones':
            mercadoAutorizar($accountId, $numero, 'ofertante', false);
            jsonOk(['invitaciones' => invitacionesParaOfertante($accountId)]);

        case 'ver_invitacion':
            mercadoAutorizar($accountId, $numero, 'ofertante', false);
            $ficha = licitacionPrivadaParaViewer($accountId, $licId);
            if ($ficha === null || $ficha['es_duena'] || $ficha['estado_publicacion'] === 'borrador') {
                jsonError(404, 'no_disponible', 'No tienes una invitación a esa licitación.');
            }
            marcarInvitacionVista($accountId, $licId);
            jsonOk([
                'licitacion' => licitacionPrivadaParaViewer($accountId, $licId),
                'documentos' => documentosLicitacionParaViewer($accountId, $licId),
                'mi_oferta' => ofertaDeLaCuenta($accountId, $licId),
            ]);

        // ---------------------------------------------------- OFERTANTE (escritura, admin)
        case 'ofertar':
            $r = mercadoAutorizar($accountId, $numero, 'ofertante', true);
            jsonOk(['oferta' => ofertarPrivada($accountId, $licId, ['monto_oferta' => $d['monto_oferta'] ?? null, 'resumen' => $d['resumen'] ?? ''], $autor($r))]);

        default:
            jsonError(400, 'accion_invalida', 'Acción desconocida para el mercado privado.');
    }
} catch (InvalidArgumentException $e) {
    jsonError(400, 'datos_invalidos', $e->getMessage());
}
