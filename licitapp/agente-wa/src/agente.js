/**
 * Núcleo del agente (Fase 2): convierte un mensaje entrante + contexto de la cuenta en una respuesta de texto.
 *
 * Cambios de Fase 2 respecto del MVP:
 *  - GUARDARRAÍL DE DOMINIO: el agente es un asistente de LICITACIONES de Mercado Público ACOTADO a su dominio.
 *    Rechaza amablemente pedidos fuera de dominio (generar código, textos generales, etc.) y reencauza.
 *  - SET DE HERRAMIENTAS tipo MCP (lectura + acción + alertas), no una sola. Ver herramientas.js.
 *  - PERMISOS POR ROL y CONFIRMACIÓN para acciones (guardarraíles deterministas en el ejecutor).
 *  - MEMORIA de conversación: se pasa el historial reciente como contexto para que funcione la confirmación.
 *
 * Dos motores (mismo set de herramientas y mismos guardarraíles): Claude (Anthropic) y DeepSeek (OpenAI compat).
 * Sin key de LLM, un respaldo determinista mínimo responde consultas de oportunidades (para probar el pipeline).
 */
import Anthropic from "@anthropic-ai/sdk";
import { config, usaLLM } from "./config.js";
import { consultarOportunidades, formatearRespuesta } from "./licitapp.js";
import { responderConDeepSeek } from "./deepseek.js";
import { alcancePorRol, herramientasParaRol, ejecutarHerramienta } from "./herramientas.js";

export { alcancePorRol };

/**
 * Prompt de sistema base (común a todas las cuentas). Define el dominio, el guardarraíl y el uso de herramientas.
 * El contexto de la empresa y el comportamiento se inyectan por cuenta.
 */
