<?php
/**
 * Reglas de afinidad: puntajes por factor, evidencia, exclusiones, cobertura y conversión de montos.
 */

putenv('VALOR_UF=40000');
putenv('VALOR_UTM=70000');
require __DIR__ . '/_base.php';
require_once __DIR__ . '/../config/afinidad.php';

function perfil(array $cambios = []): array
{
    return $cambios + [
        'servicios' => ['marketing digital', 'desarrollo web', 'marketing'],
        'terminos_genericos' => ['curso', 'taller', 'capacitación'],
        'rubros_unspsc' => ['8014'],
        'sectores' => [],
        'regiones' => [],
        'capacidades' => ['HubSpot', 'SEO'],
        'exclusiones' => ['obra civil'],
        'monto_min_clp' => 1000000.0,
        'monto_max_clp' => 50000000.0,
        'umbral' => 40,
        'version' => 1,
    ];
}

function lic(array $cambios = []): array
{
    return $cambios + [
        'nombre' => 'Servicio de marketing digital', 'descripcion' => 'Gestión de campañas con SEO', 'criterios_evaluacion' => null,
        'sector' => 'Municipalidades', 'organismo_nombre' => 'MUNICIPALIDAD X', 'region' => 'Región de Valparaíso',
        'monto_estimado' => '10000000', 'moneda' => 'CLP', 'tipo' => 'LE',
    ];
}

$items = [['codigo_producto_onu' => '80141601', 'nombre_producto' => 'Promoción', 'descripcion' => null, 'rubro1' => null, 'rubro2' => null, 'rubro3' => null]];

seccion('Caso completo');
$r = calcularAfinidad(perfil(), lic(), $items);
check($r['desglose']['servicios']['puntos'] === 30, 'servicios: tema en el nombre (25) + rubro UNSPSC (5)');
check($r['desglose']['sector']['puntos'] === 20 && $r['desglose']['region']['puntos'] === 15, 'sin restricción de sector/región da puntaje completo');
check($r['desglose']['presupuesto']['puntos'] === 15, 'monto dentro del rango');
check($r['desglose']['capacidades']['puntos'] === 5, 'capacidad SEO mencionada');
check($r['score'] === 71 && $r['cobertura'] === 100, 'score 71 = 30 + contexto 55 × 0,75 (cobertura 100%)');
check($r['formula'] === 'servicios 30 + contexto 55 × 0.75 = 71', 'fórmula explicada');
check(str_contains(implode(' ', $r['desglose']['servicios']['evidencia']), '80141601'), 'evidencia incluye el código UNSPSC');

seccion('Términos y tildes');
check(contieneTermino(normalizarTexto('CAPACITACIONES para funcionarios'), 'capacitación'), 'ignora tildes y acepta plural');
check(!contieneTermino(normalizarTexto('Campanas de extracción'), 'campaña publicitaria'), 'frase completa: campana ≠ campaña publicitaria');
check(!contieneTermino(normalizarTexto('Servicio de marketingdigital'), 'marketing digital'), 'no coincide con palabras pegadas');
check(!contieneTermino(normalizarTexto('Webinar'), 'web'), 'respeta límites de palabra');
check(sinTerminosContenidos(['marketing', 'marketing digital']) === ['marketing digital'], 'marketing dentro de marketing digital cuenta una vez');

seccion('Sin coincidencia de servicios');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Compra de neumáticos', 'descripcion' => 'Neumáticos para camiones']), []);
check($r['score'] === 0 && !$r['coincide_servicios'], 'región y presupuesto solos no generan oportunidad');

seccion('Exclusión');
$r = calcularAfinidad(perfil(), lic(['descripcion' => 'Incluye obra civil menor y marketing digital']), $items);
check($r['descartada'] && $r['score'] === 0, 'término excluido descarta');
check(str_contains((string) $r['motivo_descarte'], 'obra civil'), 'motivo de descarte explícito');

