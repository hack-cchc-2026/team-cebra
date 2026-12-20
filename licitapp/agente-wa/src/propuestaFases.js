/**
 * La propuesta comercial en 3 fases por WhatsApp (journey del oferente, incremento 10). Solo cuentas OFERTANTES.
 *
 *   fase_propuesta_comercial            lectura   en qué fase está, rondas con sus notas, validación y pieza final.
 *   iterar_propuesta_comercial          acción*   Fase 1: ronda con IA usando el PEDIDO REAL del usuario (no el del modelo).
 *   volver_ronda_propuesta_comercial    acción*   Fase 1: vuelve al texto de una ronda anterior (crea otra versión).
 *   enviar_maqueta_validacion           acción    Fase 1 → 2: maqueta + enlace de validación (URL pública vigente).
 *   validar_propuesta_comercial         acción    Fase 2: validación interna (aprobada | observaciones).
 *   producir_pieza_final                acción    Fase 2 → 3: KV oficial, texto congelado, URL pública de la final.
 *   volver_fase_propuesta_comercial     acción    vuelve a una fase anterior con motivo (queda registrado).
 *   (*) reversibles: crean una versión nueva y no borran nada, así que no piden «sí»; las demás sí (guardarraíl 2).
 *
 * Guardarraíles en código: permisos por rol y tipo de cuenta (herramientas.js), el pedido de iteración se toma del
 * MENSAJE REAL del usuario, la respuesta al usuario con URLs la arma el sistema (no el modelo) y Licitapp valida todo
 * otra vez (fase, rol admin para validar/producir, hash del texto, cifras respaldadas, URL pública HTTPS).
 * Avisos proactivos: cicloAvisosFase() entrega las decisiones del cliente y la pieza final lista (servicio con token).
 */
import { apiGet, apiPost } from "./licitapp.js";
import { servicioComercial, plano, _internos as internosComercial } from "./comercialWa.js";
import { enviarTexto } from "./qrworker.js";

const okJ = (o) => JSON.stringify({ ok: true, ...o });
const falloJ = (error, mensaje) => JSON.stringify({ ok: false, error, mensaje });

/** La respuesta determinista del turno (la que verá el usuario, en vez del texto del modelo). */
function fijarRespuesta(ctx, texto) {
  ctx.comercial = ctx.comercial || {};
  (ctx.comercial.respuestas ||= []).push(texto);
}

async function llamar(fn) {
  try {
    const { data } = await fn();
    return { data };
  } catch (err) {
    return { error: err.apiCodigo || "error", mensaje: String(err?.message || err) };
  }
}

/** ¿El mensaje real del usuario pide un cambio de redacción? */
export const PIDE_CAMBIO =
  /\b(haz(la|lo)?|hacerla|ac[oó]rt|corta|res[uú]m|simplific|refuerz|reforzar|enfatiz|destac|agreg|a[nñ]ad|quit|elimin|cambi|mejor|reescrib|redact|ajust|enfoc|incluy|incluir|subraya|tono|m[aá]s (corta|breve|formal|directa|clara|concreta|comercial)|menos (t[eé]cnica|larga|formal))/i;
const PIDE_RONDA = /\b(ronda|versi[oó]n|vuelve|volv(er|amos)|regres|anterior|deshac)/i;

const nombreFase = (f) => ({ 1: "Fase 1 · Borrador e iteración con IA", 2: "Fase 2 · Maqueta y validación", 3: "Fase 3 · Pieza final con KV oficial" })[f] || `Fase ${f}`;

