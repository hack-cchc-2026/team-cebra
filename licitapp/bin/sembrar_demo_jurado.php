<?php
/**
 * Datos de ejemplo 100 % FICTICIOS para probar Licitador.app sin datos reales y sin descargar ChileCompra.
 *
 *   php bin/migrate.php --crear-db          # con DB_NAME apuntando a una base nueva (p. ej. licitapp_demo)
 *   php bin/sembrar_demo_jurado.php         # siembra la demo (solo si la base no tiene cuentas)
 *   php bin/sembrar_demo_jurado.php --vaciar  # vacía la base y vuelve a sembrar (solo bases cuyo nombre contiene «demo» o termina en _test)
 *
 * Qué deja:
 *   · Cuenta «Constructora Quillay Andino SpA (ficticia)» (ofertante, perfil de obras viales y construcción menor),
 *     con 2 usuarios: demo.admin@quillay-andino.test (admin) y demo.miembro@quillay-andino.test (miembro).
 *   · Cuenta «Municipalidad Ficticia de Valle Verde» (demandante), con demo.mandante@valle-verde.test (admin).
 *   · 7 licitaciones inventadas de organismos inventados (códigos 999x-…), entre ellas la demo de pavimentación
 *     9991-12-LE26, con su carpeta de oferta (requisitos, criterios, fechas, riesgos) y el borrador de propuesta comercial.
 *   · Pipeline de Seguimiento con casos en Interesa, Preparando oferta, Postulada y Perdida, tareas y contexto de empresa.
 *
 * Contraseña de los 3 usuarios: la de DEMO_CLAVE (abajo) o la variable de entorno DEMO_CLAVE. Es solo para la demo.
 * Ningún dato corresponde a empresas, personas, RUT, teléfonos ni licitaciones reales.
 */

require __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/afinidad.php';
require_once __DIR__ . '/../config/api_auth.php';
require_once __DIR__ . '/../config/web.php';
require_once __DIR__ . '/../config/normalizar.php';
require_once __DIR__ . '/../config/licitaciones_repo.php';
require_once __DIR__ . '/../config/decisiones.php';
require_once __DIR__ . '/../config/cuentas.php';
require_once __DIR__ . '/../config/tareas.php';
require_once __DIR__ . '/../config/ofertas.php';
soloCli();

const DEMO_CLAVE_POR_DEFECTO = 'LicitadorDemo2026!';
$clave = getenv('DEMO_CLAVE') ?: DEMO_CLAVE_POR_DEFECTO;
$args = argumentos($argv);
$db = getDB();
$base = (string) env('DB_NAME');

