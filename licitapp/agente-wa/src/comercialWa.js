/**
 * Flujo comercial por WhatsApp (journey del oferente, incremento 9). Voz y texto (el audio llega transcrito).
 *
 * Lo que NO se deja al LLM (guardarraíles deterministas, en código):
 *  - El «sí» / «no» / «solo avísale» / «reintentar» a una oferta pendiente lo interpreta continuarComercialWa() ANTES
 *    del LLM, y solo vale para la oferta vigente de ESTA conversación (cuenta + número + persona), que vive en la base
 *    (agente_wa_acciones). Un «confirmado» inventado por el modelo no ejecuta nada: las tools no tienen ese parámetro.
 *  - registrar_interes exige que el MENSAJE REAL del usuario exprese la decisión («vamos por esta», «quiero postular a
 *    la segunda»), sin negación ni hipótesis, y que la licitación esté identificada (código escrito, ordinal sobre la
 *    última lista mostrada, o «esta» con un foco único). Si no, devuelve el motivo para que el agente pregunte.
 *  - asignar_responsable solo avisa/comparte si el texto del usuario lo pide; sin verbo de asignar solo comparte con
 *    quien YA es responsable.
 *  - Los envíos por el puente cuentan como hechos solo con message_id del puente (modo live). En modo dry nada se
 *    marca como enviado ni cambia de estado.
 * La lógica de negocio (estados, borrador, enlace, permisos, consentimiento, aislamiento) vive en Licitapp
 * (config/comercial_wa.php, servicio agente_wa_comercial.php).
 */
import { config } from "./config.js";
import { enviarTexto } from "./qrworker.js";
import { urlsLocalesEn } from "./urlPublica.js";

/* ------------------------------------------------------------------ servicio */

export async function servicioComercial(body) {
  if (!config.agenteWaToken) throw Object.assign(new Error("Falta AGENTE_WA_TOKEN."), { apiCodigo: "sin_token" });
  let res;
  try {
    res = await fetch(`${config.licitappApiBase}/api/v1/agente_wa_comercial.php`, {
      method: "POST",
      headers: { Authorization: `Bearer ${config.agenteWaToken}`, "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(body),
    });
  } catch (err) {
    throw Object.assign(new Error(`No se pudo contactar Licitapp: ${String(err?.message || err)}`), { apiCodigo: "red", apiStatus: 0 });
  }
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    throw Object.assign(new Error(cuerpo?.error?.mensaje || `HTTP ${res.status}`), { apiCodigo: cuerpo?.error?.codigo || `http_${res.status}`, apiStatus: res.status });
  }
  return cuerpo.data;
}

const base = (ctx) => ({ account_id: ctx.accountId, numero: ctx.numero });

/* ------------------------------------------------------------------ lenguaje */

const FIN = String.raw`(?=$|[\s,.;:!¡¿?])`;
export const SI = new RegExp(String.raw`^\s*(s[ií]+|sip|confirmo|confirmar|dale|ok|okay|ya|de acuerdo|correcto|h[aá]zlo|hagámoslo|perfecto|por favor|bueno|claro|env[ií]a(lo|melo)?|m[aá]nd(a|ame)(lo)?|prep[aá]ralo)` + FIN, "i");
export const NO = new RegExp(String.raw`^\s*(no|nop|cancel(a|ar)|anul(a|ar)|descart(a|ar)|olv[ií]dalo|todav[ií]a no|a[uú]n no|despu[eé]s|m[aá]s tarde|d[eé]jalo)` + FIN, "i");
export const SOLO_AVISO = /\b(solo|s[oó]lo|nada m[aá]s|solamente)\s+(av[ií]sa|av[ií]sale|el aviso|notif)|\bsin (el )?(enlace|link|borrador)\b|\bav[ií]sale nom[aá]s\b/i;
export const REINTENTAR = /\b(reintent|vuelve a intentar|int[eé]ntalo de nuevo|de nuevo|otra vez|reenv[ií]a)/i;

