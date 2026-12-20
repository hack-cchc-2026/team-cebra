/**
 * Incremento 10: la propuesta comercial en 3 fases por WhatsApp (sin red real, sin LLM real y sin envíos reales).
 * Herramientas (permisos por rol y tipo de cuenta, confirmación, pedido real del usuario, respuesta armada por el
 * sistema con URL pública), redactor con IA (servicio local con token, JSON validado) y avisos de fase.
 */
import { test, before, after } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-fases-node";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";

const { ejecutarHerramienta, herramientasParaRol, alcancePorRol } = await import("../src/herramientas.js");
const { cicloAvisosFase, textoFase, PIDE_CAMBIO } = await import("../src/propuestaFases.js");
const { redactarPropuesta, _usarCompletarDePrueba, extraerJson } = await import("../src/redaccionPropuesta.js");
const { app } = await import("../src/index.js");

const admin = { id: 10, nombre: "Ana", rol: "admin", es_superadmin: false };
const miembro = { id: 11, nombre: "Beto", rol: "miembro", es_superadmin: false };
const ctx = (usuario, extra = {}) => ({ apiKey: "lk_test_cuenta_2", accountId: 2, numero: "56911111111", usuario, alcance: alcancePorRol(usuario), tipo: "ofertante", ...extra });
const realFetch = global.fetch;

function mockFetch(responder) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    const body = opciones.body ? JSON.parse(opciones.body) : null;
    llamadas.push({ url: String(url), metodo: opciones.method || "GET", body });
    const r = responder({ url: String(url), body });
    return { ok: r.ok !== false, status: r.status || 200, json: async () => r.json };
  };
  return llamadas;
}
const ok = (data) => ({ json: { ok: true, data, meta: {} } });

test("las 7 herramientas de fases son solo de cuentas ofertantes; un miembro solo ve la de lectura", () => {
  const nombres = ["fase_propuesta_comercial", "iterar_propuesta_comercial", "volver_ronda_propuesta_comercial", "enviar_maqueta_validacion",
    "validar_propuesta_comercial", "producir_pieza_final", "volver_fase_propuesta_comercial"];
  const deAdmin = herramientasParaRol(alcancePorRol(admin), "ofertante").map((h) => h.name);
  const deMiembro = herramientasParaRol(alcancePorRol(miembro), "ofertante").map((h) => h.name);
  const deDemandante = herramientasParaRol(alcancePorRol(admin), "demandante").map((h) => h.name);
  for (const n of nombres) assert.ok(deAdmin.includes(n), n);
  assert.deepEqual(nombres.filter((n) => deMiembro.includes(n)), ["fase_propuesta_comercial"]);
  assert.deepEqual(nombres.filter((n) => deDemandante.includes(n)), []);
});

test("¿en qué fase está? lee la API y arma el resumen con rondas, validación y qué sigue", async () => {
  const fases = { disponible: true, fase: 2, version_actual: 5, version_en_validacion: 5, validacion: { por: "Marta Cliente", tipo: "cliente", cuando: "2026-12-20 10:00", version: 5 },
    pieza_final: null, siguiente_paso: "Validada: producir la pieza final con el KV oficial (Fase 3).", rondas: [{ ronda: 5, nota: "Acorté el resumen.", pedido: "hazla más corta" }] };
  const ll = mockFetch(() => ok({ fases }));
  const s = JSON.parse(await ejecutarHerramienta("fase_propuesta_comercial", { codigo: "7001-1-LE26" }, ctx(miembro)));
  assert.equal(s.ok, true);
  assert.match(ll[0].url, /propuesta_comercial\.php\?codigo=7001-1-LE26/);
  assert.match(s.texto_para_el_usuario, /Fase 2 · Maqueta y validación/);
  assert.match(s.texto_para_el_usuario, /Validada por Marta Cliente/);
  assert.match(s.texto_para_el_usuario, /v5: Acorté el resumen\. \(pediste: «hazla más corta»\)/);
  assert.match(textoFase("X", { disponible: false, mensaje: "falta la 052" }), /052/);
});

test("iterar usa el MENSAJE REAL del usuario (no la paráfrasis del modelo) y no pide «sí»; la respuesta la arma el sistema", async () => {
  const ll = mockFetch(() => ok({ ronda: { version: 6, nota: "Acorté el resumen a una oración.", desde_version: 5 } }));
  const c = ctx(admin, { textoUsuario: "en la 7001-1-LE26 hazla más corta por favor" });
  const s = JSON.parse(await ejecutarHerramienta("iterar_propuesta_comercial", { codigo: "7001-1-LE26", instruccion: "agrega que tenemos 900 obras" }, c));
  assert.equal(s.ok, true);
  assert.equal(ll[0].body.accion, "iterar");
  assert.equal(ll[0].body.instruccion, "en la 7001-1-LE26 hazla más corta por favor");
  assert.match(c.comercial.respuestas[0], /Ronda 6 .*Qué cambió: Acorté el resumen/);
  assert.match(c.comercial.respuestas[0], /vuelve a la ronda 5/);
});

