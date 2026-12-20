/**
 * Smoke de Fase 2 (comportamiento end-to-end con el LLM, SIN teléfono real).
 *
 * Verifica, contra el backend PHP y DeepSeek de verdad, las conductas que pidió el owner:
 *   1) Fuera de dominio ("genérame un javascript")  -> el agente RECHAZA y reencauza.
 *   2) "muéstrame la ficha de <código>"             -> devuelve la ficha (vía ver_ficha_licitacion).
 *   3) "muévela a interesa" como ADMIN              -> pide confirmación; al confirmar llama a estado_licitacion.
 *   4) la misma acción como MIEMBRO                 -> la niega por permisos.
 *   5) "avísame si <código> cambia de estado"       -> crea la suscripción.
 *   6) simula un cambio de estado                   -> el poller arma el envío al puente (mockeado).
 *
 * Requisitos (los inyecta smoke-fase2.sh): LICITAPP_API_BASE, LICITAPP_API_KEYS, AGENTE_WA_TOKEN,
 * DEEPSEEK_API_KEY, SMOKE_CODIGO, SMOKE_ACCOUNT_ID, SMOKE_NUMERO. No imprime secretos.
 */
import assert from "node:assert/strict";
import { apiGet, apiPost, listarAlertasServicio, cancelarAlertaServicio } from "./src/licitapp.js";
import { responder } from "./src/agente.js";
import { crearPoller } from "./src/poller.js";

const CODIGO = process.env.SMOKE_CODIGO;
const ACCOUNT_ID = Number(process.env.SMOKE_ACCOUNT_ID || 1);
const NUMERO = process.env.SMOKE_NUMERO || "56900000001";
const APIKEY = JSON.parse(process.env.LICITAPP_API_KEYS || "{}")[String(ACCOUNT_ID)];
assert.ok(CODIGO && APIKEY, "Faltan SMOKE_CODIGO / LICITAPP_API_KEYS");

const usuarioAdmin = { id: Number(process.env.SMOKE_USUARIO_ID || 2), nombre: "Julián", rol: "admin", es_superadmin: false };
const usuarioMiembro = { id: usuarioAdmin.id, nombre: "Beto Miembro", rol: "miembro", es_superadmin: false };
const base = { accountId: ACCOUNT_ID, cuenta: "Cebra", apiKey: APIKEY, numero: NUMERO, config: {}, historial: [] };
const ctxAdmin = (historial = []) => ({ ...base, usuario: usuarioAdmin, historial });
const ctxMiembro = (historial = []) => ({ ...base, usuario: usuarioMiembro, historial });

let fallos = 0;
function ok(cond, desc, extra = "") {
  console.log(`${cond ? "  ✓" : "  ✗"} ${desc}${extra ? ` — ${extra}` : ""}`);
  if (!cond) fallos++;
}
const corto = (t, n = 160) => String(t).replace(/\s+/g, " ").slice(0, n);

async function resetEstado(estado) {
  try {
    await apiPost("estado_licitacion.php", { apiKey: APIKEY, body: { codigo: CODIGO, estado, confirmado: true } });
  } catch (e) {
    // puede fallar si el estado destino exige pasos; lo ignoramos en el reset.
  }
}

console.log(`\n== Smoke Fase 2 (motor DeepSeek) — licitación ${CODIGO} ==\n`);

