/**
 * Herramientas de trabajo del equipo: el agente ve el seguimiento, las carpetas de oferta, las tareas y las cuentas
 * objetivo, y escribe directo (completa la carpeta al leer las bases, marca requisitos, mueve estados, crea y cierra
 * tareas, registra notas). Cada escritura queda a nombre de la persona dueña de la key, en la bitácora, y se puede
 * deshacer desde el panel. Solo postulada, ganada y perdida exigen la confirmación explícita de la persona.
 * Para escribir, la key debe ser personal y tener el permiso cuentas:escribir (lo valida la API).
 */

import { createHash } from 'node:crypto';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { z } from 'zod';
import { codigo, consultar, ESCRITURA, escribir, SOLO_LECTURA } from './comun.js';
import * as f from './formatAgente.js';
import { LicitappClient } from './licitappClient.js';

const codigoComprador = z.string().regex(/^[A-Za-z0-9-]{1,20}$/, 'Código del organismo (campo "codigo" de ver_cuentas)')
  .describe('Código del organismo comprador (campo "codigo" de ver_cuentas)');
const fechaDia = z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Formato AAAA-MM-DD');
const fechaHora = z.string().regex(/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2})?$/, 'Formato AAAA-MM-DD o AAAA-MM-DD HH:MM');
const porcentaje = z.number().min(0).max(100);
const responsable = z.string().min(1).max(120).describe('Nombre o correo de alguien del equipo (ver "Equipo" en la respuesta de ver_oferta o ver_tareas)');

/** De dónde sale cada dato de las bases: obligatorio citarlo para que el equipo lo verifique. */
const fuente = {
  fuente_archivo: z.string().max(200).optional().describe('Archivo de donde sale (p. ej. "Bases administrativas.pdf")'),
  fuente_pagina: z.string().max(20).optional().describe('Página o sección (p. ej. "12" o "4.2")'),
  fuente_cita: z.string().max(500).optional().describe('Texto breve citado de las bases'),
};
const requisito = z.object({
  titulo: z.string().min(1).max(300),
  detalle: z.string().max(5000).optional(),
  tipo: z.enum(['administrativo', 'tecnico', 'economico', 'garantia', 'otro']).optional(),
  excluyente: z.boolean().optional().describe('true si no cumplirlo deja la oferta fuera de bases'),
  responsable: responsable.optional(),
  ...fuente,
});
const criterio = z.object({
  titulo: z.string().min(1).max(300),
  detalle: z.string().max(5000).optional().describe('Cómo se asigna el puntaje (tramos, fórmula)'),
  ponderacion: porcentaje.optional().describe('Peso del criterio en % (las ponderaciones deben sumar 100)'),
  autoevaluacion: porcentaje.optional().describe('Cuánto obtendría la empresa en este criterio, de 0 a 100, con su justificación en detalle'),
  ...fuente,
});
const fechaClave = z.object({
  titulo: z.string().min(1).max(300),
  tipo: z.enum(['preguntas', 'respuestas', 'visita', 'garantia', 'cierre', 'apertura', 'adjudicacion', 'otra']).optional(),
  fecha: fechaHora,
  detalle: z.string().max(5000).optional(),
  ...fuente,
});
const riesgo = z.object({
  titulo: z.string().min(1).max(300),
  tipo: z.enum(['alto', 'medio', 'bajo']).optional().describe('Gravedad'),
  detalle: z.string().max(5000).optional().describe('Por qué es un riesgo y cómo mitigarlo'),
  ...fuente,
});

/** Misma escritura el mismo día = misma clave: si el modelo repite la llamada, la API no duplica la tarea o la nota. */
function claveIdempotencia(datos: unknown): string {
  const dia = new Date().toISOString().slice(0, 10);
  return 'mcp-' + createHash('sha256').update(dia + JSON.stringify(datos)).digest('hex').slice(0, 40);
}

