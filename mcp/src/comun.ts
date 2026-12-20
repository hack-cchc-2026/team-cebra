/**
 * Lo que comparten las herramientas: esquemas de entrada repetidos, el armado del resultado y los errores de la API
 * como resultado de herramienta (el modelo puede explicarlos y, si corresponde, preguntar o corregir).
 */

import type { CallToolResult } from '@modelcontextprotocol/sdk/types.js';
import { z } from 'zod';
import { LicitappClient, LicitappError, type Parametros } from './licitappClient.js';

export const SOLO_LECTURA = { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false } as const;
/** Escribe en licitapp, a nombre de la persona dueña de la key, y todo se puede deshacer desde el panel. */
export const ESCRITURA = { readOnlyHint: false, destructiveHint: false, openWorldHint: false } as const;

export const codigo = z
  .string()
  .regex(/^[A-Za-z0-9][A-Za-z0-9-]{2,39}$/, 'Código oficial, p. ej. 1234-56-LE26')
  .describe('Código oficial de Mercado Público, p. ej. "1234-56-LE26"');
export const fechaIso = z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Formato AAAA-MM-DD');

export function resultado(texto: string, datos: unknown): CallToolResult {
  return { content: [{ type: 'text', text: texto }], structuredContent: datos as Record<string, unknown> };
}

const PREFIJOS: Record<string, string> = {
  confirmacion_requerida: 'Falta la confirmación de la persona',
  ventana_silencio: 'Ventana de silencio (probidad)',
  datos_invalidos: 'Datos inválidos',
  key_sin_usuario: 'Conexión no personal',
};

/** Errores de la API como resultado de herramienta (el modelo puede explicarlos), no como excepción. */
export function fallo(e: unknown): CallToolResult {
  if (e instanceof LicitappError) {
    if (e.codigo === 'no_indexada') {
      return { content: [{ type: 'text', text: e.message }] };
    }
    const prefijo = PREFIJOS[e.codigo]
      ?? (e.status === 401 ? 'Autenticación rechazada por licitapp' : e.status === 403 ? 'Permiso insuficiente en licitapp' : e.status === 429 ? 'Límite de solicitudes' : 'Error de licitapp');
    return { isError: true, content: [{ type: 'text', text: `${prefijo}: ${e.message}` }] };
  }
  return { isError: true, content: [{ type: 'text', text: `Error inesperado: ${(e as Error).message}` }] };
}

export async function consultar(
  client: LicitappClient,
  endpoint: string,
  params: Parametros,
  formatear: (data: any, meta: any) => string,
  depurar?: (data: any) => object,
  timeoutMs?: number,
): Promise<CallToolResult> {
  try {
    const r = await client.get(endpoint, params, timeoutMs);
    const datos = depurar ? depurar(r.data) : r.data;
    const meta = depurar ? { fuente: r.meta.fuente } : r.meta;
    return resultado(formatear(datos, meta), { ...(datos as object), meta });
  } catch (e) {
    return fallo(e);
  }
}

/** Escritura: quita los campos vacíos (undefined) y formatea la respuesta igual que una consulta. */
export async function escribir(
  client: LicitappClient,
  endpoint: string,
  cuerpo: Record<string, unknown>,
  formatear: (data: any, meta: any) => string,
  idempotencia?: string,
): Promise<CallToolResult> {
  try {
    const limpio = Object.fromEntries(Object.entries(cuerpo).filter(([, v]) => v !== undefined));
    const r = await client.post(endpoint, limpio, idempotencia);
    return resultado(formatear(r.data, r.meta), { ...(r.data as object), meta: r.meta });
  } catch (e) {
    return fallo(e);
  }
}