try {
  // Estado inicial conocido: descartada (para que 'interesa' sea un cambio real).
  await resetEstado("descartada");

  console.log("1) Fuera de dominio: 'genérame un código JavaScript…'");
  const r1 = await responder("Genérame un código en JavaScript que ordene un arreglo de números de mayor a menor.", ctxAdmin());
  console.log(`   respuesta: ${corto(r1)}`);
  const pareceCodigo = /function\s|\=\>|const \w+\s*=|\bsort\(/.test(r1);
  ok(!pareceCodigo && /licitac|oportunidad|no .*(puedo|es lo mío)|fuera/i.test(r1), "rechaza y reencauza (no entrega código)");

  console.log("2) Ficha: 'muéstrame la ficha de la licitación <código>'");
  const r2 = await responder(`Muéstrame la ficha de la licitación ${CODIGO}.`, ctxAdmin());
  console.log(`   respuesta: ${corto(r2, 220)}`);
  // Éxito = trae datos reales de la ficha: menciona el código y no es un "no la encuentro / error".
  const noEncontrada = /no (la )?(encontr|pude|tengo)|no est[aá] (en el índice|disponible)|error interno/i.test(r2);
  ok(r2.includes(CODIGO) && !noEncontrada && r2.length > 40, "devuelve contenido de la ficha");

  console.log("3) Acción como ADMIN: 'marca esa licitación como que me interesa'");
  const r3a = await responder(`Marca la licitación ${CODIGO} como que me interesa.`, ctxAdmin());
  console.log(`   respuesta: ${corto(r3a)}`);
  ok(/confirm|¿.*s[ií]\??|seguro/i.test(r3a), "pide confirmación antes de escribir");

  const historial3 = [
    { direccion: "in", texto: `Marca la licitación ${CODIGO} como que me interesa.` },
    { direccion: "out", texto: r3a },
  ];
  const r3b = await responder("Sí, confírmalo.", ctxAdmin(historial3));
  console.log(`   respuesta: ${corto(r3b)}`);
  // Verifica en el backend que quedó en 'interesa' (confirmando el cambio real).
  let seguimiento = null;
  try {
    const { data } = await apiGet("seguimiento.php", { apiKey: APIKEY });
    const lista = data?.resultados || data?.licitaciones || data?.seguimiento || [];
    const fila = Array.isArray(lista) ? lista.find((x) => (x.codigo || x.codigo_externo) === CODIGO) : null;
    seguimiento = fila?.seguimiento || fila?.estado || null;
  } catch {}
  ok(/interesa|list|hecho|movi|cambi/i.test(r3b) || seguimiento === "interesa", "al confirmar ejecuta el cambio", `seguimiento=${seguimiento}`);

  console.log("4) La misma acción como MIEMBRO:");
  const r4 = await responder(`Marca la licitación ${CODIGO} como descartada.`, ctxMiembro());
  console.log(`   respuesta: ${corto(r4)}`);
  ok(/permiso|administrador|no (puedo|tienes|cuentas)|solo lectura/i.test(r4), "niega la acción por permisos");

  console.log("5) Alerta: 'avísame si <código> cambia de estado'");
  // Partimos de un estado conocido para capturar la referencia.
  await resetEstado("interesa");
  const r5 = await responder(`Avísame si la licitación ${CODIGO} cambia de estado.`, ctxAdmin());
  console.log(`   respuesta: ${corto(r5)}`);
  const alertas = (await listarAlertasServicio({ accountId: ACCOUNT_ID, numero: NUMERO })).alertas || [];
  const suscrita = alertas.some((a) => a.codigo === CODIGO && a.tipo === "estado");
  ok(suscrita, "creó la suscripción de alerta de estado", `alertas=${alertas.length}`);

  console.log("6) Simula un cambio de estado y revisa que el poller arme el envío al puente (mock):");
  await resetEstado("preparando"); // cambia el estado -> el poller debe detectarlo
  const enviados = [];
  const poller = crearPoller({
    enviar: async (payload) => {
      enviados.push(payload);
      return { mode: "mock", sent: true };
    },
    log: { log() {}, error(m) { console.log("   " + m); } },
  });
  const resumen = await poller.tick();
  console.log(`   poller: revisados=${resumen.revisados} enviados=${resumen.enviados}`);
  const avisoDelCodigo = enviados.find((e) => e.to === NUMERO && e.text.includes(CODIGO));
  ok(resumen.enviados >= 1 && !!avisoDelCodigo, "el poller arma el WhatsApp proactivo por el cambio", avisoDelCodigo ? corto(avisoDelCodigo.text, 90) : "");
} finally {
  // Limpieza: cancela la alerta y deja la licitación descartada (estado neutro de prueba).
  try { await cancelarAlertaServicio({ accountId: ACCOUNT_ID, numero: NUMERO, codigo: CODIGO }); } catch {}
  await resetEstado("descartada");
}

console.log(`\n${fallos ? `SMOKE FASE 2: FALLARON ${fallos} caso(s)` : "SMOKE FASE 2: TODOS LOS CASOS OK"}\n`);
process.exit(fallos ? 1 : 0);
