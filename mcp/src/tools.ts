/**
 * Herramientas MCP de búsqueda y mercado: las 5 de la propuesta (licitaciones, oportunidades, análisis y estado), 3 de
 * inteligencia de mercado (panorama, dónde competir y precios para ganar) y las del perfil. Todas son de solo lectura y
 * consultan el índice local de licitapp: ninguna dispara llamadas a ChileCompra en línea. Las de trabajo del equipo
 * (seguimiento, carpetas de oferta, tareas y cuentas) están en agente.ts.
 */

import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { z } from 'zod';
import { codigo, consultar, fechaIso, SOLO_LECTURA } from './comun.js';
import * as f from './format.js';
import { LicitappClient, type Parametros } from './licitappClient.js';

const limit = z.number().int().min(1).max(25).default(10).describe('Resultados por página (máx. 25)');
const cursor = z.string().max(200).optional().describe('Cursor de la página siguiente (viene en la respuesta anterior)');
/** Lista de términos para simular el perfil: se envía separada por ";". */
const terminos = (descripcion: string) => z.array(z.string().min(1).max(80)).max(30).optional().describe(descripcion);
/** La simulación reevalúa el mercado de 36 meses: puede tardar más que una consulta normal. */
const TIMEOUT_SIMULACION_MS = 45000;

const filtrosMercado = {
  region: z.string().max(100).optional().describe('Parte del nombre de la región, p. ej. "Biobío", "Metropolitana"'),
  tipo_comprador: z.string().max(60).optional().describe('Tipo de comprador, p. ej. "Municipalidades", "Hospitales", "Universidades", "Ministerios"'),
};

