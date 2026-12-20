<?php
/**
 * Catálogo oficial de la división político-administrativa de Chile: 16 regiones, 56 provincias y 346 comunas con sus
 * Códigos Únicos Territoriales (CUT, SUBDERE/INE, vigente desde la creación de la Región de Ñuble, Ley 21.033 de 2018).
 * Archivo de datos local: no se consulta internet en tiempo de ejecución. Generado el 2026-12-20 (fuente base: tabla CUT
 * publicada como bdcut-cl, con los códigos 16xxx de Ñuble corregidos a los oficiales).
 *
 * regiones:   cut => romano, nombre oficial, corto (para listas), orden de norte a sur, capital (CUT de comuna),
 *             homonima (comuna que da nombre a la región: Santiago, Valparaíso…; null si no hay), alias aceptados.
 * comunas:    cut => nombre oficial, provincia, región y variantes con que aparecen en ChileCompra u otras fuentes.
 * Las funciones están en geo_chile.php.
 */

return array (
  'regiones' => 
  array (
    15 => 
    array (
      'cut' => '15',
      'romano' => 'XV',
      'nombre' => 'Región de Arica y Parinacota',
      'corto' => 'Arica y Parinacota',
      'orden' => 1,
      'capital' => '15101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Arica',
        1 => 'Arica y Parinacota',
        2 => 'AyP',
        3 => 'XV',
      ),
    ),
    '01' => 
    array (
      'cut' => '01',
      'romano' => 'I',
      'nombre' => 'Región de Tarapacá',
      'corto' => 'Tarapacá',
      'orden' => 2,
      'capital' => '01101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Tarapacá',
        1 => 'I',
      ),
    ),
    '02' => 
    array (
      'cut' => '02',
      'romano' => 'II',
      'nombre' => 'Región de Antofagasta',
      'corto' => 'Antofagasta',
      'orden' => 3,
      'capital' => '02101',
      'homonima' => '02101',
      'alias' => 
      array (
        0 => 'Antofagasta',
        1 => 'II',
      ),
    ),
    '03' => 
    array (
      'cut' => '03',
      'romano' => 'III',
      'nombre' => 'Región de Atacama',
      'corto' => 'Atacama',
      'orden' => 4,
      'capital' => '03101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Atacama',
        1 => 'III',
      ),
    ),
    '04' => 
    array (
      'cut' => '04',
      'romano' => 'IV',
      'nombre' => 'Región de Coquimbo',
      'corto' => 'Coquimbo',
      'orden' => 5,
      'capital' => '04101',
      'homonima' => '04102',
      'alias' => 
      array (
        0 => 'Coquimbo',
        1 => 'IV',
      ),
    ),
    '05' => 
    array (
      'cut' => '05',
      'romano' => 'V',
      'nombre' => 'Región de Valparaíso',
      'corto' => 'Valparaíso',
      'orden' => 6,
      'capital' => '05101',
      'homonima' => '05101',
      'alias' => 
      array (
        0 => 'Valparaíso',
        1 => 'V',
      ),
    ),
    13 => 
    array (
      'cut' => '13',
      'romano' => 'RM',
      'nombre' => 'Región Metropolitana de Santiago',
      'corto' => 'Metropolitana de Santiago',
      'orden' => 7,
      'capital' => '13101',
      'homonima' => '13101',
      'alias' => 
      array (
        0 => 'Metropolitana',
        1 => 'Región Metropolitana',
        2 => 'Metropolitana de Santiago',
        3 => 'RM',
        4 => 'R.M.',
        5 => 'R M',
        6 => 'Santiago',
        7 => 'Gran Santiago',
        8 => 'Stgo',
        9 => 'XIII',
      ),
    ),
    '06' => 
    array (
      'cut' => '06',
      'romano' => 'VI',
      'nombre' => 'Región del Libertador General Bernardo O\'Higgins',
      'corto' => 'O\'Higgins',
      'orden' => 8,
      'capital' => '06101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'O\'Higgins',
        1 => 'Libertador General Bernardo O\'Higgins',
        2 => 'Libertador Bernardo O\'Higgins',
        3 => 'Libertador Gral. Bernardo O\'Higgins',
        4 => 'VI',
      ),
    ),
    '07' => 
    array (
      'cut' => '07',
      'romano' => 'VII',
      'nombre' => 'Región del Maule',
      'corto' => 'Maule',
      'orden' => 9,
      'capital' => '07101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Maule',
        1 => 'VII',
      ),
    ),
    16 => 
    array (
      'cut' => '16',
      'romano' => 'XVI',
      'nombre' => 'Región de Ñuble',
      'corto' => 'Ñuble',
      'orden' => 10,
      'capital' => '16101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Ñuble',
        1 => 'XVI',
      ),
    ),
    '08' => 
    array (
      'cut' => '08',
      'romano' => 'VIII',
      'nombre' => 'Región del Biobío',
      'corto' => 'Biobío',
      'orden' => 11,
      'capital' => '08101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Biobío',
        1 => 'Bío Bío',
        2 => 'Bio-Bío',
        3 => 'Bío-Bío',
        4 => 'VIII',
      ),
    ),
    '09' => 
    array (
      'cut' => '09',
      'romano' => 'IX',
      'nombre' => 'Región de La Araucanía',
      'corto' => 'La Araucanía',
      'orden' => 12,
      'capital' => '09101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Araucanía',
        1 => 'La Araucanía',
        2 => 'IX',
      ),
    ),
    14 => 
    array (
      'cut' => '14',
      'romano' => 'XIV',
      'nombre' => 'Región de Los Ríos',
      'corto' => 'Los Ríos',
      'orden' => 13,
      'capital' => '14101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Los Ríos',
        1 => 'XIV',
      ),
    ),
    10 => 
    array (
      'cut' => '10',
      'romano' => 'X',
      'nombre' => 'Región de Los Lagos',
      'corto' => 'Los Lagos',
      'orden' => 14,
      'capital' => '10101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Los Lagos',
        1 => 'X',
      ),
    ),
    11 => 
    array (
      'cut' => '11',
      'romano' => 'XI',
      'nombre' => 'Región de Aysén del General Carlos Ibáñez del Campo',
      'corto' => 'Aysén',
      'orden' => 15,
      'capital' => '11101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Aysén',
        1 => 'Aisén',
        2 => 'Aysén del General Carlos Ibáñez del Campo',
        3 => 'Aisén del Gral. Carlos Ibáñez del Campo',
        4 => 'XI',
      ),
    ),
    12 => 
    array (
      'cut' => '12',
      'romano' => 'XII',
      'nombre' => 'Región de Magallanes y de la Antártica Chilena',
      'corto' => 'Magallanes',
      'orden' => 16,
      'capital' => '12101',
      'homonima' => NULL,
      'alias' => 
      array (
        0 => 'Magallanes',
        1 => 'Magallanes y de la Antártica Chilena',
        2 => 'Magallanes y Antártica Chilena',
        3 => 'Magallanes y de la Antártica',
        4 => 'XII',
      ),
    ),
  ),
  'provincias' => 
  array (
    '011' => 
    array (
      'cut' => '011',
      'nombre' => 'Iquique',
      'region' => '01',
    ),
    '014' => 
    array (
      'cut' => '014',
      'nombre' => 'Tamarugal',
      'region' => '01',
    ),
    '021' => 
    array (
      'cut' => '021',
      'nombre' => 'Antofagasta',
      'region' => '02',
    ),
    '022' => 
    array (
      'cut' => '022',
      'nombre' => 'El Loa',
      'region' => '02',
    ),
    '023' => 
    array (
      'cut' => '023',
      'nombre' => 'Tocopilla',
      'region' => '02',
    ),
    '031' => 
    array (
      'cut' => '031',
      'nombre' => 'Copiapó',
      'region' => '03',
    ),
    '032' => 
    array (
      'cut' => '032',
      'nombre' => 'Chañaral',
      'region' => '03',
    ),
    '033' => 
    array (
      'cut' => '033',
      'nombre' => 'Huasco',
      'region' => '03',
    ),
    '041' => 
    array (
      'cut' => '041',
      'nombre' => 'Elqui',
      'region' => '04',
    ),
    '042' => 
    array (
      'cut' => '042',
      'nombre' => 'Choapa',
      'region' => '04',
    ),
    '043' => 
    array (
      'cut' => '043',
      'nombre' => 'Limarí',
      'region' => '04',
    ),
    '051' => 
    array (
      'cut' => '051',
      'nombre' => 'Valparaíso',
      'region' => '05',
    ),
    '052' => 
    array (
      'cut' => '052',
      'nombre' => 'Isla de Pascua',
      'region' => '05',
    ),
    '053' => 
    array (
      'cut' => '053',
      'nombre' => 'Los Andes',
      'region' => '05',
    ),
    '054' => 
    array (
      'cut' => '054',
      'nombre' => 'Petorca',
      'region' => '05',
    ),
    '055' => 
    array (
      'cut' => '055',
      'nombre' => 'Quillota',
      'region' => '05',
    ),
    '056' => 
    array (
      'cut' => '056',
      'nombre' => 'San Antonio',
      'region' => '05',
    ),
    '057' => 
    array (
      'cut' => '057',
      'nombre' => 'San Felipe de Aconcagua',
      'region' => '05',
    ),
    '058' => 
    array (
      'cut' => '058',
      'nombre' => 'Marga Marga',
      'region' => '05',
    ),
    '061' => 
    array (
      'cut' => '061',
      'nombre' => 'Cachapoal',
      'region' => '06',
    ),
    '062' => 
    array (
      'cut' => '062',
      'nombre' => 'Cardenal Caro',
      'region' => '06',
    ),
    '063' => 
    array (
      'cut' => '063',
      'nombre' => 'Colchagua',
      'region' => '06',
    ),
    '071' => 
    array (
      'cut' => '071',
      'nombre' => 'Talca',
      'region' => '07',
    ),
    '072' => 
    array (
      'cut' => '072',
      'nombre' => 'Cauquenes',
      'region' => '07',
    ),
    '073' => 
    array (
      'cut' => '073',
      'nombre' => 'Curicó',
      'region' => '07',
    ),
    '074' => 
    array (
      'cut' => '074',
      'nombre' => 'Linares',
      'region' => '07',
    ),
    '081' => 
    array (
      'cut' => '081',
      'nombre' => 'Concepción',
      'region' => '08',
    ),
    '082' => 
    array (
      'cut' => '082',
      'nombre' => 'Arauco',
      'region' => '08',
    ),
    '083' => 
    array (
      'cut' => '083',
      'nombre' => 'Biobío',
      'region' => '08',
    ),
    '091' => 
    array (
      'cut' => '091',
      'nombre' => 'Cautín',
      'region' => '09',
    ),
    '092' => 
    array (
      'cut' => '092',
      'nombre' => 'Malleco',
      'region' => '09',
    ),
    101 => 
    array (
      'cut' => '101',
      'nombre' => 'Llanquihue',
      'region' => '10',
    ),
    102 => 
    array (
      'cut' => '102',
      'nombre' => 'Chiloé',
      'region' => '10',
    ),
    103 => 
    array (
      'cut' => '103',
      'nombre' => 'Osorno',
      'region' => '10',
    ),
    104 => 
    array (
      'cut' => '104',
      'nombre' => 'Palena',
      'region' => '10',
    ),
    111 => 
    array (
      'cut' => '111',
      'nombre' => 'Coyhaique',
      'region' => '11',
    ),
    112 => 
    array (
      'cut' => '112',
      'nombre' => 'Aysén',
      'region' => '11',
    ),
    113 => 
    array (
      'cut' => '113',
      'nombre' => 'Capitán Prat',
      'region' => '11',
    ),
    114 => 
    array (
      'cut' => '114',
      'nombre' => 'General Carrera',
      'region' => '11',
    ),
    121 => 
    array (
      'cut' => '121',
      'nombre' => 'Magallanes',
      'region' => '12',
    ),
    122 => 
    array (
      'cut' => '122',
      'nombre' => 'Antártica Chilena',
      'region' => '12',
    ),
    123 => 
    array (
      'cut' => '123',
      'nombre' => 'Tierra del Fuego',
      'region' => '12',
    ),
    124 => 
    array (
      'cut' => '124',
      'nombre' => 'Última Esperanza',
      'region' => '12',
    ),
    131 => 
    array (
      'cut' => '131',
      'nombre' => 'Santiago',
      'region' => '13',
    ),
    132 => 
    array (
      'cut' => '132',
      'nombre' => 'Cordillera',
      'region' => '13',
    ),
    133 => 
    array (
      'cut' => '133',
      'nombre' => 'Chacabuco',
      'region' => '13',
    ),
    134 => 
    array (
      'cut' => '134',
      'nombre' => 'Maipo',
      'region' => '13',
    ),
    135 => 
    array (
      'cut' => '135',
      'nombre' => 'Melipilla',
      'region' => '13',
    ),
    136 => 
    array (
      'cut' => '136',
      'nombre' => 'Talagante',
      'region' => '13',
    ),
    141 => 
    array (
      'cut' => '141',
      'nombre' => 'Valdivia',
      'region' => '14',
    ),
    142 => 
    array (
      'cut' => '142',
      'nombre' => 'Ranco',
      'region' => '14',
    ),
    151 => 
    array (
      'cut' => '151',
      'nombre' => 'Arica',
      'region' => '15',
    ),
    152 => 
    array (
      'cut' => '152',
      'nombre' => 'Parinacota',
      'region' => '15',
    ),
    161 => 
    array (
      'cut' => '161',
      'nombre' => 'Diguillín',
      'region' => '16',
    ),
    162 => 
    array (
      'cut' => '162',
      'nombre' => 'Itata',
      'region' => '16',
    ),
    163 => 
    array (
      'cut' => '163',
      'nombre' => 'Punilla',
      'region' => '16',
    ),
  ),
  'comunas' => 
  array (
    '01101' => 
    array (
      'cut' => '01101',
      'nombre' => 'Iquique',
      'provincia' => '011',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01107' => 
    array (
      'cut' => '01107',
      'nombre' => 'Alto Hospicio',
      'provincia' => '011',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01401' => 
    array (
      'cut' => '01401',
      'nombre' => 'Pozo Almonte',
      'provincia' => '014',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01402' => 
    array (
      'cut' => '01402',
      'nombre' => 'Camiña',
      'provincia' => '014',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01403' => 
    array (
      'cut' => '01403',
      'nombre' => 'Colchane',
      'provincia' => '014',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01404' => 
    array (
      'cut' => '01404',
      'nombre' => 'Huara',
      'provincia' => '014',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '01405' => 
    array (
      'cut' => '01405',
      'nombre' => 'Pica',
      'provincia' => '014',
      'region' => '01',
      'variantes' => 
      array (
      ),
    ),
    '02101' => 
    array (
      'cut' => '02101',
      'nombre' => 'Antofagasta',
      'provincia' => '021',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02102' => 
    array (
      'cut' => '02102',
      'nombre' => 'Mejillones',
      'provincia' => '021',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02103' => 
    array (
      'cut' => '02103',
      'nombre' => 'Sierra Gorda',
      'provincia' => '021',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02104' => 
    array (
      'cut' => '02104',
      'nombre' => 'Taltal',
      'provincia' => '021',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02201' => 
    array (
      'cut' => '02201',
      'nombre' => 'Calama',
      'provincia' => '022',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02202' => 
    array (
      'cut' => '02202',
      'nombre' => 'Ollagüe',
      'provincia' => '022',
      'region' => '02',
      'variantes' => 
      array (
        0 => 'Ollague',
      ),
    ),
    '02203' => 
    array (
      'cut' => '02203',
      'nombre' => 'San Pedro de Atacama',
      'provincia' => '022',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02301' => 
    array (
      'cut' => '02301',
      'nombre' => 'Tocopilla',
      'provincia' => '023',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '02302' => 
    array (
      'cut' => '02302',
      'nombre' => 'María Elena',
      'provincia' => '023',
      'region' => '02',
      'variantes' => 
      array (
      ),
    ),
    '03101' => 
    array (
      'cut' => '03101',
      'nombre' => 'Copiapó',
      'provincia' => '031',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03102' => 
    array (
      'cut' => '03102',
      'nombre' => 'Caldera',
      'provincia' => '031',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03103' => 
    array (
      'cut' => '03103',
      'nombre' => 'Tierra Amarilla',
      'provincia' => '031',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03201' => 
    array (
      'cut' => '03201',
      'nombre' => 'Chañaral',
      'provincia' => '032',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03202' => 
    array (
      'cut' => '03202',
      'nombre' => 'Diego de Almagro',
      'provincia' => '032',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03301' => 
    array (
      'cut' => '03301',
      'nombre' => 'Vallenar',
      'provincia' => '033',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03302' => 
    array (
      'cut' => '03302',
      'nombre' => 'Alto del Carmen',
      'provincia' => '033',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03303' => 
    array (
      'cut' => '03303',
      'nombre' => 'Freirina',
      'provincia' => '033',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '03304' => 
    array (
      'cut' => '03304',
      'nombre' => 'Huasco',
      'provincia' => '033',
      'region' => '03',
      'variantes' => 
      array (
      ),
    ),
    '04101' => 
    array (
      'cut' => '04101',
      'nombre' => 'La Serena',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04102' => 
    array (
      'cut' => '04102',
      'nombre' => 'Coquimbo',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04103' => 
    array (
      'cut' => '04103',
      'nombre' => 'Andacollo',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04104' => 
    array (
      'cut' => '04104',
      'nombre' => 'La Higuera',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04105' => 
    array (
      'cut' => '04105',
      'nombre' => 'Paihuano',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
        0 => 'Paiguano',
      ),
    ),
    '04106' => 
    array (
      'cut' => '04106',
      'nombre' => 'Vicuña',
      'provincia' => '041',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04201' => 
    array (
      'cut' => '04201',
      'nombre' => 'Illapel',
      'provincia' => '042',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04202' => 
    array (
      'cut' => '04202',
      'nombre' => 'Canela',
      'provincia' => '042',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04203' => 
    array (
      'cut' => '04203',
      'nombre' => 'Los Vilos',
      'provincia' => '042',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04204' => 
    array (
      'cut' => '04204',
      'nombre' => 'Salamanca',
      'provincia' => '042',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04301' => 
    array (
      'cut' => '04301',
      'nombre' => 'Ovalle',
      'provincia' => '043',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04302' => 
    array (
      'cut' => '04302',
      'nombre' => 'Combarbalá',
      'provincia' => '043',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04303' => 
    array (
      'cut' => '04303',
      'nombre' => 'Monte Patria',
      'provincia' => '043',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04304' => 
    array (
      'cut' => '04304',
      'nombre' => 'Punitaqui',
      'provincia' => '043',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '04305' => 
    array (
      'cut' => '04305',
      'nombre' => 'Río Hurtado',
      'provincia' => '043',
      'region' => '04',
      'variantes' => 
      array (
      ),
    ),
    '05101' => 
    array (
      'cut' => '05101',
      'nombre' => 'Valparaíso',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05102' => 
    array (
      'cut' => '05102',
      'nombre' => 'Casablanca',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05103' => 
    array (
      'cut' => '05103',
      'nombre' => 'Concón',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
        0 => 'Con Con',
      ),
    ),
    '05104' => 
    array (
      'cut' => '05104',
      'nombre' => 'Juan Fernández',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
        0 => 'Archipiélago Juan Fernández',
      ),
    ),
    '05105' => 
    array (
      'cut' => '05105',
      'nombre' => 'Puchuncaví',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05107' => 
    array (
      'cut' => '05107',
      'nombre' => 'Quintero',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05109' => 
    array (
      'cut' => '05109',
      'nombre' => 'Viña del Mar',
      'provincia' => '051',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05201' => 
    array (
      'cut' => '05201',
      'nombre' => 'Isla de Pascua',
      'provincia' => '052',
      'region' => '05',
      'variantes' => 
      array (
        0 => 'Rapa Nui',
      ),
    ),
    '05301' => 
    array (
      'cut' => '05301',
      'nombre' => 'Los Andes',
      'provincia' => '053',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05302' => 
    array (
      'cut' => '05302',
      'nombre' => 'Calle Larga',
      'provincia' => '053',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05303' => 
    array (
      'cut' => '05303',
      'nombre' => 'Rinconada',
      'provincia' => '053',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05304' => 
    array (
      'cut' => '05304',
      'nombre' => 'San Esteban',
      'provincia' => '053',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05401' => 
    array (
      'cut' => '05401',
      'nombre' => 'La Ligua',
      'provincia' => '054',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05402' => 
    array (
      'cut' => '05402',
      'nombre' => 'Cabildo',
      'provincia' => '054',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05403' => 
    array (
      'cut' => '05403',
      'nombre' => 'Papudo',
      'provincia' => '054',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05404' => 
    array (
      'cut' => '05404',
      'nombre' => 'Petorca',
      'provincia' => '054',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05405' => 
    array (
      'cut' => '05405',
      'nombre' => 'Zapallar',
      'provincia' => '054',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05501' => 
    array (
      'cut' => '05501',
      'nombre' => 'Quillota',
      'provincia' => '055',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05502' => 
    array (
      'cut' => '05502',
      'nombre' => 'La Calera',
      'provincia' => '055',
      'region' => '05',
      'variantes' => 
      array (
        0 => 'Calera',
      ),
    ),
    '05503' => 
    array (
      'cut' => '05503',
      'nombre' => 'Hijuelas',
      'provincia' => '055',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05504' => 
    array (
      'cut' => '05504',
      'nombre' => 'La Cruz',
      'provincia' => '055',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05506' => 
    array (
      'cut' => '05506',
      'nombre' => 'Nogales',
      'provincia' => '055',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05601' => 
    array (
      'cut' => '05601',
      'nombre' => 'San Antonio',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05602' => 
    array (
      'cut' => '05602',
      'nombre' => 'Algarrobo',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05603' => 
    array (
      'cut' => '05603',
      'nombre' => 'Cartagena',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05604' => 
    array (
      'cut' => '05604',
      'nombre' => 'El Quisco',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05605' => 
    array (
      'cut' => '05605',
      'nombre' => 'El Tabo',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05606' => 
    array (
      'cut' => '05606',
      'nombre' => 'Santo Domingo',
      'provincia' => '056',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05701' => 
    array (
      'cut' => '05701',
      'nombre' => 'San Felipe',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05702' => 
    array (
      'cut' => '05702',
      'nombre' => 'Catemu',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05703' => 
    array (
      'cut' => '05703',
      'nombre' => 'Llaillay',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
        0 => 'Llay Llay',
        1 => 'Llay-Llay',
      ),
    ),
    '05704' => 
    array (
      'cut' => '05704',
      'nombre' => 'Panquehue',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05705' => 
    array (
      'cut' => '05705',
      'nombre' => 'Putaendo',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05706' => 
    array (
      'cut' => '05706',
      'nombre' => 'Santa María',
      'provincia' => '057',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05801' => 
    array (
      'cut' => '05801',
      'nombre' => 'Quilpué',
      'provincia' => '058',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05802' => 
    array (
      'cut' => '05802',
      'nombre' => 'Limache',
      'provincia' => '058',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05803' => 
    array (
      'cut' => '05803',
      'nombre' => 'Olmué',
      'provincia' => '058',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '05804' => 
    array (
      'cut' => '05804',
      'nombre' => 'Villa Alemana',
      'provincia' => '058',
      'region' => '05',
      'variantes' => 
      array (
      ),
    ),
    '06101' => 
    array (
      'cut' => '06101',
      'nombre' => 'Rancagua',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06102' => 
    array (
      'cut' => '06102',
      'nombre' => 'Codegua',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06103' => 
    array (
      'cut' => '06103',
      'nombre' => 'Coinco',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06104' => 
    array (
      'cut' => '06104',
      'nombre' => 'Coltauco',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06105' => 
    array (
      'cut' => '06105',
      'nombre' => 'Doñihue',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06106' => 
    array (
      'cut' => '06106',
      'nombre' => 'Graneros',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06107' => 
    array (
      'cut' => '06107',
      'nombre' => 'Las Cabras',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06108' => 
    array (
      'cut' => '06108',
      'nombre' => 'Machalí',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06109' => 
    array (
      'cut' => '06109',
      'nombre' => 'Malloa',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06110' => 
    array (
      'cut' => '06110',
      'nombre' => 'Mostazal',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
        0 => 'San Francisco de Mostazal',
      ),
    ),
    '06111' => 
    array (
      'cut' => '06111',
      'nombre' => 'Olivar',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06112' => 
    array (
      'cut' => '06112',
      'nombre' => 'Peumo',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06113' => 
    array (
      'cut' => '06113',
      'nombre' => 'Pichidegua',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06114' => 
    array (
      'cut' => '06114',
      'nombre' => 'Quinta de Tilcoco',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06115' => 
    array (
      'cut' => '06115',
      'nombre' => 'Rengo',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06116' => 
    array (
      'cut' => '06116',
      'nombre' => 'Requínoa',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06117' => 
    array (
      'cut' => '06117',
      'nombre' => 'San Vicente',
      'provincia' => '061',
      'region' => '06',
      'variantes' => 
      array (
        0 => 'San Vicente de Tagua Tagua',
        1 => 'San Vicente de TT',
      ),
    ),
    '06201' => 
    array (
      'cut' => '06201',
      'nombre' => 'Pichilemu',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06202' => 
    array (
      'cut' => '06202',
      'nombre' => 'La Estrella',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06203' => 
    array (
      'cut' => '06203',
      'nombre' => 'Litueche',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06204' => 
    array (
      'cut' => '06204',
      'nombre' => 'Marchihue',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
        0 => 'Marchigue',
      ),
    ),
    '06205' => 
    array (
      'cut' => '06205',
      'nombre' => 'Navidad',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06206' => 
    array (
      'cut' => '06206',
      'nombre' => 'Paredones',
      'provincia' => '062',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06301' => 
    array (
      'cut' => '06301',
      'nombre' => 'San Fernando',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06302' => 
    array (
      'cut' => '06302',
      'nombre' => 'Chépica',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06303' => 
    array (
      'cut' => '06303',
      'nombre' => 'Chimbarongo',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06304' => 
    array (
      'cut' => '06304',
      'nombre' => 'Lolol',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06305' => 
    array (
      'cut' => '06305',
      'nombre' => 'Nancagua',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06306' => 
    array (
      'cut' => '06306',
      'nombre' => 'Palmilla',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06307' => 
    array (
      'cut' => '06307',
      'nombre' => 'Peralillo',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06308' => 
    array (
      'cut' => '06308',
      'nombre' => 'Placilla',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06309' => 
    array (
      'cut' => '06309',
      'nombre' => 'Pumanque',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '06310' => 
    array (
      'cut' => '06310',
      'nombre' => 'Santa Cruz',
      'provincia' => '063',
      'region' => '06',
      'variantes' => 
      array (
      ),
    ),
    '07101' => 
    array (
      'cut' => '07101',
      'nombre' => 'Talca',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07102' => 
    array (
      'cut' => '07102',
      'nombre' => 'Constitución',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07103' => 
    array (
      'cut' => '07103',
      'nombre' => 'Curepto',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07104' => 
    array (
      'cut' => '07104',
      'nombre' => 'Empedrado',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07105' => 
    array (
      'cut' => '07105',
      'nombre' => 'Maule',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07106' => 
    array (
      'cut' => '07106',
      'nombre' => 'Pelarco',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07107' => 
    array (
      'cut' => '07107',
      'nombre' => 'Pencahue',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07108' => 
    array (
      'cut' => '07108',
      'nombre' => 'Río Claro',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07109' => 
    array (
      'cut' => '07109',
      'nombre' => 'San Clemente',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07110' => 
    array (
      'cut' => '07110',
      'nombre' => 'San Rafael',
      'provincia' => '071',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07201' => 
    array (
      'cut' => '07201',
      'nombre' => 'Cauquenes',
      'provincia' => '072',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07202' => 
    array (
      'cut' => '07202',
      'nombre' => 'Chanco',
      'provincia' => '072',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07203' => 
    array (
      'cut' => '07203',
      'nombre' => 'Pelluhue',
      'provincia' => '072',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07301' => 
    array (
      'cut' => '07301',
      'nombre' => 'Curicó',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07302' => 
    array (
      'cut' => '07302',
      'nombre' => 'Hualañé',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07303' => 
    array (
      'cut' => '07303',
      'nombre' => 'Licantén',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07304' => 
    array (
      'cut' => '07304',
      'nombre' => 'Molina',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07305' => 
    array (
      'cut' => '07305',
      'nombre' => 'Rauco',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07306' => 
    array (
      'cut' => '07306',
      'nombre' => 'Romeral',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07307' => 
    array (
      'cut' => '07307',
      'nombre' => 'Sagrada Familia',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07308' => 
    array (
      'cut' => '07308',
      'nombre' => 'Teno',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07309' => 
    array (
      'cut' => '07309',
      'nombre' => 'Vichuquén',
      'provincia' => '073',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07401' => 
    array (
      'cut' => '07401',
      'nombre' => 'Linares',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07402' => 
    array (
      'cut' => '07402',
      'nombre' => 'Colbún',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07403' => 
    array (
      'cut' => '07403',
      'nombre' => 'Longaví',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07404' => 
    array (
      'cut' => '07404',
      'nombre' => 'Parral',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07405' => 
    array (
      'cut' => '07405',
      'nombre' => 'Retiro',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07406' => 
    array (
      'cut' => '07406',
      'nombre' => 'San Javier',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07407' => 
    array (
      'cut' => '07407',
      'nombre' => 'Villa Alegre',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '07408' => 
    array (
      'cut' => '07408',
      'nombre' => 'Yerbas Buenas',
      'provincia' => '074',
      'region' => '07',
      'variantes' => 
      array (
      ),
    ),
    '08101' => 
    array (
      'cut' => '08101',
      'nombre' => 'Concepción',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08102' => 
    array (
      'cut' => '08102',
      'nombre' => 'Coronel',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08103' => 
    array (
      'cut' => '08103',
      'nombre' => 'Chiguayante',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08104' => 
    array (
      'cut' => '08104',
      'nombre' => 'Florida',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08105' => 
    array (
      'cut' => '08105',
      'nombre' => 'Hualqui',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08106' => 
    array (
      'cut' => '08106',
      'nombre' => 'Lota',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08107' => 
    array (
      'cut' => '08107',
      'nombre' => 'Penco',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08108' => 
    array (
      'cut' => '08108',
      'nombre' => 'San Pedro de la Paz',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08109' => 
    array (
      'cut' => '08109',
      'nombre' => 'Santa Juana',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08110' => 
    array (
      'cut' => '08110',
      'nombre' => 'Talcahuano',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08111' => 
    array (
      'cut' => '08111',
      'nombre' => 'Tomé',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08112' => 
    array (
      'cut' => '08112',
      'nombre' => 'Hualpén',
      'provincia' => '081',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08201' => 
    array (
      'cut' => '08201',
      'nombre' => 'Lebu',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08202' => 
    array (
      'cut' => '08202',
      'nombre' => 'Arauco',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08203' => 
    array (
      'cut' => '08203',
      'nombre' => 'Cañete',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08204' => 
    array (
      'cut' => '08204',
      'nombre' => 'Contulmo',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08205' => 
    array (
      'cut' => '08205',
      'nombre' => 'Curanilahue',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08206' => 
    array (
      'cut' => '08206',
      'nombre' => 'Los Álamos',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08207' => 
    array (
      'cut' => '08207',
      'nombre' => 'Tirúa',
      'provincia' => '082',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08301' => 
    array (
      'cut' => '08301',
      'nombre' => 'Los Ángeles',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08302' => 
    array (
      'cut' => '08302',
      'nombre' => 'Antuco',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08303' => 
    array (
      'cut' => '08303',
      'nombre' => 'Cabrero',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08304' => 
    array (
      'cut' => '08304',
      'nombre' => 'Laja',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08305' => 
    array (
      'cut' => '08305',
      'nombre' => 'Mulchén',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08306' => 
    array (
      'cut' => '08306',
      'nombre' => 'Nacimiento',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08307' => 
    array (
      'cut' => '08307',
      'nombre' => 'Negrete',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08308' => 
    array (
      'cut' => '08308',
      'nombre' => 'Quilaco',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08309' => 
    array (
      'cut' => '08309',
      'nombre' => 'Quilleco',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08310' => 
    array (
      'cut' => '08310',
      'nombre' => 'San Rosendo',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08311' => 
    array (
      'cut' => '08311',
      'nombre' => 'Santa Bárbara',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08312' => 
    array (
      'cut' => '08312',
      'nombre' => 'Tucapel',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08313' => 
    array (
      'cut' => '08313',
      'nombre' => 'Yumbel',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
      ),
    ),
    '08314' => 
    array (
      'cut' => '08314',
      'nombre' => 'Alto Biobío',
      'provincia' => '083',
      'region' => '08',
      'variantes' => 
      array (
        0 => 'Alto Bio Bio',
        1 => 'Alto Bío Bío',
        2 => 'Alto Bio-Bio',
      ),
    ),
    '09101' => 
    array (
      'cut' => '09101',
      'nombre' => 'Temuco',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09102' => 
    array (
      'cut' => '09102',
      'nombre' => 'Carahue',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09103' => 
    array (
      'cut' => '09103',
      'nombre' => 'Cunco',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09104' => 
    array (
      'cut' => '09104',
      'nombre' => 'Curarrehue',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09105' => 
    array (
      'cut' => '09105',
      'nombre' => 'Freire',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09106' => 
    array (
      'cut' => '09106',
      'nombre' => 'Galvarino',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09107' => 
    array (
      'cut' => '09107',
      'nombre' => 'Gorbea',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09108' => 
    array (
      'cut' => '09108',
      'nombre' => 'Lautaro',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09109' => 
    array (
      'cut' => '09109',
      'nombre' => 'Loncoche',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09110' => 
    array (
      'cut' => '09110',
      'nombre' => 'Melipeuco',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09111' => 
    array (
      'cut' => '09111',
      'nombre' => 'Nueva Imperial',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09112' => 
    array (
      'cut' => '09112',
      'nombre' => 'Padre Las Casas',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
        0 => 'Padre las Casas',
      ),
    ),
    '09113' => 
    array (
      'cut' => '09113',
      'nombre' => 'Perquenco',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09114' => 
    array (
      'cut' => '09114',
      'nombre' => 'Pitrufquén',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09115' => 
    array (
      'cut' => '09115',
      'nombre' => 'Pucón',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09116' => 
    array (
      'cut' => '09116',
      'nombre' => 'Saavedra',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
        0 => 'Puerto Saavedra',
      ),
    ),
    '09117' => 
    array (
      'cut' => '09117',
      'nombre' => 'Teodoro Schmidt',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09118' => 
    array (
      'cut' => '09118',
      'nombre' => 'Toltén',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09119' => 
    array (
      'cut' => '09119',
      'nombre' => 'Vilcún',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09120' => 
    array (
      'cut' => '09120',
      'nombre' => 'Villarrica',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09121' => 
    array (
      'cut' => '09121',
      'nombre' => 'Cholchol',
      'provincia' => '091',
      'region' => '09',
      'variantes' => 
      array (
        0 => 'Chol Chol',
        1 => 'Chol-Chol',
      ),
    ),
    '09201' => 
    array (
      'cut' => '09201',
      'nombre' => 'Angol',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09202' => 
    array (
      'cut' => '09202',
      'nombre' => 'Collipulli',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09203' => 
    array (
      'cut' => '09203',
      'nombre' => 'Curacautín',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09204' => 
    array (
      'cut' => '09204',
      'nombre' => 'Ercilla',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09205' => 
    array (
      'cut' => '09205',
      'nombre' => 'Lonquimay',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09206' => 
    array (
      'cut' => '09206',
      'nombre' => 'Los Sauces',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09207' => 
    array (
      'cut' => '09207',
      'nombre' => 'Lumaco',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09208' => 
    array (
      'cut' => '09208',
      'nombre' => 'Purén',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09209' => 
    array (
      'cut' => '09209',
      'nombre' => 'Renaico',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09210' => 
    array (
      'cut' => '09210',
      'nombre' => 'Traiguén',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    '09211' => 
    array (
      'cut' => '09211',
      'nombre' => 'Victoria',
      'provincia' => '092',
      'region' => '09',
      'variantes' => 
      array (
      ),
    ),
    10101 => 
    array (
      'cut' => '10101',
      'nombre' => 'Puerto Montt',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10102 => 
    array (
      'cut' => '10102',
      'nombre' => 'Calbuco',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10103 => 
    array (
      'cut' => '10103',
      'nombre' => 'Cochamó',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10104 => 
    array (
      'cut' => '10104',
      'nombre' => 'Fresia',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10105 => 
    array (
      'cut' => '10105',
      'nombre' => 'Frutillar',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10106 => 
    array (
      'cut' => '10106',
      'nombre' => 'Los Muermos',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10107 => 
    array (
      'cut' => '10107',
      'nombre' => 'Llanquihue',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10108 => 
    array (
      'cut' => '10108',
      'nombre' => 'Maullín',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10109 => 
    array (
      'cut' => '10109',
      'nombre' => 'Puerto Varas',
      'provincia' => '101',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10201 => 
    array (
      'cut' => '10201',
      'nombre' => 'Castro',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10202 => 
    array (
      'cut' => '10202',
      'nombre' => 'Ancud',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10203 => 
    array (
      'cut' => '10203',
      'nombre' => 'Chonchi',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10204 => 
    array (
      'cut' => '10204',
      'nombre' => 'Curaco de Vélez',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10205 => 
    array (
      'cut' => '10205',
      'nombre' => 'Dalcahue',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10206 => 
    array (
      'cut' => '10206',
      'nombre' => 'Puqueldón',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10207 => 
    array (
      'cut' => '10207',
      'nombre' => 'Queilén',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10208 => 
    array (
      'cut' => '10208',
      'nombre' => 'Quellón',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10209 => 
    array (
      'cut' => '10209',
      'nombre' => 'Quemchi',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10210 => 
    array (
      'cut' => '10210',
      'nombre' => 'Quinchao',
      'provincia' => '102',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10301 => 
    array (
      'cut' => '10301',
      'nombre' => 'Osorno',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10302 => 
    array (
      'cut' => '10302',
      'nombre' => 'Puerto Octay',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10303 => 
    array (
      'cut' => '10303',
      'nombre' => 'Purranque',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10304 => 
    array (
      'cut' => '10304',
      'nombre' => 'Puyehue',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10305 => 
    array (
      'cut' => '10305',
      'nombre' => 'Río Negro',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10306 => 
    array (
      'cut' => '10306',
      'nombre' => 'San Juan de la Costa',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
        0 => 'San Juan de La Costa',
      ),
    ),
    10307 => 
    array (
      'cut' => '10307',
      'nombre' => 'San Pablo',
      'provincia' => '103',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10401 => 
    array (
      'cut' => '10401',
      'nombre' => 'Chaitén',
      'provincia' => '104',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10402 => 
    array (
      'cut' => '10402',
      'nombre' => 'Futaleufú',
      'provincia' => '104',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10403 => 
    array (
      'cut' => '10403',
      'nombre' => 'Hualaihué',
      'provincia' => '104',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    10404 => 
    array (
      'cut' => '10404',
      'nombre' => 'Palena',
      'provincia' => '104',
      'region' => '10',
      'variantes' => 
      array (
      ),
    ),
    11101 => 
    array (
      'cut' => '11101',
      'nombre' => 'Coyhaique',
      'provincia' => '111',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Coihaique',
      ),
    ),
    11102 => 
    array (
      'cut' => '11102',
      'nombre' => 'Lago Verde',
      'provincia' => '111',
      'region' => '11',
      'variantes' => 
      array (
      ),
    ),
    11201 => 
    array (
      'cut' => '11201',
      'nombre' => 'Aysén',
      'provincia' => '112',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Aisén',
        1 => 'Puerto Aysén',
        2 => 'Puerto Aisén',
      ),
    ),
    11202 => 
    array (
      'cut' => '11202',
      'nombre' => 'Cisnes',
      'provincia' => '112',
      'region' => '11',
      'variantes' => 
      array (
      ),
    ),
    11203 => 
    array (
      'cut' => '11203',
      'nombre' => 'Guaitecas',
      'provincia' => '112',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Las Guaitecas',
        1 => 'Melinka',
      ),
    ),
    11301 => 
    array (
      'cut' => '11301',
      'nombre' => 'Cochrane',
      'provincia' => '113',
      'region' => '11',
      'variantes' => 
      array (
      ),
    ),
    11302 => 
    array (
      'cut' => '11302',
      'nombre' => 'O\'Higgins',
      'provincia' => '113',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Villa OHiggins',
        1 => 'Villa O\'Higgins',
      ),
    ),
    11303 => 
    array (
      'cut' => '11303',
      'nombre' => 'Tortel',
      'provincia' => '113',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Caleta Tortel',
      ),
    ),
    11401 => 
    array (
      'cut' => '11401',
      'nombre' => 'Chile Chico',
      'provincia' => '114',
      'region' => '11',
      'variantes' => 
      array (
      ),
    ),
    11402 => 
    array (
      'cut' => '11402',
      'nombre' => 'Río Ibáñez',
      'provincia' => '114',
      'region' => '11',
      'variantes' => 
      array (
        0 => 'Puerto Ibáñez',
      ),
    ),
    12101 => 
    array (
      'cut' => '12101',
      'nombre' => 'Punta Arenas',
      'provincia' => '121',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12102 => 
    array (
      'cut' => '12102',
      'nombre' => 'Laguna Blanca',
      'provincia' => '121',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12103 => 
    array (
      'cut' => '12103',
      'nombre' => 'Río Verde',
      'provincia' => '121',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12104 => 
    array (
      'cut' => '12104',
      'nombre' => 'San Gregorio',
      'provincia' => '121',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12201 => 
    array (
      'cut' => '12201',
      'nombre' => 'Cabo de Hornos',
      'provincia' => '122',
      'region' => '12',
      'variantes' => 
      array (
        0 => 'Navarino',
        1 => 'Puerto Williams',
      ),
    ),
    12202 => 
    array (
      'cut' => '12202',
      'nombre' => 'Antártica',
      'provincia' => '122',
      'region' => '12',
      'variantes' => 
      array (
        0 => 'Antártica Chilena',
      ),
    ),
    12301 => 
    array (
      'cut' => '12301',
      'nombre' => 'Porvenir',
      'provincia' => '123',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12302 => 
    array (
      'cut' => '12302',
      'nombre' => 'Primavera',
      'provincia' => '123',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12303 => 
    array (
      'cut' => '12303',
      'nombre' => 'Timaukel',
      'provincia' => '123',
      'region' => '12',
      'variantes' => 
      array (
      ),
    ),
    12401 => 
    array (
      'cut' => '12401',
      'nombre' => 'Natales',
      'provincia' => '124',
      'region' => '12',
      'variantes' => 
      array (
        0 => 'Puerto Natales',
      ),
    ),
    12402 => 
    array (
      'cut' => '12402',
      'nombre' => 'Torres del Paine',
      'provincia' => '124',
      'region' => '12',
      'variantes' => 
      array (
        0 => 'Torres del Payne',
      ),
    ),
    13101 => 
    array (
      'cut' => '13101',
      'nombre' => 'Santiago',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
        0 => 'Santiago Centro',
        1 => 'Stgo Centro',
        2 => 'Stgo',
        3 => 'Santiago de Chile',
      ),
    ),
    13102 => 
    array (
      'cut' => '13102',
      'nombre' => 'Cerrillos',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13103 => 
    array (
      'cut' => '13103',
      'nombre' => 'Cerro Navia',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13104 => 
    array (
      'cut' => '13104',
      'nombre' => 'Conchalí',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13105 => 
    array (
      'cut' => '13105',
      'nombre' => 'El Bosque',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13106 => 
    array (
      'cut' => '13106',
      'nombre' => 'Estación Central',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13107 => 
    array (
      'cut' => '13107',
      'nombre' => 'Huechuraba',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13108 => 
    array (
      'cut' => '13108',
      'nombre' => 'Independencia',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13109 => 
    array (
      'cut' => '13109',
      'nombre' => 'La Cisterna',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13110 => 
    array (
      'cut' => '13110',
      'nombre' => 'La Florida',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13111 => 
    array (
      'cut' => '13111',
      'nombre' => 'La Granja',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13112 => 
    array (
      'cut' => '13112',
      'nombre' => 'La Pintana',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13113 => 
    array (
      'cut' => '13113',
      'nombre' => 'La Reina',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13114 => 
    array (
      'cut' => '13114',
      'nombre' => 'Las Condes',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13115 => 
    array (
      'cut' => '13115',
      'nombre' => 'Lo Barnechea',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13116 => 
    array (
      'cut' => '13116',
      'nombre' => 'Lo Espejo',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13117 => 
    array (
      'cut' => '13117',
      'nombre' => 'Lo Prado',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13118 => 
    array (
      'cut' => '13118',
      'nombre' => 'Macul',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13119 => 
    array (
      'cut' => '13119',
      'nombre' => 'Maipú',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13120 => 
    array (
      'cut' => '13120',
      'nombre' => 'Ñuñoa',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13121 => 
    array (
      'cut' => '13121',
      'nombre' => 'Pedro Aguirre Cerda',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
        0 => 'PAC',
      ),
    ),
    13122 => 
    array (
      'cut' => '13122',
      'nombre' => 'Peñalolén',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13123 => 
    array (
      'cut' => '13123',
      'nombre' => 'Providencia',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13124 => 
    array (
      'cut' => '13124',
      'nombre' => 'Pudahuel',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13125 => 
    array (
      'cut' => '13125',
      'nombre' => 'Quilicura',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13126 => 
    array (
      'cut' => '13126',
      'nombre' => 'Quinta Normal',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13127 => 
    array (
      'cut' => '13127',
      'nombre' => 'Recoleta',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13128 => 
    array (
      'cut' => '13128',
      'nombre' => 'Renca',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13129 => 
    array (
      'cut' => '13129',
      'nombre' => 'San Joaquín',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13130 => 
    array (
      'cut' => '13130',
      'nombre' => 'San Miguel',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13131 => 
    array (
      'cut' => '13131',
      'nombre' => 'San Ramón',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13132 => 
    array (
      'cut' => '13132',
      'nombre' => 'Vitacura',
      'provincia' => '131',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13201 => 
    array (
      'cut' => '13201',
      'nombre' => 'Puente Alto',
      'provincia' => '132',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13202 => 
    array (
      'cut' => '13202',
      'nombre' => 'Pirque',
      'provincia' => '132',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13203 => 
    array (
      'cut' => '13203',
      'nombre' => 'San José de Maipo',
      'provincia' => '132',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13301 => 
    array (
      'cut' => '13301',
      'nombre' => 'Colina',
      'provincia' => '133',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13302 => 
    array (
      'cut' => '13302',
      'nombre' => 'Lampa',
      'provincia' => '133',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13303 => 
    array (
      'cut' => '13303',
      'nombre' => 'Tiltil',
      'provincia' => '133',
      'region' => '13',
      'variantes' => 
      array (
        0 => 'Til Til',
        1 => 'Til-Til',
      ),
    ),
    13401 => 
    array (
      'cut' => '13401',
      'nombre' => 'San Bernardo',
      'provincia' => '134',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13402 => 
    array (
      'cut' => '13402',
      'nombre' => 'Buin',
      'provincia' => '134',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13403 => 
    array (
      'cut' => '13403',
      'nombre' => 'Calera de Tango',
      'provincia' => '134',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13404 => 
    array (
      'cut' => '13404',
      'nombre' => 'Paine',
      'provincia' => '134',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13501 => 
    array (
      'cut' => '13501',
      'nombre' => 'Melipilla',
      'provincia' => '135',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13502 => 
    array (
      'cut' => '13502',
      'nombre' => 'Alhué',
      'provincia' => '135',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13503 => 
    array (
      'cut' => '13503',
      'nombre' => 'Curacaví',
      'provincia' => '135',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13504 => 
    array (
      'cut' => '13504',
      'nombre' => 'María Pinto',
      'provincia' => '135',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13505 => 
    array (
      'cut' => '13505',
      'nombre' => 'San Pedro',
      'provincia' => '135',
      'region' => '13',
      'variantes' => 
      array (
        0 => 'San Pedro de Melipilla',
      ),
    ),
    13601 => 
    array (
      'cut' => '13601',
      'nombre' => 'Talagante',
      'provincia' => '136',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13602 => 
    array (
      'cut' => '13602',
      'nombre' => 'El Monte',
      'provincia' => '136',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13603 => 
    array (
      'cut' => '13603',
      'nombre' => 'Isla de Maipo',
      'provincia' => '136',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13604 => 
    array (
      'cut' => '13604',
      'nombre' => 'Padre Hurtado',
      'provincia' => '136',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    13605 => 
    array (
      'cut' => '13605',
      'nombre' => 'Peñaflor',
      'provincia' => '136',
      'region' => '13',
      'variantes' => 
      array (
      ),
    ),
    14101 => 
    array (
      'cut' => '14101',
      'nombre' => 'Valdivia',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14102 => 
    array (
      'cut' => '14102',
      'nombre' => 'Corral',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14103 => 
    array (
      'cut' => '14103',
      'nombre' => 'Lanco',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14104 => 
    array (
      'cut' => '14104',
      'nombre' => 'Los Lagos',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14105 => 
    array (
      'cut' => '14105',
      'nombre' => 'Máfil',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14106 => 
    array (
      'cut' => '14106',
      'nombre' => 'Mariquina',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14107 => 
    array (
      'cut' => '14107',
      'nombre' => 'Paillaco',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14108 => 
    array (
      'cut' => '14108',
      'nombre' => 'Panguipulli',
      'provincia' => '141',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14201 => 
    array (
      'cut' => '14201',
      'nombre' => 'La Unión',
      'provincia' => '142',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14202 => 
    array (
      'cut' => '14202',
      'nombre' => 'Futrono',
      'provincia' => '142',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14203 => 
    array (
      'cut' => '14203',
      'nombre' => 'Lago Ranco',
      'provincia' => '142',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    14204 => 
    array (
      'cut' => '14204',
      'nombre' => 'Río Bueno',
      'provincia' => '142',
      'region' => '14',
      'variantes' => 
      array (
      ),
    ),
    15101 => 
    array (
      'cut' => '15101',
      'nombre' => 'Arica',
      'provincia' => '151',
      'region' => '15',
      'variantes' => 
      array (
      ),
    ),
    15102 => 
    array (
      'cut' => '15102',
      'nombre' => 'Camarones',
      'provincia' => '151',
      'region' => '15',
      'variantes' => 
      array (
      ),
    ),
    15201 => 
    array (
      'cut' => '15201',
      'nombre' => 'Putre',
      'provincia' => '152',
      'region' => '15',
      'variantes' => 
      array (
      ),
    ),
    15202 => 
    array (
      'cut' => '15202',
      'nombre' => 'General Lagos',
      'provincia' => '152',
      'region' => '15',
      'variantes' => 
      array (
      ),
    ),
    16101 => 
    array (
      'cut' => '16101',
      'nombre' => 'Chillán',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16102 => 
    array (
      'cut' => '16102',
      'nombre' => 'Bulnes',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16103 => 
    array (
      'cut' => '16103',
      'nombre' => 'Chillán Viejo',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16104 => 
    array (
      'cut' => '16104',
      'nombre' => 'El Carmen',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16105 => 
    array (
      'cut' => '16105',
      'nombre' => 'Pemuco',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16106 => 
    array (
      'cut' => '16106',
      'nombre' => 'Pinto',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16107 => 
    array (
      'cut' => '16107',
      'nombre' => 'Quillón',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16108 => 
    array (
      'cut' => '16108',
      'nombre' => 'San Ignacio',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16109 => 
    array (
      'cut' => '16109',
      'nombre' => 'Yungay',
      'provincia' => '161',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16201 => 
    array (
      'cut' => '16201',
      'nombre' => 'Quirihue',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16202 => 
    array (
      'cut' => '16202',
      'nombre' => 'Cobquecura',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16203 => 
    array (
      'cut' => '16203',
      'nombre' => 'Coelemu',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16204 => 
    array (
      'cut' => '16204',
      'nombre' => 'Ninhue',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16205 => 
    array (
      'cut' => '16205',
      'nombre' => 'Portezuelo',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16206 => 
    array (
      'cut' => '16206',
      'nombre' => 'Ránquil',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16207 => 
    array (
      'cut' => '16207',
      'nombre' => 'Treguaco',
      'provincia' => '162',
      'region' => '16',
      'variantes' => 
      array (
        0 => 'Trehuaco',
      ),
    ),
    16301 => 
    array (
      'cut' => '16301',
      'nombre' => 'San Carlos',
      'provincia' => '163',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16302 => 
    array (
      'cut' => '16302',
      'nombre' => 'Coihueco',
      'provincia' => '163',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16303 => 
    array (
      'cut' => '16303',
      'nombre' => 'Ñiquén',
      'provincia' => '163',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16304 => 
    array (
      'cut' => '16304',
      'nombre' => 'San Fabián',
      'provincia' => '163',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
    16305 => 
    array (
      'cut' => '16305',
      'nombre' => 'San Nicolás',
      'provincia' => '163',
      'region' => '16',
      'variantes' => 
      array (
      ),
    ),
  ),
);
