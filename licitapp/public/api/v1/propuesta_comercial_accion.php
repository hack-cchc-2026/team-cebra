<?php
/**
 * POST /api/v1/propuesta_comercial_accion.php — acciones sobre el borrador de propuesta comercial (incremento 8):
 *   · { codigo, accion: "generar" }                          — genera una versión NUEVA del borrador (queda en borrador).
 *   · { codigo, accion: "enlace", dias?: 1..90, version? }   — crea un enlace en vivo de solo lectura y devuelve su URL
 *                                                              (el token se entrega SOLO aquí; en la base queda su hash).
 *   · { codigo, accion: "revocar", enlace_id }               — revoca un enlace de esta propuesta.
 * Incremento 10 — las 3 fases (config/propuesta_fases.php):
 *   · { codigo, accion: "iterar", instruccion }              — Fase 1: ronda con IA (versión nueva + nota de qué cambió).
 *   · { codigo, accion: "restaurar", version }               — Fase 1: vuelve al texto de una ronda anterior.
 *   · { codigo, accion: "a_validacion", dias? }              — Fase 1 → 2: maqueta para validar + enlace de VALIDACIÓN (url).
 *   · { codigo, accion: "enlace_validacion", dias? }         — otro enlace de validación de la maqueta vigente (url).
 *   · { codigo, accion: "validar", decision, observaciones? } — validación interna (solo administradores).
 *   · { codigo, accion: "final" }                            — Fase 2 → 3: pieza final con KV + enlace de la final (url).
 *   · { codigo, accion: "volver_fase", hacia, motivo }        — vuelve a una fase anterior (queda registrado).
 * La empresa sale de la key (personal, cuentas:escribir); la licitación, del código. Todo queda en la bitácora.
 * Aprobar se hace con el ciclo de estados (panel o propuesta.php no aplica a la comercial: usa estado en el panel).
 */

require __DIR__ . '/../../../config/api.php';
require_once __DIR__ . '/../../../config/api_cuentas.php';
require_once __DIR__ . '/../../../config/propuesta_enlaces.php';
require_once __DIR__ . '/../../../config/propuesta_fases.php';

$autor = autorApi($cuenta);
$d = cuerpoJson();
$l = licitacionApi($cuenta, is_string($d['codigo'] ?? null) ? $d['codigo'] : null);
$acc = (int) $cuenta['account_id'];

