/** Guardarraíles de lenguaje del flujo comercial (sin red). */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://127.0.0.1:9/api-de-prueba";
process.env.SEND_MODE = "dry";
const m = await import("../src/comercialWa.js");
const ctx = (historial = []) => ({ accountId: 1, numero: "569", historial });

test("decisión vs consulta, negación e hipótesis (con y sin tildes)", () => {
  const c = ctx();
  for (const t of ["vamos por esta", "Vamos con la segunda", "quiero postular a la segunda", "postulemos a esa", "nos interesa la primera", "me interesa, vamos por ella"]) {
    assert.ok(m.expresaInteres(t, c), t);
  }
  for (const t of ["¿vamos por esta?", "y si vamos por la segunda", "no vamos por esa", "no quiero postular", "¿conviene postular?", "podríamos ir por la tercera", "tal vez vamos por esa", "muéstrame la segunda"]) {
    assert.ok(!m.expresaInteres(t, c), t);
  }
});

test("«sí» cuenta como decisión solo si el agente preguntó por registrarla como Interesado", () => {
  assert.ok(m.expresaInteres("sí", ctx([{ direccion: "out", texto: "¿Quieres que registre 1-1-LE26 como Interesado?" }])));
  assert.ok(!m.expresaInteres("sí", ctx([{ direccion: "out", texto: "¿Te muestro la ficha?" }])));
  assert.ok(!m.expresaInteres("sí", ctx()));
});

test("referencias: código escrito, ordinal sobre la última lista, «esta» con foco o ambigua", () => {
  const c = ctx();
  m._limpiarMemoria();
  assert.deepEqual(m.resolverReferencia("vamos por la segunda", c).ambigua, true, "sin lista no adivina");
  m.recordarDeTexto("1. 100-1-LE26\n2. 200-2-LP26\n3. 300-3-LR26", c);
  assert.equal(m.resolverReferencia("quiero postular a la segunda", c).codigo, "200-2-LP26");
  assert.equal(m.resolverReferencia("vamos por la última", c).codigo, "300-3-LR26");
  assert.equal(m.resolverReferencia("vamos por la 900-9-LE26", c).codigo, "900-9-LE26");
  assert.ok(m.resolverReferencia("vamos por esta", c).ambigua, "«esta» con 3 en la lista es ambigua");
  assert.ok(m.resolverReferencia("vamos por la quinta", c).ambigua, "fuera de rango");
  m.recordarDeTexto("La ficha de 200-2-LP26 dice…", c);
  assert.equal(m.resolverReferencia("vamos por ésta", c).codigo, "200-2-LP26", "una sola mostrada = foco");
  m._limpiarMemoria();
  const h = ctx([{ direccion: "out", texto: "1. 100-1-LE26 2. 200-2-LP26" }]);
  assert.equal(m.resolverReferencia("la segunda", h).codigo, "200-2-LP26", "tras un reinicio usa el historial");
});

test("respuestas a la oferta: sí, no, solo avísale, reintentar", () => {
  for (const t of ["sí", "si", "Sí, por favor", "dale", "ok", "confirmo", "mándamelo"]) assert.ok(m.SI.test(m.plano(t)), t);
  for (const t of ["no", "No, gracias", "todavía no", "más tarde", "cancela"]) assert.ok(m.NO.test(m.plano(t)), t);
  for (const t of ["sinceramente no sé", "okupa", "yapo cuéntame otra cosa"]) assert.ok(!m.SI.test(m.plano(t)), t);
  for (const t of ["solo avísale", "sólo avísale", "sin el enlace", "avísale nomás"]) assert.ok(m.SOLO_AVISO.test(m.plano(t)), t);
  for (const t of ["reintentar", "inténtalo de nuevo", "vuelve a intentar"]) assert.ok(m.REINTENTAR.test(m.plano(t)), t);
});

test("en modo dry nada cuenta como enviado", async () => {
  await assert.rejects(m._internos.enviarConfirmado({ to: "1", text: "x", clientMessageId: "c" }, async () => ({ mode: "dry", sent: false })), /SEND_MODE=dry/);
  await assert.rejects(m._internos.enviarConfirmado({ to: "1", text: "x", clientMessageId: "c" }, async () => ({ mode: "live", sent: true, response: {} })), /no confirmó/);
  assert.equal(await m._internos.enviarConfirmado({ to: "1", text: "x", clientMessageId: "c" }, async () => ({ mode: "live", sent: true, response: { message_id: "w1" } })), "w1");
});
