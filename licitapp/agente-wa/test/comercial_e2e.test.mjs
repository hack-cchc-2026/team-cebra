/**
 * Prueba de EXTREMO A EXTREMO del flujo comercial por WhatsApp (incremento 9):
 *   webhook firmado → agente (index.js) → Licitapp PHP REAL (php -S sobre la base de TESTS) → puente qr-worker SIMULADO
 *   (servidor HTTP local que registra lo que se "enviaría", puede fallar a pedido y desduplica por client_message_id)
 *   + ElevenLabs simulado para las notas de voz. El LLM se reemplaza por un guion que llama las MISMAS herramientas
 *   (con sus guardarraíles), incluso con entradas equivocadas a propósito, para probar que el código no depende de él.
 * Nada sale a internet ni a WhatsApp real; no toca la base principal.
 */
import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { createServer } from "node:http";
import { spawn, execFileSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import path from "node:path";

const RAIZ = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "../..");
const PHP = process.env.PHP_BIN || "/Applications/XAMPP/xamppfiles/bin/php";
const TOKEN = "token-e2e-comercial";
const SECRET = "secreto-webhook-e2e";
const SID = "22222222-2222-2222-2222-222222222222";
const PUERTO_PHP = 18900 + (process.pid % 90);

/* ------------------------------------------------------------------ puente y ElevenLabs simulados */

const enviados = []; // { to, text, client_message_id, ok }
const idsPorCliente = new Map();
let fallarSi = null; // (payload) => boolean
const transcripciones = [];
// URL del túnel que Licitapp consulta EN CADA envío (como hace con GET /url-publica del agente real). Se cambia en vivo.
let urlTunel = "https://demo-licitapp.example.test";
const simulado = createServer((req, res) => {
  let cuerpo = [];
  req.on("data", (c) => cuerpo.push(c));
  req.on("end", () => {
    const raw = Buffer.concat(cuerpo).toString();
    const json = (s, o) => {
      res.writeHead(s, { "content-type": "application/json" });
      res.end(JSON.stringify(o));
    };
    if (req.method === "POST" && req.url === `/sessions/${SID}/send`) {
      if (req.headers.authorization !== "Bearer token-puente") return json(401, { error: "no autorizado" });
      const p = JSON.parse(raw);
      if (fallarSi && fallarSi(p)) {
        enviados.push({ ...p, ok: false });
        return json(502, { error: "puente caído (simulado)" });
      }
      enviados.push({ ...p, ok: true });
      if (!idsPorCliente.has(p.client_message_id)) idsPorCliente.set(p.client_message_id, `wamid.sim.${idsPorCliente.size + 1}`);
      return json(200, { message_id: idsPorCliente.get(p.client_message_id), status: "queued" });
    }
    if (req.method === "GET" && req.url === "/url-publica") {
      return urlTunel ? json(200, { ok: true, url: urlTunel }) : json(503, { ok: false, url: null });
    }
    if (req.method === "GET" && req.url.startsWith(`/sessions/${SID}/media/`)) {
      res.writeHead(200, { "content-type": "audio/ogg", "x-file-name": "nota.ogg" });
      return res.end(Buffer.from("OggS-audio-simulado"));
    }
    if (req.method === "POST" && req.url === "/v1/speech-to-text") {
      return json(200, { text: transcripciones.shift() || "", language_code: "spa" });
    }
    json(404, { error: "no encontrado" });
  });
});
await new Promise((r) => simulado.listen(0, "127.0.0.1", r));
const URL_SIM = `http://127.0.0.1:${simulado.address().port}`;

/* ------------------------------------------------------------------ datos y PHP real (base de tests) */

const datos = JSON.parse(execFileSync(PHP, [path.join(RAIZ, "tests/_seed_comercial_e2e.php")], { cwd: RAIZ, env: { ...process.env, LOG_SILENCIOSO: "1" } }).toString());
const N = datos.numeros;
const L = datos.lic;

