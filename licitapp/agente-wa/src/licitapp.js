/**
 * Cliente de la API v1 de Licitapp (SOLO LECTURA) y formateadores de respuesta.
 *
 * La empresa la determina la API key (Bearer), nunca un parámetro: por eso account_id
 * aquí es sólo una comprobación de identidad del MVP. El endpoint usado es
 *   GET {LICITAPP_API_BASE}/api/v1/oportunidades.php
 * que devuelve las licitaciones abiertas ordenadas por afinidad con el perfil de la cuenta.
 *
 * TODO (fases siguientes): este módulo es el punto donde se enchufarían más herramientas
 * de lectura (p. ej. /seguimiento.php, /panorama.php) y, por separado, las de escritura.
 * El MVP expone a propósito UNA sola herramienta de lectura.
 */
import { config } from "./config.js";

/**
 * Resuelve el número entrante a un usuario/cuenta del panel usando el servicio de Licitapp.
 * @param {string} numero número del remitente (se normaliza en el backend a E.164 solo dígitos).
 * @returns {Promise<null | {account_id:number, cuenta:string, usuario:object, config:object}>}
 *   null si el número no está registrado o el agente está apagado para esa persona (el agente IGNORA).
 */
export async function resolverUsuario(numero) {
  if (!config.agenteWaToken) {
    throw new Error("Falta AGENTE_WA_TOKEN para resolver el número con Licitapp.");
  }
  const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_resolver.php`);
  url.searchParams.set("numero", String(numero ?? ""));

  let res;
  try {
    res = await fetch(url, {
      headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" },
    });
  } catch (err) {
    throw new Error(`No se pudo contactar el servicio del agente de Licitapp: ${String(err)}`);
  }
  // 404 = sin usuario: no es un error, es "ignorar". Cualquier otro no-OK sí es error.
  if (res.status === 404) return null;
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const detalle = cuerpo?.error?.mensaje || cuerpo?.error?.codigo || `HTTP ${res.status}`;
    throw new Error(`El servicio del agente respondió con error: ${detalle}`);
  }
  return cuerpo.data || null;
}

/**
 * Guarda el par entrante/saliente de la conversación (memoria/auditoría). No lanza: el registro nunca
 * debe impedir responder al usuario.
 */
export async function registrarConversacion({ accountId, usuarioId, numero, entrante, saliente }) {
  if (!config.agenteWaToken) return;
  try {
    const res = await fetch(`${config.licitappApiBase}/api/v1/agente_wa_conversacion.php`, {
      method: "POST",
      headers: {
        Authorization: `Bearer ${config.agenteWaToken}`,
        "Content-Type": "application/json",
        Accept: "application/json",
      },
      body: JSON.stringify({ account_id: accountId, usuario_id: usuarioId ?? null, numero, entrante, saliente }),
    });
    if (!res.ok) console.warn(`[licitapp] No se pudo registrar la conversación (HTTP ${res.status}).`);
  } catch (err) {
    console.warn(`[licitapp] No se pudo registrar la conversación: ${String(err?.message || err)}`);
  }
}

/**
 * Consulta las oportunidades (licitaciones por afinidad) de la cuenta de la API key.
 * @param {object} args
 * @param {string} args.apiKey api key de la cuenta (la empresa sale siempre de la key).
 * @param {object} [args.filtros] { umbral?: number, desde?: 'AAAA-MM-DD', limit?: number }
 * @returns {Promise<{cuenta:string, umbral:number, perfil:object, resultados:Array, meta:object}>}
 */
export async function consultarOportunidades({ apiKey, filtros = {} } = {}) {
  if (!apiKey) {
    throw new Error("No hay api key configurada para esta cuenta (revisa LICITAPP_API_KEYS).");
  }
  const url = new URL(`${config.licitappApiBase}/api/v1/oportunidades.php`);
  if (filtros.umbral != null) url.searchParams.set("umbral", String(filtros.umbral));
  if (filtros.desde) url.searchParams.set("desde", String(filtros.desde));
  url.searchParams.set("limit", String(Math.min(Math.max(Number(filtros.limit) || 10, 1), 50)));

  let res;
  try {
    res = await fetch(url, {
      headers: {
        Authorization: `Bearer ${apiKey}`,
        Accept: "application/json",
      },
    });
  } catch (err) {
    throw new Error(`No se pudo contactar la API de Licitapp: ${String(err)}`);
  }

  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const detalle = cuerpo?.error?.mensaje || cuerpo?.error?.codigo || `HTTP ${res.status}`;
    throw new Error(`La API de Licitapp respondió con error: ${detalle}`);
  }

  const data = cuerpo.data || {};

  return {
    cuenta: data.cuenta ?? null,
    umbral: data.umbral ?? null,
    perfil: data.perfil ?? null,
    resultados: Array.isArray(data.resultados) ? data.resultados : [],
    meta: cuerpo.meta ?? {},
  };
}

/**
 * GET genérico a la API v1 con la api key de la cuenta. Devuelve `data` del sobre {ok,data,...}.
 * Lanza un Error con mensaje legible si la API responde error (incluye el código para que el agente
 * pueda explicarlo: p. ej. permiso_insuficiente, no_indexada, confirmacion_requerida).
 * @param {string} endpoint nombre del script, p. ej. "licitacion.php".
 * @param {object} args { apiKey, query }
 */
export async function apiGet(endpoint, { apiKey, query = {} } = {}) {
  return apiPeticion(endpoint, { apiKey, metodo: "GET", query });
}

/** POST genérico a la API v1 con la api key de la cuenta (escrituras). */
export async function apiPost(endpoint, { apiKey, body = {} } = {}) {
  return apiPeticion(endpoint, { apiKey, metodo: "POST", body });
}

async function apiPeticion(endpoint, { apiKey, metodo = "GET", query = {}, body = null } = {}) {
  if (!apiKey) {
    throw new Error("No hay api key configurada para esta cuenta (revisa LICITAPP_API_KEYS).");
  }
  const url = new URL(`${config.licitappApiBase}/api/v1/${endpoint}`);
  for (const [k, v] of Object.entries(query)) {
    if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
  }
  const opciones = {
    method: metodo,
    headers: { Authorization: `Bearer ${apiKey}`, Accept: "application/json" },
  };
  if (metodo === "POST") {
    opciones.headers["Content-Type"] = "application/json";
    opciones.body = JSON.stringify(body ?? {});
  }
  let res;
  try {
    res = await fetch(url, opciones);
  } catch (err) {
    throw new Error(`No se pudo contactar la API de Licitapp: ${String(err)}`);
  }
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const codigo = cuerpo?.error?.codigo || `http_${res.status}`;
    const mensaje = cuerpo?.error?.mensaje || `HTTP ${res.status}`;
    const e = new Error(mensaje);
    e.apiCodigo = codigo;
    e.apiStatus = res.status;
    throw e;
  }
  return { data: cuerpo.data ?? null, meta: cuerpo.meta ?? {} };
}

// --- Servicio de alertas (token de servicio, cruzado entre cuentas) ---

async function servicioAlertas({ metodo = "GET", query = {}, body = null } = {}) {
  if (!config.agenteWaToken) throw new Error("Falta AGENTE_WA_TOKEN para el servicio de alertas.");
  const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_alertas.php`);
  for (const [k, v] of Object.entries(query)) {
    if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
  }
  const opciones = {
    method: metodo,
    headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" },
  };
  if (metodo === "POST") {
    opciones.headers["Content-Type"] = "application/json";
    opciones.body = JSON.stringify(body ?? {});
  }
  const res = await fetch(url, opciones);
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const codigo = cuerpo?.error?.codigo || `http_${res.status}`;
    const e = new Error(cuerpo?.error?.mensaje || `HTTP ${res.status}`);
    e.apiCodigo = codigo;
    throw e;
  }
  return cuerpo.data ?? {};
}

