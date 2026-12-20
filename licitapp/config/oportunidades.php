<?php
/**
 * Bandeja de oportunidades: licitaciones y Compras Ágiles que calzan con el perfil, en una sola lista o por tipo.
 * Las licitaciones se consultan aquí; las Compras Ágiles con las funciones de config/compra_agil.php. La vista
 * "Todas" junta ambas con estados equivalentes y ordena por cierre (o afinidad) sin importar el tipo.
 */

require_once __DIR__ . '/compra_agil.php';

const TIPOS_OPORTUNIDAD = ['todas' => 'Todas', 'licitaciones' => 'Licitaciones', 'compra_agil' => 'Compra Ágil'];

/** Estados de la licitación en la bandeja (decisiones.relevancia y decisiones.seguimiento). */
const VISTAS_LICITACION = ['pendientes' => 'Por revisar', 'relevantes' => 'Me sirven', 'seguimiento' => 'En seguimiento', 'todas' => 'Todas', 'descartadas' => 'No aplican'];
const CONDICIONES_LICITACION = [
    'pendientes' => "d.relevancia IS NULL AND COALESCE(d.seguimiento, 'nueva') <> 'descartada'",
    'relevantes' => "d.relevancia = 'relevante'",
    'seguimiento' => "d.seguimiento IN ('interesa', 'preparando', 'postulada')",
    'descartadas' => "(d.relevancia = 'no_relevante' OR d.seguimiento = 'descartada')",
    'todas' => '1=1',
];

/**
 * Estados de "Todas" y su equivalente en cada tipo: lo que falta revisar, lo que ya interesa (me sirve, en
 * seguimiento o cotizando) y lo descartado.
 */
const VISTAS_BANDEJA = [
    'revisar' => ['Por revisar', 'pendientes', 'abiertas'],
    'interesan' => ['Me interesan', 'interesan', 'cotizando'],
    'descartadas' => ['No aplican', 'descartadas', 'descartadas'],
];