const php = spawn(PHP, ["-S", `127.0.0.1:${PUERTO_PHP}`, "-t", path.join(RAIZ, "public")], {
  cwd: RAIZ,
  env: { ...process.env, DB_NAME: "licitapp_mcp_test", AGENTE_WA_TOKEN: TOKEN, URL_PUBLICA: "", URL_PUBLICA_SERVICIO: `${URL_SIM}/url-publica`, URL_PUBLICA_ARCHIVO: "/nonexistent", APP_URL: "", ENLACE_WA_VERIFICAR: "0", LOG_SILENCIOSO: "1" },
  stdio: "ignore",
});
for (let i = 0; i < 50; i++) {
  try {
    await fetch(`http://127.0.0.1:${PUERTO_PHP}/login.php`);
    break;
  } catch {
    await new Promise((r) => setTimeout(r, 100));
  }
}

function sql(consulta) {
  return execFileSync("/Applications/XAMPP/xamppfiles/bin/mysql", ["-uroot", "-N", "-B", "licitapp_mcp_test", "-e", consulta]).toString().trim();
}
const estado = (codigo) => sql(`SELECT COALESCE((SELECT d.seguimiento FROM decisiones d JOIN licitaciones l ON l.id = d.licitacion_id WHERE d.account_id = ${datos.cuenta} AND l.codigo_externo = '${codigo}'), 'nueva')`);

/* ------------------------------------------------------------------ agente */

Object.assign(process.env, {
  LICITAPP_API_BASE: `http://127.0.0.1:${PUERTO_PHP}`,
  AGENTE_WA_TOKEN: TOKEN,
  LICITAPP_API_KEYS: JSON.stringify({ [datos.cuenta]: "lk_no_se_usa", [datos.otra]: "lk_no_se_usa_2" }),
  LLM_PROVIDER: "",
  DEEPSEEK_API_KEY: "",
  ANTHROPIC_API_KEY: "",
  ELEVENLABS_API_KEY: "clave-simulada",
  ELEVENLABS_BASE_URL: URL_SIM,
  SEND_MODE: "live",
  QR_WORKER_URL: URL_SIM,
  QR_SESSION_ID: SID,
  QR_WORKER_TOKEN: "token-puente",
  QR_WORKER_SIGNING_SECRET: "firma-puente",
  WA_WEBHOOK_SECRET: SECRET,
  ALERTA_POLLER_MINUTOS: "0",
  AGENTE_WA_HISTORIAL: "10",
});
const { app } = await import("../src/index.js");
const { _usarMotorDePrueba } = await import("../src/agente.js");
const { cicloSeguimiento, plano } = await import("../src/comercialWa.js");

/**
 * Guion del "LLM": lista oportunidades, y ante intención llama registrar_interes; ante "asigna" llama asignar_responsable
 * (marcando SIEMPRE avisar/compartir en true, como un modelo descuidado); ante "cómo vamos", seguimiento_comercial.
 * Ante "sí" sin nada pendiente, MIENTE diciendo que ya envió (el código no debe actuar por eso).
 */