export function registrarHerramientasAgente(server: McpServer, client: LicitappClient): void {
  /* ---------------------------------------------------------------- lectura */

  server.registerTool(
    'ver_seguimiento',
    {
      title: 'Ver seguimiento',
      description:
        'Las licitaciones que la empresa está trabajando (Interesa, Preparando oferta, Postulada y las ganadas o perdidas de ' +
        'los últimos 30 días): cierre, responsable, cómo va su carpeta de oferta (requisitos listos, excluyentes pendientes, ' +
        'puntaje estimado, próxima fecha clave) y tareas pendientes. Para "¿en qué estamos?" o "¿qué ofertas tenemos abiertas?".',
      inputSchema: { estado: z.enum(['interesa', 'preparando', 'postulada', 'ganada', 'perdida']).optional().describe('Solo un estado') },
      annotations: { title: 'Ver seguimiento', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'seguimiento.php', args, f.textoSeguimiento),
  );

  server.registerTool(
    'ver_oferta',
    {
      title: 'Ver carpeta de oferta',
      description:
        'Carpeta de oferta de una licitación: datos públicos, estado en Seguimiento, resumen de las bases y recomendación, ' +
        'monto a ofertar y garantía, requisitos (con estado, si son excluyentes y el documento que los respalda), criterios ' +
        '(ponderación y autoevaluación), fechas clave y riesgos, cada uno con su id y su fuente; documentos subidos (solo ' +
        'nombre), tareas pendientes, el equipo y los últimos cambios. Úsala antes de completar o actualizar la carpeta.',
      inputSchema: { codigo },
      annotations: { title: 'Ver carpeta de oferta', ...SOLO_LECTURA },
    },
    async ({ codigo }) => consultar(client, 'oferta.php', { codigo }, f.textoOferta),
  );

  server.registerTool(
    'ver_tareas',
    {
      title: 'Ver tareas',
      description:
        'Tareas del equipo (de ofertas, de cuentas y generales) con su id, fecha y responsable, más el resumen de atrasadas, ' +
        'de hoy y de la semana. Filtros: vista (atrasadas, hoy, semana, despues, sin_fecha, hechas; sin vista, todas las ' +
        'pendientes), mias (las de la persona conectada), licitacion, cuenta o texto. Para "¿qué tengo pendiente?".',
      inputSchema: {
        vista: z.enum(['atrasadas', 'hoy', 'semana', 'despues', 'sin_fecha', 'hechas']).optional(),
        mias: z.boolean().optional().describe('Solo las de la persona dueña de la conexión'),
        licitacion: codigo.optional().describe('Solo las de esta licitación (código oficial)'),
        cuenta: codigoComprador.optional().describe('Solo las de esta cuenta objetivo (código del comprador)'),
        q: z.string().max(80).optional().describe('Texto en la tarea, el comprador o la licitación'),
      },
      annotations: { title: 'Ver tareas', ...SOLO_LECTURA },
    },
    async ({ mias, ...args }) => consultar(client, 'tareas.php', { ...args, mias: mias ? 1 : undefined }, f.textoTareas),
  );

  server.registerTool(
    'ver_cuentas',
    {
      title: 'Ver cuentas objetivo',
      description:
        'Los compradores que el equipo trabaja como cuentas objetivo: etapa de la relación, responsable, puntaje, próxima ' +
        'tarea, atrasadas, última interacción y si están en ventana de silencio (no se les puede contactar fuera del foro).',
      inputSchema: {
        q: z.string().max(80).optional().describe('Parte del nombre del organismo'),
        etapa: z.enum(['identificada', 'contacto', 'relacion', 'cliente']).optional(),
      },
      annotations: { title: 'Ver cuentas objetivo', ...SOLO_LECTURA },
    },
    async (args) => consultar(client, 'cuentas.php', args, f.textoCuentas),
  );

  server.registerTool(
    'ver_cuenta',
    {
      title: 'Ver expediente de cuenta',
      description:
        'Expediente de una cuenta objetivo: objetivo y meta, ventana de silencio, cómo evalúa el comprador (criterios que más ' +
        'usa), contactos, tareas pendientes y sugeridas, registros recientes (reuniones, llamadas, notas, debriefs), ' +
        'licitaciones en seguimiento y contratos por vencer.',
      inputSchema: { codigo: codigoComprador },
      annotations: { title: 'Ver expediente de cuenta', ...SOLO_LECTURA },
    },
    async ({ codigo }) => consultar(client, 'cuenta.php', { codigo }, f.textoCuenta),
  );

  /* ---------------------------------------------------------------- escritura */

  server.registerTool(
    'completar_oferta',
    {
      title: 'Completar carpeta de oferta',
      description:
        'Completa de una vez la carpeta de oferta con lo que sacas de las bases que la persona te compartió: resumen, ' +
        'recomendación (postular, revisar o no_postular, con motivo), monto a ofertar, garantía de seriedad y las listas de ' +
        'requisitos, criterios de evaluación, fechas clave y riesgos. CITA SIEMPRE la fuente de cada ítem (archivo, página ' +
        'y texto breve) y no inventes nada que no esté en las bases. Un ítem con el mismo título se actualiza, no se ' +
        'duplica. crear_tareas: una tarea por requisito pendiente (3 días antes del cierre). Si la licitación no estaba en ' +
        'Seguimiento, queda en "Interesa". Se aplica directo, a nombre de la persona, y se puede deshacer en el panel.',
      inputSchema: {
        codigo,
        resumen: z.string().max(20000).optional().describe('Resumen de las bases: objeto, alcance, plazos, condiciones relevantes'),
        recomendacion: z.enum(['postular', 'revisar', 'no_postular']).optional(),
        recomendacion_motivo: z.string().max(1000).optional(),
        monto_oferta: z.number().nonnegative().max(1e13).optional().describe('Monto a ofertar en CLP (solo si la persona lo definió)'),
        garantia_seriedad_monto: z.number().nonnegative().max(1e13).optional().describe('Monto de la garantía de seriedad en CLP'),
        garantia_seriedad_vence: fechaDia.optional().describe('Vigencia mínima de la garantía de seriedad (AAAA-MM-DD)'),
        requisitos: z.array(requisito).max(100).optional(),
        criterios: z.array(criterio).max(100).optional(),
        fechas: z.array(fechaClave).max(100).optional(),
        riesgos: z.array(riesgo).max(100).optional(),
        crear_tareas: z.boolean().optional().describe('Crear una tarea por cada requisito pendiente que no tenga'),
      },
      annotations: { title: 'Completar carpeta de oferta', ...ESCRITURA, idempotentHint: true },
    },
    async (args) => escribir(client, 'completar_oferta.php', args, f.textoCompletarOferta),
  );

  server.registerTool(
    'actualizar_item_oferta',
    {
      title: 'Actualizar ítem de la carpeta',
      description:
        'Cambia un ítem de la carpeta de oferta por su id (de ver_oferta): marcar un requisito o riesgo listo, pendiente o ' +
        'no_aplica (al marcarlo listo se cierra su tarea), asignar responsable, ajustar la autoevaluación de un criterio, ' +
        'mover una fecha o corregir título, detalle o fuente. quitar: true lo saca de la carpeta (se puede deshacer).',
      inputSchema: {
        codigo,
        item_id: z.number().int().positive(),
        estado: z.enum(['pendiente', 'listo', 'no_aplica']).optional().describe('Solo requisitos y riesgos'),
        titulo: z.string().min(1).max(300).optional(),
        detalle: z.string().max(5000).optional(),
        tipo: z.string().max(30).optional(),
        excluyente: z.boolean().optional(),
        ponderacion: porcentaje.optional(),
        autoevaluacion: porcentaje.optional(),
        fecha: fechaHora.optional(),
        responsable: responsable.optional(),
        ...fuente,
        quitar: z.boolean().optional().describe('Sacar el ítem de la carpeta'),
      },
      annotations: { title: 'Actualizar ítem de la carpeta', ...ESCRITURA, idempotentHint: true },
    },
    async (args) => escribir(client, 'item_oferta.php', args, f.textoItem),
  );

  server.registerTool(
    'cambiar_estado_licitacion',
    {
      title: 'Cambiar estado en Seguimiento',
      description:
        'Mueve una licitación en Seguimiento: interesa, preparando (preparando oferta), postulada, ganada, perdida o ' +
        'descartada. POSTULADA, GANADA y PERDIDA cierran el ciclo: antes pregúntale a la persona y envía confirmado: true ' +
        'solo después de su "sí" explícito en esta conversación; sin eso la API responde que falta la confirmación. ' +
        'Queda en la bitácora y se puede deshacer.',
      inputSchema: {
        codigo,
        estado: z.enum(['interesa', 'preparando', 'postulada', 'ganada', 'perdida', 'descartada']),
        confirmado: z.boolean().optional().describe('true solo si la persona confirmó explícitamente postulada, ganada o perdida'),
      },
      annotations: { title: 'Cambiar estado en Seguimiento', ...ESCRITURA, idempotentHint: true },
    },
    async (args) => escribir(client, 'estado_licitacion.php', args, f.textoEstadoLicitacion),
  );

  server.registerTool(
    'guardar_tarea',
    {
      title: 'Crear o actualizar tarea',
      description:
        'Sin id, crea una tarea (titulo obligatorio) con fecha, responsable y, si corresponde, la licitación o la cuenta ' +
        'objetivo; le llega al responsable en el resumen diario, en Google Chat y en el panel. Con id (de ver_tareas o ' +
        'ver_oferta), la cambia: reprogramar, reasignar, marcar hecha o cancelada, anotar el resultado. Las tareas de ' +
        'contacto con un organismo en ventana de silencio quedan en pausa: no propongas reuniones ni llamadas.',
      inputSchema: {
        id: z.number().int().positive().optional().describe('Id de la tarea a cambiar; sin id se crea una nueva'),
        titulo: z.string().min(1).max(200).optional(),
        detalle: z.string().max(5000).optional(),
        fecha: fechaDia.optional().describe('Fecha límite (AAAA-MM-DD)'),
        responsable: responsable.optional(),
        licitacion: codigo.optional().describe('Licitación a la que pertenece (al crear)'),
        cuenta: codigoComprador.optional().describe('Cuenta objetivo a la que pertenece (al crear)'),
        estado: z.enum(['pendiente', 'hecha', 'cancelada']).optional(),
        resultado: z.string().max(2000).optional().describe('Qué se logró o por qué se cancela'),
      },
      annotations: { title: 'Crear o actualizar tarea', ...ESCRITURA, idempotentHint: false },
    },
    async (args) => {
      if (!args.id && !args.titulo) {
        return { isError: true, content: [{ type: 'text', text: 'Para crear una tarea indica el titulo (o el id para cambiar una existente).' }] };
      }
      return escribir(client, 'tarea.php', args, f.textoTarea, args.id ? undefined : claveIdempotencia(args));
    },
  );

  server.registerTool(
    'registrar_nota',
    {
      title: 'Registrar nota o reunión',
      description:
        'Registra en el expediente de una cuenta objetivo una nota interna, un debrief de licitación o una reunión, llamada o ' +
        'correo con el organismo (con fecha, asistentes y si fue por Ley del Lobby). Indica el código del comprador o la ' +
        'licitación. Un contacto ocurrido durante la ventana de silencio se rechaza: una pregunta por el foro va como nota.',
      inputSchema: {
        codigo: codigoComprador.optional().describe('Código del comprador; si falta, se usa el de la licitación'),
        licitacion: codigo.optional().describe('Licitación relacionada'),
        tipo: z.enum(['nota', 'reunion', 'llamada', 'correo', 'debrief']).default('nota'),
        titulo: z.string().min(1).max(200),
        cuerpo: z.string().max(20000).optional().describe('Lo conversado, acuerdos y próximos pasos'),
        ocurrido_at: fechaHora.optional().describe('Cuándo ocurrió (por defecto, ahora)'),
        asistentes: z.array(z.string().min(1).max(120)).max(30).optional().describe('Nombres de los contactos del organismo'),
        es_lobby: z.boolean().optional().describe('La reunión fue solicitada por Ley del Lobby'),
        referencia_lobby: z.string().max(100).optional().describe('Folio de la audiencia de lobby'),
      },
      annotations: { title: 'Registrar nota o reunión', ...ESCRITURA, idempotentHint: false },
    },
    async (args) => {
      if (!args.codigo && !args.licitacion) {
        return { isError: true, content: [{ type: 'text', text: 'Indica el código del comprador (codigo) o el de la licitación.' }] };
      }
      return escribir(client, 'registrar_nota.php', args, f.textoNota, claveIdempotencia(args));
    },
  );
}