/** Resumen en texto de la fase (para el usuario de WhatsApp). */
export function textoFase(codigo, f) {
  if (!f?.disponible) return f?.mensaje || "Las fases de la propuesta no están activas.";
  if (f.fase === undefined) return f.mensaje || `Aún no hay borrador comercial de ${codigo}.`;
  const lineas = [`📌 Propuesta comercial de ${codigo}: ${nombreFase(f.fase)} (versión ${f.version_actual}).`];
  if (f.validacion) lineas.push(`Validada por ${f.validacion.por} (${f.validacion.tipo}) el ${f.validacion.cuando}, versión ${f.validacion.version}.`);
  if (f.pieza_final) lineas.push(`Pieza final: versión ${f.pieza_final.version}, ${f.pieza_final.kv}; texto idéntico al aprobado.`);
  const ult = (f.rondas || []).slice(0, 3);
  if (ult.length) lineas.push("Últimas rondas:\n" + ult.map((r) => `· v${r.ronda}: ${r.nota}${r.pedido ? ` (pediste: «${r.pedido}»)` : ""}`).join("\n"));
  if (f.ultimas_observaciones?.length) lineas.push(`Últimas observaciones: «${f.ultimas_observaciones[0].observaciones}» (${f.ultimas_observaciones[0].por}).`);
  lineas.push(`Qué sigue: ${f.siguiente_paso}`);
  return lineas.join("\n");
}

const esquemaCodigo = { codigo: { type: "string", description: "Código oficial de la licitación." } };

