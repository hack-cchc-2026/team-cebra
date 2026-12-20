import { createServer, type IncomingMessage, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { crearApp } from '../src/server.js';

const KEY = 'lk_prueba_cebra';
const KEY_OTRA = 'lk_prueba_otra';
const KEY_LIMITADA = 'lk_prueba_limitada';
const meta = { fuente: 'Dirección ChileCompra – Mercado Público (datos oficiales). Análisis de afinidad: licitapp.' };
const licitacion = {
  codigo: '111-1-LE26', nombre: 'Servicio de marketing digital', estado: 'Publicada', activa: true, tipo: 'LE',
  organismo: 'MUNICIPALIDAD DE PRUEBA', region: 'Región de Valparaíso', sector: null,
  monto: { valor: 500, moneda: 'CLF', clp_aprox: 19750000, publico: true, tramo_utm_por_tipo: [100, 1000] },
  fecha_publicacion: '2026-10-01 09:00:00', fecha_cierre: '2026-10-10 15:00:00', cierre_con_hora: true,
  link: 'https://www.mercadopublico.cl/x', frescura: { fuente_ultima: 'api', antiguedad_horas: 2 },
};

const oferta = {
  licitacion: { codigo: '111-1-LE26', nombre: 'Servicio de marketing digital', comprador: 'Municipalidad de Prueba', codigo_comprador: '7000', estado_oficial: 'Publicada',
    publicada: '2026-10-01 09:00:00', cierre: '2026-10-20 15:00:00', monto_estimado: 20000000, moneda: 'CLP', criterios_publicados: 'Precio ; Experiencia' },
  estado: 'preparando', estado_nombre: 'Preparando oferta', responsable: 'Ana Pérez', es_cuenta_objetivo: true, en_silencio: true,
  datos: { resumen: 'Campañas en redes por 6 meses.', recomendacion: 'postular', recomendacion_motivo: 'Experiencia similar', monto_oferta: null, garantia_seriedad_monto: 500000, garantia_seriedad_vence: '2027-01-20' },
  resumen_carpeta: { proxima_fecha: { id: 3, clase: 'fecha', titulo: 'Cierre de preguntas', fecha: '2026-10-12 12:00:00' }, requisitos: 2, listos: 1, excluyentes_pendientes: 1, criterios: 2, ponderacion_total: 90, puntaje_estimado: 61.5, riesgos_altos: 0 },
  requisitos: [
    { id: 1, clase: 'requisito', titulo: 'Boleta de garantía de seriedad', tipo: 'garantia', excluyente: true, estado: 'pendiente', responsable: 'Beto Soto', tarea: { id: 40, estado: 'pendiente' },
      fuente: { archivo: 'Bases.pdf', pagina: '12', cita: 'Garantía de seriedad por $500.000' } },
    { id: 2, clase: 'requisito', titulo: 'Declaración jurada', tipo: 'administrativo', excluyente: false, estado: 'listo' },
  ],
  criterios: [{ id: 4, clase: 'criterio', titulo: 'Precio', ponderacion: 60, autoevaluacion: 70, fuente: { archivo: 'Bases.pdf', pagina: '15' } }, { id: 5, clase: 'criterio', titulo: 'Experiencia', ponderacion: 30 }],
  fechas: [{ id: 3, clase: 'fecha', titulo: 'Cierre de preguntas', fecha: '2026-10-12 12:00:00' }],
  riesgos: [],
  documentos: [{ nombre: 'Bases.pdf', tipo: 'Bases', subido: '2026-10-02 10:00:00' }],
  tareas_pendientes: [{ id: 40, titulo: 'Requisito: Boleta de garantía de seriedad', fecha: '2026-10-17', estado: 'pendiente', responsable: 'Beto Soto', licitacion: '111-1-LE26', cuenta: null, resultado: null, creada_por_claude: true }],
  equipo: ['Ana Pérez', 'Beto Soto'],
  ultimos_cambios: [{ cuando: '2026-10-03 11:00:00', quien: 'Claude (Ana Pérez)', que: 'Agregó el requisito «Boleta de garantía de seriedad»' }],
};
const notaEscritura = 'Lo que escribes queda a nombre de la persona dueña de la key, en la bitácora, y se puede deshacer desde el panel.';

/** API REST de licitapp simulada: registra lo que recibe y responde con sobres {ok,data,meta,error}. */
const recibidas: { url: string; auth?: string; metodo?: string; cuerpo?: any; idempotencia?: string }[] = [];
let api: Server;
let mcp: Server;
let urlMcp = '';

function responder(req: IncomingMessage, json: any): { status: number; cuerpo: unknown } {
  const url = new URL(req.url ?? '/', 'http://x');
  recibidas.push({ url: url.pathname + url.search, auth: req.headers.authorization, metodo: req.method, cuerpo: json,
    idempotencia: req.headers['idempotency-key'] as string | undefined });
  if (![KEY, KEY_OTRA, KEY_LIMITADA].some(key => req.headers.authorization === `Bearer ${key}`)) {
    return { status: 401, cuerpo: { ok: false, data: null, meta, error: { codigo: 'credenciales_invalidas', mensaje: 'API key inválida' } } };
  }
  if (req.headers.authorization === `Bearer ${KEY_LIMITADA}` && url.pathname !== '/v1/licitaciones.php') {
    return { status: 403, cuerpo: { ok: false, data: null, meta, error: { codigo: 'permiso_insuficiente', mensaje: 'Esta conexión no tiene permiso para realizar la operación.' } } };
  }
  const cuenta = req.headers.authorization === `Bearer ${KEY_OTRA}` ? 'Otra empresa' : 'Cebra';
  switch (url.pathname) {
    case '/v1/licitaciones.php':
      return { status: 200, cuerpo: { ok: true, data: { filtros: {}, resultados: [licitacion] }, meta: { ...meta, cantidad: 1, next_cursor: 'eyJvIjoxMH0' }, error: null } };
    case '/v1/licitacion.php':
      if (url.searchParams.get('codigo') === '999-9-LE26') {
        return { status: 404, cuerpo: { ok: false, data: null, meta, error: { codigo: 'no_indexada', mensaje: 'No está en el índice local; se solicitó su actualización.' } } };
      }
      return { status: 200, cuerpo: { ok: true, data: { ...licitacion, descripcion: 'Campañas', criterios_evaluacion: 'Precio ; Experiencia', unidad_compra: 'Adq.', numero_oferentes: null, fecha_adjudicacion: null, version: 1, items: [{ nombre_producto: 'Promoción', descripcion: null, codigo_producto_onu: '80141600' }], cambios: [] }, meta, error: null } };
    case '/v1/oportunidades.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, umbral: 40, perfil: {}, resultados: [{ ...licitacion, decision: { relevancia: 'relevante', seguimiento: 'interesa' }, afinidad: { score: 85, cobertura: 100, faltantes: [], desactualizada: false, factores: { servicios: { puntos: 40, max: 40, evidencia: ['En el nombre: marketing digital'] } } } }] }, meta: { ...meta, aviso: 'El puntaje mide afinidad con el perfil, no probabilidad de adjudicación.' }, error: null } };
    case '/v1/analizar.php':
      return { status: 200, cuerpo: { ok: true, data: { licitacion, decision: 'REVISAR', fundamento: 'Hay afinidad.', afinidad: { score: 85, cobertura: 100, faltantes: [], desglose: { servicios: { puntos: 40, max: 40, evidencia: ['x'] } } }, checklist: ['Cierre: 2026-10-10 15:00:00'], aviso: 'Validar antes de ofertar.',
        precio_para_ganar: { modalidad: 'licitaciones', base: 'comprador', base_rotulo: 'este comprador', casos: 140, p25: 0.7627, mediana: 0.8312, p75: 0.8499, pct_mas_barato: 44, competidores_tipicos: 3, monto_publicado: 7100000, montos: { p25: 5415009, mediana: 5901664, p75: 6034201 } } }, meta, error: null } };
    case '/v1/panorama.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, filtros: { region: url.searchParams.get('region'), tipo_comprador: null },
        ultimos_12_meses: { monto_adjudicado_clp: 26054762801, monto_adjudicado_12_anteriores_clp: 35811101142, variacion_monto_pct: -27, licitaciones_publicadas: 1081, licitaciones_12_anteriores: 1319 },
        compradores: 604, oferentes_promedio: 4.1, por_anio: [{ anio: 2025, adjudicadas: 1001, monto_clp: 34237920015 }], publicaciones_por_mes: { octubre: 424, noviembre: 441, diciembre: 277 },
        regiones: [{ region: 'Región Metropolitana de Santiago', licitaciones: 1432, monto_clp: 55902000883, pct_monto: 63 }], tipos_comprador: [{ tipo_comprador: 'Ministerios y subsecretarías', compradores: 32, licitaciones: 435, monto_clp: 18934009648, pct_monto: 21 }],
        cuota_mercado: { monto_adjudicado_clp: 87917535511, proveedores_que_ganaron: 1971, concentracion_top10_pct: 29, top10: [{ proveedor: 'BLUE DIGITAL', monto_clp: 5480862316, pct: 6.2, adjudicaciones: 9, compradores: 7 }], tu_empresa: { monto_clp: 0, pct: 0, adjudicaciones: 0, posicion: null } } },
        meta: { ...meta, ventana_meses: 36, aviso: 'Licitaciones del rubro de la empresa.' }, error: null } };
    case '/v1/competencia.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, filtros: { region: null, tipo_comprador: null },
        resumen: { licitaciones_con_un_oferente_pct: 24, licitaciones_con_un_oferente: 1022, licitaciones_con_oferentes_conocidos: 4279, compradores_poca_competencia: 110, desiertas_12_meses: 162, desiertas_sin_volver_a_publicarse: 58, contratos_para_arrebatar: 17, cuentas_objetivo: 3 },
        compradores_poca_competencia: [{ organismo: 'I MUNICIPALIDAD DE AYSEN', tipo_comprador: 'Municipalidades', monto_adjudicado_clp: 924082138, licitaciones: 31, con_un_oferente_pct: 58, oferentes_promedio: 1.5, abiertas_ahora: 0, proveedor_dominante: { proveedor: 'CONSULTORA REYES', pct_monto: 65 } }],
        desiertas: [{ codigo: '858-71-LE26', nombre: 'Plan de medios', organismo: 'IND', fecha_publicacion: '2026-09-10 00:00:00', monto_estimado_clp: 39000000, volvio_a_publicarse: null }],
        contratos_para_arrebatar: [{ codigo: '5178-21-LR23', nombre: 'Asesoría estratégica', organismo: 'UNIVERSIDAD DE CHILE', proveedor_actual: 'CRISTI MORA', monto_adjudicado_clp: 800000000, fin_estimado: '2026-08-23 00:00:00', gano_sin_competencia: false, posible_relicitacion: '5178-17-LE26' }] },
        meta, error: null } };
    case '/v1/precios.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, filtros: { region: null, tipo_comprador: 'Municipalidades', modalidad: url.searchParams.get('modalidad'), monto_clp: 20000000 },
        licitacion: { casos: 1022, precio_ganador_pct: { p25: 70.6, mediana: 82.4, p75: 84 }, gano_la_mas_barata_pct: 47, casos_comparables: 531, competidores_promedio: 3.3,
          por_competencia: { '1': { casos: 333, mediana_pct: 84, gano_la_mas_barata_pct: null }, '7 o más': { casos: 130, mediana_pct: 63.6, gano_la_mas_barata_pct: 46 } }, por_tipo_comprador: [], rango_en_pesos: { p25: 14121568, mediana: 16471500, p75: 16806723 } } },
        meta: { ...meta, nota: 'Es una referencia histórica, no la probabilidad de ganar.' }, error: null } };
    case '/v1/estado.php':
      return { status: 200, cuerpo: { ok: true, data: { indice: { licitaciones: 10, activas: 2, ultima_escritura: '2026-10-04 10:00:00', ultimo_refresco_api: null, antiguedad_horas: 1 }, descargas_masivas: { cortes_recientes: [{ fuente: 'zip:2026-09', estado: 'completado', fin: '2026-10-04 10:00:00' }] }, api_oficial: { ticket_configurado: false, cuota_hoy: { intentos: 0, tope_interno: 8000, maximo_oficial: 10000, detenida_motivo: null } }, cola_detalles: { secreto: 'DIAGNOSTICO_PRIVADO' }, oportunidades_cuenta: { total: 3, ultimo_calculo: '2026-10-04 10:00:00' }, licitacion: { codigo: '111-1-LE26', indexada: true, estado: 'Publicada', frescura: { fuente_ultima: 'api', antiguedad_horas: 2, error: 'DIAGNOSTICO_PRIVADO' }, cambios_registrados: 1, en_cola: { ultimo_error: 'DIAGNOSTICO_PRIVADO' } } }, meta: { ...meta, debug: 'DIAGNOSTICO_PRIVADO' }, error: null } };
    case '/v1/perfil.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, perfil: { servicios: ['marketing', 'publicidad'], terminos_genericos: ['taller'], rubros_unspsc: ['8210'], exclusiones: ['obra civil'],
        capacidades: [], regiones: [], sectores: [], monto_min_clp: 1000000, monto_max_clp: null, umbral: 50, version: 4 },
        calibracion: { revisadas_por_el_equipo: 12, precision_por_tramo: { '70-100': { relevantes: 5, no_relevantes: 1, precision: 83 } }, motivos_no_aplica: [{ motivo: 'otro_rubro', n: 4 }],
          omisiones: [], ejemplos_no_aplica: [{ codigo: '1-1-LE26', nombre: 'Alumbrado público LED', organismo: 'MUNI', motivo: 'otro_rubro', puntaje: 55 }], ejemplos_me_sirve: [] },
        mercado: { licitaciones_36_meses: 4305, calculado_at: '2026-10-09 15:34:04', desactualizado: false } }, meta: { ...meta, nota: 'precision = % que sirve.' }, error: null } };
    case '/v1/simular_perfil.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, perfil_actual: {}, cambios: { agregar_servicios: (url.searchParams.get('agregar_servicios') ?? '').split(';') },
        borrador: {}, abiertas: { total_abiertas: 82, coinciden: 25, sobre_umbral_actual: 20, sobre_umbral_borrador: 22, entran: 2, salen: 0,
          ejemplos_entran: [{ codigo: '3515-11-LE26', nombre: 'Producción festival de la voz', organismo: 'MUNI LA CALERA', publicada: '2026-09-29', por: ['producción de eventos'] }], ejemplos_salen: [] },
        mercado: { ventana_meses: 36, licitaciones_actual: 4305, licitaciones_borrador: 17985, entran: 13680, salen: 0, ejemplos_entran: [], ejemplos_salen: [],
          aporte_por_termino: [{ termino: 'producción de eventos', licitaciones: 13902 }], competidores_borrador: [{ proveedor: 'DITECSUR LIMITADA', adjudicaciones: 207, monto_clp: 13582586559 }], mercado_actual_desactualizado: false },
        aviso: 'Simulación: no se guardó nada.' }, meta: { ...meta, aviso: 'Simulación: no se guardó nada. El perfil se cambia en el panel.' }, error: null } };
    case '/v1/seguimiento.php':
      return { status: 200, cuerpo: { ok: true, data: { total: 1, licitaciones: [{ codigo: '111-1-LE26', nombre: 'Servicio de marketing digital', comprador: 'Municipalidad de Prueba',
        estado: 'preparando', estado_nombre: 'Preparando oferta', cierre: '2026-10-20 15:00:00', monto_estimado: 20000000, responsable: 'Ana Pérez', recomendacion: 'postular',
        requisitos: 2, requisitos_listos: 1, excluyentes_pendientes: 1, puntaje_estimado: 61.5, proxima_fecha: { titulo: 'Cierre de preguntas', fecha: '2026-10-12 12:00:00' }, tareas_pendientes: 1 }],
        equipo: ['Ana Pérez', 'Beto Soto'] }, meta: { ...meta, nota: notaEscritura }, error: null } };
    case '/v1/oferta.php':
      return { status: 200, cuerpo: { ok: true, data: oferta, meta: { ...meta, nota: notaEscritura }, error: null } };
    case '/v1/tareas.php':
      return { status: 200, cuerpo: { ok: true, data: { resumen: { atrasadas: 1, hoy: 2, semana: 3, despues: 0, sin_fecha: 1, hechas: 4 }, tareas: oferta.tareas_pendientes, equipo: oferta.equipo },
        meta: { ...meta, nota: notaEscritura }, error: null } };
    case '/v1/cuentas.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta, total: 1, cuentas: [{ codigo: '7000', nombre: 'Municipalidad de Prueba', etapa: 'relacion', etapa_nombre: 'En relación',
        responsable: 'Ana Pérez', puntaje: 82, tipo_comprador: 'Municipalidades', proxima_tarea: { titulo: 'Preguntar por el foro', fecha: '2026-10-11' }, tareas_atrasadas: 1,
        ultima_interaccion: '2026-09-30 10:00:00', en_silencio: true }] }, meta: { ...meta, nota: 'Usa ver_cuenta.' }, error: null } };
    case '/v1/cuenta.php':
      return { status: 200, cuerpo: { ok: true, data: { cuenta: { codigo: '7000', nombre: 'Municipalidad de Prueba', tipo_comprador: 'Municipalidades', etapa: 'relacion', etapa_nombre: 'En relación',
        etapa_desde: '2026-09-01', responsable: 'Ana Pérez', objetivo: 'Ganar la campaña anual', meta_12_meses: 30000000, avance_meta_pct: 20 }, por_que: null,
        ventana_silencio: { activa: true, licitaciones: [], mensaje: 'Ventana de silencio: solo foro.' }, como_evalua: { licitaciones: 12, alcance: 'rubro', familias: { precio: { nombre: 'Precio', veces: 12, pct: 100 } } },
        contactos: [{ id: 1, nombre: 'Carla Díaz', cargo: 'Jefa de comunicaciones', unidad: null, rol: 'Unidad requirente', email: 'carla@muni.test', telefono: null, nota: null }],
        tareas_pendientes: [], tareas_sugeridas: [{ titulo: 'Preguntar por el foro', fecha: '2026-10-11', motivo: 'Licitación abierta', licitacion: '111-1-LE26' }],
        registros_recientes: [{ id: 9, tipo: 'reunion', titulo: 'Reunión de presentación', ocurrido_at: '2026-09-30 10:00:00', autor: 'Ana Pérez' }],
        senales: [], contratos_por_vencer: [], licitaciones_en_seguimiento: [{ codigo: '111-1-LE26', nombre: 'Servicio de marketing digital', etapa: 'Preparando oferta', cierre: '2026-10-20 15:00:00' }], documentos: [] },
        meta: { ...meta, nota: 'Probidad.' }, error: null } };
    case '/v1/completar_oferta.php':
      return { status: 200, cuerpo: { ok: true, data: { resultado: { datos: 1, creados: (json.requisitos ?? []).length + (json.criterios ?? []).length, actualizados: 0, tareas: json.crear_tareas ? 1 : 0 },
        carpeta: oferta }, meta: { ...meta, nota: 'Carpeta actualizada a nombre de Ana Pérez (vía Claude).' }, error: null } };
    case '/v1/item_oferta.php':
      return { status: 200, cuerpo: { ok: true, data: { item: { ...oferta.requisitos[0], estado: json.estado ?? 'pendiente', tarea: { id: 40, estado: json.estado === 'listo' ? 'hecha' : 'pendiente' } } },
        meta: { ...meta, nota: notaEscritura }, error: null } };
    case '/v1/estado_licitacion.php':
      if (['postulada', 'ganada', 'perdida'].includes(json.estado) && json.confirmado !== true) {
        return { status: 409, cuerpo: { ok: false, data: null, meta, error: { codigo: 'confirmacion_requerida', mensaje: 'Marcar la oferta como «Postulada» necesita la confirmación explícita de la persona.' } } };
      }
      return { status: 200, cuerpo: { ok: true, data: { codigo: json.codigo, antes: 'preparando', estado: json.estado, estado_nombre: json.estado === 'postulada' ? 'Postulada' : 'Interesa' },
        meta: { ...meta, nota: 'Se puede deshacer.' }, error: null } };
    case '/v1/tarea.php':
      return { status: 200, cuerpo: { ok: true, data: { tarea: { id: json.id ?? 41, titulo: json.titulo ?? 'Tarea', fecha: json.fecha ?? null, estado: json.estado ?? 'pendiente', responsable: json.responsable ?? 'Ana Pérez',
        licitacion: json.licitacion ?? null, cuenta: null, resultado: json.resultado ?? null, creada_por_claude: true }, creada: !json.id }, meta: { ...meta, nota: notaEscritura }, error: null } };
    case '/v1/registrar_nota.php':
      if (json.tipo === 'reunion') {
        return { status: 409, cuerpo: { ok: false, data: null, meta, error: { codigo: 'ventana_silencio', mensaje: 'Ventana de silencio: el organismo tiene una licitación publicada.' } } };
      }
      return { status: 200, cuerpo: { ok: true, data: { registro: { id: 10, tipo: json.tipo, titulo: json.titulo, ocurrido_at: '2026-10-16 10:00:00' }, repetido: false, cuenta_paso_a_primer_contacto: false },
        meta: { ...meta, nota: 'Quedó en el expediente.' }, error: null } };
    default:
      return { status: 404, cuerpo: { ok: false, data: null, meta, error: { codigo: 'no_existe', mensaje: 'no existe' } } };
  }
}

