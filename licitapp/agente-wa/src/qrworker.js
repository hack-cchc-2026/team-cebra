/**
 * Envío de la respuesta de WhatsApp a través del puente qr-worker (SocialShop/Baileys).
 *
 * Contrato del worker (POST /sessions/:id/send): body { to, client_message_id, type, text }.
 * Es idempotente por client_message_id. La petición app->worker va firmada:
 *   Authorization:     Bearer <QR_WORKER_TOKEN>
 *   X-WACRM-Timestamp: unix seconds
 *   X-WACRM-Signature: sha256=HMAC(QR_WORKER_SIGNING_SECRET, `${ts}.${rawBody}`)
 *
 * SEND_MODE controla el comportamiento:
 *   dry  -> no llama al worker; sólo loguea el payload (prueba sin teléfono).
 *   live -> envía de verdad.
 */
import { createHmac } from "node:crypto";
import { config } from "./config.js";
import { sinUrlsLocales } from "./urlPublica.js";

function firmar(secret, timestamp, rawBody) {
  return createHmac("sha256", secret).update(`${timestamp}.${rawBody}`).digest("hex");
}

/**
 * Envía (o simula) un mensaje de texto a `to` por la sesión configurada.
 * @param {object} args { to, text, clientMessageId }
 * @returns {Promise<{mode:string, sent:boolean, payload:object, response?:any}>}
 */
export async function enviarTexto({ to, text: textoOriginal, clientMessageId }) {
  // Red de seguridad: ningún mensaje sale con una dirección interna (localhost, 127.x, red privada): no abre en el teléfono.
  const { texto: text, cambiado } = sinUrlsLocales(textoOriginal);
  if (cambiado) console.warn(`[qr-worker] Se quitó una URL interna de un mensaje a ${to} (no hay URL pública en ese enlace).`);
  const payload = {
    to,
    client_message_id: clientMessageId,
    type: "text",
    text,
  };

  if (config.sendMode !== "live") {
    console.log(
      `[qr-worker][DRY] Enviaría a ${to} por sesión ${config.qrSessionId || "(sin QR_SESSION_ID)"}:\n` +
        JSON.stringify(payload, null, 2),
    );
    return { mode: "dry", sent: false, payload };
  }

  // Modo live: requiere worker configurado.
  for (const [k, v] of Object.entries({
    QR_SESSION_ID: config.qrSessionId,
    QR_WORKER_TOKEN: config.qrWorkerToken,
    QR_WORKER_SIGNING_SECRET: config.qrWorkerSigningSecret,
  })) {
    if (!v) throw new Error(`SEND_MODE=live pero falta ${k}`);
  }

  const rawBody = JSON.stringify(payload);
  const ts = Math.floor(Date.now() / 1000).toString();
  const url = `${config.qrWorkerUrl}/sessions/${config.qrSessionId}/send`;

  const res = await fetch(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Authorization: `Bearer ${config.qrWorkerToken}`,
      "X-WACRM-Timestamp": ts,
      "X-WACRM-Signature": `sha256=${firmar(config.qrWorkerSigningSecret, ts, rawBody)}`,
    },
    body: rawBody,
  });

  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const detalle = data?.error || `HTTP ${res.status}`;
    throw new Error(`El qr-worker rechazó el envío: ${detalle}`);
  }
  console.log(`[qr-worker][LIVE] Enviado a ${to}: message_id=${data?.message_id} status=${data?.status}`);
  return { mode: "live", sent: true, payload, response: data };
}

/**
 * Descarga los bytes de un adjunto entrante del qr-worker (hay un TTL antes de que los borre).
 * Autenticación igual que /send: Bearer QR_WORKER_TOKEN + firma HMAC de `${ts}.${rawBody}` (rawBody = "" en GET).
 *
 * @param {object} args { mediaId, sessionId? }  sessionId por defecto el de config.qrSessionId.
 * @returns {Promise<{ bytes: Buffer, mime: string, fileName: string }>}
 */
export async function descargarMedia({ mediaId, sessionId } = {}) {
  if (!mediaId) throw new Error("Falta mediaId para descargar el adjunto.");
  const session = sessionId || config.qrSessionId;
  for (const [k, v] of Object.entries({
    QR_SESSION_ID: session,
    QR_WORKER_TOKEN: config.qrWorkerToken,
    QR_WORKER_SIGNING_SECRET: config.qrWorkerSigningSecret,
  })) {
    if (!v) throw new Error(`descargarMedia requiere ${k}.`);
  }
  const ts = Math.floor(Date.now() / 1000).toString();
  const url = `${config.qrWorkerUrl}/sessions/${session}/media/${encodeURIComponent(mediaId)}`;
  const res = await fetch(url, {
    headers: {
      Authorization: `Bearer ${config.qrWorkerToken}`,
      "X-WACRM-Timestamp": ts,
      "X-WACRM-Signature": `sha256=${firmar(config.qrWorkerSigningSecret, ts, "")}`,
    },
  });
  if (!res.ok) {
    let detalle = `HTTP ${res.status}`;
    try {
      const err = await res.json();
      detalle = err?.error || detalle;
    } catch {}
    throw new Error(`El qr-worker rechazó la descarga del adjunto ${mediaId}: ${detalle}`);
  }
  const mime = res.headers.get("content-type") || "application/octet-stream";
  const fileNameHeader = res.headers.get("x-file-name") || "";
  let fileName = "archivo";
  try {
    fileName = decodeURIComponent(fileNameHeader) || "archivo";
  } catch {
    fileName = fileNameHeader || "archivo";
  }
  const arrayBuffer = await res.arrayBuffer();
  return { bytes: Buffer.from(arrayBuffer), mime, fileName };
}