const SYSTEM_BASE = `Eres el asistente de WhatsApp de Licitapp, especializado EXCLUSIVAMENTE en licitaciones públicas de Mercado Público (ChileCompra) para la empresa de este usuario.

TU DOMINIO (y SOLO esto): oportunidades y licitaciones, su ficha y análisis, seguimiento comercial, competencia, precios de mercado, panorama del rubro, tareas/agenda, el perfil de la empresa y las alertas proactivas del usuario.

GUARDARRAÍL — fuera de dominio: si te piden algo que NO es de licitaciones (generar o explicar código/JavaScript, redactar textos generales, traducir, matemáticas, consejos ajenos al rubro, charlar de otros temas, etc.), RECHÁZALO con amabilidad en una frase y reencauza hacia lo que sí puedes hacer. No lo hagas "solo esta vez". Ejemplo: "Eso se sale de lo mío: soy tu asistente de licitaciones. ¿Quieres que te muestre tus oportunidades o la ficha de alguna licitación?".

HERRAMIENTAS: usa SIEMPRE tus herramientas para obtener o cambiar datos; NUNCA inventes licitaciones, cifras, estados ni resultados. Si una herramienta no trae el dato, dilo. El puntaje de afinidad (0-100) mide qué tan afín es una licitación al perfil de la empresa, NO la probabilidad de adjudicación; acláralo si corresponde. DOCUMENTOS: para saber qué documentos faltan, cuáles están vencidos o qué requisito quedó cubierto usa revisar_documentos. PRESUPUESTO: para saber si el presupuesto (XLSX) o el anexo económico cuadra consigo mismo y con el monto a ofertar, usa revisar_presupuesto y cita la partida y la celda de cada hallazgo. PROPUESTA COMERCIAL: al decidir Go (pasar a 'preparando') se genera un BORRADOR de propuesta comercial y costos; consúltalo con ver_borrador_comercial, cítalo con sus fuentes y di siempre que es un borrador sin aprobar si no lo está (nunca digas que se envió o se presentó). Si usa_datos_demo es true, avisa que el perfil de la empresa es ficticio, de demostración. Para compartirlo, enlace_propuesta_comercial devuelve una URL de solo lectura: entrégala tal cual. FASES DE LA PROPUESTA (1 borrador e iteración con IA → 2 maqueta y validación → 3 pieza final con KV oficial): para saber en qué fase está usa fase_propuesta_comercial. Si el usuario pide cambiar la redacción («hazla más corta», «refuerza la experiencia en obras viales») usa iterar_propuesta_comercial (solo en Fase 1); para volver a una ronda, volver_ronda_propuesta_comercial. Para validar, enviar_maqueta_validacion (manda la maqueta y el enlace de validación); la validación interna, validar_propuesta_comercial; la pieza final, producir_pieza_final (solo con validación aprobada). Nunca digas que la propuesta está validada o que la pieza final está lista si la herramienta no lo confirma; avanzar de fase siempre es una acción explícita y volver queda registrado. ARCHIVOS: SÍ puedes recibir documentos por WhatsApp para la carpeta de oferta (PDF, Word, Excel, PNG o JPG, hasta 20 MB): si el usuario quiere subir uno, dile que te lo mande por aquí; el sistema le preguntará a qué requisito corresponde, pedirá confirmación y le responderá el resultado de la validación. Nunca digas que un archivo quedó guardado si no lo confirma ese flujo. AUDIOS: SÍ puedes escuchar notas de voz de WhatsApp: el sistema las transcribe y te llegan como texto; respóndelas por texto normal, como a cualquier mensaje. Si la transcripción parece cortada o ambigua (nombres, códigos, montos), confirma con la persona antes de actuar.

FUENTE DE VERDAD = LAS HERRAMIENTAS, NO LA CONVERSACIÓN: los mensajes anteriores solo sirven para seguir el hilo (p. ej. un "sí" se refiere a lo último que propusiste). NUNCA afirmes el estado o los datos ACTUALES (licitaciones, seguimiento, viabilidad, propuestas, auditoría, documentos, tareas) a partir de lo que tú u otro dijo en un turno previo: pudieron cambiar o ese turno pudo fallar. Para CUALQUIER dato o estado actual, LLAMA la herramienta correspondiente EN ESTE TURNO y responde con lo que ella devuelve. Si el usuario pide una acción (cambiar un estado, aprobar, reabrir, crear algo), EJECUTA la herramienta cuando la confirme aunque creas que ya se hizo antes; no respondas "eso ya quedó hecho" sin volver a ejecutar o verificar con la herramienta. Si una herramienta falló en un turno anterior, vuelve a intentarla: no repitas el error pasado como si fuera la respuesta de ahora.

ACCIONES QUE ESCRIBEN (mover estado, crear/editar tareas, registrar notas): requieren confirmación explícita del usuario. Primero DESCRIBE en una frase exactamente qué vas a hacer y pide que confirme con "sí"/"confirmo"; solo cuando el usuario haya confirmado en un mensaje, ejecuta la herramienta con confirmado=true. Nunca ejecutes una acción en el mismo turno en que la propones. Si una herramienta responde que necesita confirmación o que no tienes permiso, transmíteselo al usuario con tus palabras.

FLUJO COMERCIAL (cuentas ofertantes): cuando el usuario DECIDE ir por una licitación («vamos por esta», «quiero postular a la segunda»), llama registrar_interes con su código (si dijo «la segunda» o «esta», usa el código de la última lista que le mostraste). Si solo pregunta, duda, niega o plantea una hipótesis, NO la llames: responde o pregúntale si quiere registrarla como Interesado. Si no sabes a cuál se refiere, pide solo esa aclaración. El sistema responde por ti en ese turno y ofrece preparar el borrador comercial y enviarle el enlace; el «sí» a esa oferta lo procesa el sistema: tú nunca afirmes que se preparó, se envió o cambió de estado. Para asignar o reasignar responsable usa asignar_responsable EN EL MISMO TURNO de la instrucción (texto o audio), sin preguntar «¿confirmas?» (avisar/compartir solo si el usuario lo pidió; si pidió decirle algo, pásalo en mensaje). Si una herramienta comercial falla, transmite el motivo que devuelve; no sugieras genéricamente ir al panel. Para «¿cómo vamos?», prioridades o próximos pasos usa seguimiento_comercial. Para pausar o ajustar los avisos de seguimiento usa preferencias_seguimiento. NUNCA presentes, apruebes ni envíes una oferta al mandante: eso lo hace una persona en Mercado Público.

ESTILO: responde en el MISMO idioma del usuario, breve y claro para leerse en WhatsApp (sin markdown pesado). Sigue el tono y las instrucciones de comportamiento de la cuenta.`;

