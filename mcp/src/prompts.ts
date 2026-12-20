/**
 * Prompts del servidor: los procesos del equipo escritos paso a paso, para que el agente los siga igual cada vez
 * (preparar una oferta, revisar pendientes, registrar una reunión y hacer el debrief de una licitación).
 */

import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import type { GetPromptResult } from '@modelcontextprotocol/sdk/types.js';
import { z } from 'zod';

function mensaje(lineas: string[]): GetPromptResult {
  return { messages: [{ role: 'user', content: { type: 'text', text: lineas.join('\n') } }] };
}

const codigoLicitacion = z.string().regex(/^[A-Za-z0-9][A-Za-z0-9-]{2,39}$/).describe('Código oficial de la licitación, p. ej. 1234-56-LE26');

export function registrarPrompts(server: McpServer): void {
  server.registerPrompt(
    'preparar_oferta',
    {
      title: 'Preparar una oferta',
      description: 'Lee las bases, completa la carpeta de oferta (requisitos, criterios, fechas, riesgos) con citas y deja las tareas listas.',
      argsSchema: { codigo: codigoLicitacion },
    },
    ({ codigo }) => mensaje([
      `Ayúdame a preparar la oferta para la licitación ${codigo}.`,
      `1. Revisa la carpeta con ver_oferta (${codigo}) y la ficha con obtener_licitacion.`,
      '2. Si en esta conversación no te he compartido las bases (y anexos), pídemelas: no completes nada que no esté en ellas.',
      '3. Al leerlas, usa completar_oferta con: resumen; requisitos (marca los excluyentes y su tipo); criterios de evaluación con su ponderación; '
        + 'fechas clave (preguntas, respuestas, visita, garantía, cierre, apertura); riesgos (multas, plazos, boletas, exigencias difíciles); '
        + 'y monto y vigencia de la garantía de seriedad. Cita en cada ítem el archivo, la página y un texto breve.',
      '4. Propón la autoevaluación de cada criterio (0–100, con su justificación en el detalle) y una recomendación (postular, revisar o no_postular) con motivo.',
      '5. Si sirve para el precio, usa analizar_oportunidad o precios_para_ganar (son referencia histórica, no probabilidad de ganar).',
      '6. Crea las tareas de los requisitos pendientes (crear_tareas) y asígnalas según lo que te diga del equipo.',
      '7. Cierra con lo crítico: excluyentes pendientes, próximas fechas, ponderaciones que no suman 100 % y quién hace qué.',
      'Si el organismo está en ventana de silencio, cualquier consulta va solo por el foro de Mercado Público.',
    ]),
  );

  server.registerPrompt(
    'revisar_pendientes',
    {
      title: 'Revisar mis pendientes',
      description: 'Tareas atrasadas y de hoy, ofertas en preparación y fechas clave próximas, priorizadas.',
    },
    () => mensaje([
      'Revisa mis pendientes.',
      '1. ver_tareas con mias: true (atrasadas, hoy y la semana) y ver_seguimiento.',
      '2. Ordena por urgencia: primero lo que vence hoy o está atrasado, luego cierres de ofertas en los próximos 7 días, '
        + 'requisitos excluyentes pendientes y fechas clave (foro, visita, garantía) cercanas.',
      '3. Dame una lista corta: qué hacer hoy, qué esta semana y qué está trabado.',
      '4. Si te cuento que algo ya está hecho, márcalo con guardar_tarea o actualizar_item_oferta; si una fecha cambió, reprográmala.',
      'No propongas contactar organismos en ventana de silencio.',
    ]),
  );

  server.registerPrompt(
    'registrar_reunion',
    {
      title: 'Registrar una reunión',
      description: 'Deja en el expediente de la cuenta una reunión, llamada o correo con el organismo y crea las tareas acordadas.',
      argsSchema: {
        comprador: z.string().regex(/^[A-Za-z0-9-]{1,20}$/).describe('Código del organismo comprador (de ver_cuentas)'),
        notas: z.string().min(1).max(20000).describe('Lo conversado, asistentes y acuerdos'),
      },
    },
    ({ comprador, notas }) => mensaje([
      `Registra esta interacción con el comprador ${comprador}:`,
      notas,
      `1. Revisa el expediente con ver_cuenta (${comprador}), sobre todo la ventana de silencio.`,
      '2. Si hay ventana de silencio vigente, no la registres como reunión, llamada ni correo: avísame (las consultas van por el foro).',
      '3. Si no, usa registrar_nota con el tipo que corresponda, la fecha, los asistentes y si fue por Ley del Lobby; '
        + 'en el cuerpo, un resumen claro: contexto, lo conversado, acuerdos y próximos pasos.',
      '4. Crea con guardar_tarea cada próximo paso acordado, con responsable y fecha.',
    ]),
  );

  server.registerPrompt(
    'debrief_licitacion',
    {
      title: 'Debrief de una licitación',
      description: 'Qué funcionó y qué no en una licitación ganada o perdida, registrado para la próxima.',
      argsSchema: {
        codigo: codigoLicitacion,
        resultado: z.enum(['ganada', 'perdida']).describe('Cómo terminó'),
      },
    },
    ({ codigo, resultado }) => mensaje([
      `Hagamos el debrief de la licitación ${codigo} (${resultado}).`,
      `1. Revisa la carpeta con ver_oferta (${codigo}) y la ficha con obtener_licitacion.`,
      `2. Si en Seguimiento aún no figura como ${resultado}, pregúntame si lo confirmo y solo con mi sí usa cambiar_estado_licitacion con confirmado: true.`,
      '3. Si te comparto el acta de evaluación o de adjudicación, compara nuestro puntaje por criterio con el del ganador y el precio; cita la página.',
      '4. Pregúntame qué funcionó, qué no y qué haríamos distinto.',
      `5. Regístralo con registrar_nota (tipo debrief, licitacion ${codigo}). Si el comprador no es cuenta objetivo, dímelo para agregarlo en el panel.`,
      '6. Crea con guardar_tarea lo que sigue: pedir retroalimentación por los canales formales, preparar la próxima licitación similar o la renovación del contrato.',
    ]),
  );
}