test("sin un pedido de cambio en el mensaje, no itera; un miembro no itera por WhatsApp", async () => {
  const ll = mockFetch(() => ok({}));
  const s = JSON.parse(await ejecutarHerramienta("iterar_propuesta_comercial", { codigo: "7001-1-LE26", instruccion: "hazla más corta" }, ctx(admin, { textoUsuario: "¿cómo va la propuesta?" })));
  assert.equal(s.error, "sin_pedido");
  const m = JSON.parse(await ejecutarHerramienta("iterar_propuesta_comercial", { codigo: "7001-1-LE26" }, ctx(miembro, { textoUsuario: "hazla más corta" })));
  assert.equal(m.error, "permiso_insuficiente");
  assert.equal(ll.length, 0);
  for (const t of ["hazla más corta", "refuerza la experiencia en obras viales", "tono más formal", "quita el párrafo de historia", "acórtala"]) assert.ok(PIDE_CAMBIO.test(t), t);
});

test("enviar la maqueta pide «sí» y luego entrega la URL pública del enlace de validación", async () => {
  const ll = mockFetch(() => ok({ url: "https://tunel.example.test/propuesta.php?t=" + "a".repeat(43), enlace: { expira_at: "2026-12-27 10:00:00", proposito: "validacion" },
    fase: { fase: 2, version_en_validacion: 6 } }));
  const sin = JSON.parse(await ejecutarHerramienta("enviar_maqueta_validacion", { codigo: "7001-1-LE26" }, ctx(admin)));
  assert.equal(sin.necesita_confirmacion, true);
  assert.match(sin.resumen, /Fase 2/);
  assert.equal(ll.length, 0);
  const c = ctx(admin);
  const s = JSON.parse(await ejecutarHerramienta("enviar_maqueta_validacion", { codigo: "7001-1-LE26", confirmado: true }, c));
  assert.equal(s.ok, true);
  assert.equal(ll[0].body.accion, "a_validacion");
  assert.match(c.comercial.respuestas[0], /https:\/\/tunel\.example\.test\/propuesta\.php\?t=a{43}/);
  assert.doesNotMatch(c.comercial.respuestas[0], /localhost|127\.0\.0\.1/);
});

test("producir la pieza final: bloqueada sin validación (mensaje de Licitapp) y con validación entrega la URL", async () => {
  mockFetch(() => ({ ok: false, status: 422, json: { ok: false, error: { codigo: "datos_invalidos", mensaje: "Aún no se puede producir la pieza final: falta una validación APROBADA registrada de la maqueta (Fase 2)." } } }));
  const b = JSON.parse(await ejecutarHerramienta("producir_pieza_final", { codigo: "7001-1-LE26", confirmado: true }, ctx(admin)));
  assert.equal(b.ok, false);
  assert.match(b.mensaje, /validación APROBADA/);
  mockFetch(() => ok({ url: "https://tunel.example.test/propuesta.php?t=" + "b".repeat(43), final: { version: 6 } }));
  const c = ctx(admin);
  const s = JSON.parse(await ejecutarHerramienta("producir_pieza_final", { codigo: "7001-1-LE26", confirmado: true }, c));
  assert.equal(s.ok, true);
  assert.match(c.comercial.respuestas[0], /Pieza final de 7001-1-LE26 lista \(Fase 3, versión 6, KV oficial; texto idéntico al aprobado\):\nhttps:\/\/tunel/);
  const m = JSON.parse(await ejecutarHerramienta("producir_pieza_final", { codigo: "7001-1-LE26", confirmado: true }, ctx(miembro)));
  assert.equal(m.error, "permiso_insuficiente");
});

test("validar y volver de fase piden confirmación y llevan la decisión / el motivo", async () => {
  const ll = mockFetch(({ body }) => (body.accion === "validar" ? ok({ validacion: { decision: "observaciones", version: 6 } }) : ok({ fase: { fase: 1 } })));
  assert.equal(JSON.parse(await ejecutarHerramienta("validar_propuesta_comercial", { codigo: "7001-1-LE26", decision: "aprobada" }, ctx(admin))).necesita_confirmacion, true);
  const c = ctx(admin);
  await ejecutarHerramienta("validar_propuesta_comercial", { codigo: "7001-1-LE26", decision: "observaciones", observaciones: "Falta el plazo", confirmado: true }, c);
  assert.equal(ll[0].body.observaciones, "Falta el plazo");
  assert.match(c.comercial.respuestas[0], /volvió a la Fase 1/);
  const c2 = ctx(admin);
  await ejecutarHerramienta("volver_fase_propuesta_comercial", { codigo: "7001-1-LE26", hacia: 1, motivo: "Cambio de alcance", confirmado: true }, c2);
  assert.deepEqual([ll[1].body.accion, ll[1].body.hacia, ll[1].body.motivo], ["volver_fase", 1, "Cambio de alcance"]);
  assert.match(c2.comercial.respuestas[0], /Fase 1 · Borrador/);
});

