<?php
/**
 * DATOS FICTICIOS DE DEMOSTRACIÓN — contexto de empresa para la cuenta demo 2.
 *
 * «Constructora Quillay Andino SpA» NO EXISTE: es una constructora chilena inventada para mostrar el borrador de
 * propuesta comercial. Antes de fijar el nombre se buscó en la web (19-12-2026) y no apareció ninguna constructora con
 * ese nombre ni uno casi idéntico. Ninguna obra, cifra ni certificación de este archivo es real; los mandantes se
 * describen por tipo y región (sin nombrar organismos concretos) para no atribuir hechos a entidades reales.
 *
 * Todo se carga con es_demo = 1 y lote_demo = LOTE_DEMO_FICTICIO, y la fuente de cada fila dice «Perfil ficticio de
 * demostración». Para borrarlo: php bin/demo_contexto_empresa.php --borrar (o el DELETE del informe del incremento 8).
 * Para reemplazarlo por la empresa real: borrar el lote y cargar las filas reales (panel → Configuración → Contexto de
 * la empresa, o un archivo con este mismo formato) con su fuente verdadera. El programa no cambia: el perfil es DATO.
 *
 * Diseñado para calzar, de forma creíble y sin exagerar, con lo que sigue la cuenta: conservación de infraestructura
 * municipal y educacional, mantención hospitalaria, empalmes y alumbrado público, agua potable rural y sedes comunitarias.
 */

const LOTE_DEMO_FICTICIO = 'demo-ficticia-quillay-2026-12';
const NOMBRE_EMPRESA_FICTICIA = 'Constructora Quillay Andino SpA';

$f = ['fuente_titulo' => 'Perfil ficticio de demostración (Licitadorapp) — no es información de una empresa real'];

