/**
 * Redactor con IA de la propuesta comercial (journey del oferente, incremento 10, Fase 1).
 *
 * Licitapp (PHP) no tiene LLM propio: para cada ronda llama a este servicio local (POST /propuesta/redactar, solo desde
 * la misma máquina y con AGENTE_WA_TOKEN), que usa el MISMO proveedor configurado para el agente (Anthropic o DeepSeek).
 * Así el panel y WhatsApp iteran con la misma IA y la misma regla.
 *
 * Qué puede hacer la IA: reescribir la REDACCIÓN (título, resumen, propuesta de valor, enfoque, alcance, cierre y el
 * argumento de cada criterio) según el pedido. Qué NO: tocar costos, evidencia o fuentes (no se los devolvemos como
 * editables) ni inventar datos. Licitapp vuelve a validar la respuesta (límites y cifras respaldadas) antes de guardar.
 */
import Anthropic from "@anthropic-ai/sdk";
import { config, usaLLM } from "./config.js";

export const SISTEMA_REDACTOR = `Eres redactor de propuestas comerciales para licitaciones públicas en Chile. Reescribes SOLO la redacción de una propuesta según el pedido de la persona.

REGLAS (obligatorias):
- Usa ÚNICAMENTE los hechos entregados (empresa, licitación, experiencia que calza, certificaciones, criterios, costos). NO inventes obras, clientes, años, cifras, plazos, montos, porcentajes ni certificaciones. Si el pedido exige un dato que no está, NO lo inventes: dilo en la nota.
- No escribas números que no aparezcan en los hechos o en la redacción actual.
- Mantén el idioma (español de Chile), tono profesional y claro. Sin markdown.
- Si te piden «más corta», reduce de verdad; si piden reforzar algo, hazlo con la evidencia que exista.
- Puedes cambiar: titulo, resumen, propuesta_valor (lista de 1 a 6 frases), enfoque, alcance, cierre y el argumento de cada criterio (por su índice i). Deja igual lo que no haga falta cambiar.
- Respeta los límites de largo entregados.

RESPONDE SOLO con un objeto JSON válido, sin texto alrededor:
{"redaccion":{"titulo":"…","resumen":"…","propuesta_valor":["…"],"enfoque":"…","alcance":"…","cierre":"…"},"argumentos":[{"i":0,"argumento":"…"}],"nota":"Una o dos frases: qué cambiaste y por qué (según el pedido)."}
En "argumentos" incluye solo los criterios que cambiaste.`;

/** Extrae el primer objeto JSON de un texto (el modelo a veces lo envuelve en ```). */
export function extraerJson(texto) {
  const t = String(texto || "").trim().replace(/^```(?:json)?\s*/i, "").replace(/```\s*$/i, "");
  const ini = t.indexOf("{");
  const fin = t.lastIndexOf("}");
  if (ini < 0 || fin <= ini) throw new Error("La IA no devolvió JSON.");
  return JSON.parse(t.slice(ini, fin + 1));
}

/** Arma el mensaje del usuario para el LLM (pedido + redacción actual + hechos permitidos + límites). */
export function mensajeRedactor({ instruccion, redaccion, argumentos, hechos, limites }) {
  return JSON.stringify({ pedido: instruccion, redaccion_actual: redaccion, argumentos_actuales: argumentos, hechos_permitidos: hechos, limites }, null, 0);
}

async function completarConClaude(system, user) {
  const client = new Anthropic({ apiKey: config.anthropicApiKey });
  const resp = await client.messages.create({ model: config.anthropicModel, max_tokens: 2500, system, messages: [{ role: "user", content: user }] });
  return resp.content.filter((b) => b.type === "text").map((b) => b.text).join("\n");
}

async function completarConDeepSeek(system, user) {
  const res = await fetch(`${config.deepseekBaseUrl}/chat/completions`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${config.deepseekApiKey}` },
    body: JSON.stringify({
      model: config.deepseekModel,
      messages: [{ role: "system", content: system }, { role: "user", content: user }],
      response_format: { type: "json_object" },
      max_tokens: 2500,
      temperature: 0.3,
    }),
  });
  if (!res.ok) throw new Error(`DeepSeek respondió HTTP ${res.status}`);
  const data = await res.json();
  return data?.choices?.[0]?.message?.content || "";
}

let completarDePrueba = null;
/** Solo tests: reemplaza la llamada al LLM por (system, user) => texto. */
export function _usarCompletarDePrueba(fn) {
  completarDePrueba = fn;
}

/**
 * Una ronda de redacción. Devuelve {ok:true, redaccion, argumentos, nota} o lanza. No guarda nada: lo guarda Licitapp
 * tras validar la respuesta.
 */
export async function redactarPropuesta(payload) {
  const instruccion = String(payload?.instruccion || "").trim();
  if (!instruccion || typeof payload?.redaccion !== "object") throw Object.assign(new Error("Faltan el pedido o la redacción actual."), { status: 400 });
  const user = mensajeRedactor({ instruccion, redaccion: payload.redaccion, argumentos: payload.argumentos || [], hechos: payload.hechos || {}, limites: payload.limites || {} });
  let texto;
  if (completarDePrueba) texto = await completarDePrueba(SISTEMA_REDACTOR, user);
  else if (!usaLLM) throw Object.assign(new Error("No hay un proveedor de IA configurado en el agente."), { status: 503 });
  else if (config.llmProvider === "deepseek") texto = await completarConDeepSeek(SISTEMA_REDACTOR, user);
  else texto = await completarConClaude(SISTEMA_REDACTOR, user);
  const j = extraerJson(texto);
  const red = j?.redaccion && typeof j.redaccion === "object" ? j.redaccion : {};
  const argumentos = Array.isArray(j?.argumentos) ? j.argumentos.filter((a) => a && Number.isInteger(a.i) && typeof a.argumento === "string") : [];
  return { ok: true, redaccion: { ...payload.redaccion, ...red }, argumentos, nota: typeof j?.nota === "string" ? j.nota.slice(0, 600) : "" };
}
