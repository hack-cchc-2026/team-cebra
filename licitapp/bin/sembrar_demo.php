<?php
/**
 * Datos de demo para revisar el diseño de los pipelines (Seguimiento y Cuentas objetivo) con contenido realista:
 * 16 licitaciones en todas las etapas, 3 usuarios, 14 cuentas objetivo en las 4 etapas, tareas y señales.
 *
 * Solo escribe en la base de tests (DB_NAME_TEST o licitapp_mcp_test; tests/_base.php se niega a otra) y la VACÍA
 * antes de sembrar. Correr los tests también la vacía: después, volver a sembrar.
 *
 *   php bin/sembrar_demo.php
 *   DB_NAME=licitapp_mcp_test php -S 127.0.0.1:8093 -t public
 *
 * y entrar con ana@cebra.test y la contraseña que se imprime al final (cambia en cada siembra).
 */
$raiz = dirname(__DIR__);
require $raiz . '/tests/_base.php';
require_once $raiz . '/config/web.php';
require_once $raiz . '/config/seguimiento.php';
require_once $raiz . '/config/senales.php';

limpiarBase();
$dia = static fn (int $dias, string $hora = '15:00:00'): string => date('Y-m-d', strtotime("$dias days")) . 'T' . $hora;
$org = static fn (string $cod, string $nombre, string $region = 'Región Metropolitana de Santiago'): array =>
    ['Comprador' => ['CodigoOrganismo' => $cod, 'NombreOrganismo' => $nombre, 'RegionUnidad' => $region]];
$lics = [
    ['1057-12-LE26', 'Servicio de difusión de campaña de invierno 2026', 2, 18500000, $org('7001', 'MUNICIPALIDAD DE PROVIDENCIA'), 'interesa'],
    ['2231-45-LP26', 'Diseño y producción de material gráfico para programas sociales', 5, 42000000, $org('7002', 'SERVICIO NACIONAL DE LA MUJER'), 'interesa'],
    ['4410-8-L126', 'Plan de medios digitales para campaña de vacunación', 9, 65000000, $org('7003', 'MINISTERIO DE SALUD'), 'interesa'],
    ['3301-77-LE26', 'Producción audiovisual de cápsulas educativas', 13, 12800000, $org('7004', 'JUNTA NACIONAL DE JARDINES INFANTILES', 'Región de Valparaíso'), 'interesa'],
    ['5520-3-LQ26', 'Rediseño del sitio web institucional', 24, 9500000, $org('7005', 'GOBIERNO REGIONAL DE VALPARAÍSO', 'Región de Valparaíso'), 'interesa'],
    ['6612-19-LE26', 'Gestión de redes sociales por 12 meses', -2, 24000000, $org('7006', 'MUNICIPALIDAD DE LAS CONDES'), 'interesa'],
    ['1188-2-LP26', 'Campaña comunicacional de seguridad vial', 1, 88000000, $org('7007', 'COMISIÓN NACIONAL DE SEGURIDAD DE TRÁNSITO'), 'preparando'],
    ['2290-5-LE26', 'Producción de evento de lanzamiento regional', 4, 31000000, $org('7008', 'CORFO', 'Región del Biobío'), 'preparando'],
    ['7310-41-L126', 'Servicio de fotografía institucional', 7, 6200000, $org('7009', 'UNIVERSIDAD DE CHILE'), 'preparando'],
    ['8801-9-LE26', 'Estrategia de marca para destino turístico', 11, 27500000, $org('7010', 'SERNATUR', 'Región de Los Lagos'), 'preparando'],
    ['9902-6-LP26', 'Campaña de reciclaje y economía circular', -6, 54000000, $org('7011', 'MINISTERIO DEL MEDIO AMBIENTE'), 'postulada'],
    ['9903-1-LE26', 'Diseño de señalética para parques urbanos', -10, 14300000, $org('7012', 'PARQUEMET'), 'postulada'],
    ['9904-7-LE26', 'Producción de spot radial', -25, 7800000, ['CodigoEstado' => 8, 'Estado' => 'Adjudicada'] + $org('7013', 'MUNICIPALIDAD DE ÑUÑOA'), 'postulada'],
    ['9905-2-LP26', 'Campaña de fomento lector', -45, 39000000, ['CodigoEstado' => 8, 'Estado' => 'Adjudicada'] + $org('7014', 'BIBLIOTECA NACIONAL'), 'ganada'],
    ['9906-4-LE26', 'Video corporativo anual', -60, 11500000, ['CodigoEstado' => 8, 'Estado' => 'Adjudicada'] + $org('7015', 'ENAP'), 'ganada'],
    ['9907-8-LE26', 'Material POP para feria regional', -50, 8900000, ['CodigoEstado' => 8, 'Estado' => 'Adjudicada'] + $org('7016', 'INDAP'), 'perdida'],
];
getDB()->beginTransaction();
foreach ($lics as [$codigo, $nombre, $dias, $monto, $extra]) {
    guardarRegistro(registroDesdeApi(detalleApi($codigo, $nombre, $dia($dias), ['MontoEstimado' => $monto, 'Fechas' => ['FechaPublicacion' => $dia(min($dias, 0) - 15, '09:00:00')]] + $extra)['Listado'][0]), 'api', date('Y-m-d H:i:s'));
}
getDB()->commit();