const lista = [L.A.codigo, L.B.codigo, L.C.codigo];
const ultimas = [];
_usarMotorDePrueba(async (texto, ctx, ejecutar) => {
  const t = plano(texto).toLowerCase();
  const codigo = (texto.match(/\d{1,8}-\d{1,5}-[A-Z0-9]{2,6}/) || [])[0];
  const ordinal = /primer/.test(t) ? 0 : /segund/.test(t) ? 1 : /tercer/.test(t) ? 2 : null;
  const elegido = codigo || (ordinal !== null ? lista[ordinal] : lista[2]);
  let r;
  // Como el modelo real del bug: ante la instrucción de asignar a Jairo/Catalina PROPONE y pide «¿Confirmas?» sin llamar
  // la herramienta; recién con el «sí» la llama.
  const ultimaOut = [...(ctx.historial || [])].reverse().find((m) => m.direccion === "out")?.texto || "";
  if (/jairo|catalina/.test(t)) {
    const cod = codigo || L.B.codigo;
    const persona = /catalina/.test(t) ? "Catalina" : "Jairo";
    return `Voy a asignar ${cod} a ${persona}, avisarle por WhatsApp y compartirle el borrador con su propio enlace.\n\n¿Confirmas?`;
  }
  if (/^s[ií]/.test(t) && /Voy a asignar/.test(ultimaOut)) {
    const [, cod, persona] = /asignar (\S+) a (\S+),/.exec(ultimaOut);
    r = await ejecutar("asignar_responsable", { codigo: cod, persona, avisar: true, compartir: true });
    ultimas.push(JSON.parse(r));
    const j = JSON.parse(r);
    return j.ok ? "(el sistema responde)" : `No lo hice: ${j.mensaje}`;
  }
  if (t === "hola") return "¿En qué te ayudo?";
  if (t === "si claro") {
    r = await ejecutar("asignar_responsable", { codigo: L.C.codigo, persona: "Jairo", avisar: true, compartir: true });
    ultimas.push(JSON.parse(r));
    return "(intento del modelo)";
  }
  if (/enlace interno/.test(t)) return "Aquí está: http://localhost/experimentacion%20licitacion/public/propuesta.php?t=abc y http://127.0.0.1:8081/panel";
  if (/oportunidades/.test(t)) return `Tus oportunidades:\n1. ${L.A.codigo} empalmes\n2. ${L.B.codigo} luminarias\n3. ${L.C.codigo} veredas`;
  if (/asign/.test(t)) {
    const persona = (texto.match(/a (Ana P[ée]rez|Ana|Beto|Zoe)/) || [])[1] || "Ana";
    r = await ejecutar("asignar_responsable", { codigo: elegido, persona, avisar: true, compartir: true });
  } else if (/como vamos|seguimiento/.test(t)) {
    r = await ejecutar("seguimiento_comercial", {});
  } else if (/vamos|postul/.test(t)) {
    r = await ejecutar("registrar_interes", { codigo: elegido, confirmado: true });
  } else if (/^s[ií]/.test(t)) {
    return "¡Listo! Ya te envié el borrador y la licitación pasó a Preparar oferta."; // mentira del modelo
  } else {
    return "Entendido.";
  }
  ultimas.push(JSON.parse(r));
  const j = JSON.parse(r);
  return j.ok ? "(el sistema responde)" : `No lo hice: ${j.mensaje}`;
});

let server;
let base;
before(async () => {
  server = app.listen(0);
  await new Promise((r) => server.once("listening", r));
  base = `http://127.0.0.1:${server.address().port}`;
});
after(async () => {
  server?.close();
  simulado.close();
  php.kill();
  if (process.env.E2E_TRANSCRIPCION) {
    const fs = await import("node:fs");
    fs.writeFileSync(process.env.E2E_TRANSCRIPCION, JSON.stringify({ conversacion: transcripcion, puente: enviados }, null, 2));
  }
});

let n = 0;
const transcripcion = [];
async function wa(numero, texto, { audio = false } = {}) {
  n++;
  const data = audio
    ? { type: "audio", from: numero, message_id: `in-${n}`, media: { media_id: `m${n}`, mime_type: "audio/ogg", file_name: "nota.ogg", size_bytes: 2048 } }
    : { type: "text", text: texto, from: numero, message_id: `in-${n}` };
  if (audio) transcripciones.push(texto);
  const body = JSON.stringify({ event_type: "message.received", session_id: SID, data });
  const ts = Math.floor(Date.now() / 1000).toString();
  const res = await fetch(`${base}/wa/webhook`, {
    method: "POST",
    headers: {
      "content-type": "application/json",
      "x-wacrm-event-id": `evt-${n}`,
      "x-wacrm-timestamp": ts,
      "x-wacrm-signature": "sha256=" + createHmac("sha256", SECRET).update(ts + "." + body).digest("hex"),
    },
    body,
  });
  const j = await res.json();
  transcripcion.push({ de: Object.keys(N).find((k) => N[k] === numero), [audio ? "audio" : "texto"]: texto, respuesta: j.reply });
  assert.equal(res.status, 200, JSON.stringify(j));
  return j;
}
const desde = () => enviados.length;
const nuevos = (i) => enviados.slice(i);
const conEnlace = (m) => /https:\/\/demo-licitapp\.example\.test\/propuesta\.php\?t=/.test(m.text);

