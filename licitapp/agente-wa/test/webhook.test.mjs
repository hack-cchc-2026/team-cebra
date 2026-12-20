/**
 * Tests del camino INBOUND (POST /wa/webhook): verificación de firma, resolución número->cuenta, ejecución
 * del responder y respuesta. Sin red real ni LLM: se usa el responder determinista (LLM_PROVIDER="") y se
 * mockea global.fetch SOLO para las llamadas del agente a la API de Licitapp (base :9). Las peticiones del
 * propio test al servidor levantado usan el fetch original.
 *
 * Correr: npm test  (o node --test test/)
 */
import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";

// El entorno debe fijarse ANTES de importar los módulos (config.js lee env al evaluarse).
process.env.LICITAPP_API_BASE = "http://127.0.0.1:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
// Sin claves de LLM -> config elige el respaldo determinista (offline, sin red a deepseek/anthropic).
process.env.DEEPSEEK_API_KEY = "";
process.env.ANTHROPIC_API_KEY = "";
process.env.SEND_MODE = "dry"; // no envía por el puente
process.env.ALERTA_POLLER_MINUTOS = "0";
process.env.WA_WEBHOOK_SECRET = "secreto-de-prueba";
process.env.PORT = "0";

const SECRET = process.env.WA_WEBHOOK_SECRET;
const SID = "11111111-1111-1111-1111-111111111111";
const realFetch = global.fetch; // para las peticiones del test al servidor

const { app } = await import("../src/index.js");

let server;
let base;

/** Mock de la API de Licitapp (resolver, oportunidades, registrar conversación). Deja pasar al servidor real. */
function instalarMockApi({ resolver }) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    const u = String(url);
    // Peticiones del propio test al servidor levantado: fetch real.
    if (base && u.startsWith(base)) return realFetch(url, opciones);
    llamadas.push({ url: u, metodo: opciones.method || "GET" });
    if (u.includes("agente_wa_resolver.php")) {
      if (resolver === null) return { ok: false, status: 404, json: async () => ({ ok: false }) };
      return { ok: true, status: 200, json: async () => ({ ok: true, data: resolver }) };
    }
    if (u.includes("oportunidades")) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          data: {
            cuenta: "Constructora Demo S.A.",
            umbral: 50,
            resultados: [{ codigo: "9991-12-LE26", nombre: "CONSTRUCCION DEMO", score: 88, cierre: "2026-12-21 15:00:00", organismo: "I. Municipalidad de Penco" }],
          },
          meta: {},
        }),
      };
    }
    // registrarConversacion u otros POST: ok vacío.
    return { ok: true, status: 200, json: async () => ({ ok: true, data: {}, meta: {} }) };
  };
  return llamadas;
}

const USUARIO_OK = {
  account_id: 2,
  cuenta: "Constructora Demo S.A.",
  tipo: "ofertante",
  usuario: { id: 4, nombre: "Julián", rol: "admin", es_superadmin: true },
  config: {},
};

function cuerpoMensaje(text, from = "56900000101") {
  return JSON.stringify({ event_type: "message.received", session_id: SID, data: { type: "text", text, from, message_id: "wamid-" + Date.now() } });
}

async function postWebhook(body, { firmar = true, headers = {} } = {}) {
  const ts = Math.floor(Date.now() / 1000).toString();
  const h = { "content-type": "application/json", "x-wacrm-event-id": "evt-" + Math.random().toString(16).slice(2), ...headers };
  if (firmar) {
    h["x-wacrm-timestamp"] = ts;
    h["x-wacrm-signature"] = "sha256=" + createHmac("sha256", SECRET).update(ts + "." + body).digest("hex");
  }
  const res = await realFetch(`${base}/wa/webhook`, { method: "POST", headers: h, body });
  return { status: res.status, json: await res.json() };
}

before(async () => {
  await new Promise((resolve) => {
    server = app.listen(0, "127.0.0.1", () => {
      base = `http://127.0.0.1:${server.address().port}`;
      resolve();
    });
  });
});

after(() => {
  global.fetch = realFetch;
  server?.close();
});

test("webhook: rechaza sin firma cuando hay WA_WEBHOOK_SECRET (401)", async () => {
  instalarMockApi({ resolver: USUARIO_OK });
  const r = await postWebhook(cuerpoMensaje("hola"), { firmar: false });
  assert.equal(r.status, 401);
  assert.equal(r.json.ok, false);
});

test("webhook: rechaza firma inválida (401)", async () => {
  instalarMockApi({ resolver: USUARIO_OK });
  const body = cuerpoMensaje("hola");
  const r = await postWebhook(body, { firmar: false, headers: { "x-wacrm-timestamp": String(Math.floor(Date.now() / 1000)), "x-wacrm-signature": "sha256=deadbeef" } });
  assert.equal(r.status, 401);
});

test("webhook: mensaje de texto de número conocido responde con datos de la cuenta", async () => {
  const llamadas = instalarMockApi({ resolver: USUARIO_OK });
  const r = await postWebhook(cuerpoMensaje("¿Qué oportunidades tengo?"));
  assert.equal(r.status, 200);
  assert.equal(r.json.ok, true);
  assert.equal(r.json.cuenta, 2);
  assert.match(r.json.reply, /9991-12-LE26/); // dato que vino de la API (mock), no inventado
  // Debe haber resuelto el número y consultado oportunidades contra la API.
  assert.ok(llamadas.some((l) => l.url.includes("agente_wa_resolver.php")));
  assert.ok(llamadas.some((l) => l.url.includes("oportunidades")));
});

test("webhook: número no registrado se ignora sin responder", async () => {
  instalarMockApi({ resolver: null });
  const r = await postWebhook(cuerpoMensaje("hola", "56900000000"));
  assert.equal(r.status, 200);
  assert.equal(r.json.ignorado, true);
  assert.equal(r.json.motivo, "numero_no_registrado");
});

test("webhook: evento que no es message.received se ignora", async () => {
  instalarMockApi({ resolver: USUARIO_OK });
  const body = JSON.stringify({ event_type: "message.read", session_id: SID, data: {} });
  const r = await postWebhook(body);
  assert.equal(r.status, 200);
  assert.equal(r.json.ignorado, true);
});

test("webhook: idempotencia por X-WACRM-Event-Id (no reprocesa)", async () => {
  instalarMockApi({ resolver: USUARIO_OK });
  const body = cuerpoMensaje("¿Qué oportunidades tengo?");
  const eventId = "evt-fijo-123";
  const r1 = await postWebhook(body, { headers: { "x-wacrm-event-id": eventId } });
  const r2 = await postWebhook(body, { headers: { "x-wacrm-event-id": eventId } });
  assert.equal(r1.status, 200);
  assert.equal(r2.json.duplicado, true);
});