export function registrarHerramientas(server: McpServer, client: LicitappClient): void {
  server.registerTool(
    'buscar_licitaciones',
    {
      title: 'Buscar licitaciones',
      description:
        'Busca licitaciones de Mercado Público (Chile) en el índice local de licitapp, con filtros y paginación. ' +
        'Por defecto solo abiertas (estado="activas"); usar "todas", "cerradas" o "adjudicadas" para histórico. ' +
        'Cada resultado trae fuente y fechas: menciónalas al responder.',
      inputSchema: {
        q: z.string().max(200).optional().describe('Texto libre (servicios, productos, objeto). Hasta 4 palabras: exige todas.'),
        estado: z.enum(['activas', 'cerradas', 'adjudicadas', 'todas']).default('activas'),
        region: z.string().max(100).optional().describe('Parte del nombre de la región, p. ej. "Metropolitana", "Biobío"'),
        tipo: z.string().max(3).optional().describe('Tipo de licitación: L1 (<100 UTM), LE (100–1.000), LP (≥1.000), LR (≥5.000)…'),
        organismo: z.string().max(100).optional().describe('Parte del nombre del organismo comprador'),
        monto_min: z.number().nonnegative().optional().describe('Monto estimado mínimo en CLP (conversión aproximada)'),
        monto_max: z.number().nonnegative().optional().describe('Monto estimado máximo en CLP (conversión aproximada)'),
        cierre_desde: fechaIso.optional().describe('Cierre desde (AAAA-MM-DD)'),
        cierre_hasta: fechaIso.optional().describe('Cierre hasta (AAAA-MM-DD)'),
        limit,
        cursor,
      },
      annotations: { title: 'Buscar licitaciones', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'licitaciones.php', args, f.textoBusqueda),
  );

  server.registerTool(
    'obtener_licitacion',
    {
      title: 'Obtener licitación',
      description:
        'Ficha completa de una licitación por su código oficial: estado, montos, fechas, líneas (UNSPSC), criterios de evaluación ' +
        'cuando existen y cambios registrados. Si no está indexada, licitapp solicita su actualización para el próximo refresco.',
      inputSchema: { codigo },
      annotations: { title: 'Obtener licitación', ...SOLO_LECTURA },
    },
    async ({ codigo }) => consultar(client, 'licitacion.php', { codigo }, f.textoFicha),
  );

  server.registerTool(
    'oportunidades_empresa',
    {
      title: 'Oportunidades para mi empresa',
      description:
        'Licitaciones ABIERTAS ordenadas por afinidad con el perfil comercial de la empresa dueña de la API key ' +
        '(servicios, rubros, sector, región, presupuesto, capacidades). Explica cada puntaje con evidencia y datos faltantes. ' +
        'El puntaje mide afinidad, NO probabilidad de adjudicación. Usar "desde" para lo publicado recientemente. ' +
        'Omite las que el equipo marcó como no relevantes, descartadas o perdidas en el panel, salvo incluir_descartadas.',
      inputSchema: {
        umbral: z.number().int().min(0).max(100).optional().describe('Puntaje mínimo 0–100 (por defecto, el del perfil)'),
        desde: fechaIso.optional().describe('Solo publicadas desde esta fecha (AAAA-MM-DD)'),
        incluir_descartadas: z.boolean().optional().describe('Incluir las marcadas como no relevantes, descartadas o perdidas'),
        limit,
        cursor,
      },
      annotations: { title: 'Oportunidades para mi empresa', ...SOLO_LECTURA },
    },
    async ({ incluir_descartadas, ...args }) =>
      consultar(client, 'oportunidades.php', { ...args, incluir_descartadas: incluir_descartadas ? 1 : undefined }, f.textoOportunidades),
  );

  server.registerTool(
    'analizar_oportunidad',
    {
      title: 'Analizar oportunidad',
      description:
        'Analiza una licitación contra el perfil de la empresa: afinidad por factor con evidencia, datos faltantes, ' +
        'checklist de revisión (cierre, criterios, monto, requisitos de bases) y una decisión: REVISAR, DESCARTADA, ' +
        'SIN AFINIDAD o NO DISPONIBLE. Aún no lee las bases: una persona debe validar antes de ofertar.',
      inputSchema: { codigo },
      annotations: { title: 'Analizar oportunidad', ...SOLO_LECTURA },
    },
    async ({ codigo }) => consultar(client, 'analizar.php', { codigo }, f.textoAnalisis),
  );

  server.registerTool(
    'estado_actualizacion',
    {
      title: 'Estado de actualización',
      description:
        'Frescura del índice público, último refresco de licitaciones, oportunidades de la empresa conectada y, ' +
        'si se indica un código, la antigüedad de esa licitación. No entrega diagnósticos internos del sistema.',
      inputSchema: { codigo: codigo.optional() },
      annotations: { title: 'Estado de actualización', ...SOLO_LECTURA },
    },
    async ({ codigo }) => consultar(client, 'estado.php', { codigo }, f.textoEstado, f.estadoParaCliente),
  );

  server.registerTool(
    'panorama_mercado',
    {
      title: 'Panorama del rubro',
      description:
        'Mercado del rubro de la empresa (según su perfil) en los últimos 36 meses: monto adjudicado y licitaciones de los ' +
        'últimos 12 meses frente a los 12 anteriores, monto por año, meses con más publicaciones, regiones y tipos de comprador, ' +
        'y cuota de mercado (los 10 proveedores que más ganan y la posición de la empresa). Para "¿cuánto vale mi mercado?", ' +
        '"¿quién domina mi rubro?" o "¿cuándo se compra?".',
      inputSchema: filtrosMercado,
      annotations: { title: 'Panorama del rubro', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'panorama.php', args, f.textoPanorama),
  );

  server.registerTool(
    'donde_competir',
    {
      title: 'Dónde competir con ventaja',
      description:
        'Negocios más fáciles de ganar en el rubro: compradores con poca competencia (y su proveedor dominante), licitaciones ' +
        'desiertas o revocadas del último año (y si volvieron a publicarse) y contratos de la competencia que vencen en las ' +
        'cuentas objetivo de la empresa. Para "¿dónde compito con menos competencia?" o "¿qué contratos puedo quitarle a la competencia?".',
      inputSchema: filtrosMercado,
      annotations: { title: 'Dónde competir con ventaja', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'competencia.php', args, f.textoCompetencia),
  );

  server.registerTool(
    'precios_para_ganar',
    {
      title: 'Precios para ganar',
      description:
        'A qué precio se gana en el rubro: precio ganador como % del monto publicado (estimado de la licitación o disponible ' +
        'de la Compra Ágil), cuántas veces ganó la oferta más baja y cómo baja el precio con más competidores. Con "monto" ' +
        'devuelve el rango en pesos. Es una referencia histórica, no la probabilidad de ganar. Para una licitación puntual, ' +
        'analizar_oportunidad ya incluye su rango según su comprador.',
      inputSchema: {
        ...filtrosMercado,
        modalidad: z.enum(['licitacion', 'compra_agil']).optional().describe('Solo una modalidad (por defecto, ambas)'),
        monto: z.number().positive().max(1e13).optional().describe('Monto publicado en CLP, para traducir el rango a pesos'),
      },
      annotations: { title: 'Precios para ganar', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'precios.php', args, f.textoPrecios),
  );

  server.registerTool(
    'ver_perfil',
    {
      title: 'Ver perfil y calibración',
      description:
        'Perfil comercial de la empresa (servicios, términos genéricos, rubros UNSPSC, exclusiones, capacidades, regiones, montos, ' +
        'umbral) y señales para calibrarlo: precisión por tramo de puntaje según lo que el equipo marcó, motivos de "no aplica", ' +
        'omisiones y ejemplos de lo que sirvió y lo que no. Punto de partida para mejorar el perfil con simular_perfil.',
      inputSchema: {},
      annotations: { title: 'Ver perfil y calibración', ...SOLO_LECTURA },
    },
    async () => consultar(client, 'perfil.php', {}, f.textoPerfil),
  );

  server.registerTool(
    'simular_perfil',
    {
      title: 'Simular cambios al perfil',
      description:
        'Prueba cambios al perfil SIN GUARDARLOS y muestra su efecto: licitaciones abiertas que entran o salen del umbral y ' +
        'mercado de 36 meses (cuántas licitaciones, ejemplos de las que entran y salen con el término que las trae, aporte de ' +
        'cada término y competidores resultantes). Úsalo para calibrar: un término que trae muchas licitaciones ajenas al ' +
        'negocio es ruido (quitarlo o excluir lo que arrastra); competidores que no son del rubro indican un perfil demasiado ' +
        'amplio. Itera hasta que los ejemplos y competidores se vean bien. No modifica nada: el usuario aplica el perfil en el ' +
        'panel (Perfil de empresa).',
      inputSchema: {
        agregar_servicios: terminos('Servicios o productos a agregar (frases específicas, p. ej. "producción de eventos")'),
        quitar_servicios: terminos('Servicios a quitar del perfil'),
        agregar_exclusiones: terminos('Términos que descartan una licitación (p. ej. "alumbrado", "obra civil")'),
        quitar_exclusiones: terminos('Exclusiones a quitar'),
        agregar_rubros: z.array(z.string().regex(/^\d{2,8}$/, 'Código UNSPSC de 2 a 8 dígitos')).max(30).optional().describe('Códigos UNSPSC a agregar'),
        quitar_rubros: z.array(z.string().regex(/^\d{2,8}$/)).max(30).optional().describe('Códigos UNSPSC a quitar'),
        agregar_genericos: terminos('Términos genéricos a agregar (suman poco solos, p. ej. "taller", "curso")'),
        quitar_genericos: terminos('Términos genéricos a quitar'),
        umbral: z.number().int().min(0).max(100).optional().describe('Puntaje mínimo de afinidad a simular'),
      },
      annotations: { title: 'Simular cambios al perfil', ...SOLO_LECTURA },
    },
    async (args) => {
      const params: Parametros = { umbral: args.umbral };
      for (const [clave, valor] of Object.entries(args)) {
        if (Array.isArray(valor) && valor.length) params[clave] = valor.map((t) => t.replace(/;/g, ',')).join(';');
      }
      return consultar(client, 'simular_perfil.php', params, f.textoSimulacion, undefined, TIMEOUT_SIMULACION_MS);
    },
  );
}