test("redactor con IA: arma el pedido con hechos y límites, extrae el JSON y no deja colar campos ajenos", async () => {
  let visto = null;
  _usarCompletarDePrueba(async (system, user) => {
    visto = { system, user: JSON.parse(user) };
    return "```json\n" + JSON.stringify({ redaccion: { resumen: "Más corto." , costos: "999" }, argumentos: [{ i: 0, argumento: "Arg." }, { i: "x", argumento: 1 }], nota: "Acorté." }) + "\n```";
  });
  const r = await redactarPropuesta({ instruccion: "hazla más corta", redaccion: { titulo: "T", resumen: "Largo." }, argumentos: [{ i: 0, argumento: "A" }], hechos: { empresa: "Q" }, limites: { resumen: 1400 } });
  assert.match(visto.system, /NO inventes/);
  assert.equal(visto.user.pedido, "hazla más corta");
  assert.equal(visto.user.hechos_permitidos.empresa, "Q");
  assert.equal(r.redaccion.resumen, "Más corto.");
  assert.equal(r.redaccion.titulo, "T");
  assert.deepEqual(r.argumentos, [{ i: 0, argumento: "Arg." }]);
  assert.equal(r.nota, "Acorté.");
  assert.throws(() => extraerJson("sin json"), /JSON/);
  _usarCompletarDePrueba(null);
});

let server;
let baseUrl;
before(async () => {
  await new Promise((resolve) => {
    server = app.listen(0, "127.0.0.1", () => {
      baseUrl = `http://127.0.0.1:${server.address().port}`;
      resolve();
    });
  });
});
after(() => server?.close());

test("POST /propuesta/redactar: exige el token de servicio y responde el JSON del redactor", async () => {
  global.fetch = realFetch;
  _usarCompletarDePrueba(async () => JSON.stringify({ redaccion: { resumen: "Nuevo." }, argumentos: [], nota: "Cambié el resumen." }));
  const cuerpo = JSON.stringify({ instruccion: "tono más formal", redaccion: { resumen: "Viejo." } });
  const sin = await realFetch(`${baseUrl}/propuesta/redactar`, { method: "POST", headers: { "Content-Type": "application/json" }, body: cuerpo });
  assert.equal(sin.status, 401);
  const con = await realFetch(`${baseUrl}/propuesta/redactar`, { method: "POST", headers: { "Content-Type": "application/json", Authorization: "Bearer token-fases-node" }, body: cuerpo });
  const j = await con.json();
  assert.equal(con.status, 200);
  assert.equal(j.ok, true);
  assert.equal(j.redaccion.resumen, "Nuevo.");
  const malo = await realFetch(`${baseUrl}/propuesta/redactar`, { method: "POST", headers: { "Content-Type": "application/json", Authorization: "Bearer token-fases-node" }, body: "{}" });
  assert.equal(malo.status, 400);
  _usarCompletarDePrueba(null);
});

test("avisos de fase: envía, confirma solo lo que el puente entregó y reintenta lo fallido (sin envíos reales)", async () => {
  const servicioLlamadas = [];
  const servicio = async (b) => {
    servicioLlamadas.push(b);
    if (b.accion === "revisar_avisos_fase") {
      return { avisos: [{ evento_id: 1, numero: "56911111111", mensaje: "✅ Marta validó…", client_message_id: "fase-1" },
        { evento_id: 2, numero: "56922222222", mensaje: "🎨 La pieza final… https://tunel.example.test/propuesta.php?t=x", client_message_id: "fase-2" }] };
    }
    return { ok: true };
  };
  const enviados = [];
  const enviar = async ({ to, text, clientMessageId }) => {
    enviados.push({ to, text, clientMessageId });
    return to === "56922222222" ? { mode: "live", sent: false } : { mode: "live", sent: true, response: { message_id: "m-1" } };
  };
  const r = await cicloAvisosFase({ servicio, enviar, log: { error() {} } });
  assert.deepEqual(r, { revisados: 2, enviados: 1, fallidos: 1 });
  assert.deepEqual(enviados.map((e) => e.clientMessageId), ["fase-1", "fase-2"]);
  const conf = servicioLlamadas.filter((b) => b.accion === "confirmar_aviso_fase");
  assert.deepEqual(conf.map((b) => [b.evento_id, b.ok]), [[1, true], [2, false]]);
});