try {
    switch ((string) ($d['accion'] ?? '')) {
        case 'generar':
            $g = generarBorradorComercial($acc, $l['id'], $autor, 'manual');
            jsonOk(borradorComercialParaApi($acc, $l['id']), ['nota' => 'Versión ' . $g['propuesta']['version_actual'] . ' del borrador generada (sin aprobar). ' . NOTA_ESCRITURA_API]);
            break;
        case 'enlace':
            $p = propuestaComercial($acc, $l['id']) ?? throw new InvalidArgumentException('Aún no hay borrador comercial: genéralo primero.');
            $dias = isset($d['dias']) && is_numeric($d['dias']) ? (int) $d['dias'] : ENLACE_DIAS_DEFECTO;
            $version = isset($d['version']) && is_numeric($d['version']) ? (int) $d['version'] : null;
            $en = crearEnlacePropuesta($acc, $p['id'], $version, $dias, $autor);
            jsonOk(['url' => $en['url'], 'enlace' => enlaceParaApi($en['enlace']), 'estado_propuesta' => $p['estado'],
                'aviso' => $p['estado'] === 'aprobada' && $p['version_aprobada'] === $en['enlace']['version'] ? null
                    : 'Comparte con cuidado: esta versión es un BORRADOR sin aprobar y así se muestra en el enlace.'],
                ['nota' => 'El enlace es de solo lectura, caduca el ' . $en['enlace']['expira_at'] . ' y se puede revocar desde el panel. La URL no se puede volver a consultar: guárdala o crea otra.']);
            break;
        case 'revocar':
            $p = propuestaComercial($acc, $l['id']) ?? throw new InvalidArgumentException('No hay propuesta comercial en esta licitación.');
            $x = enlacePorId($acc, (int) ($d['enlace_id'] ?? 0));
            if ($x === null || $x['propuesta_id'] !== $p['id']) {
                throw new InvalidArgumentException('Ese enlace no es de esta propuesta.');
            }
            jsonOk(['enlace' => enlaceParaApi(revocarEnlacePropuesta($acc, $x['id'], $autor))], ['nota' => NOTA_ESCRITURA_API]);
            break;
        case 'iterar':
            $r = iterarPropuestaConIA($acc, $l['id'], is_string($d['instruccion'] ?? null) ? $d['instruccion'] : '', $autor);
            jsonOk(['ronda' => $r['ronda'], 'fase' => fasePropuestaParaApi($acc, $l['id'])],
                ['nota' => 'Ronda ' . $r['ronda']['version'] . ' guardada (Fase 1). La anterior sigue en el historial y se puede volver a ella. ' . NOTA_ESCRITURA_API]);
            break;
        case 'restaurar':
            $r = restaurarRondaPropuesta($acc, $l['id'], (int) ($d['version'] ?? 0), $autor);
            jsonOk(['ronda' => $r['ronda'], 'fase' => fasePropuestaParaApi($acc, $l['id'])], ['nota' => NOTA_ESCRITURA_API]);
            break;
        case 'a_validacion':
            $dias = isset($d['dias']) && is_numeric($d['dias']) ? (int) $d['dias'] : ENLACE_DIAS_DEFECTO;
            exigirUrlPublica(); // sin URL pública no se cambia de fase: el enlace no abriría
            $r = enviarAValidacion($acc, $l['id'], $autor, $dias);
            jsonOk(['url' => $r['enlace']['url'], 'enlace' => enlaceParaApi($r['enlace']['enlace']), 'fase' => fasePropuestaParaApi($acc, $l['id'])],
                ['nota' => 'Fase 2: la maqueta de la versión ' . $r['flujo']['version_en_validacion'] . ' quedó en validación. El enlace muestra la maqueta y permite aprobar o dejar observaciones (una decisión por enlace).']);
            break;
        case 'enlace_validacion':
            $p = propuestaComercialOError($acc, $l['id']);
            $en = crearEnlaceValidacion($acc, $p, isset($d['dias']) && is_numeric($d['dias']) ? (int) $d['dias'] : ENLACE_DIAS_DEFECTO, $autor);
            jsonOk(['url' => $en['url'], 'enlace' => enlaceParaApi($en['enlace'])], ['nota' => NOTA_ESCRITURA_API]);
            break;
        case 'validar':
            $p = propuestaComercialOError($acc, $l['id']);
            $r = registrarValidacion($acc, $p['id'], (string) ($d['decision'] ?? ''), ['tipo' => 'interno', 'observaciones' => is_string($d['observaciones'] ?? null) ? $d['observaciones'] : ''], $autor);
            jsonOk(['validacion' => ['decision' => $r['validacion']['decision'], 'por' => $r['validacion']['validador_nombre'], 'version' => $r['validacion']['version'], 'cuando' => $r['validacion']['created_at']],
                'fase' => fasePropuestaParaApi($acc, $l['id'])], ['nota' => NOTA_ESCRITURA_API]);
            break;
        case 'final':
            $r = producirPiezaFinal($acc, $l['id'], $autor);
            $url = null;
            $aviso = null;
            try {
                $url = crearEnlacePropuesta($acc, $r['propuesta']['id'], $r['final']['version'], ENLACE_DIAS_DEFECTO, $autor)['url'];
            } catch (InvalidArgumentException $ex) {
                $aviso = $ex->getMessage();
            }
            jsonOk(['url' => $url, 'aviso_enlace' => $aviso, 'final' => ['version' => $r['final']['version'], 'kv' => KV_OFICIAL['nombre'], 'texto_identico_al_aprobado' => true,
                'hash' => $r['final']['hash_final']], 'fase' => fasePropuestaParaApi($acc, $l['id'])],
                ['nota' => 'Fase 3: pieza final lista con el KV oficial; el texto es idéntico al validado (hash). El PPT final se descarga en el panel.']);
            break;
        case 'volver_fase':
            $r = volverAFase($acc, $l['id'], (int) ($d['hacia'] ?? 0), is_string($d['motivo'] ?? null) ? $d['motivo'] : '', $autor);
            jsonOk(['fase' => fasePropuestaParaApi($acc, $l['id'])], ['nota' => 'Quedó registrado. ' . NOTA_ESCRITURA_API]);
            break;
        default:
            throw new InvalidArgumentException('accion: generar, enlace, revocar, iterar, restaurar, a_validacion, enlace_validacion, validar, final o volver_fase.');
    }
} catch (InvalidArgumentException $e) {
    errorEscrituraApi($e);
}