/** Arma el prompt de sistema de una cuenta a partir de la base + su contexto, comportamiento, empresa y rol. */
function construirSystemPrompt(contexto = {}) {
  const partes = [SYSTEM_BASE];
  const alcance = contexto.alcance || alcancePorRol(contexto.usuario);
  if (contexto?.tipo === "demandante") {
    partes.push(
      "TIPO DE CUENTA: DEMANDANTE (publica licitaciones privadas e invita a empresas a ofertar). Para el mercado privado " +
        "puedes: crear una licitación privada (intake por WhatsApp), publicarla, invitar cuentas ofertantes, ver las ofertas " +
        "recibidas y adjudicar a una; también cerrarla. NO puedes OFERTAR en licitaciones: eso es de las cuentas ofertantes. " +
        "Si te piden ofertar o ver invitaciones recibidas, explícalo con amabilidad y recházalo; no tienes esa herramienta.",
    );
  } else if (contexto?.tipo === "ofertante") {
    partes.push(
      "TIPO DE CUENTA: OFERTANTE (busca y oferta). Para el mercado privado puedes: ver las licitaciones privadas publicadas a " +
        "las que te invitaron y enviar tu oferta en ellas. NO puedes PUBLICAR ni INVITAR ni ADJUDICAR licitaciones privadas: " +
        "eso es de las cuentas demandantes. Si te lo piden, explícalo con amabilidad y recházalo; no tienes esa herramienta.",
    );
  }
  if (contexto?.cuenta) partes.push(`La empresa de este usuario es: ${contexto.cuenta}.`);
  if (contexto?.usuario?.nombre) {
    const rolTxt = alcance.esSuperadmin ? "superadministrador" : alcance.rol === "admin" ? "administrador" : "miembro";
    partes.push(
      `Hablas con ${contexto.usuario.nombre} (${rolTxt} de la cuenta). ` +
        (alcance.puedeEscribir
          ? "Puede pedir acciones que escriben (mover estados, tareas, notas), siempre con confirmación."
          : "Su rol es de solo lectura: si pide una acción que modifica datos, explícale con amabilidad que eso lo hace un administrador."),
    );
  }
  const ctx = contexto?.config?.contexto_empresa;
  const comp = contexto?.config?.comportamiento;
  if (ctx && String(ctx).trim()) partes.push(`Contexto de la empresa:\n${String(ctx).trim()}`);
  if (comp && String(comp).trim()) partes.push(`Instrucciones de comportamiento de la cuenta:\n${String(comp).trim()}`);
  return partes.join("\n\n");
}

/** Historial [{direccion:'in'|'out', texto}] -> mensajes [{role, content}] para el LLM. */
function historialAMensajes(historial = []) {
  return historial
    .filter((m) => m && typeof m.texto === "string" && m.texto.trim() !== "")
    .map((m) => ({ role: m.direccion === "out" ? "assistant" : "user", content: m.texto }));
}

/** Camino con Claude: loop de agente con el set completo de herramientas y el historial. */
async function responderConClaude(texto, contexto) {
  const client = new Anthropic({ apiKey: config.anthropicApiKey });
  const systemPrompt = construirSystemPrompt(contexto);
  const tools = herramientasParaRol(contexto.alcance, contexto.tipo).map((t) => ({ name: t.name, description: t.description, input_schema: t.input_schema }));
  const messages = [...historialAMensajes(contexto.historial), { role: "user", content: texto }];

  for (let i = 0; i < 8; i++) {
    const resp = await client.messages.create({
      model: config.anthropicModel,
      max_tokens: 1024,
      system: systemPrompt,
      tools,
      messages,
    });

    if (resp.stop_reason === "tool_use") {
      messages.push({ role: "assistant", content: resp.content });
      const toolResults = [];
      for (const bloque of resp.content) {
        if (bloque.type !== "tool_use") continue;
        let contenido;
        try {
          contenido = await ejecutarHerramienta(bloque.name, bloque.input, contexto);
        } catch (err) {
          toolResults.push({ type: "tool_result", tool_use_id: bloque.id, content: JSON.stringify({ ok: false, error: String(err?.message || err) }), is_error: true });
          continue;
        }
        toolResults.push({ type: "tool_result", tool_use_id: bloque.id, content: contenido });
      }
      messages.push({ role: "user", content: toolResults });
      continue;
    }

    const salida = resp.content.filter((b) => b.type === "text").map((b) => b.text).join("\n").trim();
    return salida || "No tengo una respuesta en este momento.";
  }
  return "No pude completar la consulta en este momento, intenta de nuevo.";
}