const INTENCION = /\b(vamos (por|con|a postular|a ir por|a participar)|vamos a ofertar|quiero (postular|ir por|participar|ofertar|presentarme|tomar)|queremos (postular|ir por|participar|ofertar)|postulemos|postularemos|participemos|ofertemos|nos (interesa|quedamos con)|me interesa|la tomamos|lo tomamos|t[oó]mala|t[oó]mal[ao]s?|vamos con todo|ir por (esta|esa|la))\b/i;
const NEGACION = /\b(no (vamos|quiero|queremos|nos interesa|me interesa|postul|particip|ofert|la tom)|ni (cagando|loco|loca)|tampoco|desc[aá]rta)/i;
const HIPOTESIS = /\b(y si|si (fu[eé]ramos|vamos|postul|quisi|decidi|nos interesa|me interesa)|conviene|convendr[ií]a|deber[ií]amos|valdr[ií]a|qu[eé] tal si|podr[ií]amos|ser[ií]a (buena|bueno|conveniente)|supongamos|en caso de|quiz[aá]s?|tal vez|a lo mejor)\b|\?/i;
const ASIGNAR = /\b(as[ií]gn|reasign|responsable|a cargo|encarg|que la (vea|lleve|tome|prepare)|p[aá]sa(se)?la a|p[aá]s[aá]sel[ao] a|se (lo|la) pas(e|es|as|a)\b|p[aá]s(a|ale|asela|asele)\s+(la|esta|esa)\s+(licitaci[oó]n|\d)|d[eé]sela a|d[aá]sela a)/i;
const AVISAR = /\b(av[ií]sa|av[ií]sale|avisarle|notif[ií]ca|cu[eé]ntale|escr[ií]bele|inf[oó]rmale|dile|decile|dec[ií]rle|com[eé]ntale|hazle saber|que se entere|mensaje)/i;
// Lo que la persona pidió decirle al responsable («dile que revise los anexos antes del lunes»).
const MENSAJE_PEDIDO = /\b(?:dile|decile|dec[ií]rle|av[ií]sale|cu[eé]ntale|com[eé]ntale|escr[ií]bele|inf[oó]rmale|hazle saber|mensaje)\s*(?:de\s+)?(?:que|:)\s+(.{3,300}?)\s*[.!]?\s*$/i;

/**
 * Texto de la instrucción del usuario: el mensaje actual y, si es solo una confirmación («sí», «sí, por favor») a una
 * propuesta del agente («… ¿Confirmas?»), también el mensaje anterior del usuario (texto o transcripción de audio)
 * dentro de los últimos 30 minutos. Así una instrucción dada por audio o en otro mensaje no se pierde, y un «sí» suelto
 * sin instrucción previa del usuario sigue sin ejecutar nada.
 */
export function textoInstruccion(ctx) {
  const actual = String(ctx.textoUsuario || "");
  if (!SI.test(plano(actual))) return actual;
  const h = ctx.historial || [];
  const ultimaOut = [...h].reverse().find((m) => m.direccion === "out");
  if (!ultimaOut || !/\?/.test(ultimaOut.texto)) return actual;
  const idxOut = h.lastIndexOf(ultimaOut);
  const previa = [...h.slice(0, idxOut)].reverse().find((m) => m.direccion === "in");
  if (!previa) return actual;
  const fecha = Date.parse(String(previa.created_at || "").replace(" ", "T"));
  if (Number.isFinite(fecha) && Date.now() - fecha > 30 * 60 * 1000) return actual;
  return `${String(previa.texto).replace(/^\[audio\]\s*/i, "")}\n${actual}`;
}
const COMPARTIR = /\b(borrador|enlace|link|propuesta|comp[aá]rt|m[aá]nd(a|ale|arle)|env[ií](a|ale|arle))/i;
const PIDE_SEGUIMIENTO = /\b(seguimiento|pr[oó]xim[oa]s? (pasos?|acciones?)|c[oó]mo vamos|c[oó]mo van|prioriza|qu[eé] (hago|sigue|toca|hay que hacer)|recordatorio|pendientes? (de|con) (las )?licitaci|en qu[eé] estamos)/i;

