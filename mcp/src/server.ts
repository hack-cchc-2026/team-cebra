/**
 * Servidor MCP por Streamable HTTP SIN ESTADO: cada POST /mcp crea su propio servidor y transporte,
 * responde en JSON (sin SSE) y termina. Así tolera reinicios de Passenger y proxies que cortan streams.
 */

import express, { type Request, type Response } from 'express';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/streamableHttp.js';
import { LicitappClient } from './licitappClient.js';
import { registrarHerramientasAgente } from './agente.js';
import { registrarPrompts } from './prompts.js';
import { registrarHerramientas } from './tools.js';

export const VERSION = '0.1.0';

const INSTRUCCIONES = [
  'licitapp consulta licitaciones de Mercado Público (Chile) desde un índice local actualizado por descargas masivas diarias',
  'y por la API oficial de ChileCompra; no son consultas en tiempo real.',
  'Al responder: cita la fuente (Dirección ChileCompra) y las fechas de cierre y actualización;',
  'aclara que el puntaje de afinidad no es probabilidad de adjudicación;',
  'no inventes requisitos que no estén en los datos y recomienda revisar las bases antes de ofertar.',
  'Para "¿qué oportunidades hay para mi empresa?" usa oportunidades_empresa; para buscar por tema, buscar_licitaciones.',
  'Para preguntas de mercado usa panorama_mercado (tamaño, tendencia, cuota), donde_competir (poca competencia, desiertas,',
  'contratos para arrebatar) y precios_para_ganar (a qué precio se gana); los precios son referencia histórica, no probabilidad de ganar.',
  'Para mejorar o crear el perfil de la empresa: ver_perfil y luego simular_perfil, iterando hasta que los ejemplos y los competidores',
  'se vean del rubro; las simulaciones no guardan nada: indica al usuario qué cambios aplicar en el panel (Perfil de empresa).',
  'Para trabajar las ofertas: ver_seguimiento, ver_oferta, ver_tareas, ver_cuentas y ver_cuenta. Con una key personal con',
  'permiso de escritura puedes completar la carpeta de oferta (completar_oferta, actualizar_item_oferta), mover estados',
  '(cambiar_estado_licitacion), crear y cerrar tareas (guardar_tarea) y registrar notas y reuniones (registrar_nota): se',
  'aplica directo a nombre de la persona, queda en la bitácora y se puede deshacer en el panel; di siempre qué cambiaste.',
  'Al completar la carpeta desde las bases, cita archivo, página y texto de cada dato y no inventes lo que no esté.',
  'Postulada, ganada y perdida exigen preguntarle antes a la persona: envía confirmado: true solo tras su sí explícito.',
  'Probidad: si el organismo está en ventana de silencio (licitación publicada o en evaluación), solo se le consulta por el',
  'foro de Mercado Público; no propongas reuniones, llamadas ni correos con él. Las reuniones con autoridades van por Ley del Lobby.',
].join(' ');

export function crearServidorMcp(client: LicitappClient): McpServer {
  const server = new McpServer({ name: 'licitapp', version: VERSION }, { instructions: INSTRUCCIONES });
  registrarHerramientas(server, client);
  registrarHerramientasAgente(server, client);
  registrarPrompts(server);
  return server;
}

export interface OpcionesApp {
  apiUrl: string;
  timeoutMs?: number;
  fetchImpl?: typeof fetch;
}

function errorRpc(res: Response, status: number, code: number, message: string): void {
  res.status(status).json({ jsonrpc: '2.0', error: { code, message }, id: null });
}

export function crearApp(opciones: OpcionesApp): express.Express {
  const app = express();
  app.disable('x-powered-by');
  app.use(express.json({ limit: '1mb' }));

  app.get('/health', (_req, res) => {
    res.json({ ok: true, servicio: 'licitapp-mcp', version: VERSION });
  });

  app.post('/mcp', async (req: Request, res: Response) => {
    const authorization = req.headers.authorization;
    if (!authorization || !/^Bearer\s+\S+$/i.test(authorization)) {
      res.set('WWW-Authenticate', 'Bearer');
      errorRpc(res, 401, -32001, 'Falta el header Authorization: Bearer <api key de licitapp>');
      return;
    }
    const client = new LicitappClient(opciones.apiUrl, authorization, opciones.timeoutMs, opciones.fetchImpl);
    const server = crearServidorMcp(client);
    const transport = new StreamableHTTPServerTransport({ sessionIdGenerator: undefined, enableJsonResponse: true });
    res.on('close', () => {
      void transport.close();
      void server.close();
    });
    try {
      await server.connect(transport);
      await transport.handleRequest(req, res, req.body);
    } catch (e) {
      console.error('[licitapp-mcp] error atendiendo /mcp:', (e as Error).message);
      if (!res.headersSent) {
        errorRpc(res, 500, -32603, 'Error interno del servidor MCP');
      }
    }
  });

  const sinEstado = (_req: Request, res: Response) => {
    res.set('Allow', 'POST');
    errorRpc(res, 405, -32000, 'Método no permitido: este servidor MCP es sin estado (solo POST /mcp)');
  };
  app.get('/mcp', sinEstado);
  app.delete('/mcp', sinEstado);

  return app;
}
