/**
 * Set de herramientas tipo MCP del agente de WhatsApp (Fase 2).
 *
 * Cada herramienta tiene: name, description, input_schema (formato de Anthropic; el camino de DeepSeek lo
 * traduce a "function"), una categoría (lectura | accion | alerta) y un ejecutor. El ejecutor llama a la API v1
 * con la api key de la cuenta resuelta (la empresa sale SIEMPRE de la key) o al servicio de alertas.
 *
 * Dos guardarraíles deterministas, independientes del LLM:
 *   1) PERMISOS POR ROL: las herramientas de acción (escritura) solo las puede ejecutar admin/superadmin.
 *      Un miembro recibe permiso_insuficiente y el agente se lo explica. (Reusa el rol de la Fase 1.)
 *   2) CONFIRMACIÓN: toda acción de escritura exige input.confirmado === true. Sin él NO escribe: devuelve
 *      necesita_confirmacion con un resumen de lo que hará, para que el agente lo describa y espere el "sí".
 *
 * Las alertas (suscribirse/cancelarse a avisos) son de bajo riesgo y reversibles: disponibles para todo rol y
 * sin confirmación. ver_mis_alertas es lectura.
 */
import {
  apiGet,
  apiPost,
  resumirOportunidad,
  crearAlertaServicio,
  listarAlertasServicio,
  cancelarAlertaServicio,
} from "./licitapp.js";
import {
  estadoIntake,
  iniciarIntake,
  fijarDatosIntake,
  clasificarUltimoDocumento,
  cancelarIntake,
  confirmarCrearIntake,
} from "./intake.js";
import {
  misPrivadas,
  invitablesPrivada,
  ofertasRecibidasPrivada,
  publicarPrivada,
  cerrarPrivada,
  invitarOfertantePrivada,
  adjudicarPrivada,
  misInvitaciones,
  verInvitacion,
  ofertarPrivada,
} from "./mercado.js";
import { HERRAMIENTAS_COMERCIALES } from "./comercialWa.js";
import { HERRAMIENTAS_FASES } from "./propuestaFases.js";

/** Permisos por rol (reusa el rol que resuelve la Fase 1). admin/superadmin escriben; miembro solo lee. */
export function alcancePorRol(usuario) {
  const rol = usuario?.rol === "admin" ? "admin" : "miembro";
  const esSuperadmin = Boolean(usuario?.es_superadmin);
  const puedeEscribir = rol === "admin" || esSuperadmin;
  return { rol, esSuperadmin, puedeLeer: true, puedeEscribir };
}

const ok = (obj) => JSON.stringify({ ok: true, ...obj });
const fallo = (codigo, mensaje, extra = {}) => JSON.stringify({ ok: false, error: codigo, mensaje, ...extra });

/** Envuelve una llamada a la API y normaliza el error (conserva el código de la API para el agente). */
async function llamar(fn) {
  try {
    const { data } = await fn();
    return { data };
  } catch (err) {
    return { error: err.apiCodigo || "error", mensaje: String(err?.message || err) };
  }
}

function devolver(r, armar) {
  if (r.error) return fallo(r.error, r.mensaje);
  return ok(armar(r.data));
}

// --------------------------------------------------------------------------------------------------
//  Definición de las herramientas
// --------------------------------------------------------------------------------------------------

/**
 * Filtro «Zona de Santiago» (oriente, sur, poniente…): apagado por pedido del dueño (20-12-2026). Sin
 * ZONAS_SANTIAGO=1 en el .env del agente, buscar_licitaciones no ofrece el campo zona (la API PHP también lo ignora
 * salvo que su .env tenga ZONAS_SANTIAGO=1). Para reactivarlo, poner la variable en ambos .env y reiniciar.
 */
export const ZONAS_SANTIAGO = ["1", "true", "si", "sí", "on"].includes(String(process.env.ZONAS_SANTIAGO || "").trim().toLowerCase());