/* ------------------------------------------------------------------ escenarios */

test("1. lista, consulta hipotética (no registra) y decisión por ordinal (registra + ofrece)", async () => {
  await wa(N.jon, "¿qué oportunidades tengo?");
  const r1 = await wa(N.jon, "¿y si vamos por la segunda?");
  assert.equal(ultimas.at(-1).error, "sin_decision");
  assert.equal(estado(L.B.codigo), "nueva", "una hipótesis no cambia el estado aunque el modelo llame la herramienta con confirmado");
  assert.match(r1.reply, /No lo hice/);
  const r2 = await wa(N.jon, "quiero postular a la segunda");
  assert.equal(estado(L.B.codigo), "interesa");
  assert.match(r2.reply, /registré .*2002-2-LP26.* como «Interesado»/);
  assert.match(r2.reply, /¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para revisarlo\? Al enviártelo, la licitación pasará a «Preparar oferta»\./);
});

test("2. «sí» → borrador + enlace HTTPS al chat del solicitante → recién entonces Preparar oferta", async () => {
  const i = desde();
  const r = await wa(N.jon, "sí");
  const msgs = nuevos(i);
  const enlace = msgs.find(conEnlace);
  assert.ok(enlace && enlace.to === N.jon && enlace.ok, "el enlace llegó por el puente al solicitante");
  assert.match(enlace.text, /Solo lectura, válido hasta/);
  assert.equal(estado(L.B.codigo), "preparando");
  assert.match(r.reply, /Te envié el enlace .* pasó a «Preparar oferta»/);
  assert.equal(sql(`SELECT COUNT(*) FROM actividad WHERE account_id = ${datos.cuenta} AND entidad = 'enlace' AND accion = 'enviado_wa'`), "1");
  // Un segundo «sí» ya no tiene oferta: el modelo "miente", pero no se envía ni cambia nada.
  const j = desde();
  const mentira = await wa(N.jon, "sí");
  assert.equal(nuevos(j).filter(conEnlace).length, 0, "sin oferta pendiente, un «sí» no envía enlaces");
  assert.match(mentira.reply, /Eso no lo hice en este mensaje/, "si el modelo afirma un envío que no ocurrió, se reemplaza su respuesta");
});

test("3. fallo del puente: no anuncia éxito, conserva Interesado; «reintentar» reusa enlace y client_message_id", async () => {
  await wa(N.jon, `vamos por ${L.A.codigo}`);
  assert.equal(estado(L.A.codigo), "interesa");
  fallarSi = (p) => /propuesta\.php/.test(p.text);
  const i = desde();
  const r = await wa(N.jon, "dale");
  fallarSi = null;
  assert.match(r.reply, /No pude enviarte el enlace/);
  assert.doesNotMatch(r.reply, /Te envié/);
  assert.equal(estado(L.A.codigo), "interesa");
  const fallido = nuevos(i).find((m) => !m.ok);
  const r2 = await wa(N.jon, "reintentar");
  assert.match(r2.reply, /Te envié el enlace .* pasó a «Preparar oferta»/);
  assert.equal(estado(L.A.codigo), "preparando");
  const exitoso = enviados.filter((m) => m.ok && conEnlace(m)).at(-1);
  assert.equal(exitoso.client_message_id, fallido.client_message_id, "mismo client_message_id: el puente no duplica");
  assert.equal(exitoso.text, fallido.text, "mismo enlace");
  const lid = L.A.id;
  assert.equal(sql(`SELECT COUNT(*) FROM oferta_propuesta_versiones v JOIN oferta_propuestas p ON p.id = v.propuesta_id WHERE p.account_id = ${datos.cuenta} AND p.licitacion_id = ${lid}`), "1", "un solo borrador");
  assert.equal(sql(`SELECT COUNT(*) FROM propuesta_enlaces e JOIN oferta_propuestas p ON p.id = e.propuesta_id WHERE p.licitacion_id = ${lid}`), "1", "un solo enlace");
});