export const HERRAMIENTAS_FASES = [
  {
    name: "fase_propuesta_comercial",
    categoria: "lectura",
    tipos: ["ofertante"],
    description:
      "En qué FASE está la propuesta comercial de una licitación (1 borrador e iteración con IA, 2 maqueta y validación, 3 pieza " +
      "final con KV oficial), sus rondas con la nota de qué cambió, la validación (quién y cuándo), las observaciones y qué " +
      "sigue. Úsala cuando pregunten por la propuesta, su estado o su fase. Solo lectura.",
    input_schema: { type: "object", properties: esquemaCodigo, required: ["codigo"], additionalProperties: false },
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiGet("propuesta_comercial.php", { apiKey: ctx.apiKey, query: { codigo: input?.codigo } }));
      if (r.error) return falloJ(r.error, r.mensaje);
      const f = r.data?.fases;
      return okJ({ texto_para_el_usuario: textoFase(input?.codigo, f), fases: f });
    },
  },
  {
    name: "iterar_propuesta_comercial",
    categoria: "accion",
    sinConfirmacion: true,
    tipos: ["ofertante"],
    description:
      "FASE 1: pide a la IA un cambio en la redacción de la propuesta comercial («hazla más corta», «refuerza la experiencia en " +
      "obras viales», «tono más formal»). Crea una ronda nueva (versión) con una nota de qué cambió y por qué; la anterior queda " +
      "en el historial. No toca costos ni evidencia y no inventa cifras. Úsala solo cuando el usuario PIDE un cambio. Solo en " +
      "la Fase 1: si está en Fase 2 o 3, explícale que hay que volver a la Fase 1 (y que habrá que validar de nuevo).",
    input_schema: {
      type: "object",
      properties: { ...esquemaCodigo, instruccion: { type: "string", description: "El cambio que pidió el usuario, con sus palabras." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      // El pedido es el MENSAJE REAL del usuario (no una paráfrasis del modelo). Sin pedido de cambio, no se itera.
      const real = String(ctx.textoUsuario ?? input?.instruccion ?? "").trim();
      if (!PIDE_CAMBIO.test(plano(real))) {
        return falloJ("sin_pedido", "El mensaje del usuario no pide un cambio concreto de redacción: pregúntale qué quiere cambiar.");
      }
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "iterar", instruccion: real.slice(0, 500) } }));
      if (r.error) return falloJ(r.error, r.mensaje);
      const ro = r.data.ronda;
      const texto = `✏️ Ronda ${ro.version} de la propuesta de ${input?.codigo} lista (Fase 1). Qué cambió: ${ro.nota}\n` +
        `La ronda ${ro.desde_version} quedó en el historial: si prefieres volver a ella, dime «vuelve a la ronda ${ro.desde_version}». ` +
        "Cuando el contenido esté listo, dime «envíala a validación» y te mando la maqueta.";
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto, ronda: ro });
    },
  },
  {
    name: "volver_ronda_propuesta_comercial",
    categoria: "accion",
    sinConfirmacion: true,
    tipos: ["ofertante"],
    description:
      "FASE 1: vuelve al texto de una ronda (versión) anterior de la propuesta comercial. Crea una ronda nueva con ese texto; " +
      "nada se borra. Úsala cuando el usuario pida volver a una ronda o versión anterior.",
    input_schema: {
      type: "object",
      properties: { ...esquemaCodigo, ronda: { type: "integer", minimum: 1, description: "Número de ronda (versión) a la que volver." } },
      required: ["codigo", "ronda"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      if (ctx.textoUsuario !== undefined && !PIDE_RONDA.test(plano(ctx.textoUsuario))) {
        return falloJ("sin_pedido", "El usuario no pidió volver a una ronda anterior: confírmalo con él.");
      }
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "restaurar", version: input?.ronda } }));
      if (r.error) return falloJ(r.error, r.mensaje);
      const texto = `↩️ ${r.data.ronda.nota} Quedó como ronda ${r.data.ronda.version} de ${input?.codigo}.`;
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto });
    },
  },
  {
    name: "enviar_maqueta_validacion",
    categoria: "accion",
    tipos: ["ofertante"],
    description:
      "FASE 1 → 2: congela la versión actual como MAQUETA (diseño simple, para validar contenido, datos, precios y condiciones) " +
      "y crea un enlace de VALIDACIÓN (caduca en 'dias', 7 por defecto) donde el cliente o tu equipo aprueba o deja " +
      "observaciones. El sistema entrega la URL al usuario. ACCIÓN que escribe: describe qué hará y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: { ...esquemaCodigo, dias: { type: "integer", minimum: 1, maximum: 90 }, confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `pasar la propuesta comercial de ${input?.codigo} a la Fase 2 (maqueta para validar) y crear un enlace de validación que caduca en ${input?.dias ?? 7} días`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "a_validacion", dias: input?.dias ?? 7 } }));
      if (r.error) return falloJ(r.error, r.mensaje);
      const f = r.data.fase;
      const texto = `🧾 Maqueta de la propuesta de ${input?.codigo} lista para validar (Fase 2, versión ${f.version_en_validacion}):\n${r.data.url}\n` +
        `Válido hasta ${r.data.enlace.expira_at}. Quien la abra puede aprobarla o dejar observaciones (una decisión por enlace); las observaciones la devuelven a la Fase 1. Te aviso por aquí cuando responda.`;
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto });
    },
  },
  {
    name: "validar_propuesta_comercial",
    categoria: "accion",
    tipos: ["ofertante"],
    description:
      "FASE 2: registra TU validación interna de la maqueta: decision='aprobada' (contenido, datos, precios y condiciones OK) " +
      "u 'observaciones' (con el texto; vuelve a la Fase 1). Queda quién y cuándo. ACCIÓN: describe la decisión y espera 'sí'; " +
      "solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: {
        ...esquemaCodigo,
        decision: { type: "string", enum: ["aprobada", "observaciones"] },
        observaciones: { type: "string", description: "Obligatorio si decision='observaciones'." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["codigo", "decision"],
      additionalProperties: false,
    },
    resumenAccion: (input) =>
      input?.decision === "aprobada" ? `VALIDAR (aprobar) la maqueta de la propuesta comercial de ${input?.codigo}` : `dejar observaciones en la maqueta de ${input?.codigo} y volverla a la Fase 1`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() =>
        apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "validar", decision: input?.decision, observaciones: input?.observaciones || "" } }),
      );
      if (r.error) return falloJ(r.error, r.mensaje);
      const texto = r.data.validacion.decision === "aprobada"
        ? `✅ Validaste la maqueta de ${input?.codigo} (versión ${r.data.validacion.version}). Para producir la pieza final con el KV oficial dime «produce la pieza final».`
        : `📝 Observaciones registradas en ${input?.codigo}: la propuesta volvió a la Fase 1. Pídeme los cambios y la vuelvo a enviar a validar.`;
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto });
    },
  },
  {
    name: "producir_pieza_final",
    categoria: "accion",
    tipos: ["ofertante"],
    description:
      "FASE 2 → 3: produce la pieza final con el KV oficial. Solo si la maqueta tiene una validación APROBADA registrada; el " +
      "texto aprobado queda congelado (se verifica por hash que sea idéntico). El sistema entrega la URL pública de la pieza " +
      "final. ACCIÓN: descríbelo y espera 'sí'; solo entonces confirmado=true.",
    input_schema: {
      type: "object",
      properties: { ...esquemaCodigo, confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `producir la pieza final con el KV oficial de la propuesta comercial de ${input?.codigo} (Fase 3; el texto aprobado queda congelado)`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() => apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "final" } }));
      if (r.error) return falloJ(r.error, r.mensaje);
      const d = r.data;
      const texto = d.url
        ? `🎨 Pieza final de ${input?.codigo} lista (Fase 3, versión ${d.final.version}, KV oficial; texto idéntico al aprobado):\n${d.url}\nSolo lectura; la puedes revocar en el panel. El PPT final se descarga en el panel.`
        : `🎨 Pieza final de ${input?.codigo} lista (Fase 3, versión ${d.final.version}), pero ahora no pude crear el enlace público (${d.aviso_enlace}). Pídemelo en un rato.`;
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto });
    },
  },
  {
    name: "volver_fase_propuesta_comercial",
    categoria: "accion",
    tipos: ["ofertante"],
    description:
      "Vuelve la propuesta comercial a una fase ANTERIOR (hacia=1 para volver a iterar el texto, hacia=2 para revalidar la " +
      "maqueta) con un motivo. Anula la validación y la pieza final vigentes y queda registrado. ACCIÓN: describe y espera 'sí'.",
    input_schema: {
      type: "object",
      properties: {
        ...esquemaCodigo,
        hacia: { type: "integer", enum: [1, 2] },
        motivo: { type: "string", description: "Por qué se vuelve (queda registrado)." },
        confirmado: { type: "boolean", description: "true SOLO si el usuario ya confirmó." },
      },
      required: ["codigo", "hacia", "motivo"],
      additionalProperties: false,
    },
    resumenAccion: (input) => `volver la propuesta comercial de ${input?.codigo} a la Fase ${input?.hacia} (motivo: ${input?.motivo || "—"}); la validación vigente queda sin efecto`,
    ejecutar: async (input, ctx) => {
      const r = await llamar(() =>
        apiPost("propuesta_comercial_accion.php", { apiKey: ctx.apiKey, body: { codigo: input?.codigo, accion: "volver_fase", hacia: input?.hacia, motivo: input?.motivo || "" } }),
      );
      if (r.error) return falloJ(r.error, r.mensaje);
      const texto = `↩️ La propuesta de ${input?.codigo} volvió a la ${nombreFase(r.data.fase.fase)} (quedó registrado). Habrá que validarla de nuevo antes de la pieza final.`;
      fijarRespuesta(ctx, texto);
      return okJ({ texto_para_el_usuario: texto });
    },
  },
];