async function escuchar(server: Server): Promise<number> {
  await new Promise<void>((ok) => server.listen(0, '127.0.0.1', ok));
  return (server.address() as AddressInfo).port;
}

beforeAll(async () => {
  api = createServer((req, res) => {
    let crudo = '';
    req.on('data', (parte) => (crudo += parte));
    req.on('end', () => {
      const { status, cuerpo } = responder(req, crudo ? JSON.parse(crudo) : {});
      res.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(cuerpo));
    });
  });
  const puertoApi = await escuchar(api);
  mcp = crearApp({ apiUrl: `http://127.0.0.1:${puertoApi}/v1`, timeoutMs: 3000 }).listen(0, '127.0.0.1');
  await new Promise((ok) => mcp.once('listening', ok));
  urlMcp = `http://127.0.0.1:${(mcp.address() as AddressInfo).port}`;
});

afterAll(() => {
  api.close();
  mcp.close();
});

let id = 0;
async function rpc(method: string, params: unknown = {}, key: string | null = KEY) {
  const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
  if (key) headers.Authorization = `Bearer ${key}`;
  const res = await fetch(`${urlMcp}/mcp`, { method: 'POST', headers, body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }) });
  return { status: res.status, cuerpo: (await res.json()) as any };
}
const llamar = (name: string, args: unknown = {}, key: string | null = KEY) => rpc('tools/call', { name, arguments: args }, key);