/** FROM/WHERE de las licitaciones abiertas con afinidad de la cuenta. Filtros: q, plazo (días al cierre). */
function baseLicitacionesCuenta(int $accountId, int $umbral, array $f): array
{
    $sql = 'FROM oportunidades o JOIN licitaciones l ON l.id = o.licitacion_id
        LEFT JOIN decisiones d ON d.account_id = o.account_id AND d.licitacion_id = o.licitacion_id
        WHERE o.account_id = ? AND o.descartada = 0 AND o.score >= ? AND ' . SQL_ACTIVA;
    $params = [$accountId, $umbral];
    if (($f['q'] ?? '') !== '') {
        $sql .= ' AND (l.nombre LIKE ? OR l.organismo_nombre LIKE ?)';
        array_push($params, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
    }
    if (!empty($f['plazo'])) {
        $sql .= ' AND l.fecha_cierre < NOW() + INTERVAL ' . (int) $f['plazo'] . ' DAY';
    }
    return [$sql, $params];
}

function condicionLicitacion(string $vista): string
{
    return $vista === 'interesan'
        ? "(d.relevancia = 'relevante' OR d.seguimiento IN ('interesa', 'preparando', 'postulada'))"
        : (CONDICIONES_LICITACION[$vista] ?? CONDICIONES_LICITACION['pendientes']);
}

/** Contadores de licitaciones por estado (una consulta), más las urgentes (cierran en 3 días) y las recién publicadas. */
function conteosLicitaciones(int $accountId, int $umbral, array $f): array
{
    [$base, $params] = baseLicitacionesCuenta($accountId, $umbral, $f);
    $vistas = array_keys(CONDICIONES_LICITACION) + [99 => 'interesan'];
    $select = implode(', ', array_map(static fn (string $v): string => 'SUM(' . condicionLicitacion($v) . ") AS $v", $vistas));
    $stmt = getDB()->prepare("SELECT $select, SUM(l.fecha_cierre < NOW() + INTERVAL 3 DAY AND " . CONDICIONES_LICITACION['pendientes'] . ") AS urgentes,
        SUM(l.fecha_publicacion >= CURDATE() - INTERVAL 1 DAY AND " . CONDICIONES_LICITACION['pendientes'] . ") AS nuevas $base");
    $stmt->execute($params);
    return array_map('intval', $stmt->fetch() ?: []);
}

function listarLicitacionesCuenta(int $accountId, int $umbral, array $f, string $vista, string $orden, int $limite, int $offset): array
{
    [$base, $params] = baseLicitacionesCuenta($accountId, $umbral, $f);
    $stmt = getDB()->prepare("SELECT l.*, o.score, o.desglose, o.faltantes, d.relevancia, d.motivo, d.seguimiento $base AND " . condicionLicitacion($vista)
        . ($orden === 'cierre' ? ' ORDER BY l.fecha_cierre ASC, o.score DESC' : ' ORDER BY o.score DESC, l.fecha_cierre ASC')
        . ' LIMIT ' . max(1, $limite) . ' OFFSET ' . max(0, $offset));
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Compras Ágiles abiertas sin decidir que cierran en N días y las publicadas desde ayer (para el resumen). */
function urgentesYNuevasCa(int $accountId, int $umbral): array
{
    [$base, $params] = baseComprasAgilesCuenta($accountId, []);
    $stmt = getDB()->prepare('SELECT SUM(c.fecha_cierre < NOW() + INTERVAL 3 DAY) AS urgentes, SUM(c.fecha_publicacion >= CURDATE() - INTERVAL 1 DAY) AS nuevas '
        . "$base AND " . condicionVistaCa('abiertas'));
    $stmt->execute([...$params, $umbral]);
    return array_map('intval', $stmt->fetch() ?: ['urgentes' => 0, 'nuevas' => 0]);
}

/**
 * Lista combinada de "Todas": licitaciones y Compras Ágiles del estado pedido, ordenadas juntas por cierre (o por
 * afinidad), paginadas. Cada fila lleva 'tipo' (licitacion | compra_agil). Devuelve [filas, hay_mas].
 */
function listarBandeja(int $accountId, int $umbral, array $f, string $vista, string $orden, int $porPagina, int $offset): array
{
    [, $vistaLic, $vistaCa] = VISTAS_BANDEJA[$vista] ?? VISTAS_BANDEJA['revisar'];
    $hasta = $offset + $porPagina + 1;
    $lic = array_map(static fn (array $l): array => $l + ['tipo_bandeja' => 'licitacion', 'cierre_orden' => $l['fecha_cierre']],
        listarLicitacionesCuenta($accountId, $umbral, $f, $vistaLic, $orden, $hasta, 0));
    $fCa = ['q' => $f['q'] ?? ''] + (!empty($f['plazo']) ? ['cierre_dias' => (int) $f['plazo']] : []);
    $ca = array_map(static fn (array $c): array => $c + ['tipo_bandeja' => 'compra_agil', 'cierre_orden' => $c['fecha_cierre']],
        listarComprasAgilesCuenta($accountId, $vistaCa, $umbral, $fCa, $orden === 'score' ? 'score' : 'cierre', $hasta, 0));
    $todas = array_merge($lic, $ca);
    usort($todas, $orden === 'score'
        ? static fn (array $a, array $b): int => [(int) $b['score'], (string) $a['cierre_orden']] <=> [(int) $a['score'], (string) $b['cierre_orden']]
        : static fn (array $a, array $b): int => [$a['cierre_orden'] === null, (string) $a['cierre_orden']] <=> [$b['cierre_orden'] === null, (string) $b['cierre_orden']]);
    return [array_slice($todas, $offset, $porPagina), count($todas) > $offset + $porPagina];
}

/** Tarjeta de una licitación de la bandeja (requiere vistas.php y vistas_mercado.php). */
function tarjetaLicitacion(array $f, bool $conTipo = false): string
{
    $desglose = decodificarJson($f['desglose']);
    $faltantes = decodificarJson($f['faltantes']);
    $monto = montoPartes($f);
    $score = (int) $f['score'];
    $atenuada = $f['relevancia'] === 'no_relevante' || $f['seguimiento'] === 'descartada';
    $ficha = 'licitacion.php?codigo=' . rawurlencode($f['codigo_externo']);
    ob_start(); ?>
    <article class="op<?= $atenuada ? ' atenuada' : '' ?>">
      <div class="op-puntaje"><?= anillo($score) ?><small>Afinidad <?= nivelAfinidad($score) ?></small></div>
      <div class="op-cuerpo">
        <div class="op-identidad"><?php if ($conTipo): ?><span class="pill tipo-oportunidad tipo-licitacion"><?= icono('tablero', 12) ?>Licitación</span><?php endif; ?>
          <span><?= e($f['codigo_externo']) ?></span><span class="op-abierta">Abierta</span></div>
        <h3><a href="<?= e($ficha) ?>"><?= e(tituloLegible($f['nombre'])) ?></a></h3>
        <div class="op-meta">
          <span><?= icono('edificio', 15) ?><?= enlaceComprador($f['organismo_codigo'], $f['organismo_nombre']) ?></span>
          <?php if ($f['region']): ?><span><?= icono('mapa', 15) ?><?= e(regionCorta($f['region'])) ?></span><?php endif; ?>
        </div>
        <?= chipsCoincidencias($desglose['factores']['servicios'] ?? [], 4) ?>
        <?php if ($faltantes): ?><div class="op-falta"><?= icono('info', 13) ?> Por confirmar: <?= e(implode(' · ', $faltantes)) ?></div><?php endif; ?>
      </div>
      <div class="op-lado">
        <?= pillCierre($f['fecha_cierre']) ?>
        <div class="monto" title="<?= e($monto['detalle']) ?>"><?= e($monto['corto']) ?><small><?= e($f['tipo'] ? 'Licitación ' . $f['tipo'] : '') ?></small></div>
      </div>
      <div class="op-pie">
        <?= controlesDecision($f['codigo_externo'], ['relevancia' => $f['relevancia'], 'motivo' => $f['motivo'], 'seguimiento' => $f['seguimiento'] ?? 'nueva']) ?>
        <div class="op-enlaces">
          <a class="btn chico texto" href="<?= e($ficha) ?>">Ver detalle <?= icono('flecha', 15) ?></a>
          <?php if ($f['link']): ?><a class="btn chico texto" href="<?= e($f['link']) ?>" target="_blank" rel="noopener" title="Abrir en Mercado Público">Mercado Público <?= icono('externo', 15) ?></a><?php endif; ?>
        </div>
      </div>
    </article>
    <?php
    return (string) ob_get_clean();
}