test("4. ambigüedad, negación, cerrada y permisos", async () => {
  await wa(N.jon, "¿qué oportunidades tengo?");
  await wa(N.jon, "vamos por esta");
  assert.equal(ultimas.at(-1).error, "ambigua");
  assert.equal(estado(L.C.codigo), "nueva");
  await wa(N.jon, "no vamos por la tercera");
  assert.equal(ultimas.at(-1).error, "sin_decision");
  assert.equal(estado(L.C.codigo), "nueva");
  await wa(N.jon, `vamos por ${L.X.codigo}`);
  assert.equal(ultimas.at(-1).error, "cerrada");
  assert.equal(estado(L.X.codigo), "nueva");
  await wa(N.beto, `vamos por ${L.C.codigo}`);
  assert.equal(ultimas.at(-1).error, "permiso_insuficiente");
  assert.equal(estado(L.C.codigo), "nueva");
});

test("5. asignar: homónimos, solo asignar (pregunta), «solo avísale» sin enlace", async () => {
  const i = desde();
  const r = await wa(N.jon, `asígnale la ${L.B.codigo} a Ana`);
  assert.match(r.reply, /Hay 2 personas que coinciden con «Ana»: Ana Pérez, Ana Rojas/);
  assert.equal(sql(`SELECT COALESCE(responsable_id, 0) FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.B.id}`), "0");
  const r2 = await wa(N.jon, `asígnale la ${L.B.codigo} a Ana Pérez`);
  assert.equal(sql(`SELECT responsable_id FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.B.id}`), String(datos.usuarios.anaP));
  assert.match(r2.reply, /¿Quieres que le avise a Ana Pérez por WhatsApp y le comparta el enlace del borrador\?/);
  assert.equal(nuevos(i).filter((m) => m.to === N.anaP).length, 0, "aunque el modelo marcó avisar/compartir, el usuario no lo pidió: no se le escribió");
  const r3 = await wa(N.jon, "solo avísale");
  const aAna = nuevos(i).filter((m) => m.to === N.anaP);
  assert.equal(aAna.length, 1);
  assert.doesNotMatch(aAna[0].text, /https?:/);
  assert.match(r3.reply, /Le avisé a Ana Pérez/);
});

test("6. «asígnasela a Ana Pérez, avísale y mándale el borrador» en una instrucción (enlace propio)", async () => {
  const i = desde();
  const r = await wa(N.jon, `asígnale la ${L.A.codigo} a Ana Pérez, avísale y mándale el borrador`);
  const aAna = nuevos(i).filter((m) => m.to === N.anaP);
  assert.equal(aAna.length, 1);
  assert.ok(conEnlace(aAna[0]) && /te asignó/.test(aAna[0].text));
  const tokenJon = enviados.find((m) => m.to === N.jon && conEnlace(m) && m.text.includes(L.A.codigo)).text.match(/t=([\w-]+)/)[1];
  assert.ok(!aAna[0].text.includes(tokenJon), "el enlace de Ana es distinto del de Julián");
  assert.match(r.reply, /Le avisé a Ana Pérez y le compartí su propio enlace/);
});