seccion('Restricciones de perfil');
$r = calcularAfinidad(perfil(['regiones' => ['Metropolitana'], 'sectores' => ['Salud']]), lic(), $items);
check($r['desglose']['region']['puntos'] === 0 && $r['desglose']['sector']['puntos'] === 0, 'región y sector fuera del perfil');
$r = calcularAfinidad(perfil(['regiones' => ['Valparaíso']]), lic(), $items);
check($r['desglose']['region']['puntos'] === 15, 'región coincide aunque varíe la redacción');
$r = calcularAfinidad(perfil(['sectores' => ['Salud']]), lic(['sector' => null]), $items);
check($r['desglose']['sector']['puntos'] === 0 && $r['cobertura'] === 80, 'sector faltante baja la cobertura');
check(in_array('Sector del organismo comprador no informado', $r['faltantes'], true), 'faltante explicado');

seccion('Montos');
$r = calcularAfinidad(perfil(), lic(['monto_estimado' => '1000', 'moneda' => 'CLF']), $items);
check($r['desglose']['presupuesto']['puntos'] === 15, '1.000 UF ≈ $40.000.000 dentro del rango');
$r = calcularAfinidad(perfil(), lic(['monto_estimado' => '60000000']), $items);
check($r['desglose']['presupuesto']['puntos'] === 7, 'monto 20% sobre el máximo: puntaje parcial');
$r = calcularAfinidad(perfil(), lic(['monto_estimado' => '900000000']), $items);
check($r['desglose']['presupuesto']['puntos'] === 0, 'monto muy superior: 0');
$r = calcularAfinidad(perfil(), lic(['monto_estimado' => null, 'tipo' => 'L1']), $items);
check($r['desglose']['presupuesto']['puntos'] === 8 && $r['cobertura'] === 80, 'sin monto: estimado por tipo L1, cobertura baja');
$r = calcularAfinidad(perfil(), lic(['monto_estimado' => null, 'tipo' => 'LR']), $items);
check($r['desglose']['presupuesto']['puntos'] === 0, 'tipo LR (≥5.000 UTM) fuera del rango');

seccion('Términos genéricos');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Curso de confección de uniformes', 'descripcion' => 'Para emprendedoras']), []);
check(!$r['coincide_servicios'] && $r['score'] === 0, 'genérico sin tema no genera oportunidad');
check(str_contains(implode(' ', $r['desglose']['servicios']['evidencia']), 'Genéricos sin tema'), 'evidencia explica por qué no suma');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Curso de marketing digital', 'descripcion' => null]), []);
check($r['desglose']['servicios']['puntos'] === 30, 'genérico con tema en el nombre: 25 + 5');

seccion('Dónde aparece el tema');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Adquisición de servicios', 'descripcion' => 'Incluye marketing para ferias']), []);
check($r['desglose']['servicios']['puntos'] === 8, 'tema solo en la descripción: 8 (débil)');
check($r['score'] === 18, 'con servicio débil el contexto pesa poco: 8 + 50 × 0,2 = 18');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Adquisición de servicios', 'descripcion' => null]),
    [['codigo_producto_onu' => '80141601', 'nombre_producto' => 'Desarrollo web a medida', 'descripcion' => null, 'rubro1' => null, 'rubro2' => null, 'rubro3' => null]]);
check($r['desglose']['servicios']['puntos'] === 23, 'tema en las líneas (18) + rubro (5)');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Adquisición de servicios', 'descripcion' => null]),
    [['codigo_producto_onu' => '80141601', 'nombre_producto' => 'Otros', 'descripcion' => null, 'rubro1' => null, 'rubro2' => null, 'rubro3' => null]]);
check($r['desglose']['servicios']['puntos'] === 10 && $r['coincide_servicios'], 'solo rubro UNSPSC: 10 (oportunidad débil)');

seccion('Tope de servicios');
$r = calcularAfinidad(perfil(), lic(['nombre' => 'Marketing digital, desarrollo web y capacitación']), $items);
check($r['desglose']['servicios']['puntos'] === 40 && $r['score'] === 95, 'servicios topa en 40 y el contexto pesa completo (95)');

terminar();
