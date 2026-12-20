/**
 * Servicio del agente de WhatsApp para Licitapp (MVP, SOLO LECTURA).
 *
 * Flujo:
 *   qr-worker --(webhook message.received)--> POST /wa/webhook
 *     -> agente (Claude tool-use o respaldo determinista) -> consultar_oportunidades (API v1)
 *     -> respuesta de texto -> POST /sessions/:id/send del qr-worker (o dry-run).
 *
 * Idempotencia por el header X-WACRM-Event-Id (entrega at-least-once del worker).
 * Verificación de firma del webhook opcional (WA_WEBHOOK_SECRET).
 */
import { createHmac, timingSafeEqual } from "node:crypto";
import { pathToFileURL } from "node:url";
import express from "express";
import { config, usaLLM, etiquetaMotor, apiKeyDeCuenta } from "./config.js";
import { responder, alcancePorRol } from "./agente.js";
import { resolverUsuario, registrarConversacion, historialConversacion } from "./licitapp.js";
import { enviarTexto } from "./qrworker.js";
import { crearPoller } from "./poller.js";
import { estadoIntake, procesarAdjuntoEntrante } from "./intake.js";
import { recibirArchivoWa, continuarDocumentoWa, pendienteDe } from "./documentosWa.js";
import { urlPublicaVigente } from "./urlPublica.js";
import { continuarComercialWa, cerrarTurnoComercial, cicloSeguimiento } from "./comercialWa.js";
import { textoDeAudio } from "./audioWa.js";
import { redactarPropuesta } from "./redaccionPropuesta.js";
import { cicloAvisosFase } from "./propuestaFases.js";

const app = express();
app.disable("x-powered-by");

// Captura el cuerpo crudo para poder verificar la firma HMAC.
app.use(
  express.json({
    limit: "1mb",
    verify: (req, _res, buf) => {
      req.rawBody = buf.toString("utf8");
    },
  }),
);

// --- Idempotencia en memoria por event id (TTL simple) ---
const EVENT_TTL_MS = 24 * 60 * 60 * 1000;
const vistos = new Map(); // eventId -> timestamp
function yaVisto(eventId) {
  if (!eventId) return false;
  const ahora = Date.now();
  for (const [k, t] of vistos) if (ahora - t > EVENT_TTL_MS) vistos.delete(k);
  if (vistos.has(eventId)) return true;
  vistos.set(eventId, ahora);
  return false;
}

function safeEqual(a, b) {
  const ba = Buffer.from(String(a), "utf8");
  const bb = Buffer.from(String(b), "utf8");
  if (ba.length !== bb.length || ba.length === 0) return false;
  return timingSafeEqual(ba, bb);
}

/**
 * Un KB con un decimal: "48 B", "1,2 KB", "3,4 MB". Pensado para el usuario, no para auditoría.
 */
function bytesLegibles(n) {
  const num = Number(n) || 0;
  if (num < 1024) return `${num} B`;
  if (num < 1024 * 1024) return `${(num / 1024).toFixed(1).replace(".", ",")} KB`;
  return `${(num / (1024 * 1024)).toFixed(1).replace(".", ",")} MB`;
}

/**
 * Descarga el adjunto del qr-worker y lo asocia al intake activo del remitente. Decide si responder al
 * usuario con un acuse automático ("Recibí X (Y KB)") o si deja que el LLM responda en el flujo normal
 * (p. ej. cuando el mensaje trae caption con instrucciones).
 */