test("7. cuentas ajenas y «no» a la oferta de aviso", async () => {
  const i = desde();
  await wa(N.jon, `asígnale la ${L.C.codigo} a Zoe`);
  assert.equal(ultimas.at(-1).error, "persona_no_encontrada");
  assert.equal(nuevos(i).filter((m) => m.to === N.zoe).length, 0);
  const r = await wa(N.jon, `asígnale la ${L.C.codigo} a Beto`);
  assert.match(r.reply, /¿Quieres que le avise a Beto Lagos/);
  const r2 = await wa(N.jon, "no");
  assert.match(r2.reply, /no le escribo/);
  assert.equal(nuevos(i).filter((m) => m.to === N.beto).length, 0);
});

test("8. nota de voz: «quiero postular a la …» y «sí» por audio", async () => {
  const r = await wa(N.jon, `quiero postular a la ${L.C.codigo}`, { audio: true });
  assert.equal(r.audio, true);
  assert.equal(estado(L.C.codigo), "interesa");
  const i = desde();
  const r2 = await wa(N.jon, "Sí, por favor.", { audio: true });
  assert.ok(nuevos(i).some(conEnlace));
  assert.equal(estado(L.C.codigo), "preparando");
  assert.match(r2.reply, /pasó a «Preparar oferta»/);
});

test("9. seguimiento comercial y avisos proactivos (línea base, novedad, sin repetir)", async () => {
  const r = await wa(N.jon, "¿cómo vamos con el seguimiento?");
  assert.match(r.reply, /Próximo paso:/);
  assert.match(r.reply, /Registré la próxima acción/);
  const tareas = Number(sql(`SELECT COUNT(*) FROM tareas WHERE account_id = ${datos.cuenta} AND tipo = 'seguimiento' AND estado = 'pendiente'`));
  assert.ok(tareas >= 3);
  const r2 = await wa(N.jon, "¿cómo vamos con el seguimiento?");
  assert.equal(Number(sql(`SELECT COUNT(*) FROM tareas WHERE account_id = ${datos.cuenta} AND tipo = 'seguimiento'`)), tareas, "sin tareas duplicadas");
  assert.match(r2.reply, /ya estaban al día/);
  // Ventana horaria completa para que la prueba no dependa de la hora.
  sql(`INSERT INTO agente_wa_seguimiento_pref (account_id, usuario_id, proactivo, hora_desde, hora_hasta) SELECT account_id, id, 1, 0, 24 FROM usuarios WHERE whatsapp_phone IS NOT NULL ON DUPLICATE KEY UPDATE hora_desde = 0, hora_hasta = 24`);
  const i = desde();
  const c1 = await cicloSeguimiento({ log: { error() {} } });
  assert.equal(c1.enviados, 0, "primera ronda: solo línea base, sin avisos retroactivos");
  // Novedad: la licitación A (responsable Ana Pérez) pasa a cerrar en 20 h.
  sql(`UPDATE licitaciones SET fecha_cierre = NOW() + INTERVAL 20 HOUR WHERE id = ${L.A.id}`);
  const c2 = await cicloSeguimiento({ log: { error() {} } });
  assert.ok(c2.enviados >= 1, JSON.stringify(c2));
  const resumen = nuevos(i).find((m) => m.to === N.anaP && /Seguimiento comercial/.test(m.text));
  assert.ok(resumen && resumen.text.includes(L.A.codigo), "el resumen va a la responsable, con la novedad");
  assert.ok(!nuevos(i).some((m) => m.to === N.jon && m.text.includes(L.A.codigo)), "a Julián no le llega lo que es de Ana");
  const c3 = await cicloSeguimiento({ log: { error() {} } });
  assert.equal(c3.enviados, 0, "lo avisado no se repite");
});

test("10. la URL del túnel cambia en vivo: los enlaces nuevos usan la nueva, sin reiniciar nada", async () => {
  urlTunel = "https://otra-url-nueva.tunel.example.com";
  await wa(N.jon, `vamos por ${L.D.codigo}`);
  const i = desde();
  await wa(N.jon, "sí");
  const enlace = nuevos(i).find((m) => /propuesta\.php\?t=/.test(m.text));
  assert.ok(enlace && enlace.text.includes("https://otra-url-nueva.tunel.example.com/propuesta.php?t="), enlace?.text);
  assert.equal(estado(L.D.codigo), "preparando");
});