/** Crea/reactiva una suscripción de alerta para un número. tipo: "estado" | "cierre". */
export async function crearAlertaServicio({ accountId, usuarioId, numero, codigo, tipo }) {
  return servicioAlertas({ metodo: "POST", body: { accion: "crear", account_id: accountId, usuario_id: usuarioId, numero, codigo, tipo } });
}

/** Lista las suscripciones activas de un número. */
export async function listarAlertasServicio({ accountId, numero }) {
  return servicioAlertas({ query: { accion: "listar", account_id: accountId, numero } });
}

/** Cancela una suscripción por id o por código (+tipo opcional). */
export async function cancelarAlertaServicio({ accountId, numero, id, codigo, tipo }) {
  return servicioAlertas({ metodo: "POST", body: { accion: "cancelar", account_id: accountId, numero, id, codigo, tipo } });
}

/** Revisa cambios pendientes (lo usa el poller). Devuelve { cambios: [...] }. */
export async function revisarAlertasServicio(accountId = null) {
  return servicioAlertas({ query: accountId ? { accion: "revisar", account_id: accountId } : { accion: "revisar" } });
}

/** Marca la referencia de una suscripción tras avisar (para no repetir). */
export async function confirmarAlertaServicio({ id, accountId, numero, referencia }) {
  return servicioAlertas({ metodo: "POST", body: { accion: "confirmar", id, account_id: accountId, numero, referencia } });
}