/* ------------------------------------------------------------------ avisos proactivos */

/**
 * Un ciclo: pide a Licitapp los avisos de fase pendientes (decisiones del cliente, pieza final lista con su URL
 * pública) y los envía. Solo confirma los que el puente entregó (message_id en modo live); los fallidos se reintentan
 * con el mismo client_message_id.
 */
export async function cicloAvisosFase(deps = {}) {
  const servicio = deps.servicio || servicioComercial;
  const enviar = deps.enviar || enviarTexto;
  const log = deps.log || console;
  let avisos = [];
  try {
    avisos = (await servicio({ accion: "revisar_avisos_fase" }))?.avisos || [];
  } catch (err) {
    log.error(`[fases] No se pudo revisar: ${String(err?.message || err)}`);
    return { revisados: 0, enviados: 0, fallidos: 0 };
  }
  let enviados = 0;
  let fallidos = 0;
  for (const a of avisos) {
    try {
      await internosComercial.enviarConfirmado({ to: a.numero, text: a.mensaje, clientMessageId: a.client_message_id }, enviar);
      await servicio({ accion: "confirmar_aviso_fase", evento_id: a.evento_id, ok: true });
      enviados++;
    } catch (err) {
      fallidos++;
      if (!err?.sinEnvio || !/modo de prueba/.test(String(err?.message))) {
        await servicio({ accion: "confirmar_aviso_fase", evento_id: a.evento_id, ok: false }).catch(() => {});
      }
      log.error(`[fases] No se entregó el aviso a ${a.numero}; se reintentará: ${String(err?.message || err)}`);
    }
  }
  return { revisados: avisos.length, enviados, fallidos };
}