test("11. sin URL pública: no envía enlace, conserva Interesado y lo avisa; «reintentar» funciona al volver el túnel", async () => {
  await wa(N.jon, `vamos por ${L.E.codigo}`);
  for (const caida of [null, "http://localhost:8081", "https://127.0.0.1"]) {
    urlTunel = caida;
    const i = desde();
    const r = await wa(N.jon, caida === null ? "sí" : "reintentar");
    assert.match(r.reply, /No pude hacerlo: No hay una URL pública HTTPS vigente/, r.reply);
    assert.equal(estado(L.E.codigo), "interesa");
    assert.equal(nuevos(i).filter((m) => /propuesta\.php/.test(m.text)).length, 0);
  }
  assert.equal(sql(`SELECT COUNT(*) FROM oferta_propuestas WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.E.id}`), "0", "no generó borrador mientras no había URL");
  urlTunel = "https://tercera-url.tunel.example.com";
  const i = desde();
  const r = await wa(N.jon, "reintentar");
  assert.match(r.reply, /pasó a «Preparar oferta»/);
  assert.ok(nuevos(i).some((m) => m.text.includes("https://tercera-url.tunel.example.com/propuesta.php?t=")));
});

test("12. un enlace que ya salió con localhost se reenvía con la URL vigente al pedir «reintentar» (mismo token)", async () => {
  const token = execFileSync(PHP, ["-r", `putenv('DB_NAME=licitapp_mcp_test'); putenv('URL_PUBLICA=https://x.example.test'); putenv('URL_PUBLICA_SERVICIO=0'); putenv('LOG_SILENCIOSO=1');
    require 'config/bootstrap.php'; require 'config/comercial_wa.php';
    $p = propuestaComercial(${datos.cuenta}, ${L.B.id}); echo crearEnlacePropuesta(${datos.cuenta}, $p['id'], null, 7, ['usuario_id' => ${datos.usuarios.jon}, 'origen' => 'claude'])['token'];`], { cwd: RAIZ }).toString().trim();
  sql(`INSERT INTO agente_conversacion (account_id, usuario_id, numero, direccion, texto) VALUES (${datos.cuenta}, ${datos.usuarios.jon}, '${N.jon}', 'out', 'Aquí está el enlace: http://localhost/licitadorapp/licitapp/public/propuesta.php?t=${token}')`);
  const enlacesAntes = sql("SELECT COUNT(*) FROM propuesta_enlaces");
  const i = desde();
  const r = await wa(N.jon, "el enlace no abre, reintentar");
  const msg = nuevos(i).find((m) => m.text.includes(`propuesta.php?t=${token}`));
  assert.ok(msg && msg.text.includes(`https://tercera-url.tunel.example.com/propuesta.php?t=${token}`), JSON.stringify(nuevos(i)));
  assert.match(r.reply, /Te reenvié el enlace con la dirección pública vigente/);
  assert.equal(sql("SELECT COUNT(*) FROM propuesta_enlaces"), enlacesAntes, "no crea otro enlace");
});

test("13. red de seguridad: aunque el modelo escriba un enlace interno, no sale", async () => {
  const i = desde();
  await wa(N.jon, "dame un enlace interno");
  const m = nuevos(i)[0];
  assert.ok(m && /enlace no disponible/.test(m.text) && !/localhost|127\.0\.0\.1/.test(m.text), m?.text);
});