$cebra = crearCuentaConPerfil('Cebra Group SpA', perfilCebra());
$ana = crearUsuario($cebra['id'], 'ana@cebra.test', 'Ana Pérez', 'admin');
$claveDemo = $ana['clave'];
$beto = crearUsuario($cebra['id'], 'beto@cebra.test', 'Beto Rojas');
$caro = crearUsuario($cebra['id'], 'caro@cebra.test', 'Carolina Muñoz');
$resp = [$ana['id'], $beto['id'], $caro['id'], null];
$pasos = array_keys(PASOS_PREPARACION);
foreach ($lics as $i => [$codigo, , , , , $etapa]) {
    $id = licitacionIdPorCodigo($codigo);
    $cambios = ['seguimiento' => $etapa, 'responsable_id' => $resp[$i % 4]];
    if ($etapa === 'preparando') {
        $cambios['preparacion'] = array_slice($pasos, 0, $i % 4 + 1);
    }
    if ($i % 3 === 0) {
        $cambios['nota'] = 'Revisar garantía de seriedad y consultas al foro.';
    }
    guardarDecision($cebra['id'], $id, $ana['id'], $cambios);
}
foreach ([['7001', 'Campaña de verano, como cada año', 40], ['7003', 'Renovación del plan de medios', 75]] as [$cod, $titulo, $dias]) {
    crearSenal($cebra['id'], ['organismo' => $cod, 'titulo' => $titulo, 'fecha_estimada' => date('Y-m-d', strtotime("$dias days"))], $ana['id']);
}
require_once $raiz . '/config/cuentas.php';
require_once $raiz . '/config/tareas.php';
$etapas = array_keys(ETAPAS_CUENTA);
$organismos = ['7001', '7002', '7003', '7004', '7005', '7006', '7007', '7008', '7009', '7010', '7011', '7012', '7014', '7015'];
foreach ($organismos as $i => $cod) {
    $c = guardarCuenta($cebra['id'], $cod, ['nivel' => $i < 5 ? 1 : ($i < 11 ? 2 : 3), 'responsable_id' => $resp[$i % 4], 'etapa' => $etapas[$i % 4]], $ana['id']);
    if ($i % 3 !== 2) {
        crearTarea($cebra['id'], ['cuenta_id' => $c['id'], 'titulo' => ['Reunión con el área de comunicaciones', 'Enviar caso de éxito', 'Llamar al jefe de compras'][$i % 3],
            'fecha' => date('Y-m-d', strtotime(($i % 5 - 2) . ' days'))], autorUsuario($ana['id']));
    }
}
// Historial adjudicado por organismo (lo que da el "potencial" de cada cuenta).
getDB()->beginTransaction();
foreach ($organismos as $i => $cod) {
    for ($k = 1; $k <= 1 + $i % 3; $k++) {
        $monto = (8 + ($i * 7 + $k * 13) % 60) * 1000000;
        guardarRegistro(registroDesdeApi(detalleApi("H-$cod-$k", 'Servicio de difusión y campañas ' . (2024 + $k % 2), $dia(-120 * $k),
            ['CodigoEstado' => 8, 'Estado' => 'Adjudicada', 'MontoEstimado' => $monto, 'Comprador' => ['CodigoOrganismo' => $cod]])['Listado'][0]), 'api', date('Y-m-d H:i:s'));
    }
}
getDB()->commit();
getDB()->exec("UPDATE licitaciones SET monto_adjudicado_clp = monto_estimado, fecha_adjudicacion = COALESCE(fecha_adjudicacion, fecha_cierre + INTERVAL 20 DAY) WHERE codigo_estado = 8");
// Mercado de la cuenta (potencial por cuenta y puntajes), como lo deja el cron tras cada carga.
calcularMercadoCuenta($cebra['id'], true);
// Compras Ágiles abiertas (cierran en horas o días) con su afinidad, y la afinidad de las licitaciones abiertas:
// así la bandeja de Oportunidades muestra ambos tipos juntos.
require_once $raiz . '/config/compra_agil.php';
$perfilCebra = cargarPerfil($cebra['id']);
foreach ([
    ['1057-31-COT26', 'Difusión radial de campaña de prevención', 0.3, 2900000, 'MUNICIPALIDAD DE PROVIDENCIA'],
    ['2231-12-COT26', 'Diseño de afiches y material gráfico para feria', 1.2, 1800000, 'SERVICIO NACIONAL DE LA MUJER'],
    ['4410-55-COT26', 'Producción de video corto para redes sociales', 2.5, 3500000, 'MINISTERIO DE SALUD'],
    ['5520-8-COT26', 'Impresión de pendones y difusión de evento', 0.15, 950000, 'GOBIERNO REGIONAL DE VALPARAÍSO'],
    ['7310-90-COT26', 'Campaña publicitaria en redes sociales', 4, 4200000, 'UNIVERSIDAD DE CHILE'],
] as [$codigo, $nombre, $dias, $monto, $organismo]) {
    $ca = ['codigo' => $codigo, 'nombre' => $nombre, 'estado' => 'publicada', 'convocatoria' => 1, 'organismo_nombre' => $organismo,
        'region' => 'Región Metropolitana de Santiago', 'region_codigo' => 13, 'fecha_publicacion' => date('Y-m-d H:i:s', time() - 7200),
        'fecha_cierre' => date('Y-m-d H:i:s', time() + (int) ($dias * 86400)), 'moneda' => 'CLP', 'monto_disponible' => $monto, 'monto_clp' => $monto, 'total_ofertas' => 0];
    $id = guardarCompraAgil($ca)['id'];
    guardarOportunidadCa($cebra['id'], $id, $perfilCebra, afinidadCompraAgil($perfilCebra, $ca, []), true);
}
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($raiz . '/bin/calcular_afinidad.php') . ' 2>&1');

// Antigüedades variadas en la etapa: algunas pasan el plazo ("sin avanzar").
getDB()->exec("UPDATE cuentas_objetivo SET etapa_desde = NOW() - INTERVAL ((id * 17) % 120) DAY");
getDB()->exec("UPDATE decisiones_historial SET created_at = NOW() - INTERVAL ((id * 13) % 90) DAY WHERE campo = 'seguimiento'");
echo "Demo lista en " . env('DB_NAME') . ".\nUsuario: ana@cebra.test\nContraseña (solo de esta siembra): $claveDemo\n";