export const HERRAMIENTAS = [
  // ----------------------------- LECTURA -----------------------------
  {
    name: "buscar_oportunidades",
    categoria: "lectura",
    description:
      "Licitaciones ABIERTAS de la empresa ordenadas por afinidad con su perfil comercial (0-100). " +
      "La afinidad mide qué tan afín es la licitación al perfil, NO la probabilidad de adjudicación. Solo lectura.",
    input_schema: {
      type: "object",
      properties: {
        umbral: { type: "integer", description: "Afinidad mínima 0-100. Omitir para usar el umbral del perfil." },
        desde: { type: "string", description: "Solo publicadas desde esta fecha (AAAA-MM-DD). Opcional." },
        limit: { type: "integer", description: "Máximo de resultados (1-25). Por defecto 10." },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("oportunidades.php", { apiKey: ctx.apiKey, query: { umbral: input?.umbral, desde: input?.desde, limit: input?.limit ?? 10 } }));
      return devolver(r, (d) => ({ cuenta: d.cuenta, umbral: d.umbral, cantidad: (d.resultados || []).length, oportunidades: (d.resultados || []).map(resumirOportunidad) }));
    },
  },
  {
    name: "buscar_licitaciones",
    categoria: "lectura",
    description:
      "Busca licitaciones en el índice local (no solo las afines a la empresa). Útil para encontrar una por nombre, " +
      (ZONAS_SANTIAGO ? "organismo, región, comuna, zona de Santiago (oriente, sur, poniente…) o monto. Solo lectura. " : "organismo, región, comuna o monto. Solo lectura. ") +
      "Para decir dónde es cada una usa el campo ubicacion: el campo comuna es el dato crudo y a veces es la oficina central (p. ej. Santiago en una licitación de Arica).",
    input_schema: {
      type: "object",
      properties: {
        q: { type: "string", description: "Texto a buscar (nombre, organismo, producto)." },
        estado: { type: "string", enum: ["activas", "cerradas", "adjudicadas", "todas"], description: "Por defecto activas." },
        region: {
          type: "string",
          description:
            "Región en cualquier forma: nombre (biobío, ñuble, los lagos), alias (RM, Metropolitana, Santiago) o número romano (VIII). " +
            "'Santiago' como región es toda la Región Metropolitana.",
        },
        comuna: {
          type: "string",
          description:
            "Comuna oficial (346 en Chile), sin importar tildes ni variantes ('Santiago Centro' = Santiago, 'Til Til' = Tiltil). " +
            "Si la persona dice una ciudad que también es comuna (Santiago, Valparaíso, Concepción, Temuco), úsala aquí para esa comuna; " +
            "si quiere toda la región, usa region. 'Santiago' como comuna es solo el centro, no toda la RM: si no está claro, pregunta.",
        },
        ...(ZONAS_SANTIAGO ? { zona: {
          type: "string",
          description:
            "Zona del Gran Santiago, tal como la diga la persona: centro, norte, oriente (incluye nororiente; también " +
            "'sector oriente', 'barrio alto'), nororiente (Las Condes, Vitacura, Lo Barnechea), suroriente, sur, poniente " +
            "(también 'oeste', 'norponiente') o 'resto de la RM' (comunas fuera del Gran Santiago, como Melipilla o Colina). " +
            "Úsala cuando pidan una zona o sector de Santiago en vez de una comuna; fija sola la Región Metropolitana. " +
            "La respuesta trae las comunas que abarca y avisos si algo se contradecía.",
        } } : {}),
        organismo: { type: "string" },
        tamano: {
          type: "string",
          enum: ["chica", "mediana", "grande", "mayor"],
          description:
            "Rango de monto según el tipo de licitación (tramo legal en UTM): chica < 100 UTM, mediana 100 a < 1.000, grande 1.000 a < 5.000, " +
            "mayor ≥ 5.000. Preferible a monto_min/monto_max: incluye las licitaciones con monto no público (la mitad).",
        },
        monto_min: { type: "integer", description: "Monto mínimo CLP aprox. del monto estimado (las sin monto informado no entran)." },
        monto_max: { type: "integer", description: "Monto máximo CLP aprox. del monto estimado (las sin monto informado no entran)." },
        cierre_desde: { type: "string", description: "AAAA-MM-DD" },
        cierre_hasta: { type: "string", description: "AAAA-MM-DD" },
        limit: { type: "integer", description: "Máximo (1-25). Por defecto 10." },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("licitaciones.php", { apiKey: ctx.apiKey, query: { ...input, limit: input?.limit ?? 10 } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_ficha_licitacion",
    categoria: "lectura",
    description:
      "FICHA COMPLETA de una licitación por su código oficial (p. ej. 1234-56-LE26): datos, ítems/líneas, cambios y " +
      "frescura del índice. Úsala cuando pidan 'muéstrame la ficha de <código>' o el detalle de una licitación. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("licitacion.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "analizar_licitacion",
    categoria: "lectura",
    description: "Afinidad de una licitación con el perfil de la empresa + checklist, el precio para ganar (si hay casos) y la viabilidad en 4 ejes (técnica, económica, operativa, documental) con su Go/No-Go determinista. Explica el Go/No-Go citando el motivo de cada eje; NO inventes números. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("analizar.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_competencia",
    categoria: "lectura",
    description: "Dónde competir con ventaja: licitaciones con un solo oferente, compradores con poca competencia, desiertas/revocadas y contratos de la competencia que vencen. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { region: { type: "string" }, tipo_comprador: { type: "string" } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("competencia.php", { apiKey: ctx.apiKey, query: input || {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_precios",
    categoria: "lectura",
    description: "A qué precio se gana en el rubro: precio ganador como % del monto publicado, cuántas veces ganó la oferta más baja, por competencia y tipo de comprador. Solo lectura.",
    input_schema: {
      type: "object",
      properties: {
        region: { type: "string" },
        tipo_comprador: { type: "string" },
        monto: { type: "integer", description: "Monto CLP para traer el rango en pesos." },
        modalidad: { type: "string", enum: ["licitacion", "compra_agil"] },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("precios.php", { apiKey: ctx.apiKey, query: input || {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_panorama",
    categoria: "lectura",
    description: "Panorama del rubro de la empresa: adjudicado y licitaciones de los últimos 12 meses vs. los 12 anteriores, montos, estacionalidad, regiones y cuota de mercado. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { region: { type: "string" }, tipo_comprador: { type: "string" } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("panorama.php", { apiKey: ctx.apiKey, query: input || {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_seguimiento",
    categoria: "lectura",
    description: "Licitaciones que la empresa está trabajando (Interesa, Preparando, Postulada, y ganadas/perdidas recientes): estado, cierre, responsable, carpeta de oferta y tareas. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { estado: { type: "string", enum: ["interesa", "preparando", "postulada", "ganada", "perdida"] } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("seguimiento.php", { apiKey: ctx.apiKey, query: input || {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_tareas",
    categoria: "lectura",
    description: "Tareas de la empresa. vista: atrasadas, hoy, semana, despues, sin_fecha, hechas. mias=true solo las de la persona. Filtros: licitacion (código), cuenta (código del comprador), q. Solo lectura.",
    input_schema: {
      type: "object",
      properties: {
        vista: { type: "string", enum: ["atrasadas", "hoy", "semana", "despues", "sin_fecha", "hechas"] },
        mias: { type: "boolean" },
        licitacion: { type: "string" },
        cuenta: { type: "string" },
        q: { type: "string" },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const query = { ...input };
      if (query.mias === true) query.mias = "1"; else delete query.mias;
      const r = await llamar(() => apiGet("tareas.php", { apiKey: ctx.apiKey, query }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_agenda",
    categoria: "lectura",
    description: "Tareas pendientes con fecha (atrasadas, esta semana y próximas hasta 30 días). mias=true acota a la persona. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { mias: { type: "boolean" } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("agenda.php", { apiKey: ctx.apiKey, query: input?.mias === true ? { mias: "1" } : {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_perfil",
    categoria: "lectura",
    description: "Perfil comercial de la empresa y señales para calibrarlo. El perfil se edita en el panel, no por chat. Solo lectura.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      const r = await llamar(() => apiGet("perfil.php", { apiKey: ctx.apiKey, query: {} }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "ver_mis_alertas",
    categoria: "lectura",
    description: "Lista las alertas proactivas a las que este número está suscrito (cambios de estado o de cierre de una licitación).",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await listarAlertasServicio({ accountId: ctx.accountId, numero: ctx.numero });
        return ok({ alertas: d.alertas || [] });
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },

  // ----------------------------- ACCIÓN (admin/superadmin + confirmación) -----------------------------
  {
    name: "mover_estado",
    categoria: "accion",
    description:
      "Mueve una licitación en Seguimiento a un estado: interesa, preparando, postulada, ganada, perdida o descartada. " +
      "ACCIÓN que escribe: requiere confirmación explícita del usuario. Primero describe el cambio y espera 'sí'/'confirmo'; " +
      "solo entonces llama con confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        estado: { type: "string", enum: ["interesa", "preparando", "postulada", "ganada", "perdida", "descartada"] },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó explícitamente por el chat." },
      },
      required: ["codigo", "estado"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `mover la licitación ${input?.codigo} a "${input?.estado}" en Seguimiento`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiPost("estado_licitacion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, estado: input?.estado, confirmado: true } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "crear_o_editar_tarea",
    categoria: "accion",
    description:
      "Crea una tarea (sin id) o edita una (con id): titulo, detalle, fecha (AAAA-MM-DD), responsable (nombre o correo del equipo), " +
      "licitacion (código) o cuenta (código del comprador), estado (pendiente|hecha|cancelada), resultado. ACCIÓN que escribe: " +
      "requiere confirmación explícita (confirmado=true) tras describirla.",
    input_schema: {
      type: "object",
      properties: {
        id: { type: "integer", description: "Id de la tarea a editar. Omitir para crear una nueva." },
        titulo: { type: "string" },
        detalle: { type: "string" },
        fecha: { type: "string", description: "AAAA-MM-DD" },
        responsable: { type: "string", description: "Nombre o correo de alguien del equipo." },
        licitacion: { type: "string", description: "Código de licitación a la que se asocia (al crear)." },
        cuenta: { type: "string", description: "Código del comprador al que se asocia (al crear)." },
        estado: { type: "string", enum: ["pendiente", "hecha", "cancelada"] },
        resultado: { type: "string" },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó explícitamente." },
      },
      additionalProperties: false,
    },
    resumenAccion: (input) =>
      input?.id
        ? `editar la tarea #${input.id}${input?.titulo ? ` ("${input.titulo}")` : ""}`
        : `crear la tarea "${input?.titulo ?? "(sin título)"}"${input?.fecha ? ` para el ${input.fecha}` : ""}${input?.responsable ? ` a cargo de ${input.responsable}` : ""}`,
    ejecutar: async (input, ctx) => {
      const { confirmado, ...body } = input || {};
      const r = await llamar(() => apiPost("tarea.php", { apiKey: ctx.apiKey, body }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "registrar_nota",
    categoria: "accion",
    description:
      "Registra en el expediente una nota interna o un contacto (reunión, llamada, correo) con el organismo de una cuenta objetivo. " +
      "ACCIÓN que escribe: requiere confirmación explícita (confirmado=true) tras describirla. " +
      "Campos: codigo (del comprador) o licitacion (código; su comprador debe ser cuenta objetivo), tipo (nota|reunion|llamada|correo|debrief), titulo, cuerpo, ocurrido_at.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código del comprador (cuenta objetivo)." },
        licitacion: { type: "string", description: "Código de la licitación; su comprador debe ser cuenta objetivo." },
        tipo: { type: "string", enum: ["nota", "reunion", "llamada", "correo", "debrief"] },
        titulo: { type: "string" },
        cuerpo: { type: "string" },
        ocurrido_at: { type: "string", description: "AAAA-MM-DD HH:MM (opcional)." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó explícitamente." },
      },
      additionalProperties: false,
    },
    resumenAccion: (input) =>
      `registrar una ${input?.tipo ?? "nota"}${input?.titulo ? ` ("${input.titulo}")` : ""} en el expediente${input?.codigo ? ` de ${input.codigo}` : input?.licitacion ? ` del comprador de ${input.licitacion}` : ""}`,
    ejecutar: async (input, ctx) => {
      const { confirmado, ...body } = input || {};
      const r = await llamar(() => apiPost("registrar_nota.php", { apiKey: ctx.apiKey, body }));
      return devolver(r, (d) => d);
    },
  },

  {
    name: "ver_propuestas",
    categoria: "lectura",
    description:
      "Propuestas de la carpeta de oferta de una licitación (técnica, económica, administrativa): su estado " +
      "(borrador|en_revision|aprobada|descartada), la versión actual, la versión aprobada y quién la aprobó, más el " +
      "contenido de la versión vigente y el historial de versiones (el historial NO se sobrescribe). Solo lectura.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("propuestas.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo, contenido: 1 } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "auditar_inadmisibilidad",
    categoria: "lectura",
    description:
      "AUDITORÍA FINAL de inadmisibilidad de una licitación antes del cierre (journey, paso 17): revisión integral " +
      "determinista que consolida requisitos EXCLUYENTES pendientes, garantía de seriedad (exigida/registrada/vigente), " +
      "coherencia del monto a ofertar, anexos y declaraciones juradas obligatorias, y propuestas sin aprobar. Devuelve el " +
      "estado (admisible | revisar | no_admisible), cuántas causales BLOQUEAN y la lista de causales con su severidad y su " +
      "fuente. Úsala cuando pregunten si la oferta está lista para presentar o si hay riesgo de inadmisibilidad. Explica " +
      "cada causal citando su fuente; NO inventes nada. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("auditoria.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "revisar_documentos",
    categoria: "lectura",
    description:
      "ESTADO DOCUMENTAL de la carpeta de oferta de una licitación (journey, paso 13): qué documentos FALTAN, cuáles " +
      "están VENCIDOS o por vencer respecto del cierre y qué requisitos quedan CUBIERTOS por un documento válido. Cada " +
      "validación es determinista y trae su motivo citado (vigencia, coherencia con lo declarado, cobertura del " +
      "requisito). Úsala cuando pregunten qué documentos faltan, si algo está vencido o si un requisito ya está cubierto. " +
      "Responde con 'faltan', 'vencidos', 'por_vencer' y 'cubiertos'; NO inventes documentos ni fechas. Solo lectura. " +
      "Los archivos se suben en el panel (carpeta de oferta) o mandándolos por este WhatsApp: el agente pregunta a qué requisito " +
      "corresponden antes de guardarlos y responde con la validación.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("documentos_oferta.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "revisar_presupuesto",
    categoria: "lectura",
    description:
      "VALIDACIÓN DEL PRESUPUESTO (XLSX) de la carpeta de oferta: si el presupuesto es coherente consigo mismo y con el MONTO A " +
      "OFERTAR. Reglas deterministas: cantidad × precio unitario = total, sumas de capítulos y pie (GG, utilidades, IVA), UNIDAD " +
      "de cada partida vs. la del precio que usa (p. ej. una partida en m3 con un precio por kg), moneda mezclada (UF/$), precios " +
      "faltantes, celdas con error y referencias rotas. Cada hallazgo trae su CITA (hoja!celda, código de partida, fórmula). " +
      "Úsala cuando pregunten si el presupuesto o el anexo económico está bien, si cuadra con la oferta o por qué el eje económico " +
      "está en rojo. Responde con 'estado', 'contraste' y los hallazgos de 'bloquean'/'revisar' citando la partida y la celda; " +
      "los montos vienen como texto exacto: NO los redondees ni inventes. Si no hay presupuesto, di cómo subirlo. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("presupuesto_oferta.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "guardar_propuesta",
    categoria: "accion",
    description:
      "Guarda una VERSIÓN nueva de una propuesta (técnica, económica o administrativa) de una licitación. No sobrescribe: " +
      "cada vez agrega una versión al historial y la deja en 'borrador'. Úsala para redactar o corregir una propuesta. " +
      "ACCIÓN que escribe: describe el contenido y espera 'sí'; solo entonces confirmado=true. Incluye en 'insumos' de " +
      "qué sale el borrador (requisitos, criterios, notas) para la trazabilidad.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        tipo: { type: "string", enum: ["tecnica", "economica", "administrativa"] },
        titulo: { type: "string", description: "Título breve de la propuesta (opcional)." },
        contenido: { type: "string", description: "Texto de la propuesta." },
        insumos: { type: "string", description: "De qué sale el borrador (trazabilidad): requisitos/criterios/notas usados. Opcional." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó el contenido." },
      },
      required: ["codigo", "tipo"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `guardar una versión nueva de la propuesta ${input?.tipo ?? ""} de ${input?.codigo}`,
    ejecutar: async (input, ctx) => {
      const { confirmado, ...body } = input || {};
      const r = await llamar(() => apiPost("propuesta.php", { apiKey: ctx.apiKey, body }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "cambiar_estado_propuesta",
    categoria: "accion",
    description:
      "Cambia el estado de una propuesta de una licitación: en_revision (enviar a revisar), aprobada (APROBAR), borrador " +
      "(reabrir para corregir) o descartada. APROBAR es un acto explícito del oferente. ACCIÓN que escribe: describe el " +
      "cambio y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        tipo: { type: "string", enum: ["tecnica", "economica", "administrativa"] },
        estado: { type: "string", enum: ["borrador", "en_revision", "aprobada", "descartada"] },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó explícitamente." },
      },
      required: ["codigo", "tipo", "estado"],
      additionalProperties: false,
    },
    resumenAccion: (input) =>
      input?.estado === "aprobada"
        ? `APROBAR la propuesta ${input?.tipo ?? ""} de ${input?.codigo}`
        : `pasar la propuesta ${input?.tipo ?? ""} de ${input?.codigo} a "${input?.estado}"`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() =>
        apiPost("propuesta.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, tipo: input?.tipo, estado: input?.estado, confirmado: true } }),
      );
      return devolver(r, (d) => d);
    },
  },

  // ----------------------------- PROPUESTA COMERCIAL (incremento 8) -----------------------------
  {
    name: "ver_borrador_comercial",
    categoria: "lectura",
    description:
      "BORRADOR de propuesta comercial y costos de una licitación (se genera solo al decidir Go, es decir, al pasar a " +
      "'preparando'). Trae su estado (borrador|en_revision|aprobada|descartada) y versión, el argumento por cada criterio de " +
      "evaluación con su ponderación y la evidencia de la empresa que calza (cada una con su fuente), los costos (cada cifra " +
      "con su fuente; null = dato faltante), supuestos, faltantes y los enlaces en vivo creados (con sus aperturas). Si " +
      "usa_datos_demo es true, AVISA que el perfil de la empresa es ficticio, de demostración. Es un BORRADOR: nunca digas " +
      "que se envió o presentó. Montos como texto exacto; no inventes cifras. Solo lectura.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        version: { type: "integer", description: "Versión a consultar (opcional; por defecto la actual)." },
      },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const query = { codigo: input?.codigo };
      if (input?.version) query.version = input.version;
      const r = await llamar(() => apiGet("propuesta_comercial.php", { apiKey: ctx.apiKey, query }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "generar_borrador_comercial",
    categoria: "accion",
    description:
      "Genera una VERSIÓN NUEVA del borrador de propuesta comercial y costos con los datos de hoy (contexto de la empresa, " +
      "requisitos y criterios de la carpeta, presupuesto). No borra las anteriores y queda en 'borrador' (sin aprobar). " +
      "ACCIÓN que escribe: explica que crea una versión nueva y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["codigo"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `generar una versión nueva del borrador de propuesta comercial de ${input?.codigo}`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "generar" } }));
      return devolver(r, (d) => d);
    },
  },
  {
    name: "enlace_propuesta_comercial",
    categoria: "accion",
    description:
      "Crea un ENLACE EN VIVO (página web de solo lectura, se ve bien en el celular) de la propuesta comercial de una " +
      "licitación, para compartirla. Queda ligado a una versión (por defecto la actual), caduca en 'dias' (1 a 90; por " +
      "defecto 7) y se puede revocar desde el panel. Devuelve 'url': entrégala TAL CUAL en tu respuesta (no la acortes). " +
      "Si la propuesta no está aprobada, advierte que el enlace muestra un BORRADOR. ACCIÓN que escribe: di la versión y " +
      "la caducidad y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        dias: { type: "integer", minimum: 1, maximum: 90, description: "Días hasta que caduca (por defecto 7)." },
        version: { type: "integer", description: "Versión a compartir (opcional; por defecto la actual)." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["codigo"],
      additionalProperties: false,
    },
    resumenAccion: (input) =>
      `crear un enlace en vivo de la propuesta comercial de ${input?.codigo}${input?.version ? ` (v${input.version})` : ""} que caduca en ${input?.dias ?? 7} días`,
    ejecutar: async (input, ctx) => {
      const body = { codigo: input?.codigo, accion: "enlace", dias: input?.dias ?? 7 };
      if (input?.version) body.version = input.version;
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body }));
      return devolver(r, (d) => d);
    },
  },

  // ----------------------------- ALERTAS (todo rol, sin confirmación) -----------------------------
  {
    name: "crear_alerta",
    categoria: "alerta",
    description:
      "Suscribe a este número a un aviso proactivo por WhatsApp sobre una licitación. tipo='estado' avisa cuando cambia su estado " +
      "en Seguimiento; tipo='cierre' avisa cuando se acerca su cierre o cambia su fecha. Úsala cuando pidan 'avísame si <código> cambia de estado'.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        tipo: { type: "string", enum: ["estado", "cierre"], description: "estado (por defecto) o cierre." },
      },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await crearAlertaServicio({ accountId: ctx.accountId, usuarioId: ctx.usuario?.id ?? null, numero: ctx.numero, codigo: input?.codigo, tipo: input?.tipo || "estado" });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "cancelar_alerta",
    categoria: "alerta",
    description: "Cancela una alerta de este número, por id (de ver_mis_alertas) o por código de licitación (opcionalmente el tipo).",
    input_schema: {
      type: "object",
      properties: {
        id: { type: "integer" },
        codigo: { type: "string" },
        tipo: { type: "string", enum: ["estado", "cierre"] },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await cancelarAlertaServicio({ accountId: ctx.accountId, numero: ctx.numero, id: input?.id, codigo: input?.codigo, tipo: input?.tipo });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },

  // ----------------------------- LICITACIONES PRIVADAS: INTAKE POR WHATSAPP (Fase B) -----------------------------
  // Son acciones de escritura (crean/cambian estado en Licitapp), así que requieren admin + confirmación cuando
  // escriben el estado final (confirmar_y_crear_privada). El resto (iniciar, fijar, clasificar, cancelar) son
  // transiciones reversibles del intake y se ejecutan sin confirmación para que la conversación fluya.
  {
    name: "ver_intake_privada",
    categoria: "lectura",
    description:
      "Lee el estado del intake de licitación privada en curso de este número (datos recolectados, documentos " +
      "recibidos, estado y expiración). Devuelve null si no hay intake activo. Solo lectura.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await estadoIntake({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "iniciar_licitacion_privada",
    categoria: "accion",
    sinConfirmacion: true,
    description:
      "Abre un nuevo intake para CREAR una licitación privada (invitación directa, sin ChileCompra). Cierra uno " +
      "anterior en curso si existía. Pasa el agente a modo recolectar datos (nombre, mandante, cierre, monto) y " +
      "aceptar archivos adjuntos en los próximos mensajes. NO crea aún: eso lo hace confirmar_y_crear_privada.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    // No pide confirmación: abrir un intake es reversible (cancelar_intake) y no crea datos permanentes.
    ejecutar: async (_input, ctx) => {
      try {
        const d = await iniciarIntake({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "fijar_datos_privada",
    categoria: "accion",
    sinConfirmacion: true,
    description:
      "Registra o actualiza los datos de la privada en el intake activo. Campos aceptados: nombre (requerido para " +
      "confirmar), organismo_nombre (mandante/cliente), tipo, moneda (CLP/UF/USD/EUR/UTM), monto_estimado, " +
      "fecha_cierre (AAAA-MM-DD u opcionalmente con hora), descripcion. Se puede llamar varias veces (merge). Sin confirmación.",
    input_schema: {
      type: "object",
      properties: {
        nombre: { type: "string" },
        organismo_nombre: { type: "string" },
        tipo: { type: "string" },
        moneda: { type: "string" },
        monto_estimado: { type: "number" },
        fecha_cierre: { type: "string", description: "AAAA-MM-DD u AAAA-MM-DD HH:MM" },
        descripcion: { type: "string" },
      },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await fijarDatosIntake({ accountId: ctx.accountId, numero: ctx.numero, campos: input || {} });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "adjuntar_documento_privado",
    categoria: "accion",
    sinConfirmacion: true,
    description:
      "Clasifica el ÚLTIMO archivo recibido en este intake con un tipo (bases, anexo, eett, planos, formulario, " +
      "propuesta u otro). Los archivos se descargan automáticamente del qr-worker cuando el usuario los envía por " +
      "WhatsApp y quedan registrados como 'otro'; esta herramienta solo cambia su clasificación. Sin confirmación.",
    input_schema: {
      type: "object",
      properties: {
        tipo: { type: "string", enum: ["bases", "anexo", "eett", "planos", "formulario", "propuesta", "otro"] },
      },
      required: ["tipo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await clasificarUltimoDocumento({ accountId: ctx.accountId, numero: ctx.numero, tipo: input?.tipo });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "listar_documentos_privada",
    categoria: "lectura",
    description: "Lista los archivos recibidos en el intake activo con su tipo y tamaño. Solo lectura.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await estadoIntake({ accountId: ctx.accountId, numero: ctx.numero });
        const intake = d?.intake;
        if (!intake) return ok({ intake: null, documentos: [] });
        return ok({
          estado: intake.estado,
          documentos: (intake.documentos_recibidos || []).map((x) => ({ nombre: x.nombre, tipo: x.tipo, bytes: x.bytes, mime: x.mime })),
        });
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "cancelar_intake_privada",
    categoria: "accion",
    sinConfirmacion: true,
    description: "Cancela el intake activo (si existe). Sin confirmación: es reversible porque no deja datos permanentes.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await cancelarIntake({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "confirmar_y_crear_privada",
    categoria: "accion",
    description:
      "Crea la licitación privada con la metadata del intake y materializa los documentos recibidos como su carpeta " +
      "de oferta. ACCIÓN que escribe: requiere confirmación explícita del usuario (confirmado=true). Primero describe " +
      "los datos y espera 'sí'; solo entonces llama con confirmado=true. Exige al menos el nombre.",
    input_schema: {
      type: "object",
      properties: {
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó los datos y archivos." },
      },
      additionalProperties: false,
    },
    resumenAccion: () => "crear la licitación privada con los datos y archivos acumulados en este intake",
    ejecutar: async (_input, ctx) => {
      try {
        const d = await confirmarCrearIntake({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },

  // ===================== MERCADO PRIVADO — DEMANDANTE (tipo = 'demandante') =====================
  // Publica/invita/adjudica sobre SUS privadas. Escrituras: admin + confirmación. Lecturas: cualquier rol.
  {
    name: "listar_mis_privadas",
    categoria: "lectura",
    tipos: ["demandante"],
    description:
      "Lista las licitaciones privadas de tu empresa con su estado de publicación (borrador, publicada, cerrada, " +
      "adjudicada) y su código PRIV-…. Úsala para saber qué privada publicar, invitar o adjudicar. Solo lectura.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await misPrivadas({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "ver_ofertas_recibidas",
    categoria: "lectura",
    tipos: ["demandante"],
    description:
      "Muestra las ofertas recibidas en una privada tuya (empresa ofertante y monto) y el estado de cada invitación. " +
      "Requiere el id numérico de la privada (de listar_mis_privadas). Solo lectura.",
    input_schema: {
      type: "object",
      properties: { licitacion_id: { type: "integer", description: "Id numérico de tu privada." } },
      required: ["licitacion_id"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await ofertasRecibidasPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "ver_ofertantes_invitables",
    categoria: "lectura",
    tipos: ["demandante"],
    description:
      "Lista las cuentas ofertantes de la plataforma que aún puedes invitar a una privada tuya (su id y nombre). " +
      "Úsala antes de invitar para elegir a quién. Solo lectura.",
    input_schema: {
      type: "object",
      properties: { licitacion_id: { type: "integer", description: "Id numérico de tu privada." } },
      required: ["licitacion_id"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await invitablesPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "publicar_privada",
    categoria: "accion",
    tipos: ["demandante"],
    description:
      "Publica una privada tuya que está en borrador: a partir de ahí la ven las cuentas que invites. ACCIÓN que " +
      "escribe: describe cuál vas a publicar y espera 'sí'; solo entonces llama con confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        licitacion_id: { type: "integer", description: "Id numérico de tu privada en borrador." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["licitacion_id"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `publicar tu licitación privada #${input?.licitacion_id}`,
    ejecutar: async (input, ctx) => {
      try {
        const d = await publicarPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "cerrar_privada",
    categoria: "accion",
    tipos: ["demandante"],
    description:
      "Cierra una privada tuya publicada para que deje de recibir ofertas (antes de adjudicar). ACCIÓN que escribe: " +
      "describe cuál y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        licitacion_id: { type: "integer", description: "Id numérico de tu privada publicada." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["licitacion_id"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `cerrar tu licitación privada #${input?.licitacion_id} (dejará de recibir ofertas)`,
    ejecutar: async (input, ctx) => {
      try {
        const d = await cerrarPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "invitar_ofertante",
    categoria: "accion",
    tipos: ["demandante"],
    description:
      "Invita a una cuenta ofertante (por su id, de ver_ofertantes_invitables) a una privada tuya. ACCIÓN que escribe: " +
      "describe a quién y a cuál privada, espera 'sí', y recién entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        licitacion_id: { type: "integer", description: "Id numérico de tu privada." },
        ofertante_account_id: { type: "integer", description: "Id de la cuenta ofertante a invitar." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["licitacion_id", "ofertante_account_id"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `invitar a la cuenta ofertante #${input?.ofertante_account_id} a tu privada #${input?.licitacion_id}`,
    ejecutar: async (input, ctx) => {
      try {
        const d = await invitarOfertantePrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id, ofertanteAccountId: input?.ofertante_account_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "adjudicar_privada",
    categoria: "accion",
    tipos: ["demandante"],
    description:
      "Adjudica una privada tuya a una cuenta ofertante que haya ofertado (por su id, de ver_ofertas_recibidas). " +
      "Cierra la licitación y fija la ganadora. ACCIÓN que escribe: describe a quién adjudicas y espera 'sí'; solo " +
      "entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        licitacion_id: { type: "integer", description: "Id numérico de tu privada." },
        ofertante_account_id: { type: "integer", description: "Id de la cuenta ofertante ganadora (debe haber ofertado)." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["licitacion_id", "ofertante_account_id"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `adjudicar tu privada #${input?.licitacion_id} a la cuenta ofertante #${input?.ofertante_account_id}`,
    ejecutar: async (input, ctx) => {
      try {
        const d = await adjudicarPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id, ofertanteAccountId: input?.ofertante_account_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },

  // ===================== MERCADO PRIVADO — OFERTANTE (tipo = 'ofertante') =====================
  // Ve SUS invitaciones y oferta en ellas. Nunca ve ofertas de otros ofertantes. Ofertar: admin + confirmación.
  {
    name: "ver_mis_invitaciones",
    categoria: "lectura",
    tipos: ["ofertante"],
    description:
      "Lista las licitaciones privadas publicadas a las que TU empresa fue invitada, con la empresa demandante, el " +
      "estado de tu invitación (invitada/vista/ofertada) y su código. Solo lectura.",
    input_schema: { type: "object", properties: {}, additionalProperties: false },
    ejecutar: async (_input, ctx) => {
      try {
        const d = await misInvitaciones({ accountId: ctx.accountId, numero: ctx.numero });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "ver_invitacion_privada",
    categoria: "lectura",
    tipos: ["ofertante"],
    description:
      "Abre la ficha de una invitación privada (datos, documentos y TU oferta si ya la enviaste) y marca la " +
      "invitación como vista. Requiere el id numérico de la licitación (de ver_mis_invitaciones). Solo lectura.",
    input_schema: {
      type: "object",
      properties: { licitacion_id: { type: "integer", description: "Id numérico de la licitación invitada." } },
      required: ["licitacion_id"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const d = await verInvitacion({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "ofertar_en_privada",
    categoria: "accion",
    tipos: ["ofertante"],
    description:
      "Envía (o actualiza) TU oferta en una privada publicada a la que te invitaron: monto_oferta (requerido) y un " +
      "mensaje/propuesta opcional. ACCIÓN que escribe: describe el monto y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        licitacion_id: { type: "integer", description: "Id numérico de la licitación invitada." },
        monto_oferta: { type: "number", description: "Monto de tu oferta (número positivo), en la moneda de la licitación." },
        resumen: { type: "string", description: "Mensaje o propuesta para el demandante (opcional)." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó el monto." },
      },
      required: ["licitacion_id", "monto_oferta"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `enviar tu oferta de ${input?.monto_oferta} en la licitación privada #${input?.licitacion_id}`,
    ejecutar: async (input, ctx) => {
      try {
        const d = await ofertarPrivada({ accountId: ctx.accountId, numero: ctx.numero, licitacionId: input?.licitacion_id, montoOferta: input?.monto_oferta, resumen: input?.resumen });
        return ok(d);
      } catch (err) {
        return fallo(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
];

// La propuesta comercial es del que OFERTA.
for (const n of ["ver_borrador_comercial", "generar_borrador_comercial", "enlace_propuesta_comercial"]) {
  const h = HERRAMIENTAS.find((x) => x.name === n);
  if (h) h.tipos = ["ofertante"];
}

// Las herramientas del intake de privadas (Fase B) son propias de una cuenta DEMANDANTE: solo ella crea privadas.
for (const n of ["ver_intake_privada", "iniciar_licitacion_privada", "fijar_datos_privada", "adjuntar_documento_privado", "listar_documentos_privada", "cancelar_intake_privada", "confirmar_y_crear_privada"]) {
  const h = HERRAMIENTAS.find((x) => x.name === n);
  if (h) h.tipos = ["demandante"];
}

// Flujo comercial por WhatsApp (incremento 9): interés, responsable, seguimiento. Guardarraíles en comercialWa.js.
HERRAMIENTAS.push(...HERRAMIENTAS_COMERCIALES);
// La propuesta comercial en 3 fases (incremento 10): fase, iteración con IA, maqueta/validación y pieza final.
HERRAMIENTAS.push(...HERRAMIENTAS_FASES);

const POR_NOMBRE = new Map(HERRAMIENTAS.map((h) => [h.name, h]));

/** ¿La herramienta aplica a este tipo de cuenta? Sin restricción (h.tipos ausente) = común a ambos tipos. */
function aplicaATipo(h, tipo) {
  if (!h.tipos) return true;
  return tipo ? h.tipos.includes(tipo) : false; // sin tipo conocido, ocultamos las específicas por seguridad.
}

/**
 * Herramientas visibles para un rol y TIPO de cuenta: un miembro NO ve las de acción, y cada tipo
 * (ofertante/demandante) solo ve las suyas más las comunes. Devuelve {name, description, input_schema}.
 */
export function herramientasParaRol(alcance, tipo) {
  return HERRAMIENTAS
    .filter((h) => (h.categoria !== "accion" || alcance.puedeEscribir) && aplicaATipo(h, tipo))
    .map((h) => ({ name: h.name, description: h.description, input_schema: h.input_schema }));
}

/**
 * Ejecuta una herramienta por nombre. Aplica los guardarraíles de permiso y confirmación de forma
 * determinista (no dependen del LLM) y devuelve SIEMPRE un string JSON para el modelo.
 * @param {string} nombre
 * @param {object} input
 * @param {object} contexto { apiKey, accountId, cuenta, numero, usuario, alcance }
 */
export async function ejecutarHerramienta(nombre, input, contexto) {
  const h = POR_NOMBRE.get(nombre);
  if (!h) return fallo("herramienta_desconocida", `No existe la herramienta ${nombre}.`);

  const alcance = contexto?.alcance || alcancePorRol(contexto?.usuario);

  // Guardarraíl por TIPO de cuenta: si la herramienta es específica de un tipo y la cuenta es de otro, se rechaza
  // (defensa en profundidad; el endpoint de servicio también valida el tipo). Si no conocemos el tipo, no bloquea
  // (compatibilidad con llamadas directas de test sin tipo); en producción el resolver siempre entrega el tipo.
  if (h.tipos && contexto?.tipo && !h.tipos.includes(contexto.tipo)) {
    const destino = h.tipos.includes("demandante") ? "las cuentas demandantes (que publican licitaciones privadas)" : "las cuentas ofertantes (que ofertan)";
    return fallo("tipo_incorrecto", `Esa acción es para ${destino}; tu cuenta es ${contexto.tipo}. Puedo ayudarte con lo que sí corresponde a tu cuenta.`);
  }

  if (h.categoria === "accion") {
    // Guardarraíl 1: permisos por rol.
    if (!alcance.puedeEscribir) {
      return fallo(
        "permiso_insuficiente",
        `Tu rol (${alcance.rol}) no puede ejecutar acciones que modifican datos; eso lo hace un administrador de la cuenta. Puedo ayudarte con consultas.`,
      );
    }
    // Guardarraíl 2: confirmación explícita, salvo que la tool se marque sinConfirmacion
    // (p. ej. transiciones reversibles del intake de WhatsApp: iniciar/fijar/cancelar).
    if (!h.sinConfirmacion && input?.confirmado !== true) {
      const resumen = h.resumenAccion ? h.resumenAccion(input) : `ejecutar ${nombre}`;
      return JSON.stringify({
        ok: false,
        necesita_confirmacion: true,
        resumen,
        mensaje: `Voy a ${resumen}. ¿Confirmas? Responde "sí" para hacerlo.`,
      });
    }
  }

  return h.ejecutar(input || {}, contexto);
}

export const _internos = { POR_NOMBRE };