async function manejarAdjuntoEntrante(data, contexto) {
  const media = data?.media || null;
  if (!media?.media_id) {
    return { adjunto: null, respuestaInmediata: contexto.tipo !== "demandante"
      ? await recibirArchivoWa(data, contexto)
      : "Recibí un archivo pero no pude leer su identificador. ¿Lo reenvías?" };
  }
  try {
    const intake = await estadoIntake({ accountId: contexto.accountId, numero: contexto.numero });
    if (!intake?.intake) {
      // Sin intake activo: una cuenta ofertante lo sube a su carpeta de oferta (pregunta el requisito y confirma).
      if (contexto.tipo !== "demandante") {
        return { adjunto: null, respuestaInmediata: await recibirArchivoWa(data, contexto) };
      }
      // Demandante sin intake: no guardamos el archivo (evita acumular bytes sin propósito).
      return { adjunto: null, respuestaInmediata: "Recibí un archivo, pero no estamos creando una licitación privada ahora. Si quieres, dime 'crear licitación privada' y luego lo asocio." };
    }
    if (!contexto.alcance?.puedeEscribir) {
      return { adjunto: null, respuestaInmediata: "Solo un administrador de la cuenta puede subir archivos a licitaciones privadas. Puedo ayudarte con consultas." };
    }
    const r = await procesarAdjuntoEntrante({ accountId: contexto.accountId, numero: contexto.numero, media });
    const doc = r.documento;
    const yaExistia = Boolean(doc?.repetido);
    const resumen = `${doc?.nombre || media.file_name || "archivo"} (${bytesLegibles(doc?.bytes || media.size_bytes || 0)})`;
    const captionTexto = (data?.caption || "").trim();
    // Si vino caption con instrucciones (p. ej. "úsalo como bases"), dejamos que el LLM lo interprete.
    if (captionTexto) {
      return { adjunto: doc, respuestaInmediata: null };
    }
    const prefijo = yaExistia ? "Ese archivo ya estaba cargado" : "Recibí";
    return {
      adjunto: doc,
      respuestaInmediata: `${prefijo}: ${resumen}. ¿Lo clasifico como bases, anexo o EETT? También puedes enviarme más archivos y luego confirmar.`,
    };
  } catch (err) {
    const codigo = err?.apiCodigo || "error";
    if (codigo === "permiso_insuficiente") {
      return { adjunto: null, respuestaInmediata: "Solo un administrador de la cuenta puede adjuntar archivos a una licitación privada." };
    }
    console.error(`[webhook][adjunto] ${String(err?.stack || err)}`);
    return { adjunto: null, respuestaInmediata: `No pude guardar el archivo: ${String(err?.message || err)}` };
  }
}

/** Verifica la firma del webhook si hay secreto configurado. Devuelve null si OK, o un mensaje de error. */
function verificarFirma(req) {
  if (!config.waWebhookSecret) return null; // verificación desactivada (modo prueba con curl)
  const timestamp = req.get("x-wacrm-timestamp") || "";
  const provista = (req.get("x-wacrm-signature") || "").replace(/^sha256=/, "");
  const ts = Number(timestamp);
  if (!Number.isFinite(ts)) return "timestamp inválido";
  if (Math.abs(Math.floor(Date.now() / 1000) - ts) > config.maxSkewSeconds) return "timestamp fuera de ventana";
  const esperada = createHmac("sha256", config.waWebhookSecret).update(`${timestamp}.${req.rawBody ?? ""}`).digest("hex");
  return safeEqual(provista, esperada) ? null : "firma inválida";
}

// URL pública vigente (la del túnel, releída en cada consulta) para que Licitapp arme enlaces que abran en el teléfono.
// Solo desde la misma máquina.
app.get("/url-publica", (req, res) => {
  const ip = String(req.socket?.remoteAddress || "");
  if (!["127.0.0.1", "::1", "::ffff:127.0.0.1"].includes(ip)) return res.status(403).json({ ok: false, error: "solo local" });
  const url = urlPublicaVigente();
  res.set("Cache-Control", "no-store");
  return res.status(url ? 200 : 503).json({ ok: Boolean(url), url: url || null });
});

// Redactor con IA de la propuesta comercial (incremento 10): lo llama Licitapp (PHP) en cada ronda de la Fase 1, desde
// el panel o desde WhatsApp. Solo local y con el token de servicio; no guarda nada (Licitapp valida y guarda).
app.post("/propuesta/redactar", async (req, res) => {
  const ip = String(req.socket?.remoteAddress || "");
  if (!["127.0.0.1", "::1", "::ffff:127.0.0.1"].includes(ip)) return res.status(403).json({ ok: false, error: "solo local" });
  const token = String(req.get("authorization") || "").replace(/^Bearer\s+/i, "");
  if (!config.agenteWaToken || !safeEqual(token, config.agenteWaToken)) return res.status(401).json({ ok: false, error: "token" });
  try {
    return res.json(await redactarPropuesta(req.body));
  } catch (err) {
    console.error(`[propuesta/redactar] ${String(err?.message || err)}`);
    return res.status(err?.status || 502).json({ ok: false, mensaje: String(err?.message || err).slice(0, 300) });
  }
});

app.get("/health", (_req, res) =>
  res.json({ ok: true, motor: etiquetaMotor(), send_mode: config.sendMode }),
);