/** Carga el historial reciente de conversación de un número (memoria del agente). */
export async function historialConversacion({ accountId, numero, limit = 10 }) {
  if (!config.agenteWaToken) return [];
  try {
    const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_conversacion.php`);
    url.searchParams.set("account_id", String(accountId));
    url.searchParams.set("numero", String(numero));
    url.searchParams.set("limit", String(limit));
    const res = await fetch(url, { headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" } });
    const cuerpo = await res.json().catch(() => null);
    if (!res.ok || !cuerpo || cuerpo.ok !== true) return [];
    return Array.isArray(cuerpo.data?.mensajes) ? cuerpo.data.mensajes : [];
  } catch {
    return [];
  }
}

/** Normaliza una oportunidad cruda de la API a los campos que mostramos. */
export function resumirOportunidad(o) {
  return {
    codigo: o.codigo ?? null,
    nombre: o.nombre ?? "(sin nombre)",
    organismo: o.organismo ?? "(organismo no informado)",
    cierre: o.fecha_cierre ?? null,
    score: o.afinidad?.score ?? null,
    region: o.region ?? null,
    link: o.link ?? null,
  };
}

/** Fecha 'AAAA-MM-DD HH:MM:SS' -> 'DD-MM-AAAA' (o la hora si la trae y es útil). */
function fechaCorta(cierre) {
  if (!cierre) return "sin fecha";
  const m = String(cierre).match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}-${m[2]}-${m[1]}` : String(cierre);
}

/**
 * Formatea una respuesta de texto breve para WhatsApp a partir de las oportunidades.
 * Se usa tal cual en el camino determinista (sin LLM) y también está disponible para que
 * el agente la use como insumo.
 */
export function formatearRespuesta({ cuenta, umbral, resultados }, { limite = 5 } = {}) {
  if (!resultados.length) {
    return `No encontré oportunidades abiertas sobre el umbral de afinidad (${umbral ?? "—"}) para ${cuenta ?? "tu cuenta"} en este momento. Puedo avisarte cuando aparezcan nuevas.`;
  }
  const top = resultados.slice(0, limite).map(resumirOportunidad);
  const lineas = top.map((o, i) => {
    const score = o.score != null ? `afinidad ${o.score}/100` : "afinidad s/d";
    const partes = [`${i + 1}. *${o.nombre}*`, `   ${score} · cierra ${fechaCorta(o.cierre)} · ${o.organismo}`];
    if (o.codigo) partes.push(`   código ${o.codigo}`);
    return partes.join("\n");
  });
  const encabezado = `${cuenta ?? "Tu cuenta"} — ${resultados.length} oportunidad(es) abiertas, top ${top.length} por afinidad:`;
  const pie = `\nEl puntaje mide afinidad con tu perfil, no probabilidad de adjudicación.`;
  return `${encabezado}\n\n${lineas.join("\n")}${pie}`;
}
