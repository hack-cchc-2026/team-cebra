/**
 * Notas de voz de WhatsApp: el qr-worker descarga el audio (data.type = "audio", data.media = { media_id, mime_type, … })
 * y aquí se transcribe con ElevenLabs Speech-to-Text. El texto resultante sigue el flujo normal del agente, que responde
 * por texto. ElevenLabs detecta el idioma solo, así que un audio en otro idioma también se entiende (el agente responde
 * en español).
 */
import { config } from "./config.js";
import { descargarMedia } from "./qrworker.js";

// Audios procesados por número en la última hora (en memoria: se reinicia con el servicio, basta como freno de consumo).
const recientes = new Map();
function dentroDelTope(numero) {
  const ahora = Date.now();
  const lista = (recientes.get(numero) || []).filter((t) => ahora - t < 60 * 60 * 1000);
  if (lista.length >= config.audiosPorHora) {
    recientes.set(numero, lista);
    return false;
  }
  lista.push(ahora);
  recientes.set(numero, lista);
  return true;
}
const MODELOS_RESPALDO = ["scribe_v1", "scribe_v2"];

export function audiosActivos() {
  return Boolean(config.elevenlabsApiKey);
}

/** POST /v1/speech-to-text. Devuelve { texto, idioma }. Lanza Error con un mensaje legible. */
export async function transcribirAudio({ bytes, mime = "audio/ogg", fileName = "audio.ogg" }, { fetchImpl = fetch } = {}) {
  if (!config.elevenlabsApiKey) throw new Error("Falta ELEVENLABS_API_KEY.");
  const modelos = [config.elevenlabsSttModel, ...MODELOS_RESPALDO.filter((m) => m !== config.elevenlabsSttModel)];
  let ultimo = null;
  for (const modelo of modelos) {
    const form = new FormData();
    form.append("model_id", modelo);
    form.append("file", new Blob([bytes], { type: mime }), fileName);
    form.append("tag_audio_events", "false");
    const res = await fetchImpl(`${config.elevenlabsBaseUrl}/v1/speech-to-text`, {
      method: "POST",
      headers: { "xi-api-key": config.elevenlabsApiKey },
      body: form,
    });
    let cuerpo = null;
    try {
      cuerpo = await res.json();
    } catch {}
    if (res.ok) {
      return { texto: String(cuerpo?.text || "").trim(), idioma: cuerpo?.language_code || null, modelo };
    }
    const detalle = typeof cuerpo?.detail === "string" ? cuerpo.detail : cuerpo?.detail?.message || JSON.stringify(cuerpo?.detail ?? cuerpo ?? {});
    ultimo = new Error(`ElevenLabs respondió HTTP ${res.status}: ${detalle}`);
    ultimo.status = res.status;
    // Solo se prueba otro modelo si el problema parece ser el modelo; credenciales o cuota no mejoran cambiando.
    if (!(res.status === 400 || res.status === 422) || !/model/i.test(detalle)) break;
  }
  throw ultimo;
}

/**
 * Convierte una nota de voz en texto. Devuelve { texto } si se entendió, o { respuesta } con lo que hay que contestarle
 * al usuario cuando no se pudo (sin key, audio nulo o muy pesado, error del servicio, audio vacío).
 */
export async function textoDeAudio(data, { descargar = descargarMedia, transcribir = transcribirAudio, consentimiento = true, numero = data?.from || "" } = {}) {
  if (!audiosActivos()) {
    return { respuesta: "Por ahora no puedo escuchar audios. ¿Me lo escribes?" };
  }
  // El audio se envía a un tercero (ElevenLabs) para transcribirlo: solo con el opt-in de WhatsApp vigente.
  if (!consentimiento) {
    return { respuesta: "Para escuchar tus audios necesito que tengas activa la autorización de WhatsApp de Licitadorapp. Mientras tanto, ¿me lo escribes?" };
  }
  const media = data?.media || null;
  if (!media?.media_id) {
    return { respuesta: "No pude descargar tu audio. ¿Lo reenvías o me lo escribes?" };
  }
  if (Number(media.size_bytes) > config.audioMaxBytes) {
    return { respuesta: "Ese audio es muy largo para procesarlo (máximo unos 15 minutos). ¿Me lo resumes en uno más corto o por escrito?" };
  }
  if (!dentroDelTope(numero)) {
    return { respuesta: "Ya procesé varios audios tuyos en la última hora. Por ahora, ¿me lo escribes?" };
  }
  try {
    const archivo = await descargar({ mediaId: media.media_id });
    if (archivo.bytes.length > config.audioMaxBytes) {
      return { respuesta: "Ese audio es muy largo para procesarlo (máximo unos 15 minutos). ¿Me lo resumes en uno más corto o por escrito?" };
    }
    const r = await transcribir({ bytes: archivo.bytes, mime: media.mime_type || archivo.mime, fileName: media.file_name || archivo.fileName || "audio.ogg" });
    if (!r.texto) return { respuesta: "Escuché tu audio pero no logré entender palabras. ¿Lo repites o me lo escribes?" };
    return { texto: r.texto, idioma: r.idioma };
  } catch (err) {
    console.error(`[audio-wa] ${String(err?.message || err)}`);
    return { respuesta: "No pude procesar tu audio en este momento. ¿Me lo escribes?" };
  }
}