app.post("/wa/webhook", async (req, res) => {
  const eventId = req.get("x-wacrm-event-id") || null;

  const errFirma = verificarFirma(req);
  if (errFirma) return res.status(401).json({ ok: false, error: errFirma });

  const body = req.body ?? {};
  const { event_type: eventType, session_id: sessionId, data } = body;

  // Idempotencia: si ya procesamos este event id, 200 sin reprocesar.
  if (yaVisto(eventId)) return res.json({ ok: true, duplicado: true, event_id: eventId });

  // Sólo nos interesan mensajes entrantes. Admitimos texto; para document/image/video/audio solo si el remitente
  // tiene un intake de licitación privada activo (Fase B), que indica que está subiendo archivos.
  if (eventType !== "message.received") {
    return res.json({ ok: true, ignorado: true, event_type: eventType });
  }
  const tipoMensaje = data?.type || "";
  const tiposMedia = ["document", "image", "video", "audio"];
  let esMedia = tiposMedia.includes(tipoMensaje);
  if (tipoMensaje !== "text" && !esMedia) {
    return res.json({ ok: true, ignorado: true, motivo: "tipo_no_soportado", type: tipoMensaje });
  }

  let texto = (data.text || data.caption || "").trim();
  let deAudio = false;
  const from = data.from;
  if (!from) return res.json({ ok: true, ignorado: true, motivo: "sin remitente" });
  if (!esMedia && !texto) return res.json({ ok: true, ignorado: true, motivo: "sin texto" });

  try {
    // Resolución número -> usuario/cuenta/rol. Sin match: el agente IGNORA (no responde nada).
    const identidad = await resolverUsuario(from);
    if (identidad === null) {
      console.log(`[webhook] Número no registrado o agente apagado (${from}); se ignora sin responder.`);
      return res.json({ ok: true, ignorado: true, motivo: "numero_no_registrado" });
    }

    const apiKey = apiKeyDeCuenta(identidad.account_id);
    if (!apiKey) {
      // Número válido pero sin credencial de su cuenta: no exponemos nada; se ignora y se avisa en logs.
      console.error(`[webhook] Falta api key para la cuenta ${identidad.account_id} (LICITAPP_API_KEYS); se ignora.`);
      return res.json({ ok: true, ignorado: true, motivo: "cuenta_sin_credencial" });
    }

    // Memoria de conversación: carga los últimos mensajes de este número para que funcione la confirmación
    // de acciones entre turnos ("muévela a interesa" -> "¿confirmas?" -> "sí").
    const historial = config.historialMensajes
      ? await historialConversacion({ accountId: identidad.account_id, numero: from, limit: config.historialMensajes })
      : [];

    const contexto = {
      accountId: identidad.account_id,
      cuenta: identidad.cuenta,
      tipo: identidad.tipo || "ofertante",
      apiKey,
      numero: from,
      usuario: identidad.usuario,
      alcance: alcancePorRol(identidad.usuario),
      config: identidad.config || {},
      historial,
    };

    // Nota de voz: se transcribe (ElevenLabs) y desde aquí se trata como si la persona lo hubiera escrito; la
    // respuesta va por texto. Si no se puede (sin key, error), se le contesta que lo escriba.
    if (tipoMensaje === "audio") {
      const a = await textoDeAudio(data, { consentimiento: identidad.consentimiento_wa !== false, numero: from });
      if (a.respuesta) {
        const envio = await enviarTexto({ to: from, text: a.respuesta, clientMessageId: `agente-audio-${eventId || data.message_id || Date.now()}` });
        await registrarConversacion({ accountId: identidad.account_id, usuarioId: identidad.usuario?.id ?? null, numero: from, entrante: "[audio sin transcribir]", saliente: a.respuesta });
        return res.json({ ok: true, event_id: eventId, cuenta: identidad.account_id, reply: a.respuesta, audio: false, send: envio });
      }
      console.log(`[webhook] audio de ${from} transcrito (${a.idioma || "idioma ?"}, ${a.texto.length} caracteres)`);
      texto = a.texto;
      esMedia = false;
      deAudio = true;
    }

    // Si llegó un adjunto y hay intake activo, descárgalo del qr-worker y asócialo al intake ANTES de responder.
    // Así el agente puede confirmar el archivo recibido con su nombre y tamaño en la misma respuesta.
    let adjunto = null;
    if (esMedia) {
      const r = await manejarAdjuntoEntrante(data, contexto);
      adjunto = r.adjunto;
      if (r.respuestaInmediata) {
        const envio = await enviarTexto({ to: from, text: r.respuestaInmediata, clientMessageId: `agente-adj-${eventId || data.message_id || Date.now()}` });
        await registrarConversacion({ accountId: identidad.account_id, usuarioId: identidad.usuario?.id ?? null, numero: from, entrante: `[adjunto ${data?.media?.file_name || tipoMensaje}]`, saliente: r.respuestaInmediata });
        return res.json({ ok: true, event_id: eventId, cuenta: identidad.account_id, reply: r.respuestaInmediata, adjunto, send: envio });
      }
    }

    if (!esMedia && pendienteDe(contexto)) {
      const r = await continuarDocumentoWa(texto, contexto);
      if (r) {
        const envio = await enviarTexto({ to: from, text: r, clientMessageId: `agente-doc-${eventId || data.message_id || Date.now()}` });
        await registrarConversacion({ accountId: identidad.account_id, usuarioId: identidad.usuario?.id ?? null, numero: from, entrante: texto, saliente: r });
        return res.json({ ok: true, event_id: eventId, cuenta: identidad.account_id, reply: r, documento_pendiente: Boolean(pendienteDe(contexto)), send: envio });
      }
    }

    // Flujo comercial (incremento 9): el «sí»/«no»/«solo avísale»/«reintentar» a una oferta pendiente de ESTA
    // conversación lo resuelve el código, no el LLM. Vale igual para texto y voz (el audio ya viene transcrito).
    if (!esMedia && texto) {
      const r = await continuarComercialWa(texto, contexto);
      if (r) {
        const envio = await enviarTexto({ to: from, text: r, clientMessageId: `agente-com-${eventId || data.message_id || Date.now()}` });
        await registrarConversacion({ accountId: identidad.account_id, usuarioId: identidad.usuario?.id ?? null, numero: from, entrante: deAudio ? `[audio] ${texto}` : texto, saliente: r });
        return res.json({ ok: true, event_id: eventId, cuenta: identidad.account_id, reply: r, comercial: true, audio: deAudio || undefined, send: envio });
      }
    }

    const textoEntrante = texto || (adjunto ? `[adjunto ${adjunto.nombre || data?.media?.file_name || tipoMensaje}]` : "");
    contexto.textoUsuario = textoEntrante;
    const reply = await cerrarTurnoComercial(await responder(textoEntrante, contexto), contexto);
    const entranteRegistrado = deAudio ? `[audio] ${textoEntrante}` : textoEntrante;
    const clientMessageId = `agente-${eventId || data.message_id || Date.now()}`;
    const envio = await enviarTexto({ to: from, text: reply, clientMessageId });

    // Memoria/auditoría: guarda el entrante y la respuesta (no bloquea la respuesta al usuario).
    await registrarConversacion({
      accountId: identidad.account_id,
      usuarioId: identidad.usuario?.id ?? null,
      numero: from,
      entrante: entranteRegistrado,
      saliente: reply,
    });

    return res.json({ ok: true, event_id: eventId, cuenta: identidad.account_id, reply, adjunto, audio: deAudio || undefined, send: envio });
  } catch (err) {
    console.error(`[webhook] Error procesando el mensaje: ${String(err?.stack || err)}`);
    // 500 -> el worker reintentará con el mismo event id (seguro por la idempotencia).
    // Quitamos el id de "vistos" para no bloquear el reintento.
    if (eventId) vistos.delete(eventId);
    return res.status(500).json({ ok: false, error: String(err?.message || err) });
  }
});

