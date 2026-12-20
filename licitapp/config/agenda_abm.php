<?php
/**
 * Agenda diaria para las alertas: tareas del equipo atrasadas o para hoy, fechas clave de las ofertas en preparación
 * (próximos días: foro, visita, garantía, cierre), señales cuya licitación ya se
 * publicó (hay que confirmarla) y señales que se esperan en los próximos 30 días. Va dentro del resumen por correo y
 * en un mensaje diario de Google Chat, a la hora del resumen. Si no hay nada que contar, no se envía.
 */

require_once __DIR__ . '/senales.php';
require_once __DIR__ . '/ofertas.php';

const DIAS_SENAL_PRONTO = 30;

function agendaDiaria(int $accountId): array
{
    $hoy = date('Y-m-d');
    $tareas = agendaTareas($accountId);
    $senales = senalesAbiertas($accountId);
    $limite = date('Y-m-d', strtotime('+' . DIAS_SENAL_PRONTO . ' days'));
    return [
        'tareas' => array_merge($tareas['atrasadas'], array_values(array_filter($tareas['semana'], static fn (array $j): bool => $j['fecha'] === $hoy))),
        'fechas' => fechasClaveProximas($accountId),
        'publicadas' => array_values(array_filter($senales, static fn (array $s): bool => $s['candidata'] !== null)),
        'pronto' => array_values(array_filter($senales, static fn (array $s): bool => $s['candidata'] === null
            && $s['fecha_estimada'] !== null && $s['fecha_estimada'] <= $limite)),
    ];
}

function agendaVacia(array $a): bool
{
    return !$a['tareas'] && !($a['fechas'] ?? []) && !$a['publicadas'] && !$a['pronto'];
}

/** Nombre de organismo para un mensaje (sin mayúsculas sostenidas). */
function nombreOrganismoCorto(string $nombre): string
{
    return mb_convert_case(mb_strtolower($nombre), MB_CASE_TITLE);
}

/** URL absoluta a una página del panel (vacía si no hay APP_URL). */
function enlacePanel(string $ruta): string
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    return $base !== '' ? "$base/panel/$ruta" : '';
}

/** Líneas de la agenda por grupo: [titulo => [[texto, enlace]]]. */
function gruposAgenda(array $a): array
{
    $hoy = date('Y-m-d');
    $g = [];
    foreach ($a['tareas'] as $j) {
        $cuando = $j['fecha'] < $hoy ? 'Atrasada desde el ' . date('d-m', strtotime($j['fecha'])) : 'Hoy';
        $donde = $j['licitacion_codigo'] ?? ($j['organismo_nombre'] !== null ? nombreOrganismoCorto($j['organismo_nombre']) : null);
        $g['Tareas de hoy y atrasadas'][] = ["$cuando: {$j['titulo']}" . ($donde ? " — $donde" : '') . ($j['responsable'] ? " · {$j['responsable']}" : '')
            . ($j['en_pausa'] ? ' (en pausa: ventana de silencio)' : ''), enlacePanel(enlaceTarea($j))];
    }
    foreach ($a['fechas'] ?? [] as $f) {
        $g['Fechas clave de tus ofertas'][] = [date('d-m H:i', strtotime($f['fecha'])) . ": {$f['titulo']} — {$f['codigo_externo']}" . ($f['responsable'] ? " · {$f['responsable']}" : ''),
            enlacePanel('oferta.php?codigo=' . rawurlencode($f['codigo_externo']))];
    }
    foreach ($a['publicadas'] as $s) {
        $g['Señales con licitación publicada: confírmalas'][] = ["{$s['organismo_nombre']} publicó «{$s['candidata']['nombre']}» ({$s['candidata']['codigo_externo']}). "
            . "¿Es la que esperabas por «{$s['titulo']}»?", enlacePanel('plan_cuenta.php?codigo=' . rawurlencode($s['organismo_codigo']))];
    }
    foreach ($a['pronto'] as $s) {
        $g['Señales que se esperan pronto'][] = ["«{$s['titulo']}» — {$s['organismo_nombre']}, hacia el " . date('d-m-Y', strtotime($s['fecha_estimada']))
            . ($s['origen'] === 'contrato' ? ' (termina el contrato)' : ''), enlacePanel('plan_cuenta.php?codigo=' . rawurlencode($s['organismo_codigo']))];
    }
    return $g;
}

function mensajeChatAgenda(string $cuenta, array $a): array
{
    $texto = "*Licitador.app · Agenda del día para $cuenta*";
    foreach (gruposAgenda($a) as $titulo => $lineas) {
        $texto .= "\n\n*$titulo* (" . count($lineas) . ')';
        foreach (array_slice($lineas, 0, 10) as [$linea, $enlace]) {
            $texto .= "\n• " . ($enlace ? "<$enlace|" . mb_strimwidth($linea, 0, 160, '…') . '>' : mb_strimwidth($linea, 0, 160, '…'));
        }
        if (count($lineas) > 10) {
            $texto .= "\n…y " . (count($lineas) - 10) . ' más en el panel.';
        }
    }
    return ['text' => $texto];
}

function htmlAgenda(array $a): string
{
    $html = '<h3 style="margin:18px 0 4px;font-size:16px">Tu agenda del día</h3>';
    foreach (gruposAgenda($a) as $titulo => $lineas) {
        $html .= '<p style="margin:12px 0 6px;font-weight:bold;font-size:14px">' . e2($titulo) . ' (' . count($lineas) . ')</p><table style="width:100%;border-collapse:collapse">';
        foreach ($lineas as [$linea, $enlace]) {
            $html .= '<tr><td style="padding:7px 0;border-top:1px solid #e1e6ef;font-size:14px">'
                . ($enlace ? '<a href="' . e2($enlace) . '" style="color:#2b55d9">' . e2($linea) . '</a>' : e2($linea)) . '</td></tr>';
        }
        $html .= '</table>';
    }
    return $html;
}