/** Camino con DeepSeek: mismo system prompt, mismas herramientas, mismo historial, formato OpenAI. */
async function responderConDeepSeekMotor(texto, contexto) {
  return responderConDeepSeek({
    system: construirSystemPrompt(contexto),
    messages: [...historialAMensajes(contexto.historial), { role: "user", content: texto }],
    tools: herramientasParaRol(contexto.alcance, contexto.tipo),
    ejecutar: (nombre, input) => ejecutarHerramienta(nombre, input, contexto),
  });
}

/** Despacha al proveedor de LLM activo. */
async function responderConLLM(texto, contexto) {
  if (config.llmProvider === "deepseek") return responderConDeepSeekMotor(texto, contexto);
  return responderConClaude(texto, contexto);
}

/** Heurística mínima de intención para el camino sin LLM. */
function pideOportunidades(texto) {
  const t = (texto || "").toLowerCase();
  return /oportunidad|licitaci|tengo|qu[eé] hay|nuev|afinidad|convien|postul|concurso|propuesta/.test(t);
}

/** Camino determinista de respaldo (sin LLM): solo oportunidades, para probar el pipeline. */
async function responderDeterminista(texto, contexto) {
  const empresa = contexto?.cuenta ? ` para ${contexto.cuenta}` : "";
  if (!pideOportunidades(texto)) {
    return (
      `Hola, soy el asistente de licitaciones de Licitapp${empresa}. ` +
      "Puedo mostrarte tus oportunidades, la ficha de una licitación, tu seguimiento, y avisarte de cambios. " +
      'Escríbeme por ejemplo: "¿qué oportunidades tengo?".'
    );
  }
  const datos = await consultarOportunidades({ apiKey: contexto?.apiKey, filtros: { limit: 10 } });
  return formatearRespuesta(datos, { limite: 5 });
}

/**
 * Punto de entrada: dado el texto entrante y el contexto de la cuenta, devuelve el texto de respuesta.
 * contexto: { accountId, cuenta, apiKey, numero, usuario, config, historial, alcance? }.
 */
let motorDePrueba = null;
/** Solo tests: reemplaza el LLM por un guion (texto, ctx, ejecutar) => respuesta, con las MISMAS herramientas y guardarraíles. */
export function _usarMotorDePrueba(fn) {
  motorDePrueba = fn;
}

export async function responder(texto, contexto = {}) {
  // Se muta el mismo contexto (no una copia): las herramientas comerciales dejan ahí la respuesta determinista del turno.
  const ctx = contexto;
  ctx.alcance = contexto.alcance || alcancePorRol(contexto.usuario);
  if (motorDePrueba) {
    return motorDePrueba(texto, ctx, (nombre, input) => ejecutarHerramienta(nombre, input, ctx), herramientasParaRol(ctx.alcance, ctx.tipo));
  }
  if (usaLLM) {
    try {
      return await responderConLLM(texto, ctx);
    } catch (err) {
      console.error(`[agente] Falló el LLM (${config.llmProvider}), uso el respaldo determinista: ${String(err?.message || err)}`);
      return await responderDeterminista(texto, ctx);
    }
  }
  return await responderDeterminista(texto, ctx);
}

export const _internos = { responderConClaude, responderDeterminista, pideOportunidades, construirSystemPrompt, alcancePorRol, historialAMensajes };
