/**
 * Cliente del servicio de intake de licitaciones privadas (Fase B).
 *
 * Como el resolver/alertas, usa el token de servicio AGENTE_WA_TOKEN. El backend resuelve el usuario por su
 * número y rechaza (404 usuario_no_coincide) si el account_id no coincide con el de ese número, para no
 * debilitar el aislamiento de Fase A. Las acciones de escritura exigen admin: el backend responde 403
 * permiso_insuficiente si el usuario no lo es.
 *
 * Expone también `procesarAdjuntoEntrante`: descarga del qr-worker con los bytes de un adjunto y los sube al
 * intake activo. Idempotente por mediaId (el backend salta duplicados en documentos_recibidos).
 */
import { config } from "./config.js";
import { descargarMedia } from "./qrworker.js";

function requerirToken() {
  if (!config.agenteWaToken) throw new Error("Falta AGENTE_WA_TOKEN para el servicio de intake.");
}

async function intakePeticion({ metodo = "GET", query = {}, body = null } = {}) {
  requerirToken();
  const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_intake.php`);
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
    e.apiStatus = res.status;
    throw e;
  }
  return cuerpo.data ?? {};
}

export async function estadoIntake({ accountId, numero }) {
  return intakePeticion({ query: { accion: "estado", account_id: accountId, numero } });
}

export async function iniciarIntake({ accountId, numero }) {
  return intakePeticion({ metodo: "POST", body: { accion: "iniciar", account_id: accountId, numero } });
}

export async function fijarDatosIntake({ accountId, numero, campos }) {
  return intakePeticion({ metodo: "POST", body: { accion: "fijar_datos", account_id: accountId, numero, campos } });
}

export async function clasificarUltimoDocumento({ accountId, numero, tipo }) {
  return intakePeticion({ metodo: "POST", body: { accion: "clasificar_documento", account_id: accountId, numero, tipo } });
}

export async function cancelarIntake({ accountId, numero }) {
  return intakePeticion({ metodo: "POST", body: { accion: "cancelar", account_id: accountId, numero } });
}

export async function confirmarCrearIntake({ accountId, numero }) {
  return intakePeticion({ metodo: "POST", body: { accion: "confirmar_crear", account_id: accountId, numero } });
}

/**
 * Sube un adjunto (bytes en Buffer) al intake. Usa multipart/form-data; Node 18+ construye FormData/Blob nativos.
 */
export async function registrarDocumentoIntake({ accountId, numero, mediaId, fileName, mime, bytes, caption, tipo }) {
  requerirToken();
  const url = `${config.licitappApiBase}/api/v1/agente_wa_intake.php`;
  const form = new FormData();
  form.append("accion", "registrar_documento");
  form.append("account_id", String(accountId));
  form.append("numero", String(numero));
  if (mediaId) form.append("media_id", String(mediaId));
  if (fileName) form.append("nombre", String(fileName));
  if (caption) form.append("caption", String(caption));
  if (tipo) form.append("tipo", String(tipo));
  const blob = new Blob([bytes], { type: mime || "application/octet-stream" });
  form.append("archivo", blob, fileName || "archivo");
  const res = await fetch(url, {
    method: "POST",
    headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" },
    body: form,
  });
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const codigo = cuerpo?.error?.codigo || `http_${res.status}`;
    const e = new Error(cuerpo?.error?.mensaje || `HTTP ${res.status}`);
    e.apiCodigo = codigo;
    e.apiStatus = res.status;
    throw e;
  }
  return cuerpo.data ?? {};
}

/**
 * Descarga del qr-worker un adjunto entrante (por mediaId del descriptor del webhook) y lo registra en el
 * intake activo. Devuelve { documento, intake } (o lanza si no hay intake activo o hay un error de descarga).
 * Pensado para llamarse desde el webhook cuando el mensaje entrante trae media.
 *
 * @param {object} args { accountId, numero, media: { media_id, mime_type, file_name, caption? } }
 */
export async function procesarAdjuntoEntrante({ accountId, numero, media }) {
  if (!media?.media_id) throw new Error("El descriptor del adjunto no trae media_id.");
  const { bytes, mime, fileName } = await descargarMedia({ mediaId: media.media_id });
  return registrarDocumentoIntake({
    accountId,
    numero,
    mediaId: media.media_id,
    fileName: media.file_name || fileName || "archivo",
    mime: media.mime_type || mime,
    bytes,
    caption: media.caption || null,
    tipo: "otro",
  });
}