return [
    // ------------------------------------------------------------------ HISTORIA
    ['seccion' => 'historia', 'anio' => 2004, 'orden' => 1, 'titulo' => 'Fundada en 2004 en Concepción',
        'detalle' => 'Nace como contratista de conservación de edificios públicos en el Biobío y crece hacia obra civil, instalaciones eléctricas y obras sanitarias para mandantes públicos.',
        'etiquetas' => ['conservación', 'mantención', 'infraestructura pública']] + $f,
    ['seccion' => 'historia', 'anio' => 2025, 'orden' => 2, 'titulo' => 'Constructora mediana especializada en el Estado',
        'detalle' => 'Más del 80 % de sus contratos son con municipalidades, servicios de salud y el MOP; trabaja por licitación pública en Mercado Público.',
        'etiquetas' => ['mandante público', 'licitación pública']] + $f,

    // ------------------------------------------------------------------ HITOS
    ['seccion' => 'hito', 'anio' => 2009, 'titulo' => 'Inscripción en registros de contratistas del Estado (obras civiles y obras hidráulicas)', 'etiquetas' => ['registro de contratistas']] + $f,
    ['seccion' => 'hito', 'anio' => 2010, 'titulo' => 'Conservación de 9 establecimientos educacionales tras el terremoto del 27F', 'etiquetas' => ['conservación', 'establecimientos educacionales', 'reconstrucción']] + $f,
    ['seccion' => 'hito', 'anio' => 2014, 'titulo' => 'Abre oficina en Santiago para contratos de mantención de recintos de salud', 'etiquetas' => ['mantención hospitalaria']] + $f,
    ['seccion' => 'hito', 'anio' => 2017, 'titulo' => 'Crea la línea de instalaciones eléctricas y alumbrado público', 'etiquetas' => ['alumbrado público', 'instalaciones eléctricas', 'empalmes']] + $f,
    ['seccion' => 'hito', 'anio' => 2019, 'titulo' => 'Abre oficina en Iquique para la zona norte', 'etiquetas' => ['Tarapacá']] + $f,
    ['seccion' => 'hito', 'anio' => 2020, 'titulo' => 'Migra de OHSAS 18001 a ISO 45001 y certifica trinorma', 'etiquetas' => ['ISO 45001', 'OHSAS 18001', 'trinorma']] + $f,
    ['seccion' => 'hito', 'anio' => 2022, 'titulo' => 'Primer contrato de mejoramiento de un Servicio Sanitario Rural (SSR)', 'etiquetas' => ['servicio sanitario rural', 'agua potable rural']] + $f,

    // ------------------------------------------------------------------ LÍNEAS DE NEGOCIO
    ['seccion' => 'linea_negocio', 'orden' => 1, 'titulo' => 'Conservación y mantención de infraestructura pública',
        'detalle' => 'Edificios educacionales, recintos de salud, sedes comunitarias y edificios municipales: cubiertas, terminaciones, instalaciones sanitarias y eléctricas.',
        'etiquetas' => ['conservación', 'mantención', 'reparación', 'mejoramiento', 'planta física', 'terminaciones', 'infraestructura']] + $f,
    ['seccion' => 'linea_negocio', 'orden' => 2, 'titulo' => 'Obra civil y urbanización',
        'detalle' => 'Pavimentos, aceras, costaneras y espacios públicos, muros de contención, mobiliario urbano y bolardos.',
        'etiquetas' => ['obra civil', 'obras civiles', 'pavimentos', 'aceras', 'costanera', 'bolardos', 'mobiliario urbano', 'urbanización']] + $f,
    ['seccion' => 'linea_negocio', 'orden' => 3, 'titulo' => 'Instalaciones eléctricas y alumbrado público',
        'detalle' => 'Empalmes, alumbrado público LED, iluminación de espacios públicos y normalización eléctrica de edificios.',
        'etiquetas' => ['empalmes', 'empalmes eléctricos', 'luminarias', 'alumbrado público', 'iluminación', 'instalaciones eléctricas', 'postes']] + $f,
    ['seccion' => 'linea_negocio', 'orden' => 4, 'titulo' => 'Obras sanitarias y agua potable rural',
        'detalle' => 'Mejoramiento y ampliación de Servicios Sanitarios Rurales (SSR/APR), redes de agua potable y alcantarillado.',
        'etiquetas' => ['servicio sanitario rural', 'agua potable', 'alcantarillado', 'SSR', 'APR']] + $f,

    // ------------------------------------------------------------------ OBRAS DE REFERENCIA (mandantes por tipo y región)
    ['seccion' => 'obra', 'anio' => 2022, 'orden' => 1, 'titulo' => 'Empalmes eléctricos e iluminación peatonal de costanera',
        'entidad' => 'Mandante: municipalidad, Región del Biobío',
        'detalle' => 'Construcción de 6 empalmes eléctricos, 32 luminarias LED peatonales en 16 postes y reposición de aceras en 600 m de costanera. Monto: $96 millones. Plazo: 120 días.',
        'etiquetas' => ['empalmes', 'empalmes eléctricos', 'luminarias', 'iluminación', 'costanera', 'postes', 'aceras', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2024, 'orden' => 2, 'titulo' => 'Mantención de bolardos y mobiliario urbano en bulevar',
        'entidad' => 'Mandante: municipalidad, Región del Biobío',
        'detalle' => 'Reparación y reposición de 140 bolardos, escaños y basureros; pintura antivandálica. Monto: $58 millones. Plazo: 90 días.',
        'etiquetas' => ['bolardos', 'mantención', 'mobiliario urbano', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2023, 'orden' => 3, 'titulo' => 'Recambio de alumbrado público a LED y normalización de empalmes',
        'entidad' => 'Mandante: municipalidad, Región de Ñuble',
        'detalle' => 'Recambio de 1.150 luminarias de sodio por LED, normalización de 38 empalmes y certificación de la instalación. Monto: $412 millones. Plazo: 8 meses.',
        'etiquetas' => ['alumbrado público', 'luminarias', 'empalmes', 'iluminación', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2023, 'orden' => 4, 'titulo' => 'Contrato de mantención, reparación y mejoramiento de planta física hospitalaria (24 meses)',
        'entidad' => 'Mandante: servicio de salud, Región Metropolitana',
        'detalle' => 'Mantención correctiva y preventiva de la planta física, obras menores de conservación y habilitaciones con el hospital funcionando. Monto: $540 millones.',
        'etiquetas' => ['mantención', 'reparación', 'mejoramiento', 'planta física', 'hospital', 'obras menores', 'conservación', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2021, 'orden' => 5, 'titulo' => 'Conservación integral de liceo municipal',
        'entidad' => 'Mandante: municipalidad, Región de O\'Higgins',
        'detalle' => 'Cambio de cubierta, terminaciones, instalaciones sanitarias y eléctricas, accesibilidad universal. Monto: $287 millones. Plazo: 7 meses, con clases en curso.',
        'etiquetas' => ['conservación', 'liceo', 'establecimientos educacionales', 'terminaciones', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2023, 'orden' => 6, 'titulo' => 'Mejoramiento de Servicio Sanitario Rural',
        'entidad' => 'Mandante: dirección de obras hidráulicas, Región de Los Lagos',
        'detalle' => 'Estanque de 100 m³, sondaje, caseta de cloración y 6,2 km de red de distribución. Monto: $735 millones. Plazo: 14 meses.',
        'etiquetas' => ['servicio sanitario rural', 'SSR', 'agua potable', 'mejoramiento', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2020, 'orden' => 7, 'titulo' => 'Construcción y reparación de sedes comunitarias',
        'entidad' => 'Mandante: municipalidad, Región del Biobío',
        'detalle' => 'Tres sedes nuevas y reparación de cinco existentes, incluido el suministro de materiales. Monto: $310 millones.',
        'etiquetas' => ['sedes comunitarias', 'construcción', 'reparación', 'implementación', 'mandante público']] + $f,
    ['seccion' => 'obra', 'anio' => 2024, 'orden' => 8, 'titulo' => 'Conservación de infraestructura en establecimientos de educación y salud municipal',
        'entidad' => 'Mandante: corporación municipal, Región de Tarapacá',
        'detalle' => 'Recuperación de terminaciones, techumbres e instalaciones en 5 recintos. Monto: $185 millones.',
        'etiquetas' => ['conservación', 'recuperación', 'terminaciones', 'infraestructura', 'mandante público']] + $f,

    // ------------------------------------------------------------------ CERTIFICACIONES
    ['seccion' => 'certificacion', 'orden' => 1, 'anio' => 2012, 'titulo' => 'ISO 9001:2015 — Gestión de la calidad', 'detalle' => 'Certificada desde 2012; recertificada en 2024.',
        'etiquetas' => ['ISO 9001', 'calidad']] + $f,
    ['seccion' => 'certificacion', 'orden' => 2, 'anio' => 2016, 'titulo' => 'ISO 14001:2015 — Gestión ambiental', 'detalle' => 'Certificada desde 2016; incluye gestión de residuos de obra.',
        'etiquetas' => ['ISO 14001', 'medio ambiente']] + $f,
    ['seccion' => 'certificacion', 'orden' => 3, 'anio' => 2020, 'titulo' => 'ISO 45001:2018 — Seguridad y salud en el trabajo', 'detalle' => 'Migrada en 2020 desde OHSAS 18001:2007 (certificada desde 2013).',
        'etiquetas' => ['ISO 45001', 'OHSAS 18001', 'seguridad']] + $f,
    ['seccion' => 'certificacion', 'orden' => 4, 'titulo' => 'Registro de contratistas del MOP: obras civiles y obras hidráulicas',
        'etiquetas' => ['registro de contratistas', 'MOP', 'obras civiles', 'obras hidráulicas']] + $f,
    ['seccion' => 'certificacion', 'orden' => 5, 'titulo' => 'Instaladores eléctricos autorizados SEC (clase A) en el equipo',
        'detalle' => 'Cuatro instaladores clase A en planta; tramitan y certifican empalmes ante la distribuidora.',
        'etiquetas' => ['SEC', 'instalaciones eléctricas', 'empalmes']] + $f,

    // ------------------------------------------------------------------ COBERTURA
    ['seccion' => 'cobertura', 'orden' => 1, 'titulo' => 'Casa matriz en Concepción; oficinas en Santiago e Iquique', 'etiquetas' => ['Biobío', 'Metropolitana', 'Tarapacá']] + $f,
    ['seccion' => 'cobertura', 'orden' => 2, 'titulo' => 'Obras ejecutadas en 7 regiones: Tarapacá, Coquimbo, Metropolitana, O\'Higgins, Ñuble, Biobío y Los Lagos',
        'etiquetas' => ['Tarapacá', 'Coquimbo', 'Metropolitana', 'O\'Higgins', 'Ñuble', 'Biobío', 'Los Lagos']] + $f,

    // ------------------------------------------------------------------ TAMAÑO Y CAPACIDAD
    ['seccion' => 'tamano', 'orden' => 1, 'anio' => 2025, 'titulo' => '320 trabajadores en promedio (85 profesionales y técnicos)'] + $f,
    ['seccion' => 'tamano', 'orden' => 2, 'anio' => 2025, 'titulo' => 'Ventas 2025: $21.400 millones; patrimonio: $6.800 millones'] + $f,
    ['seccion' => 'tamano', 'orden' => 3, 'titulo' => 'Capacidad para hasta 12 obras simultáneas; línea de boletas de garantía por $3.500 millones'] + $f,
    ['seccion' => 'tamano', 'orden' => 4, 'titulo' => 'Equipos propios: 2 camiones grúa con canastillo, 2 retroexcavadoras y 14 vehículos de faena',
        'etiquetas' => ['camión grúa', 'alumbrado público']] + $f,

    // ------------------------------------------------------------------ EXPERIENCIA POR TIPO DE OBRA
    ['seccion' => 'experiencia', 'orden' => 1, 'titulo' => 'Alumbrado público y empalmes: más de 3.000 luminarias instaladas y 70 empalmes desde 2017',
        'etiquetas' => ['alumbrado público', 'luminarias', 'empalmes', 'iluminación', 'postes']] + $f,
    ['seccion' => 'experiencia', 'orden' => 2, 'titulo' => 'Conservación de establecimientos educacionales: 14 contratos desde 2010',
        'etiquetas' => ['conservación', 'liceo', 'establecimientos educacionales', 'terminaciones']] + $f,
    ['seccion' => 'experiencia', 'orden' => 3, 'titulo' => 'Mantención de recintos de salud: contratos marco con 3 servicios de salud',
        'etiquetas' => ['mantención', 'hospital', 'planta física', 'obras menores', 'conservación']] + $f,
    ['seccion' => 'experiencia', 'orden' => 4, 'titulo' => 'Espacio público: aceras, costaneras, bolardos y mobiliario urbano en 11 contratos municipales',
        'etiquetas' => ['aceras', 'costanera', 'bolardos', 'mobiliario urbano', 'espacio público']] + $f,
    ['seccion' => 'experiencia', 'orden' => 5, 'titulo' => 'Agua potable rural: 4 sistemas SSR mejorados o ampliados',
        'etiquetas' => ['servicio sanitario rural', 'SSR', 'agua potable']] + $f,

    // ------------------------------------------------------------------ RECONOCIMIENTOS
    ['seccion' => 'reconocimiento', 'orden' => 1, 'anio' => 2025, 'titulo' => 'Tasa de accidentabilidad 1,8 % en 2025 y cero accidentes graves en 3 años', 'etiquetas' => ['seguridad']] + $f,
    ['seccion' => 'reconocimiento', 'orden' => 2, 'anio' => 2024, 'titulo' => 'Evaluación de desempeño «muy bueno» del mandante en el contrato hospitalario 2023–2024', 'etiquetas' => ['calidad', 'mantención']] + $f,
];