export const RE_CODIGO = /\b\d{1,8}-\d{1,5}-[A-Z0-9]{2,6}\b/g;
const ORDINALES = [
  [/\b(primer[ao]?|1(ra|ro|°|º))\b|\b(la|el|numero|n°|nº|#)\s*1\b/i, 0],
  [/\b(segund[ao]|2(da|do|°|º))\b|\b(la|el|numero|n°|nº|#)\s*2\b/i, 1],
  [/\b(tercer[ao]?|3(ra|ro|°|º))\b|\b(la|el|numero|n°|nº|#)\s*3\b/i, 2],
  [/\b(cuart[ao]|4(ta|to|°|º))\b|\b(la|el|numero|n°|nº|#)\s*4\b/i, 3],
  [/\b(quint[ao]|5(ta|to|°|º))\b|\b(la|el|numero|n°|nº|#)\s*5\b/i, 4],
  [/\b(sext[ao]|6(ta|to))\b/i, 5],
  [/\b(ultim[ao])\b/i, -1],
];
const DEICTICO = /\b([eé]sta|[eé]sa|[eé]ste|[eé]se|esta licitaci[oó]n|esa licitaci[oó]n|la misma|aquella)\b/i;

/** Sin tildes (las regex trabajan sobre texto normalizado: \\b de JS no reconoce letras acentuadas). */
export function plano(texto) {
  return String(texto || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "");
}

export function codigosEn(texto) {
  return [...new Set(String(texto || "").toUpperCase().match(RE_CODIGO) || [])];
}

/* ------------------------------------------------------------------ memoria de la conversación */

/** Última lista de licitaciones mostrada y foco, por conversación (cuenta:número). Se reconstruye desde el historial. */
const memoria = new Map();
const claveMem = (ctx) => `${ctx.accountId}:${ctx.numero}`;
export function _limpiarMemoria() {
  memoria.clear();
}

/** Guarda lo que el usuario VIO: varias licitaciones = lista (para ordinales); una sola = foco («esta»). */
export function recordarDeTexto(texto, ctx) {
  const cods = codigosEn(texto);
  if (!cods.length) return;
  const m = memoria.get(claveMem(ctx)) || {};
  if (cods.length >= 2) memoria.set(claveMem(ctx), { lista: cods, foco: null, ts: Date.now() });
  else memoria.set(claveMem(ctx), { lista: m.lista || [], foco: cods[0], ts: Date.now() });
}

function memoriaDe(ctx) {
  const m = memoria.get(claveMem(ctx));
  if (m && Date.now() - m.ts < 6 * 3600 * 1000) return m;
  // Tras un reinicio: lo último que el agente mostró en el historial persistido.
  const salientes = (ctx.historial || []).filter((h) => h.direccion === "out").reverse();
  for (const h of salientes) {
    const cods = codigosEn(h.texto);
    if (cods.length >= 2) return { lista: cods, foco: null };
    if (cods.length === 1) return { lista: [], foco: cods[0] };
  }
  return { lista: [], foco: null };
}

/**
 * ¿A qué licitación se refiere el texto? → { codigo } | { ambigua, motivo } | null (no hay referencia).
 * Código escrito > ordinal sobre la última lista > «esta» con foco único.
 */
export function resolverReferencia(textoOriginal, ctx) {
  const texto = plano(textoOriginal);
  const escritos = codigosEn(texto);
  if (escritos.length === 1) return { codigo: escritos[0] };
  if (escritos.length > 1) return { ambigua: true, motivo: "El mensaje menciona varias licitaciones; pregunta a cuál se refiere." };
  const m = memoriaDe(ctx);
  for (const [re, i] of ORDINALES) {
    if (re.test(texto)) {
      if (!m.lista.length) return { ambigua: true, motivo: "Se refiere a una posición de una lista, pero no hay una lista reciente: pide el código o el nombre." };
      const idx = i < 0 ? m.lista.length - 1 : i;
      if (idx >= m.lista.length) return { ambigua: true, motivo: `La última lista tenía ${m.lista.length} licitaciones: pide cuál.` };
      return { codigo: m.lista[idx] };
    }
  }
  if (DEICTICO.test(texto) || /\b(vamos por|vamos con|postul)/i.test(texto)) {
    if (m.foco) return { codigo: m.foco };
    if (m.lista.length === 1) return { codigo: m.lista[0] };
    if (m.lista.length > 1) return { ambigua: true, motivo: `Hay ${m.lista.length} licitaciones en la última lista: pregunta cuál (por número o código).` };
  }
  return null;
}

/** ¿El mensaje real del usuario expresa la decisión de ir por una licitación? (no consulta, negación ni hipótesis). */
export function expresaInteres(texto, ctx) {
  const t = plano(texto);
  if (INTENCION.test(t) && !NEGACION.test(t) && !HIPOTESIS.test(t)) return true;
  // «sí» a la pregunta del agente «¿la registro como Interesado?».
  const ultima = [...(ctx.historial || [])].reverse().find((h) => h.direccion === "out");
  return SI.test(t) && !NEGACION.test(t) && Boolean(ultima) && /interesad[oa]/i.test(ultima.texto) && /\?/.test(ultima.texto) && !/vamos con otra/i.test(t);
}

/* ------------------------------------------------------------------ envío por el puente */

/** Envía y devuelve el message_id del puente, o lanza. En modo dry NO cuenta como enviado. */
async function enviarConfirmado({ to, text, clientMessageId }, enviar = enviarTexto) {
  const r = await enviar({ to, text, clientMessageId });
  const id = r?.response?.message_id;
  if (r?.mode !== "live" || r?.sent !== true || !id) {
    throw Object.assign(new Error(r?.mode === "dry" ? "modo de prueba (SEND_MODE=dry): no se envió" : "el puente no confirmó el envío"), { sinEnvio: true });
  }
  return String(id);
}

/** Envía el enlace del borrador al solicitante y cierra el ciclo (Preparar oferta solo si el puente confirmó). */
async function completarPreparacion(prep, ctx, deps) {
  try {
    const mensajeId = await enviarConfirmado({ to: prep.destino, text: prep.mensaje, clientMessageId: prep.client_message_id }, deps.enviar);
    const c = await servicioComercial({ accion: "confirmar_envio", ...base(ctx), accion_id: prep.accion_id, mensaje_id: mensajeId });
    return c.texto;
  } catch (err) {
    const f = await servicioComercial({ accion: "fallo_envio", ...base(ctx), accion_id: prep.accion_id, error: String(err?.message || err) });
    return f.texto;
  }
}

/** Envía el aviso/enlace al responsable (a SU número) y devuelve el texto para quien lo pidió. */
async function completarAviso(r, ctx, deps) {
  if (!r.envio) return r.texto;
  const prefijo = r.texto_asignacion ? `${r.texto_asignacion} ` : "";
  try {
    const mensajeId = await enviarConfirmado({ to: r.envio.destino, text: r.envio.mensaje, clientMessageId: r.envio.client_message_id }, deps.enviar);
    const c = await servicioComercial({ accion: "confirmar_aviso", ...base(ctx), accion_id: r.envio.accion_id, mensaje_id: mensajeId });
    return prefijo + c.texto;
  } catch (err) {
    const f = await servicioComercial({ accion: "fallo_aviso", ...base(ctx), accion_id: r.envio.accion_id, error: String(err?.message || err) });
    return prefijo + f.texto;
  }
}

/* ------------------------------------------------------------------ respuesta determinista a lo pendiente */

/**
 * Antes del LLM: si esta conversación tiene una oferta comercial abierta o un envío fallido, interpreta el mensaje.
 * Devuelve el texto a responder, o null si el mensaje no es una respuesta a eso (entonces sigue el LLM).
 */
export async function continuarComercialWa(texto, ctx, deps = ctx.deps || {}) {
  if (ctx.tipo === "demandante" || !config.agenteWaToken) return null;
  let pendiente;
  try {
    pendiente = (await servicioComercial({ accion: "pendiente", ...base(ctx) }))?.accion;
  } catch {
    return null; // sin servicio (p. ej. 050 sin aplicar o sin consentimiento): no interfiere.
  }
  if (!pendiente) return repararEnlacesLocales(texto, ctx, deps);
  const t = plano(texto).trim();
  const id = pendiente.id;
  try {
    if (pendiente.estado === "en_curso") {
      return SI.test(t) || REINTENTAR.test(t) ? "Estoy en eso; te aviso apenas termine." : null;
    }
    if (pendiente.estado === "fallida") {
      if (!(REINTENTAR.test(t) || SI.test(t))) {
        if (NO.test(t)) return (await servicioComercial({ accion: "rechazar", ...base(ctx), accion_id: id })).texto;
        return null;
      }
      const r = await servicioComercial({ accion: "reintentar", ...base(ctx), accion_id: id });
      return pendiente.tipo === "preparar_enviar" ? completarPreparacion(r, ctx, deps) : completarAviso(r, ctx, deps);
    }
    // Oferta abierta.
    if (pendiente.tipo === "avisar_responsable" && SOLO_AVISO.test(t)) {
      const r = await servicioComercial({ accion: "avisar", ...base(ctx), accion_id: id, modo: "solo_aviso" });
      return completarAviso(r, ctx, deps);
    }
    if (NO.test(t)) return (await servicioComercial({ accion: "rechazar", ...base(ctx), accion_id: id })).texto;
    if (!SI.test(t)) return null;
    if (pendiente.tipo === "preparar_enviar") {
      const prep = await servicioComercial({ accion: "preparar", ...base(ctx), accion_id: id });
      return completarPreparacion(prep, ctx, deps);
    }
    if (pendiente.tipo === "avisar_responsable") {
      const r = await servicioComercial({ accion: "avisar", ...base(ctx), accion_id: id, modo: "todo" });
      return completarAviso(r, ctx, deps);
    }
    return null;
  } catch (err) {
    // Error de Licitapp (cerrada, sin URL pública, permisos…): se dice tal cual; nada se anuncia como hecho.
    return `No pude hacerlo: ${String(err?.message || err)}`;
  }
}

/**
 * Enlaces que salieron con una dirección interna (localhost) antes del arreglo: con «reintentar» (o «el enlace no abre»)
 * se reenvía el MISMO enlace (mismo token, sin crear otro) con la URL pública vigente. El token se toma del historial
 * guardado de esta misma conversación.
 */
const PIDE_REENVIO = /\b(reintent|vuelve a intentar|reenv|no (abre|funciona|sirve|carga)|localhost)/i;
async function repararEnlacesLocales(texto, ctx, deps) {
  if (!PIDE_REENVIO.test(plano(texto))) return null;
  const salientes = (ctx.historial || []).filter((h) => h.direccion === "out").slice(-10).reverse();
  let tokens = [];
  for (const h of salientes) {
    tokens = urlsLocalesEn(h.texto).map((u) => (/propuesta\.php\?t=([A-Za-z0-9_-]{43})/.exec(u) || [])[1]).filter(Boolean);
    if (tokens.length) break;
  }
  if (!tokens.length) return null;
  const partes = [];
  for (const token of [...new Set(tokens)].slice(0, 3)) {
    try {
      const r = await servicioComercial({ accion: "reparar_enlace", ...base(ctx), token });
      await enviarConfirmado({ to: ctx.numero, text: r.mensaje, clientMessageId: r.client_message_id }, deps.enviar);
      partes.push("Te reenvié el enlace con la dirección pública vigente (es el mismo enlace, ahora abre desde el teléfono).");
    } catch (err) {
      partes.push(`No pude reenviar el enlace: ${String(err?.message || err)}`);
    }
  }
  return partes.join("\n");
}

/* ------------------------------------------------------------------ herramientas para el LLM */

/** Registra la respuesta determinista de una acción comercial para que sea la respuesta del turno (no el LLM). */
function fijarRespuesta(ctx, texto) {
  ctx.comercial = ctx.comercial || {};
  (ctx.comercial.respuestas ||= []).push(texto);
}
const okJ = (o) => JSON.stringify({ ok: true, ...o });
const falloJ = (error, mensaje) => JSON.stringify({ ok: false, error, mensaje });

export const HERRAMIENTAS_COMERCIALES = [
  {
    name: "registrar_interes",
    categoria: "accion",
    sinConfirmacion: true,
    tipos: ["ofertante"],
    description:
      "Registra (o recupera) una licitación como «Interesado» en Seguimiento cuando el usuario DECIDE ir por ella " +
      "(«vamos por esta», «quiero postular a la segunda»). Úsala solo ante una decisión, nunca por una consulta, una negación " +
      "o una hipótesis. Indica el código oficial: si el usuario dijo «la segunda» o «esta», usa el código de la última lista " +
      "que le mostraste. Nunca retrocede estados avanzados. La respuesta que verá el usuario (incluida la oferta de preparar " +
      "el borrador) la arma el sistema.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string", description: "Código oficial de la licitación (p. ej. 1057489-374-LP26)." } },
      required: ["codigo"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const texto = ctx.textoUsuario || "";
      if (!expresaInteres(texto, ctx)) {
        return falloJ("sin_decision", "El mensaje del usuario no expresa una decisión de ir por la licitación (es consulta, negación o hipótesis): no registres nada. Si corresponde, pregúntale si quiere registrarla como Interesado.");
      }
      const codigo = String(input?.codigo || "").trim().toUpperCase();
      const ref = resolverReferencia(texto, ctx);
      if (ref?.ambigua) return falloJ("ambigua", ref.motivo);
      if (ref?.codigo && ref.codigo !== codigo) {
        return falloJ("referencia_distinta", `Según la conversación, el usuario se refiere a ${ref.codigo}, no a ${codigo}. Confírmalo con él antes de registrar.`);
      }
      if (!ref) {
        const m = memoriaDe(ctx);
        const conocidas = new Set([...m.lista, m.foco, ...codigosEn((ctx.historial || []).map((h) => h.texto).join(" "))].filter(Boolean));
        if (!conocidas.has(codigo)) return falloJ("sin_identificar", "No queda claro a qué licitación se refiere: pídele solo el código o el nombre.");
      }
      try {
        const r = await servicioComercial({ accion: "interes", ...base(ctx), codigo });
        recordarDeTexto(codigo, ctx);
        fijarRespuesta(ctx, r.texto);
        if (r.oferta) ctx.comercial.ofertaCreada = r.oferta.accion_id;
        return okJ({ hecho: r.resultado, texto_para_el_usuario: r.texto });
      } catch (err) {
        return falloJ(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "asignar_responsable",
    categoria: "accion",
    sinConfirmacion: true,
    tipos: ["ofertante"],
    description:
      "Asigna o reasigna el responsable de una licitación a un miembro de la cuenta (por su nombre), y SOLO si el usuario lo " +
      "pidió explícitamente, le avisa por WhatsApp y/o le comparte el borrador con un enlace propio. Admite «asígnasela a Ana, " +
      "avísale y mándale el borrador» o «dile que revise los anexos». NO requiere confirmación: llámala EN EL MISMO TURNO de la " +
      "instrucción (texto o audio), sin preguntar «¿confirmas?». Si hay varias personas con ese nombre, el sistema pide aclarar. " +
      "Si algo falla, el sistema explica el motivo real; no sugieras ir al panel. Nunca envía nada al mandante.",
    input_schema: {
      type: "object",
      properties: {
        codigo: { type: "string", description: "Código oficial de la licitación." },
        persona: { type: "string", description: "Nombre de la persona del equipo, tal como lo dijo el usuario." },
        avisar: { type: "boolean", description: "true si el usuario pidió avisarle." },
        compartir: { type: "boolean", description: "true si el usuario pidió mandarle el borrador o el enlace." },
        mensaje: { type: "string", description: "Lo que el usuario pidió decirle, si lo hizo (el sistema usa sus palabras textuales)." },
      },
      required: ["codigo", "persona"],
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const deps = ctx.deps || {};
      const original = textoInstruccion(ctx);
      const texto = plano(original);
      const codigo = String(input?.codigo || "").trim().toUpperCase();
      const ref = resolverReferencia(texto, ctx);
      if (ref?.ambigua && !SI.test(plano(ctx.textoUsuario))) return falloJ("ambigua", ref.motivo);
      if (ref?.codigo && ref.codigo !== codigo) return falloJ("referencia_distinta", `El usuario parece referirse a ${ref.codigo}, no a ${codigo}: confírmalo.`);
      // Lo que se hace y se envía a un tercero depende del texto real del usuario (o de su instrucción confirmada), no de
      // lo que proponga el modelo.
      const asigna = ASIGNAR.test(texto);
      const compartir = Boolean(input?.compartir) && COMPARTIR.test(texto);
      const mPedido = MENSAJE_PEDIDO.exec(original.split("\n")[0]) || MENSAJE_PEDIDO.exec(original);
      const mensaje = mPedido ? mPedido[1].trim() : "";
      // Mandarle el borrador a quien se le asigna implica escribirle: el mensaje dice también que quedó a cargo.
      const avisar = (Boolean(input?.avisar) && AVISAR.test(texto)) || Boolean(mensaje) || (asigna && compartir);
      if (!asigna && !avisar && !compartir) {
        return falloJ("sin_instruccion", "El usuario no pidió asignar, avisar ni compartir en su mensaje ni en el anterior que confirmó: pregúntale a quién y qué quiere (sin mencionar errores internos).");
      }
      try {
        const r = await servicioComercial({ accion: "asignar", ...base(ctx), codigo, persona: String(input?.persona || ""), avisar, compartir, solo_responsable: !asigna, mensaje });
        const final = await completarAviso(r, ctx, deps);
        fijarRespuesta(ctx, final);
        if (r.oferta) ctx.comercial.ofertaCreada = r.oferta.accion_id;
        return okJ({ hecho: r.resultado, texto_para_el_usuario: final });
      } catch (err) {
        return falloJ(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "seguimiento_comercial",
    categoria: "lectura",
    tipos: ["ofertante"],
    description:
      "Seguimiento comercial activo: prioriza las licitaciones en Interesa / Preparando oferta (abiertas) según cierre, ajuste " +
      "al perfil, bases, excluyentes, riesgos, borrador, monto, responsable y tareas; explica por qué y, si el usuario pidió " +
      "seguimiento y es administrador, registra la próxima acción como tarea (sin duplicar, cerrando lo avanzado). " +
      "codigo opcional para una sola; solo_mias para las suyas. La respuesta la arma el sistema.",
    input_schema: {
      type: "object",
      properties: { codigo: { type: "string" }, solo_mias: { type: "boolean" } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      const aplicar = Boolean(ctx.alcance?.puedeEscribir) && PIDE_SEGUIMIENTO.test(plano(ctx.textoUsuario));
      try {
        const r = await servicioComercial({ accion: "seguimiento", ...base(ctx), aplicar, codigo: input?.codigo || null, solo_mias: Boolean(input?.solo_mias) });
        fijarRespuesta(ctx, r.texto);
        recordarDeTexto(r.texto, ctx);
        return okJ({ texto_para_el_usuario: r.texto, items: (r.items || []).map((i) => ({ codigo: i.codigo, proxima_accion: i.proxima_accion, porque: i.porque })) });
      } catch (err) {
        return falloJ(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
  {
    name: "preferencias_seguimiento",
    categoria: "alerta",
    tipos: ["ofertante"],
    description:
      "Activa o pausa los avisos proactivos de seguimiento comercial del usuario y su horario (horas de Chile). " +
      "Ej.: «pausa los avisos de seguimiento», «avísame solo entre 8 y 18».",
    input_schema: {
      type: "object",
      properties: { proactivo: { type: "boolean" }, hora_desde: { type: "integer" }, hora_hasta: { type: "integer" } },
      additionalProperties: false,
    },
    ejecutar: async (input, ctx) => {
      try {
        const body = { accion: "preferencias", ...base(ctx) };
        for (const k of ["proactivo", "hora_desde", "hora_hasta"]) if (input?.[k] !== undefined) body[k] = input[k];
        const r = await servicioComercial(body);
        fijarRespuesta(ctx, r.texto);
        return okJ({ texto_para_el_usuario: r.texto });
      } catch (err) {
        return falloJ(err.apiCodigo || "error", String(err?.message || err));
      }
    },
  },
];

/* ------------------------------------------------------------------ después del LLM */

/**
 * Cierra el turno: si una acción comercial respondió, ESA es la respuesta (no lo que redacte el modelo); si el LLM
 * respondió otra cosa, la oferta anterior caduca (el «sí» siguiente ya no la ejecuta). Recuerda lo mostrado.
 */
const AFIRMA_ENVIO = /\b(te )?(envie|mande|comparti)\b.{0,40}\b(enlace|borrador|link)\b|\b(la )?(pase|movi|paso|quedo)\b.{0,25}\bpreparar oferta\b|\b(le )?avise a\b/i;
export const RESPUESTA_SEGURA =
  "Eso no lo hice en este mensaje. Para preparar el borrador y enviarte el enlace dime por cuál licitación vamos (por ejemplo «vamos por la 2002-2-LP26»); para avisar a alguien, «asígnasela a <nombre> y avísale».";

export async function cerrarTurnoComercial(reply, ctx) {
  const c = ctx.comercial || {};
  let final = c.respuestas?.length ? c.respuestas.join("\n\n") : reply;
  // Si ninguna acción comercial corrió en este turno, el modelo no puede afirmar que envió, avisó o cambió de etapa.
  if (!c.respuestas?.length && AFIRMA_ENVIO.test(plano(final))) final = RESPUESTA_SEGURA;
  if (ctx.tipo !== "demandante" && config.agenteWaToken) {
    try {
      await servicioComercial({ accion: "expirar", ...base(ctx), excepto: c.ofertaCreada || 0 });
    } catch {
      /* sin servicio: nada que expirar */
    }
  }
  recordarDeTexto(final, ctx);
  return final;
}

/* ------------------------------------------------------------------ seguimiento proactivo (poller) */

/** Un ciclo: pide los resúmenes pendientes, los envía y confirma solo los que el puente entregó. */
export async function cicloSeguimiento(deps = {}) {
  const servicio = deps.servicio || servicioComercial;
  const enviar = deps.enviar || enviarTexto;
  const log = deps.log || console;
  let resumenes = [];
  try {
    resumenes = (await servicio({ accion: "revisar_seguimiento" }))?.resumenes || [];
  } catch (err) {
    log.error(`[seguimiento] No se pudo revisar: ${String(err?.message || err)}`);
    return { revisados: 0, enviados: 0, fallidos: 0 };
  }
  let enviados = 0;
  let fallidos = 0;
  for (const r of resumenes) {
    try {
      await enviarConfirmado({ to: r.numero, text: r.mensaje, clientMessageId: r.client_message_id }, enviar);
      await servicio({ accion: "confirmar_seguimiento", account_id: r.account_id, usuario_id: r.usuario_id, huellas: r.huellas });
      enviados++;
    } catch (err) {
      fallidos++;
      log.error(`[seguimiento] No se entregó el resumen a ${r.numero}; se reintentará: ${String(err?.message || err)}`);
    }
  }
  return { revisados: resumenes.length, enviados, fallidos };
}

export const _internos = { enviarConfirmado, memoriaDe, INTENCION, NEGACION, HIPOTESIS, AVISAR, COMPARTIR, ASIGNAR, PIDE_SEGUIMIENTO };