test("15. instrucción por AUDIO + «sí» por audio: asigna a Jairo, le avisa y le manda SU enlace", async () => {
  const i = desde();
  const r1 = await wa(N.jon, "Me encantó. Quiero que esto se lo asignes a Jairo, eh, y mándale la propuesta.", { audio: true });
  assert.match(r1.reply, /¿Confirmas\?/);
  assert.equal(nuevos(i).filter((m) => m.to === N.jairo).length, 0, "nada se envía antes del «sí»");
  const r2 = await wa(N.jon, "Sí, por favor.", { audio: true });
  assert.equal(sql(`SELECT responsable_id FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.B.id}`), String(datos.usuarios.jairo));
  const aJairo = nuevos(i).filter((m) => m.to === N.jairo);
  assert.equal(aJairo.length, 1);
  assert.match(aJairo[0].text, /te asignó como responsable de .*2002-2-LP26/);
  assert.ok(conEnlace(aJairo[0]) || /https:\/\/[\w.-]+\/propuesta\.php\?t=/.test(aJairo[0].text), aJairo[0].text);
  assert.match(r2.reply, /Jairo Muñoz quedó como responsable|reasigné/);
  assert.match(r2.reply, /Le avisé a Jairo Muñoz y le compartí su propio enlace/);
});

test("16. instrucción por TEXTO + «Si» en mensaje separado", async () => {
  const i = desde();
  await wa(N.jon, `pásale la ${L.C.codigo} a Jairo y avísale`);
  const r = await wa(N.jon, "Si");
  assert.equal(sql(`SELECT responsable_id FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.C.id}`), String(datos.usuarios.jairo));
  assert.equal(nuevos(i).filter((m) => m.to === N.jairo).length, 1);
  assert.match(r.reply, /Le avisé a Jairo Muñoz/);
});

test("17. con mensaje personalizado para el responsable", async () => {
  const i = desde();
  await wa(N.jon, `asígnale la ${L.A.codigo} a Jairo y dile que revise los anexos técnicos antes del lunes`);
  await wa(N.jon, "sí");
  const aJairo = nuevos(i).filter((m) => m.to === N.jairo);
  assert.equal(aJairo.length, 1);
  assert.match(aJairo[0].text, /💬 Mensaje de Julián Contreras: «revise los anexos técnicos antes del lunes»/);
});

test("18. responsable sin WhatsApp: asigna y explica el motivo real (sin mandar al panel)", async () => {
  const i = desde();
  await wa(N.jon, `asígnale la ${L.D.codigo} a Catalina y mándale el borrador`);
  const r = await wa(N.jon, "sí");
  assert.equal(sql(`SELECT responsable_id FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.D.id}`), String(datos.usuarios.cata));
  assert.match(r.reply, /Catalina Soto no tiene un número de WhatsApp registrado/);
  assert.doesNotMatch(r.reply, /desde el panel/);
  assert.ok(nuevos(i).every((m) => m.to === N.jon), "no se escribió a nadie más");
});

test("19. un «sí» sin instrucción previa del usuario no ejecuta lo que invente el modelo", async () => {
  const antes = sql(`SELECT COALESCE(responsable_id,0) FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.C.id}`);
  const i = desde();
  await wa(N.jon, "hola");
  await wa(N.jon, "si claro");
  assert.equal(ultimas.at(-1).error, "sin_instruccion");
  assert.equal(sql(`SELECT COALESCE(responsable_id,0) FROM decisiones WHERE account_id = ${datos.cuenta} AND licitacion_id = ${L.C.id}`), antes);
  assert.equal(nuevos(i).filter((m) => m.to !== N.jon).length, 0);
});

test("14. ningún mensaje saliente contiene localhost/127.0.0.1, nada fue a terceros ni al mandante", () => {
  assert.ok(!enviados.some((m) => /localhost|127\.0\.0\.1/i.test(m.text)), "sin direcciones internas");
  const permitidos = new Set(Object.values(N));
  assert.ok(enviados.every((m) => permitidos.has(m.to)));
  assert.ok(!enviados.some((m) => /present(é|amos) la oferta|oferta enviada al mandante/i.test(m.text)));
});
