<?php
/**
 * Formulario del perfil: lectura del POST (lo usan perfil.php y la vista previa) y simulación
 * de un perfil en borrador contra las licitaciones abiertas, sin guardar nada.
 */

require_once __DIR__ . '/afinidad.php';

const REGIONES_CHILE = ['Arica', 'Tarapacá', 'Antofagasta', 'Atacama', 'Coquimbo', 'Valparaíso', 'Metropolitana', "O'Higgins",
    'Maule', 'Ñuble', 'Biobío', 'Araucanía', 'Los Ríos', 'Los Lagos', 'Aysén', 'Magallanes'];

function lineasFormulario(string $texto): array
{
    $vistos = [];
    foreach (preg_split('/\R|;/', $texto) as $v) {
        $v = trim($v);
        if ($v !== '' && !isset($vistos[mb_strtolower($v)])) {
            $vistos[mb_strtolower($v)] = $v;
        }
    }
    return array_values($vistos);
}

function perfilDesdeFormulario(array $post): array
{
    $monto = static fn (string $campo): ?float => ($v = preg_replace('/[^\d]/', '', (string) ($post[$campo] ?? ''))) === '' ? null : (float) $v;
    return [
        'servicios' => lineasFormulario((string) ($post['servicios'] ?? '')),
        'terminos_genericos' => lineasFormulario((string) ($post['terminos_genericos'] ?? '')),
        'rubros_unspsc' => array_values(array_filter(lineasFormulario((string) ($post['rubros_unspsc'] ?? '')), static fn ($c) => ctype_digit($c))),
        'exclusiones' => lineasFormulario((string) ($post['exclusiones'] ?? '')),
        'capacidades' => lineasFormulario((string) ($post['capacidades'] ?? '')),
        'regiones' => array_values(array_intersect((array) ($post['regiones'] ?? []), REGIONES_CHILE)),
        'sectores' => array_values(array_map('strval', (array) ($post['sectores'] ?? []))),
        'monto_min_clp' => $monto('monto_min_clp'),
        'monto_max_clp' => $monto('monto_max_clp'),
        'umbral' => max(0, min(100, (int) ($post['umbral'] ?? 50))),
    ];
}

/**
 * Compara el perfil en borrador con el guardado sobre las licitaciones abiertas.
 * Devuelve cuántas oportunidades habría, cuántas entran o salen del umbral y las 5 más afines.
 */
function vistaPreviaPerfil(int $accountId, array $borrador): array
{
    $actual = cargarPerfil($accountId);
    $umbralActual = (int) ($actual['umbral'] ?? 50);
    $stmt = getDB()->prepare('SELECT licitacion_id, score FROM oportunidades WHERE account_id = ? AND descartada = 0');
    $stmt->execute([$accountId]);
    $scoresActuales = array_map('intval', array_column($stmt->fetchAll(), 'score', 'licitacion_id'));

    // Vista previa del perfil se calcula sobre las licitaciones abiertas de ChileCompra: las privadas de cada cuenta no entran.
    $licitaciones = getDB()->query('SELECT l.* FROM licitaciones l WHERE ' . SQL_ACTIVA . ' AND ' . SQL_LICITACIONES_PUBLICAS)->fetchAll();
    $items = itemsPorLicitacion(array_map(static fn ($l) => (int) $l['id'], $licitaciones));
    $perfil = $borrador + ['version' => 0];

    $coinciden = 0;
    $sobre = [];
    $resultados = [];
    foreach ($licitaciones as $l) {
        $r = calcularAfinidad($perfil, $l, $items[(int) $l['id']] ?? []);
        if (!$r['coincide_servicios'] || $r['descartada']) {
            continue;
        }
        $coinciden++;
        if ($r['score'] >= $borrador['umbral']) {
            $sobre[(int) $l['id']] = true;
        }
        $resultados[] = ['id' => (int) $l['id'], 'codigo' => $l['codigo_externo'], 'nombre' => $l['nombre'], 'score' => $r['score']];
    }
    $sobreActual = array_filter($scoresActuales, static fn ($s) => $s >= $umbralActual);
    usort($resultados, static fn ($x, $y) => $y['score'] <=> $x['score']);
    $top = array_map(static fn ($r) => $r + ['nueva' => !isset($sobreActual[$r['id']])], array_slice($resultados, 0, 5));

    return [
        'coinciden' => $coinciden,
        'sobre_umbral' => count($sobre),
        'actual_sobre_umbral' => count($sobreActual),
        'entran' => count(array_diff_key($sobre, $sobreActual)),
        'salen' => count(array_diff_key($sobreActual, $sobre)),
        'abiertas' => count($licitaciones),
        'top' => $top,
    ];
}
