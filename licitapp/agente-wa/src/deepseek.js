/**
 * Cliente de DeepSeek (API compatible con OpenAI) con loop de tool-use multi-herramienta.
 *
 * DeepSeek expone /chat/completions estilo OpenAI y soporta function calling, así que usamos el MISMO set
 * de herramientas que el camino de Claude, solo traducido al formato de funciones de OpenAI. Las herramientas
 * se ejecutan con el mismo ejecutor del agente, de modo que la lógica de negocio y los guardarraíles
 * (permisos por rol, confirmación) son idénticos en ambos caminos.
 *
 * No agrega dependencias: usa fetch nativo de Node.
 */
import { config } from "./config.js";

/**
 * Corre el loop de agente con DeepSeek.
 * @param {object} args
 * @param {string} args.system  system prompt.
 * @param {Array}  args.messages historial + turno actual: [{role:'user'|'assistant', content:string}].
 * @param {Array}  args.tools    herramientas en formato Anthropic ({name, description, input_schema}).
 * @param {(name:string, input:object)=>Promise<string>} args.ejecutar  ejecutor (devuelve texto/JSON).
 * @param {number} [args.maxPasos]
 * @returns {Promise<string>}
 */
export async function responderConDeepSeek({ system, messages: historial, tools, ejecutar, maxPasos = 8 }) {
  const tools_ = (tools || []).map((t) => ({
    type: "function",
    function: { name: t.name, description: t.description, parameters: t.input_schema },
  }));
  const messages = [{ role: "system", content: system }, ...historial.map((m) => ({ role: m.role, content: m.content }))];

  for (let i = 0; i < maxPasos; i++) {
    const msg = await chat(messages, tools_);
    const toolCalls = msg.tool_calls || [];

    if (toolCalls.length === 0) {
      return (msg.content || "").trim() || "No tengo una respuesta en este momento.";
    }

    messages.push({ role: "assistant", content: msg.content ?? "", tool_calls: toolCalls });
    for (const tc of toolCalls) {
      let input = {};
      try {
        input = tc.function?.arguments ? JSON.parse(tc.function.arguments) : {};
      } catch {
        input = {};
      }
      let contenido;
      try {
        contenido = await ejecutar(tc.function?.name, input);
      } catch (err) {
        contenido = JSON.stringify({ ok: false, error: String(err?.message || err) });
      }
      messages.push({ role: "tool", tool_call_id: tc.id, content: contenido });
    }
  }
  return "No pude completar la consulta en este momento, intenta de nuevo.";
}

/** Una llamada a /chat/completions. Devuelve el objeto message de la primera opción. */
async function chat(messages, tools) {
  const res = await fetch(`${config.deepseekBaseUrl}/chat/completions`, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      Authorization: `Bearer ${config.deepseekApiKey}`,
    },
    body: JSON.stringify({
      model: config.deepseekModel,
      messages,
      tools,
      tool_choice: "auto",
      max_tokens: 1024,
      temperature: 0.2,
    }),
  });

  if (!res.ok) {
    const detalle = await res.text().catch(() => "");
    throw new Error(`DeepSeek respondió HTTP ${res.status}: ${detalle.slice(0, 300)}`);
  }
  const data = await res.json();
  const msg = data?.choices?.[0]?.message;
  if (!msg) throw new Error("DeepSeek no devolvió un mensaje válido");
  return msg;
}