app.use((_req, res) => res.status(404).json({ ok: false, error: "No encontrado" }));

// La app se exporta para los tests (webhook inbound) sin abrir el puerto ni arrancar el poller.
export { app, verificarFirma };

// Solo escucha y arranca el poller cuando se ejecuta directamente (node src/index.js), no al importarse en un test.
const ejecutadoDirecto = Boolean(process.argv[1]) && import.meta.url === pathToFileURL(process.argv[1]).href;
if (ejecutadoDirecto) {
  app.listen(config.port, () => {
    console.log(
      `[agente-wa] escuchando en http://localhost:${config.port}  ` +
        `(motor: ${etiquetaMotor()}, SEND_MODE=${config.sendMode}, cuentas=${config.apiKeys.size}, resolver=${config.agenteWaToken ? "sí" : "NO (falta AGENTE_WA_TOKEN)"})`,
    );
    // Poller de alertas proactivas (Fase 2): corre en segundo plano si está configurado y hay token de servicio.
    if (config.agenteWaToken) {
      crearPoller().iniciar();
      // Seguimiento comercial proactivo (incremento 9): un resumen diario con novedades, en el horario de cada persona.
      const minutos = config.alertaPollerMinutos;
      if (minutos) {
        const t = setInterval(() => cicloSeguimiento().catch((err) => console.error(`[seguimiento] ${String(err?.message || err)}`)), minutos * 60 * 1000);
        if (t.unref) t.unref();
      }
      // Avisos de fase de la propuesta comercial (incremento 10): validación del cliente y pieza final lista. Cada minuto.
      {
        const t2 = setInterval(() => cicloAvisosFase().catch((err) => console.error(`[fases] ${String(err?.message || err)}`)), 60 * 1000);
        if (t2.unref) t2.unref();
      }
    } else {
      console.warn("[agente-wa] Poller de alertas inactivo: falta AGENTE_WA_TOKEN.");
    }
  });
}
