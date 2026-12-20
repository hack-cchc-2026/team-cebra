/**
 * El guardarraíl de dominio y el contexto por cuenta/rol están cableados en el system prompt.
 * (El comportamiento end-to-end con el LLM se verifica en smoke-fase2.mjs contra DeepSeek.)
 */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.LLM_PROVIDER = "";
process.env.ALERTA_POLLER_MINUTOS = "0";

const { _internos } = await import("../src/agente.js");
const { construirSystemPrompt } = _internos;

test("el system prompt acota el dominio y ordena rechazar lo que no es de licitaciones", () => {
  const sp = construirSystemPrompt({ cuenta: "Cebra", usuario: { nombre: "Ana", rol: "admin" }, config: {} });
  assert.match(sp, /licitaciones/i);
  assert.match(sp, /fuera de dominio/i);
  assert.match(sp, /c[oó]digo/i, "menciona rechazar generar código");
  assert.match(sp, /confirmaci[oó]n/i, "exige confirmación para acciones");
  assert.match(sp, /Cebra/, "inyecta la empresa de la cuenta");
  assert.match(sp, /Ana/, "menciona a la persona");
});

test("a un miembro el prompt le recuerda que es de solo lectura", () => {
  const sp = construirSystemPrompt({ cuenta: "Cebra", usuario: { nombre: "Beto", rol: "miembro" }, config: {} });
  assert.match(sp, /solo lectura/i);
});

test("el prompt enruta por TIPO: demandante puede publicar/invitar/adjudicar y NO ofertar", () => {
  const sp = construirSystemPrompt({ cuenta: "Cebra", tipo: "demandante", usuario: { nombre: "Ana", rol: "admin" }, config: {} });
  assert.match(sp, /DEMANDANTE/);
  assert.match(sp, /publicar|invitar|adjudicar/i);
  assert.match(sp, /no puedes ofertar/i);
});

test("el prompt enruta por TIPO: ofertante ve invitaciones y oferta, y NO publica/invita", () => {
  const sp = construirSystemPrompt({ cuenta: "Sur", tipo: "ofertante", usuario: { nombre: "Omar", rol: "admin" }, config: {} });
  assert.match(sp, /OFERTANTE/);
  assert.match(sp, /invit/i);
  assert.match(sp, /no puedes publicar/i);
});

test("inyecta el comportamiento configurado de la cuenta", () => {
  const sp = construirSystemPrompt({ cuenta: "Cebra", usuario: { nombre: "Ana", rol: "admin" }, config: { comportamiento: "Tutea y sé directo." } });
  assert.match(sp, /Tutea y sé directo/);
});