describe('transporte y autenticación', () => {
  it('rechaza sin Authorization con 401', async () => {
    const r = await rpc('tools/list', {}, null);
    expect(r.status).toBe(401);
    expect(r.cuerpo.error.message).toContain('Bearer');
  });

  it('GET /mcp responde 405 (sin estado)', async () => {
    const res = await fetch(`${urlMcp}/mcp`);
    expect(res.status).toBe(405);
  });

  it('health', async () => {
    const res = await fetch(`${urlMcp}/health`);
    expect(((await res.json()) as any).ok).toBe(true);
  });

  it('initialize devuelve nombre e instrucciones', async () => {
    const r = await rpc('initialize', { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'test', version: '1' } });
    expect(r.cuerpo.result.serverInfo.name).toBe('licitapp');
    expect(r.cuerpo.result.instructions).toContain('no es probabilidad');
    expect(r.cuerpo.result.instructions).toContain('confirmado: true');
    expect(r.cuerpo.result.instructions).toContain('ventana de silencio');
    expect(r.cuerpo.result.capabilities.prompts).toBeDefined();
  });

  it('lista las herramientas: las de consulta son de solo lectura y las de escritura no destructivas', async () => {
    const r = await rpc('tools/list');
    const herramientas = r.cuerpo.result.tools as any[];
    const lectura = ['analizar_oportunidad', 'buscar_licitaciones', 'donde_competir', 'estado_actualizacion', 'obtener_licitacion', 'oportunidades_empresa',
      'panorama_mercado', 'precios_para_ganar', 'simular_perfil', 'ver_cuenta', 'ver_cuentas', 'ver_oferta', 'ver_perfil', 'ver_seguimiento', 'ver_tareas'];
    const escritura = ['actualizar_item_oferta', 'cambiar_estado_licitacion', 'completar_oferta', 'guardar_tarea', 'registrar_nota'];
    expect(herramientas.map((t) => t.name).sort()).toEqual([...lectura, ...escritura].sort());
    for (const t of herramientas) {
      expect(t.annotations.readOnlyHint).toBe(lectura.includes(t.name));
      expect(t.annotations.destructiveHint).toBe(false);
    }
  });

  it('lista los prompts de los procesos del equipo y arma el de preparar una oferta', async () => {
    const r = await rpc('prompts/list');
    expect((r.cuerpo.result.prompts as any[]).map((p) => p.name).sort()).toEqual(['debrief_licitacion', 'preparar_oferta', 'registrar_reunion', 'revisar_pendientes']);
    const p = await rpc('prompts/get', { name: 'preparar_oferta', arguments: { codigo: '111-1-LE26' } });
    const texto = p.cuerpo.result.messages[0].content.text as string;
    expect(texto).toContain('ver_oferta (111-1-LE26)');
    expect(texto).toContain('Cita en cada ítem el archivo, la página');
    const d = await rpc('prompts/get', { name: 'debrief_licitacion', arguments: { codigo: '111-1-LE26', resultado: 'perdida' } });
    expect(d.cuerpo.result.messages[0].content.text).toContain('confirmado: true');
  });
});

