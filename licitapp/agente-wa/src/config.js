/**
 * Configuración del agente. Todo sale del entorno (.env).
 * Falla temprano sólo en lo imprescindible para arrancar; el resto se valida al usarse,
 * para que el modo de prueba (dry-run, sin ANTHROPIC_API_KEY) funcione igual.
 */
import "dotenv/config";

function req(name) {
  const v = process.env[name];
  if (!v) {
    console.error(`[config] Falta la variable de entorno obligatoria: ${name}`);
    process.exit(1);
  }
  return v;
}

const sinBarra = (u) => String(u || "").replace(/\/+$/, "");

/**
 * Mapa de credenciales por cuenta: cada cuenta consulta la API v1 con SU api key (la empresa sale de la key).
 * Fuentes combinadas (la segunda no pisa a la primera):
 *  - LICITAPP_API_KEYS: JSON {"2":"lk_...","3":"lk_..."}.
 *  - LICITAPP_API_KEY + DEFAULT_ACCOUNT_ID: compatibilidad con el MVP (una sola cuenta).
 */
function resolverApiKeys() {
  const mapa = new Map();
  const crudo = process.env.LICITAPP_API_KEYS;
  if (crudo) {
    let obj;
    try {
      obj = JSON.parse(crudo);
    } catch {
      console.error("[config] LICITAPP_API_KEYS no es un JSON válido; se ignora.");
      obj = null;
    }
    if (obj && typeof obj === "object") {
      for (const [k, v] of Object.entries(obj)) {
        const id = Number(k);
        if (Number.isInteger(id) && id > 0 && typeof v === "string" && v) mapa.set(id, v);
      }
    }
  }
  const unica = process.env.LICITAPP_API_KEY;
  const cuentaUnica = Number(process.env.DEFAULT_ACCOUNT_ID || 2);
  if (unica && Number.isInteger(cuentaUnica) && !mapa.has(cuentaUnica)) mapa.set(cuentaUnica, unica);
  return mapa;
}

// Proveedor de LLM: "anthropic" | "deepseek". Si no se fija, se infiere por la key disponible.
function resolverProveedor() {
  const explicito = (process.env.LLM_PROVIDER || "").toLowerCase();
  if (explicito === "anthropic" || explicito === "deepseek") return explicito;
  if (process.env.ANTHROPIC_API_KEY) return "anthropic";
  if (process.env.DEEPSEEK_API_KEY) return "deepseek";
  return "ninguno"; // sin key -> respaldo determinista
}

export const config = {
  port: Number(process.env.PORT || 8790),

  // LLM
  llmProvider: resolverProveedor(),

  // Anthropic (Claude)
  anthropicApiKey: process.env.ANTHROPIC_API_KEY || null,
  anthropicModel: process.env.ANTHROPIC_MODEL || "claude-opus-4-8",

  // DeepSeek (API compatible con OpenAI)
  deepseekApiKey: process.env.DEEPSEEK_API_KEY || null,
  deepseekModel: process.env.DEEPSEEK_MODEL || "deepseek-chat",
  deepseekBaseUrl: sinBarra(process.env.DEEPSEEK_BASE_URL || "https://api.deepseek.com"),

  // ElevenLabs Speech-to-Text: transcribe las notas de voz de WhatsApp (sin key, el agente pide escribir).
  elevenlabsApiKey: process.env.ELEVENLABS_API_KEY || null,
  elevenlabsSttModel: process.env.ELEVENLABS_STT_MODEL || "scribe_v1",
  elevenlabsBaseUrl: sinBarra(process.env.ELEVENLABS_BASE_URL || "https://api.elevenlabs.io"),
  // Topes de consumo: tamaño máximo de una nota de voz (opus de WhatsApp ≈ 2 KB/s: 2 MB ≈ 15 min) y audios por número
  // en una hora.
  audioMaxBytes: Math.max(100 * 1024, Number(process.env.AUDIO_MAX_BYTES || 2 * 1024 * 1024)),
  audiosPorHora: Math.max(1, Number(process.env.AUDIOS_POR_HORA || 20)),

  // API v1 de Licitapp
  licitappApiBase: sinBarra(req("LICITAPP_API_BASE")),
  // Credenciales por cuenta (la empresa sale siempre de la key, nunca de un parámetro).
  apiKeys: resolverApiKeys(),

  // Token de servicio para resolver número -> usuario/cuenta y guardar la conversación (AGENTE_WA_TOKEN).
  // Debe coincidir con el AGENTE_WA_TOKEN del backend de Licitapp.
  agenteWaToken: process.env.AGENTE_WA_TOKEN || null,

  // Memoria de conversación: cuántos mensajes previos se cargan como contexto del LLM (0 = desactiva).
  historialMensajes: Math.max(0, Number(process.env.AGENTE_WA_HISTORIAL || 10)),

  // Poller de alertas proactivas (Fase 2): cada cuántos minutos revisa las suscripciones (0 = desactiva).
  alertaPollerMinutos: Math.max(0, Number(process.env.ALERTA_POLLER_MINUTOS || 5)),

  // Compatibilidad: cuenta por defecto del MVP (ya no se usa para responder; solo para el mapa de keys).
  defaultAccountId: Number(process.env.DEFAULT_ACCOUNT_ID || 2),

  // Puente de WhatsApp (qr-worker)
  qrWorkerUrl: sinBarra(process.env.QR_WORKER_URL || "http://localhost:8787"),
  qrSessionId: process.env.QR_SESSION_ID || null,
  qrWorkerToken: process.env.QR_WORKER_TOKEN || null,
  qrWorkerSigningSecret: process.env.QR_WORKER_SIGNING_SECRET || null,

  // Verificación de la firma del webhook entrante (opcional)
  waWebhookSecret: process.env.WA_WEBHOOK_SECRET || null,
  // Ventana de tolerancia de reloj para la firma del webhook, en segundos.
  maxSkewSeconds: 300,

  // Envío de la respuesta: "dry" (sólo loguea) o "live" (envía por el worker).
  sendMode: (process.env.SEND_MODE || "dry").toLowerCase() === "live" ? "live" : "dry",
};

// ¿Hay un proveedor de LLM utilizable? Si no, se usa el respaldo determinista.
export const usaLLM = config.llmProvider === "anthropic"
  ? Boolean(config.anthropicApiKey)
  : config.llmProvider === "deepseek"
    ? Boolean(config.deepseekApiKey)
    : false;

/** Credencial (api key) de una cuenta, o null si no está configurada. */
export function apiKeyDeCuenta(accountId) {
  return config.apiKeys.get(Number(accountId)) || null;
}

/** Etiqueta legible del motor activo (para /health y logs). */
export function etiquetaMotor() {
  if (!usaLLM) return "respaldo-determinista";
  if (config.llmProvider === "anthropic") return `anthropic:${config.anthropicModel}`;
  if (config.llmProvider === "deepseek") return `deepseek:${config.deepseekModel}`;
  return "respaldo-determinista";
}
