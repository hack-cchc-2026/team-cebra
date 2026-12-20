/**
 * Notas de voz: transcripción con ElevenLabs (mock de fetch) y respuestas cuando no se puede. Sin red.
 */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.ELEVENLABS_API_KEY = "xi_test";
process.env.ELEVENLABS_STT_MODEL = "scribe_v1";
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";

const { config } = await import("../src/config.js");
const { transcribirAudio, textoDeAudio } = await import("../src/audioWa.js");

const audio = { bytes: Buffer.from("OggS-falso"), mime: "audio/ogg; codecs=opus", fileName: "audio.ogg" };

test("transcribirAudio llama a /v1/speech-to-text con la xi-api-key, el modelo y el archivo", async () => {
  const llamadas = [];
  const fetchImpl = async (url, op) => {
    llamadas.push({ url, op });
    return { ok: true, status: 200, json: async () => ({ text: " busca licitaciones de aseo en la zona oriente ", language_code: "spa" }) };
  };
  const r = await transcribirAudio(audio, { fetchImpl });
  assert.equal(r.texto, "busca licitaciones de aseo en la zona oriente");
  assert.equal(r.idioma, "spa");
  assert.equal(llamadas.length, 1);
  assert.equal(llamadas[0].url, "https://api.elevenlabs.io/v1/speech-to-text");
  assert.equal(llamadas[0].op.headers["xi-api-key"], "xi_test");
  assert.equal(llamadas[0].op.body.get("model_id"), "scribe_v1");
  assert.ok(llamadas[0].op.body.get("file"));
});

test("si el modelo configurado no existe prueba el de respaldo; con credencial inválida no reintenta", async () => {
  let n = 0;
  const modelos = [];
  const fetchModelo = async (_u, op) => {
    n++;
    modelos.push(op.body.get("model_id"));
    return n === 1
      ? { ok: false, status: 422, json: async () => ({ detail: { message: "Invalid model_id" } }) }
      : { ok: true, status: 200, json: async () => ({ text: "hola" }) };
  };
  assert.equal((await transcribirAudio(audio, { fetchImpl: fetchModelo })).texto, "hola");
  assert.deepEqual(modelos, ["scribe_v1", "scribe_v2"]);
  let m = 0;
  const fetch401 = async () => { m++; return { ok: false, status: 401, json: async () => ({ detail: { message: "invalid api key" } }) }; };
  await assert.rejects(transcribirAudio(audio, { fetchImpl: fetch401 }), /401/);
  assert.equal(m, 1);
});

test("textoDeAudio: transcribe la nota de voz descargada del puente", async () => {
  const r = await textoDeAudio(
    { type: "audio", media: { media_id: "m1", mime_type: "audio/ogg", file_name: "a.ogg", size_bytes: 5000 } },
    { descargar: async ({ mediaId }) => ({ bytes: Buffer.from(mediaId), mime: "audio/ogg" }), transcribir: async () => ({ texto: "qué licitaciones cierran hoy", idioma: "spa" }) },
  );
  assert.deepEqual(r, { texto: "qué licitaciones cierran hoy", idioma: "spa" });
});

test("textoDeAudio: sin key, audio nulo, muy pesado, error o vacío responde pidiendo escribir", async () => {
  const media = { media_id: "m1", mime_type: "audio/ogg", size_bytes: 5000 };
  const descargar = async () => ({ bytes: Buffer.from("x") });
  const key = config.elevenlabsApiKey;
  config.elevenlabsApiKey = null;
  assert.match((await textoDeAudio({ media })).respuesta, /no puedo escuchar/);
  config.elevenlabsApiKey = key;
  assert.match((await textoDeAudio({ media: null })).respuesta, /No pude descargar/);
  assert.match((await textoDeAudio({ media: { ...media, size_bytes: 3 * 1024 * 1024 } })).respuesta, /muy largo/);
  assert.match((await textoDeAudio({ media }, { consentimiento: false })).respuesta, /autorización de WhatsApp/);
  assert.match((await textoDeAudio({ media }, { descargar, transcribir: async () => { throw new Error("caído"); } })).respuesta, /No pude procesar/);
  assert.match((await textoDeAudio({ media }, { descargar, transcribir: async () => ({ texto: "" }) })).respuesta, /no logré entender/);
});

test("textoDeAudio: tope de audios por número en una hora", async () => {
  const media = { media_id: "m1", mime_type: "audio/ogg", size_bytes: 5000 };
  const op = { numero: "56900000001", descargar: async () => ({ bytes: Buffer.from("x") }), transcribir: async () => ({ texto: "hola" }) };
  for (let i = 0; i < config.audiosPorHora; i++) assert.equal((await textoDeAudio({ media }, op)).texto, "hola");
  assert.match((await textoDeAudio({ media }, op)).respuesta, /última hora/);
  assert.equal((await textoDeAudio({ media }, { ...op, numero: "56900000002" })).texto, "hola", "otro número no se ve afectado");
});