describe('herramientas', () => {
  it('buscar_licitaciones reenvía la key y los filtros, y cita la fuente', async () => {
    recibidas.length = 0;
    const r = await llamar('buscar_licitaciones', { q: 'marketing digital', region: 'Valparaíso', limit: 5 });
    const res = r.cuerpo.result;
    expect(res.isError).toBeFalsy();
    expect(recibidas[0].auth).toBe(`Bearer ${KEY}`);
    expect(recibidas[0].url).toContain('q=marketing+digital');
    expect(recibidas[0].url).toContain('estado=activas');
    expect(recibidas[0].url).toContain('limit=5');
    const texto = res.content[0].text as string;
    expect(texto).toContain('Servicio de marketing digital');
    expect(texto).toContain('500 CLF (≈ $19.750.000)');
    expect(texto).toContain('10 oct 2026 15:00');
    expect(texto).toContain('cursor="eyJvIjoxMH0"');
    expect(texto).toContain('Fuente: Dirección ChileCompra');
    expect(res.structuredContent.resultados).toHaveLength(1);
  });

  it('valida límites de entrada (limit > 25)', async () => {
    const r = await llamar('buscar_licitaciones', { limit: 100 });
    const error = r.cuerpo.error ?? (r.cuerpo.result?.isError ? r.cuerpo.result : null);
    expect(error).toBeTruthy();
    expect(recibidas.some((x) => x.url.includes('limit=100'))).toBe(false);
  });

  it('valida el formato del código', async () => {
    const r = await llamar('obtener_licitacion', { codigo: "1' OR 1=1" });
    expect(r.cuerpo.error ?? r.cuerpo.result?.isError).toBeTruthy();
  });

  it('obtener_licitacion arma la ficha', async () => {
    const r = await llamar('obtener_licitacion', { codigo: '111-1-LE26' });
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('Criterios de evaluación: Precio ; Experiencia');
    expect(texto).toContain('UNSPSC 80141600');
  });

  it('no indexada no es error: informa que se solicitó', async () => {
    const r = await llamar('obtener_licitacion', { codigo: '999-9-LE26' });
    expect(r.cuerpo.result.isError).toBeFalsy();
    expect(r.cuerpo.result.content[0].text).toContain('se solicitó');
  });

  it('oportunidades_empresa muestra afinidad, evidencia y aviso', async () => {
    const r = await llamar('oportunidades_empresa', { desde: '2026-10-01' });
    const texto = r.cuerpo.result.content[0].text as string;
    expect(recibidas.at(-1)!.url).toContain('desde=2026-10-01');
    expect(texto).toContain('**Afinidad 85/100**');
    expect(texto).toContain('servicios 40/40: En el nombre: marketing digital');
    expect(texto).toContain('no probabilidad de adjudicación');
    expect(texto).toContain('Decisión del equipo: marcada relevante · seguimiento: interesa');
    expect(recibidas.at(-1)!.url).not.toContain('incluir_descartadas');
  });

  it('oportunidades_empresa puede incluir las descartadas', async () => {
    await llamar('oportunidades_empresa', { incluir_descartadas: true });
    expect(recibidas.at(-1)!.url).toContain('incluir_descartadas=1');
  });

  it('analizar_oportunidad muestra decisión, precio para ganar y checklist', async () => {
    const r = await llamar('analizar_oportunidad', { codigo: '111-1-LE26' });
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('Decisión: **REVISAR**');
    expect(texto).toContain('Precio para ganar: $5.415.009 – $6.034.201 (mediana $5.901.664), 76–85 % del monto estimado, según 140 licitaciones adjudicadas de este comprador');
    expect(texto).toContain('suelen competir 3 oferentes');
    expect(texto).toContain('- Cierre: 2026-10-10 15:00:00');
  });

  it('panorama_mercado reenvía los filtros y resume tamaño, tendencia y cuota', async () => {
    recibidas.length = 0;
    const r = await llamar('panorama_mercado', { region: 'Biobío' });
    expect(recibidas[0].url).toBe('/v1/panorama.php?region=Biob%C3%ADo');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('Adjudicado en 12 meses: $26.055 M (-27 % frente a los 12 anteriores');
    expect(texto).toContain('noviembre (441)');
    expect(texto).toContain('1. BLUE DIGITAL — $5.481 M (6,2 %)');
    expect(texto).toContain('sin adjudicaciones en el rubro');
    expect(r.cuerpo.result.structuredContent.cuota_mercado.concentracion_top10_pct).toBe(29);
  });

  it('donde_competir lista poca competencia, desiertas y contratos para arrebatar', async () => {
    const r = await llamar('donde_competir');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('24 % de las licitaciones del rubro tuvo un solo oferente');
    expect(texto).toContain('**I MUNICIPALIDAD DE AYSEN** (Municipalidades)');
    expect(texto).toContain('dominante: CONSULTORA REYES (65 %)');
    expect(texto).toContain('`858-71-LE26` Plan de medios');
    expect(texto).toContain('aún no vuelve a publicarse');
    expect(texto).toContain('lo tiene CRISTI MORA');
    expect(texto).toContain('posible re-licitación `5178-17-LE26`');
  });

  it('precios_para_ganar reenvía modalidad y monto, y advierte que es referencia', async () => {
    recibidas.length = 0;
    const r = await llamar('precios_para_ganar', { modalidad: 'licitacion', monto: 20000000, tipo_comprador: 'Municipalidades' });
    expect(recibidas[0].url).toContain('modalidad=licitacion');
    expect(recibidas[0].url).toContain('monto=20000000');
    expect(recibidas[0].url).toContain('tipo_comprador=Municipalidades');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('mediana el 82,4 % del monto estimado (rango típico 70,6 %–84 %)');
    expect(texto).toContain('7 o más: 63,6 %');
    expect(texto).toContain('entre $14.121.568 y $16.806.723');
    expect(texto).toContain('no la probabilidad de ganar');
  });

  it('ver_perfil muestra las listas y las pistas de calibración', async () => {
    const r = await llamar('ver_perfil');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('- Servicios (2): marketing; publicidad');
    expect(texto).toContain('- Exclusiones (1): obra civil');
    expect(texto).toContain('70-100 pts: 83 % sirve (5 sí / 1 no)');
    expect(texto).toContain('`1-1-LE26` Alumbrado público LED — MUNI (motivo: otro_rubro)');
  });

  it('simular_perfil envía las listas separadas por ";" y muestra el efecto sin guardar', async () => {
    recibidas.length = 0;
    const r = await llamar('simular_perfil', { agregar_servicios: ['producción de eventos', 'eventos; corporativos'], agregar_exclusiones: ['alumbrado'] });
    const url = new URL(recibidas[0].url, 'http://x');
    expect(url.pathname).toBe('/v1/simular_perfil.php');
    expect(url.searchParams.get('agregar_servicios')).toBe('producción de eventos;eventos, corporativos');
    expect(url.searchParams.get('agregar_exclusiones')).toBe('alumbrado');
    expect(url.searchParams.has('umbral')).toBe(false);
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('no se guardó nada');
    expect(texto).toContain('Abiertas sobre el umbral: 20 → 22 (+2)');
    expect(texto).toContain('`3515-11-LE26` Producción festival de la voz — MUNI LA CALERA (2026-09-29) ← producción de eventos');
    expect(texto).toContain('4305 → 17985 (+13680)');
    expect(texto).toContain('producción de eventos 13902');
    expect(texto).toContain('1. DITECSUR LIMITADA — 207 adjudicaciones');
  });

  it('simular_perfil valida los rubros UNSPSC antes de llamar a la API', async () => {
    recibidas.length = 0;
    const r = await llamar('simular_perfil', { agregar_rubros: ['abc'] });
    expect(r.cuerpo.error ?? r.cuerpo.result?.isError).toBeTruthy();
    expect(recibidas).toHaveLength(0);
  });

  it('valida los parámetros de precios (modalidad desconocida, monto negativo)', async () => {
    recibidas.length = 0;
    for (const args of [{ modalidad: 'subasta' }, { monto: -5 }]) {
      const r = await llamar('precios_para_ganar', args);
      expect(r.cuerpo.error ?? r.cuerpo.result?.isError).toBeTruthy();
    }
    expect(recibidas).toHaveLength(0);
  });

  it('estado_actualizacion solo entrega fechas y datos de la empresa, incluso ante una API anterior', async () => {
    const r = await llamar('estado_actualizacion');
    const resultado = r.cuerpo.result;
    expect(resultado.content[0].text).toContain('Oportunidades de tu empresa: 3');
    expect(resultado.structuredContent.oportunidades_cuenta.total).toBe(3);
    const completo = JSON.stringify(resultado);
    for (const privado of ['DIAGNOSTICO_PRIVADO', 'api_oficial', 'descargas_masivas', 'cuota_hoy', 'cola_detalles', 'en_cola', 'ticket_configurado']) {
      expect(completo).not.toContain(privado);
    }
  });

  it('una key rechazada por licitapp vuelve como error de herramienta', async () => {
    const r = await llamar('buscar_licitaciones', {}, 'lk_otra');
    expect(r.cuerpo.result.isError).toBe(true);
    expect(r.cuerpo.result.content[0].text).toContain('Autenticación rechazada por licitapp');
  });

  it('una clave con permiso de búsqueda no puede consultar datos privados de la empresa', async () => {
    expect((await llamar('buscar_licitaciones', {}, KEY_LIMITADA)).cuerpo.result.isError).toBeFalsy();
    const r = await llamar('oportunidades_empresa', {}, KEY_LIMITADA);
    expect(r.cuerpo.result.isError).toBe(true);
    expect(r.cuerpo.result.content[0].text).toContain('Permiso insuficiente');
    expect(r.cuerpo.result.structuredContent).toBeUndefined();
  });

  it('peticiones concurrentes mantienen la clave y empresa de cada conexión', async () => {
    const claves = Array.from({ length: 12 }, (_, i) => i % 2 ? KEY_OTRA : KEY);
    const respuestas = await Promise.all(claves.map(key => llamar('oportunidades_empresa', {}, key)));
    respuestas.forEach((r, i) => {
      expect(r.cuerpo.result.structuredContent.cuenta).toBe(claves[i] === KEY ? 'Cebra' : 'Otra empresa');
    });
  });

  it('parámetros de empresa y permisos del cliente nunca se reenvían como autorización', async () => {
    recibidas.length = 0;
    await llamar('oportunidades_empresa', { account_id: 99, cuenta: 'Otra empresa', permisos: ['admin'], rol: 'admin' });
    for (const req of recibidas) {
      expect(req.auth).toBe(`Bearer ${KEY}`);
      expect(req.url).not.toMatch(/account_id|cuenta|permisos|rol/);
    }
  });

  it('una herramienta no registrada no llega a la API', async () => {
    recibidas.length = 0;
    const r = await llamar('cambiar_seguimiento', { codigo: '111-1-LE26', seguimiento: 'ganada' });
    expect(r.cuerpo.error || r.cuerpo.result?.isError).toBeTruthy();
    expect(recibidas).toHaveLength(0);
  });

  it('API caída: error claro', async () => {
    const caido = crearApp({ apiUrl: 'http://127.0.0.1:1/v1', timeoutMs: 1000 }).listen(0, '127.0.0.1');
    await new Promise((ok) => caido.once('listening', ok));
    const res = await fetch(`http://127.0.0.1:${(caido.address() as AddressInfo).port}/mcp`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${KEY}` },
      body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'estado_actualizacion', arguments: {} } }),
    });
    const cuerpo = (await res.json()) as any;
    caido.close();
    expect(cuerpo.result.isError).toBe(true);
    expect(cuerpo.result.content[0].text).toContain('No se pudo conectar');
  });
});

describe('trabajo del equipo (agente)', () => {
  it('ver_seguimiento resume cada oferta con su carpeta y tareas', async () => {
    const r = await llamar('ver_seguimiento', { estado: 'preparando' });
    expect(recibidas.at(-1)!.url).toBe('/v1/seguimiento.php?estado=preparando');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('**Preparando oferta** · cierre 20 oct 2026 15:00 · Ana Pérez');
    expect(texto).toContain('requisitos 1/2 listos (1 excluyentes pendientes) · puntaje estimado 61.5');
    expect(texto).toContain('Equipo: Ana Pérez, Beto Soto');
  });

  it('ver_oferta muestra ids, fuentes, avisos y tareas', async () => {
    const r = await llamar('ver_oferta', { codigo: '111-1-LE26' });
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('Ventana de silencio');
    expect(texto).toContain('- [ ] [#1] Boleta de garantía de seriedad (garantia) · EXCLUYENTE · Beto Soto · tarea #40 pendiente · fuente: Bases.pdf, p. 12 «Garantía de seriedad por $500.000»');
    expect(texto).toContain('- [x] [#2] Declaración jurada (administrativo) · _sin fuente_');
    expect(texto).toContain('- [#4] Precio · ponderación 60 % · autoevaluación 70/100 · fuente: Bases.pdf, p. 15');
    expect(texto).toContain('garantía de seriedad: $500.000 (vence 20 ene 2027)');
    expect(texto).toContain('[#40] Requisito: Boleta de garantía de seriedad — 17 oct 2026 · Beto Soto');
    expect(r.cuerpo.result.structuredContent.requisitos).toHaveLength(2);
  });

  it('completar_oferta envía un POST JSON con los ítems y su fuente, y avisa si las ponderaciones no suman 100', async () => {
    recibidas.length = 0;
    const r = await llamar('completar_oferta', {
      codigo: '111-1-LE26', resumen: 'Campañas en redes', recomendacion: 'postular',
      requisitos: [{ titulo: 'Boleta de garantía', excluyente: true, tipo: 'garantia', responsable: 'Beto', fuente_archivo: 'Bases.pdf', fuente_pagina: '12', fuente_cita: 'Garantía' }],
      criterios: [{ titulo: 'Precio', ponderacion: 60, fuente_archivo: 'Bases.pdf', fuente_pagina: '15' }],
      crear_tareas: true,
    });
    const req = recibidas[0];
    expect(req.metodo).toBe('POST');
    expect(req.url).toBe('/v1/completar_oferta.php');
    expect(req.auth).toBe(`Bearer ${KEY}`);
    expect(req.cuerpo.requisitos[0]).toEqual({ titulo: 'Boleta de garantía', excluyente: true, tipo: 'garantia', responsable: 'Beto', fuente_archivo: 'Bases.pdf', fuente_pagina: '12', fuente_cita: 'Garantía' });
    expect(req.cuerpo.crear_tareas).toBe(true);
    expect(req.cuerpo).not.toHaveProperty('fechas');
    const texto = r.cuerpo.result.content[0].text as string;
    expect(texto).toContain('1 datos actualizados, 2 ítems nuevos, 1 tareas creadas');
    expect(texto).toContain('Las ponderaciones suman 90 %');
  });

  it('completar_oferta valida antes de llamar a la API (ponderación > 100, fecha mal escrita)', async () => {
    recibidas.length = 0;
    for (const args of [{ codigo: '111-1-LE26', criterios: [{ titulo: 'Precio', ponderacion: 150 }] }, { codigo: '111-1-LE26', fechas: [{ titulo: 'Cierre', fecha: '20/10/2026' }] }]) {
      const r = await llamar('completar_oferta', args);
      expect(r.cuerpo.error ?? r.cuerpo.result?.isError).toBeTruthy();
    }
    expect(recibidas).toHaveLength(0);
  });

  it('actualizar_item_oferta marca un requisito listo', async () => {
    recibidas.length = 0;
    const r = await llamar('actualizar_item_oferta', { codigo: '111-1-LE26', item_id: 1, estado: 'listo' });
    expect(recibidas[0].cuerpo).toEqual({ codigo: '111-1-LE26', item_id: 1, estado: 'listo' });
    expect(r.cuerpo.result.content[0].text).toContain('Ítem [#1] Boleta de garantía de seriedad actualizado · listo · Beto Soto · tarea #40 hecha.');
  });

  it('cambiar_estado_licitacion: postulada sin confirmación vuelve como aviso para preguntar; con confirmado pasa', async () => {
    recibidas.length = 0;
    const sin = await llamar('cambiar_estado_licitacion', { codigo: '111-1-LE26', estado: 'postulada' });
    expect(sin.cuerpo.result.isError).toBe(true);
    expect(sin.cuerpo.result.content[0].text).toContain('Falta la confirmación de la persona');
    expect(recibidas[0].cuerpo).not.toHaveProperty('confirmado');
    const con = await llamar('cambiar_estado_licitacion', { codigo: '111-1-LE26', estado: 'postulada', confirmado: true });
    expect(recibidas[1].cuerpo.confirmado).toBe(true);
    expect(con.cuerpo.result.content[0].text).toContain('`111-1-LE26` pasó de «preparando» a **Postulada**.');
  });

  it('guardar_tarea crea con Idempotency-Key estable (un reintento no duplica) y actualiza por id sin ella', async () => {
    recibidas.length = 0;
    const args = { titulo: 'Pedir boleta al banco', fecha: '2026-10-17', responsable: 'Beto', licitacion: '111-1-LE26' };
    const r = await llamar('guardar_tarea', args);
    await llamar('guardar_tarea', args);
    expect(recibidas[0].idempotencia).toMatch(/^mcp-[0-9a-f]{40}$/);
    expect(recibidas[1].idempotencia).toBe(recibidas[0].idempotencia);
    expect(r.cuerpo.result.content[0].text).toContain('Tarea creada:');
    await llamar('guardar_tarea', { ...args, titulo: 'Otra tarea' });
    expect(recibidas[2].idempotencia).not.toBe(recibidas[0].idempotencia);
    const cambio = await llamar('guardar_tarea', { id: 40, estado: 'hecha', resultado: 'Boleta entregada' });
    expect(recibidas[3].idempotencia).toBeUndefined();
    expect(recibidas[3].cuerpo).toEqual({ id: 40, estado: 'hecha', resultado: 'Boleta entregada' });
    expect(cambio.cuerpo.result.content[0].text).toContain('[#40]');
  });

  it('guardar_tarea sin título ni id no llega a la API', async () => {
    recibidas.length = 0;
    const r = await llamar('guardar_tarea', { fecha: '2026-10-17' });
    expect(r.cuerpo.result.isError).toBe(true);
    expect(recibidas).toHaveLength(0);
  });

  it('registrar_nota: un contacto en ventana de silencio vuelve explicado; una nota interna se registra', async () => {
    const reunion = await llamar('registrar_nota', { codigo: '7000', tipo: 'reunion', titulo: 'Reunión con la jefa' });
    expect(reunion.cuerpo.result.isError).toBe(true);
    expect(reunion.cuerpo.result.content[0].text).toContain('Ventana de silencio (probidad)');
    const nota = await llamar('registrar_nota', { licitacion: '111-1-LE26', tipo: 'debrief', titulo: 'Debrief: perdimos por precio' });
    expect(recibidas.at(-1)!.cuerpo).toEqual({ licitacion: '111-1-LE26', tipo: 'debrief', titulo: 'Debrief: perdimos por precio' });
    expect(nota.cuerpo.result.content[0].text).toContain('Registrado: debrief «Debrief: perdimos por precio»');
  });

  it('ver_tareas, ver_cuentas y ver_cuenta resumen lo pendiente y la ventana de silencio', async () => {
    recibidas.length = 0;
    const t = await llamar('ver_tareas', { mias: true, vista: 'hoy' });
    expect(recibidas[0].url).toBe('/v1/tareas.php?vista=hoy&mias=1');
    expect(t.cuerpo.result.content[0].text).toContain('Pendientes: 1 atrasadas · 2 para hoy');
    const cs = await llamar('ver_cuentas', { etapa: 'relacion' });
    expect(cs.cuerpo.result.content[0].text).toContain('próxima tarea: Preguntar por el foro (11 oct 2026) · 1 atrasadas');
    expect(cs.cuerpo.result.content[0].text).toContain('EN VENTANA DE SILENCIO');
    const c = await llamar('ver_cuenta', { codigo: '7000' });
    const texto = c.cuerpo.result.content[0].text as string;
    expect(texto).toContain('⚠ Ventana de silencio: solo foro.');
    expect(texto).toContain('Cómo evalúa (criterios publicados en 12 licitaciones): Precio 100 %');
    expect(texto).toContain('- Carla Díaz, Jefa de comunicaciones (Unidad requirente) · carla@muni.test');
    expect(texto).toContain('**Sugeridas por reglas** (no creadas)');
  });

  it('una key sin permiso no escribe: el 403 vuelve como error de herramienta', async () => {
    const r = await llamar('guardar_tarea', { titulo: 'x' }, KEY_LIMITADA);
    expect(r.cuerpo.result.isError).toBe(true);
    expect(r.cuerpo.result.content[0].text).toContain('Permiso insuficiente');
  });
});