$cuentas = (int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
if ($cuentas > 0) {
    if (!isset($args['vaciar'])) {
        fwrite(STDERR, "La base «{$base}» ya tiene cuentas. Usa una base nueva (DB_NAME) o --vaciar si es una base de demo.\n");
        exit(1);
    }
    if (!str_contains($base, 'demo') && !str_ends_with($base, '_test')) {
        fwrite(STDERR, "--vaciar solo se permite en bases cuyo nombre contiene «demo» o termina en _test (esta es «{$base}»).\n");
        exit(1);
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $tabla) {
        if ($tabla !== 'schema_migrations') {
            $db->exec("TRUNCATE `$tabla`");
        }
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
}

// ---------------------------------------------------------------- Cuentas, perfil y usuarios
$perfilConstructora = [
    '_nota' => 'Perfil FICTICIO de demostración: constructora de obras viales y edificación menor.',
    'servicios' => ['pavimentación', 'pavimento', 'asfalto', 'hormigón', 'veredas', 'soleras', 'obras civiles', 'obras viales',
        'mejoramiento vial', 'conservación vial', 'demarcación', 'señalética vial', 'ciclovía', 'sede social', 'construcción',
        'mejoramiento de plaza', 'aguas lluvias', 'muros de contención'],
    'terminos_genericos' => ['mantención', 'reparación', 'conservación'],
    'rubros_unspsc' => ['7210', '7214', '721411', '72141103', '721015', '7215'],
    'sectores' => [],
    'regiones' => ['Región de Valparaíso', 'Región Metropolitana de Santiago'],
    'monto_min_clp' => 20000000,
    'monto_max_clp' => 600000000,
    'capacidades' => ['maquinaria de pavimentación propia', 'laboratorio de hormigones', 'prevención de riesgos', 'BIM básico'],
    'exclusiones' => ['marketing', 'publicidad', 'alimentos', 'medicamentos', 'servicio de aseo', 'vestuario', 'software'],
    'umbral' => 45,
];

$db->prepare('INSERT INTO accounts (nombre) VALUES (?)')->execute(['Constructora Quillay Andino SpA (ficticia)']);
$quillay = (int) $db->lastInsertId();
guardarPerfil($quillay, $perfilConstructora);
emitirApiKey($quillay, 'demo');
$admin = crearUsuario($quillay, 'demo.admin@quillay-andino.test', 'Daniela Ortiz (demo)', 'admin', $clave);
$miembro = crearUsuario($quillay, 'demo.miembro@quillay-andino.test', 'Matías Fuentes (demo)', 'miembro', $clave);

$db->prepare("INSERT INTO accounts (nombre) VALUES (?)")->execute(['Municipalidad Ficticia de Valle Verde']);
$valle = (int) $db->lastInsertId();
try {
    $db->prepare("UPDATE accounts SET tipo = 'demandante' WHERE id = ?")->execute([$valle]);
} catch (Throwable) {
    // Sin la migración 037 la cuenta queda como ofertante; la demo sigue funcionando.
}
$mandante = crearUsuario($valle, 'demo.mandante@valle-verde.test', 'Rocío Paredes (demo)', 'admin', $clave);

// ---------------------------------------------------------------- Licitaciones ficticias
$fecha = static fn (int $dias, string $hora = '15:00:00'): string => date('Y-m-d', strtotime("$dias days")) . 'T' . $hora;
$item = static fn (int $codigo, string $categoria, string $producto, string $desc): array => ['Cantidad' => 1, 'Listado' => [[
    'Correlativo' => 1, 'CodigoProducto' => $codigo, 'Categoria' => $categoria, 'NombreProducto' => $producto,
    'Descripcion' => $desc, 'UnidadMedida' => 'Global', 'Cantidad' => 1]]];
$obra = 'Servicios de edificación, construcción de instalaciones y mantenimiento / Servicios de construcción pesada';
$organismos = [
    'VV' => ['CodigoOrganismo' => '999001', 'NombreOrganismo' => 'MUNICIPALIDAD FICTICIA DE VALLE VERDE', 'NombreUnidad' => 'Dirección de Obras (demo)',
        'RegionUnidad' => 'Región de Valparaíso', 'ComunaUnidad' => 'Valparaíso'],
    'SR' => ['CodigoOrganismo' => '999002', 'NombreOrganismo' => 'SERVICIO REGIONAL DE VIALIDAD DEMO', 'NombreUnidad' => 'Departamento de Contratos (demo)',
        'RegionUnidad' => 'Región de Valparaíso', 'ComunaUnidad' => 'Quillota'],
    'CM' => ['CodigoOrganismo' => '999003', 'NombreOrganismo' => 'CORPORACIÓN MUNICIPAL DEMO DE LOS ROBLES', 'NombreUnidad' => 'Abastecimiento (demo)',
        'RegionUnidad' => 'Región Metropolitana de Santiago', 'ComunaUnidad' => 'Maipú'],
];
$licitaciones = [
    // código, nombre, descripción, días al cierre, monto, organismo, código UNSPSC, extra
    ['9991-12-LE26', 'Mejoramiento y pavimentación de calle Los Aromos, Valle Verde (DEMO)',
        'Obra FICTICIA de demostración: pavimentación en hormigón de 820 m de calzada, veredas, soleras y obras de aguas lluvias. Plazo 120 días corridos.',
        12, 185000000, 'VV', 72141103, []],
    ['9991-15-LP26', 'Conservación de veredas y soleras sector centro (DEMO)',
        'Obra FICTICIA: reposición de 2.400 m² de veredas y 600 m de soleras en el casco histórico.', 20, 96000000, 'VV', 72141103, []],
    ['9992-21-LP26', 'Construcción de sede social Villa Los Robles (DEMO)',
        'Obra FICTICIA: sede social de 180 m² en albañilería, con obras exteriores y accesibilidad universal.', 9, 142000000, 'CM', 72101500, []],
    ['9993-8-LE26', 'Reposición de señalética vial y demarcación de pavimentos (DEMO)',
        'Servicio FICTICIO: demarcación termoplástica y reposición de señalética vertical en 14 km de rutas.', 6, 48000000, 'SR', 72141103, []],
    ['9994-3-LR26', 'Construcción de ciclovía tramo norte, Valle Verde (DEMO)',
        'Obra FICTICIA: 2,3 km de ciclovía bidireccional con pavimento asfáltico, iluminación y señalización.', 30, 410000000, 'VV', 72141103, []],
    ['9995-5-LE26', 'Mejoramiento de plaza y áreas verdes Población Esperanza (DEMO)',
        'Obra FICTICIA ya adjudicada: mejoramiento de plaza con juegos inclusivos y pavimentos.', -40, 63000000, 'CM', 72101500,
        ['CodigoEstado' => 8, 'Estado' => 'Adjudicada']],
    ['9996-2-LE26', 'Servicio de aseo de dependencias municipales (DEMO)',
        'Servicio FICTICIO fuera del rubro de la constructora: sirve para ver cómo la afinidad lo deja abajo.', 10, 35000000, 'VV', 76111500, []],
];
$ids = [];
$db->beginTransaction();
foreach ($licitaciones as [$codigo, $nombre, $desc, $dias, $monto, $org, $unspsc, $extra]) {
    $detalle = array_replace_recursive([
        'CodigoExterno' => $codigo, 'Nombre' => $nombre, 'CodigoEstado' => 5, 'Estado' => 'Publicada', 'Descripcion' => $desc,
        'Tipo' => substr($codigo, -4, 2), 'Moneda' => 'CLP', 'MontoEstimado' => $monto, 'VisibilidadMonto' => 1,
        'Comprador' => $organismos[$org],
        'Fechas' => ['FechaPublicacion' => $fecha(min($dias, 0) - 10, '09:00:00'), 'FechaCierre' => $fecha($dias)],
        'Items' => $item($unspsc, $obra, $unspsc === 76111500 ? 'Servicios de limpieza' : 'Obras de construcción', $desc),
    ], $extra);
    guardarRegistro(registroDesdeApi($detalle), 'api', date('Y-m-d H:i:s'));
    $ids[$codigo] = (int) $db->query('SELECT id FROM licitaciones WHERE codigo_externo = ' . $db->quote($codigo))->fetchColumn();
}
$db->commit();
$db->exec("UPDATE licitaciones SET monto_adjudicado_clp = monto_estimado, fecha_adjudicacion = fecha_cierre + INTERVAL 15 DAY
    WHERE codigo_estado = 8 AND codigo_externo LIKE '999%'");

// Afinidad (bandeja de Oportunidades) para todas las cuentas.
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/calcular_afinidad.php') . ' 2>&1', $salidaAfinidad, $codAfinidad);

// ---------------------------------------------------------------- Contexto de empresa (ficticio) para la propuesta
$avisos = [];
try {
    require_once __DIR__ . '/../config/contexto_empresa.php';
    if (contextoEmpresaDisponible()) {
        $datosContexto = require __DIR__ . '/datos/demo_contexto_ficticio.php';
        foreach ($datosContexto as $fila) {
            guardarEntradaContexto($quillay, $fila + ['es_demo' => 1, 'lote_demo' => LOTE_DEMO_FICTICIO], ['usuario_id' => null, 'origen' => 'sistema']);
        }
    } else {
        $avisos[] = 'Contexto de empresa omitido: falta la migración 049.';
    }
} catch (Throwable $e) {
    $avisos[] = 'Contexto de empresa: ' . $e->getMessage();
}

// ---------------------------------------------------------------- Carpeta de oferta de la demo de pavimentación
$autor = autorUsuario($admin['id']);
$pav = $ids['9991-12-LE26'];
completarOferta($quillay, $pav, [
    'resumen' => 'Pavimentación en hormigón de 820 m de calzada con veredas, soleras y aguas lluvias. Plazo 120 días. Bases FICTICIAS de demostración.',
    'recomendacion' => 'postular',
    'recomendacion_motivo' => 'Calza con la experiencia en obras viales y la maquinaria propia; plazo y monto dentro de la capacidad.',
    'monto_oferta' => 178500000,
    'garantia_seriedad_monto' => 1850000,
    'garantia_seriedad_vence' => date('Y-m-d', strtotime('+100 days')),
    'requisitos' => [
        ['titulo' => 'Boleta de garantía de seriedad de la oferta', 'tipo' => 'garantia', 'excluyente' => 1, 'estado' => 'pendiente',
            'fuente_archivo' => 'Bases administrativas (demo).pdf', 'fuente_pagina' => '7', 'fuente_cita' => 'Garantía de seriedad por $1.850.000, vigencia mínima 90 días.'],
        ['titulo' => 'Certificado F30 de antecedentes laborales', 'tipo' => 'administrativo', 'excluyente' => 1, 'estado' => 'listo',
            'fuente_archivo' => 'Bases administrativas (demo).pdf', 'fuente_pagina' => '5'],
        ['titulo' => 'Experiencia en al menos 3 obras de pavimentación', 'tipo' => 'tecnico', 'excluyente' => 0, 'estado' => 'pendiente',
            'fuente_archivo' => 'Bases técnicas (demo).pdf', 'fuente_pagina' => '3'],
        ['titulo' => 'Presupuesto detallado por partidas (formato del mandante)', 'tipo' => 'economico', 'excluyente' => 1, 'estado' => 'pendiente',
            'fuente_archivo' => 'Formulario económico (demo).xlsx'],
    ],
    'criterios' => [
        ['titulo' => 'Oferta económica', 'ponderacion' => 50, 'autoevaluacion' => 70],
        ['titulo' => 'Experiencia del oferente', 'ponderacion' => 30, 'autoevaluacion' => 85],
        ['titulo' => 'Plazo de ejecución', 'ponderacion' => 15, 'autoevaluacion' => 80],
        ['titulo' => 'Cumplimiento de requisitos formales', 'ponderacion' => 5, 'autoevaluacion' => 100],
    ],
    'fechas' => [
        ['titulo' => 'Visita a terreno obligatoria', 'tipo' => 'visita', 'fecha' => date('Y-m-d 10:00:00', strtotime('+3 days'))],
        ['titulo' => 'Cierre de preguntas en el foro', 'tipo' => 'preguntas', 'fecha' => date('Y-m-d 18:00:00', strtotime('+5 days'))],
        ['titulo' => 'Cierre de ofertas', 'tipo' => 'cierre', 'fecha' => date('Y-m-d 15:00:00', strtotime('+12 days'))],
    ],
    'riesgos' => [
        ['titulo' => 'Napa freática alta en el tramo final', 'tipo' => 'medio', 'detalle' => 'Puede exigir drenaje adicional; consultar en el foro.'],
        ['titulo' => 'Plazo ajustado en temporada de lluvias', 'tipo' => 'bajo'],
    ],
    'crear_tareas' => true,
], $autor);

// ---------------------------------------------------------------- Pipeline de Seguimiento
$avisoBorrador = null;
foreach ([
    ['9991-15-LP26', 'interesa'], ['9993-8-LE26', 'interesa'], ['9991-12-LE26', 'preparando'],
    ['9995-5-LE26', 'postulada'],
] as [$codigo, $etapa]) {
    try {
        $r = cambiarEstadoLicitacion($quillay, $ids[$codigo], $etapa, $autor, true);
        if ($codigo === '9991-12-LE26' && empty($r['borrador_comercial'])) {
            $avisoBorrador = 'La propuesta comercial no se generó (¿falta la migración 049/052?).';
        }
    } catch (Throwable $e) {
        $avisos[] = "$codigo → $etapa: " . $e->getMessage();
    }
}
try {
    cambiarEstadoLicitacion($quillay, $ids['9995-5-LE26'], 'perdida', $autor, true);
} catch (Throwable $e) {
    $avisos[] = '9995-5-LE26 → perdida: ' . $e->getMessage();
}
guardarDecision($quillay, $ids['9991-12-LE26'], $admin['id'], ['responsable_id' => $admin['id'], 'nota' => 'Demo: revisar garantía y visita a terreno.']);
guardarDecision($quillay, $ids['9991-15-LP26'], $admin['id'], ['responsable_id' => $miembro['id']]);
guardarDecision($quillay, $ids['9996-2-LE26'], $admin['id'], ['relevancia' => 'no_relevante', 'motivo' => 'fuera_rubro', 'seguimiento' => 'descartada']);
if ($avisoBorrador) {
    $avisos[] = $avisoBorrador;
}

foreach ([
    ['Coordinar visita a terreno de calle Los Aromos', 2, $admin['id'], $pav],
    ['Pedir cotización de hormigón H-30 a dos proveedores', 4, $miembro['id'], $pav],
    ['Revisar bases de la ciclovía tramo norte', 7, $miembro['id'], $ids['9994-3-LR26']],
] as [$titulo, $dias, $responsable, $licId]) {
    try {
        crearTarea($quillay, ['titulo' => $titulo, 'fecha' => date('Y-m-d', strtotime("+$dias days")), 'responsable_id' => $responsable,
            'licitacion_id' => $licId], $autor);
    } catch (Throwable $e) {
        $avisos[] = "Tarea «$titulo»: " . $e->getMessage();
    }
}

// ---------------------------------------------------------------- Resumen
echo "Demo FICTICIA sembrada en la base «{$base}».\n\n";
echo "Cuentas y usuarios (contraseña de todos: $clave):\n";
echo "  · Constructora Quillay Andino SpA (ficticia), ofertante\n";
echo "      demo.admin@quillay-andino.test    (admin)\n";
echo "      demo.miembro@quillay-andino.test  (miembro, solo lectura en WhatsApp)\n";
echo "  · Municipalidad Ficticia de Valle Verde, demandante\n";
echo "      demo.mandante@valle-verde.test    (admin)\n\n";
echo 'Licitaciones de ejemplo: ' . implode(', ', array_keys($ids)) . "\n";
echo "Demo principal: panel/oferta.php?codigo=9991-12-LE26 (pavimentación, en «Preparando oferta», con carpeta y propuesta).\n";
if ($codAfinidad !== 0) {
    $avisos[] = 'calcular_afinidad.php terminó con código ' . $codAfinidad . ': ' . implode(' | ', array_slice($salidaAfinidad, -3));
}
if ($avisos) {
    echo "\nAvisos:\n  - " . implode("\n  - ", $avisos) . "\n";
}
