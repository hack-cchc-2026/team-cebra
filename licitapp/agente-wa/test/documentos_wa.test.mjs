/**
 * Recepción de documentos de la carpeta de oferta por WhatsApp (incremento 5): flujo conversacional determinista con
 * confirmación, descarga autenticada del puente, rechazo con motivo (nunca "guardado" si no se guardó), permisos por
 * rol y el camino completo por el webhook. Sin red: se mockea fetch (puente :8787 y API de Licitapp :9).
 *
 * Correr: npm test
 */
import { test, before, after, beforeEach } from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";

process.env.LICITAPP_API_BASE = "http://127.0.0.1:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
process.env.DEEPSEEK_API_KEY = "";
process.env.ANTHROPIC_API_KEY = "";
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";
process.env.WA_WEBHOOK_SECRET = "secreto-de-prueba";
process.env.QR_WORKER_URL = "http://127.0.0.1:8787";
process.env.QR_SESSION_ID = "11111111-1111-1111-1111-111111111111";
process.env.QR_WORKER_TOKEN = "tok-puente";
process.env.QR_WORKER_SIGNING_SECRET = "firma-puente";
process.env.PORT = "0";

const realFetch = global.fetch;
const { recibirArchivoWa, continuarDocumentoWa, pendienteDe, venceEnTexto, extensionDe, textoResultado, _limpiarPendientes } = await import("../src/documentosWa.js");
const { alcancePorRol } = await import("../src/herramientas.js");
const { app } = await import("../src/index.js");

const admin = { id: 4, nombre: "Ana", rol: "admin", es_superadmin: false };
const miembro = { id: 5, nombre: "Beto", rol: "miembro", es_superadmin: false };
const ctx = (usuario = admin, numero = "56911111111") => ({ accountId: 2, numero, tipo: "ofertante", usuario, alcance: alcancePorRol(usuario) });

const CARPETAS = [
  { codigo: "1111-1-LE26", nombre: "Otra obra", cierre: "2026-12-30 15:00:00", requisitos: [{ id: 7, titulo: "Boleta de garantía", excluyente: true, situacion_nombre: "Falta el documento", cubre: false }] },
  { codigo: "9991-12-LE26", nombre: "CONSTRUCCION EMPALMES", cierre: "2026-12-21 15:00:00", requisitos: [
    { id: 101, titulo: "Garantía de seriedad de la oferta", excluyente: true, situacion_nombre: "Falta el documento", cubre: false },
    { id: 103, titulo: "Anexo económico: precios unitarios", excluyente: false, situacion_nombre: "Falta el documento", cubre: false },
  ] },
];

/** Mock de fetch: puente (GET media) y servicio de documentos (inspeccionar/guardar). Registra todo. */
function instalarMock({ inspeccionar, guardar, media = Buffer.from("%PDF-1.4 prueba"), base = null } = {}) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    const u = String(url);
    if (base && u.startsWith(base)) return realFetch(url, opciones);
    const body = opciones.body instanceof FormData ? opciones.body : null;
    const registro = { url: u, metodo: opciones.method || "GET", headers: opciones.headers || {}, accion: body?.get("accion") ?? null, campos: body ? Object.fromEntries([...body.entries()].filter(([k]) => k !== "archivo")) : null, archivo: body?.get("archivo") ?? null };
    llamadas.push(registro);
    if (u.includes("/media/")) {
      return { ok: true, status: 200, headers: new Headers({ "content-type": "application/pdf", "x-file-name": "boleta.pdf" }), arrayBuffer: async () => media };
    }
    if (u.includes("agente_wa_resolver.php")) {
      return { ok: true, status: 200, json: async () => ({ ok: true, data: { account_id: 2, cuenta: "Constructora Demo", tipo: "ofertante", usuario: admin, config: {} } }) };
    }
    if (u.includes("agente_wa_intake.php")) return { ok: true, status: 200, json: async () => ({ ok: true, data: { intake: null } }) };
    if (u.includes("agente_wa_documentos.php")) {
      const r = registro.accion === "inspeccionar" ? inspeccionar : registro.accion === "guardar" ? guardar : null;
      const valor = typeof r === "function" ? r(registro) : r;
      if (valor?.error) return { ok: false, status: valor.status || 400, json: async () => ({ ok: false, error: valor.error }) };
      return { ok: true, status: 200, json: async () => ({ ok: true, data: valor ?? {} }) };
    }
    return { ok: true, status: 200, json: async () => ({ ok: true, data: {}, meta: {} }) };
  };
  return llamadas;
}

const MEDIA = { media_id: "ABCDEF123456", mime_type: "application/pdf", file_name: "boleta.pdf", size_bytes: 15 };
const RESULTADO = {
  repetido: false,
  licitacion: { codigo: "9991-12-LE26", nombre: "CONSTRUCCION EMPALMES" },
  documento: { id: 9, nombre: "boleta.pdf", bytes: 15, sha256: "x" },
  validacion: { estado: "vencido", estado_nombre: "Vencido", motivos: [{ severidad: "bloquea", texto: "Vence el 2026-12-01 (declarado al subir), antes del cierre (2026-12-21): no estará vigente al presentar." }] },
  validacion_disponible: true,
  requisito: { id: 101, titulo: "Garantía de seriedad de la oferta", estado: "pendiente" },
  requisito_marcado: false,
  presupuesto: null,
  avisos: [],
};

beforeEach(() => _limpiarPendientes());

test("utilidades: extensión por nombre o MIME y vencimiento en el texto", () => {
  assert.equal(extensionDe("Boleta.PDF", ""), "pdf");
  assert.equal(extensionDe("", "image/jpeg"), "jpg");
  assert.equal(venceEnTexto("1, vence 31-12-2027"), "2027-12-31");
  assert.equal(venceEnTexto("sí, vence el 2027-03-05"), "2027-03-05");
  assert.equal(venceEnTexto("sí"), null);
});

test("sin media (el puente no lo entregó): responde el motivo, no descarga y no lo da por guardado", async () => {
  const llamadas = instalarMock();
  const r = await recibirArchivoWa({ type: "document", media: null }, ctx());
  assert.match(r, /No pude recibir el archivo/);
  assert.match(r, /No quedó guardado/);
  assert.equal(llamadas.length, 0);
});

test("miembro (solo lectura): no descarga ni guarda", async () => {
  const llamadas = instalarMock();
  const r = await recibirArchivoWa({ type: "document", media: MEDIA }, ctx(miembro));
  assert.match(r, /administrador/);
  assert.equal(llamadas.length, 0);
});

test("tipo y tamaño: audio, .exe, .webp y > 20 MB se rechazan antes de descargar", async () => {
  const llamadas = instalarMock();
  assert.match(await recibirArchivoWa({ type: "audio", media: { ...MEDIA, file_name: "nota.ogg", mime_type: "audio/ogg" } }, ctx()), /no lo guardé/);
  assert.match(await recibirArchivoWa({ type: "document", media: { ...MEDIA, file_name: "factura.exe", mime_type: "application/octet-stream" } }, ctx()), /solo PDF/);
  assert.match(await recibirArchivoWa({ type: "image", media: { ...MEDIA, file_name: "image-x.webp", mime_type: "image/webp" } }, ctx()), /No quedó guardado/);
  assert.match(await recibirArchivoWa({ type: "document", media: { ...MEDIA, size_bytes: 25 * 1024 * 1024 } }, ctx()), /máximo es 20 MB/);
  assert.equal(llamadas.length, 0);
});

test("flujo completo: descarga autenticada → inspecciona → carpeta → requisito (+vencimiento) → confirma → guarda y responde la validación", async () => {
  const llamadas = instalarMock({ inspeccionar: { archivo: { nombre: "boleta.pdf", avisos: [] }, carpetas: CARPETAS, sugerida: null }, guardar: RESULTADO });
  const c = ctx();
  const r1 = await recibirArchivoWa({ type: "document", media: MEDIA, text: null }, c);
  // Descarga del puente con Bearer + firma HMAC (cuerpo vacío en GET).
  const desc = llamadas.find((l) => l.url.includes("/media/ABCDEF123456"));
  assert.ok(desc, "descarga el adjunto del puente por media_id");
  assert.equal(desc.headers.Authorization, "Bearer tok-puente");
  const ts = desc.headers["X-WACRM-Timestamp"];
  assert.equal(desc.headers["X-WACRM-Signature"], `sha256=${createHmac("sha256", "firma-puente").update(`${ts}.`).digest("hex")}`);
  const insp = llamadas.find((l) => l.accion === "inspeccionar");
  assert.equal(insp.headers.Authorization, "Bearer token-de-servicio-de-prueba");
  assert.equal(insp.campos.account_id, "2");
  assert.equal(insp.campos.numero, "56911111111");
  assert.ok(insp.archivo && insp.archivo.size > 0, "manda los bytes a inspeccionar");
  assert.match(r1, /Aún no está guardado/);
  assert.match(r1, /¿A qué licitación/);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 0, "no guarda antes de confirmar");

  const r2 = await continuarDocumentoWa("2", c);
  assert.match(r2, /requisito de 9991-12-LE26/);
  assert.match(r2, /1\) Garantía de seriedad/);
  assert.match(r2, /0\) Ninguno/);
  const r3 = await continuarDocumentoWa("1 vence 01-12-2026", c);
  assert.match(r3, /Voy a guardar «boleta\.pdf»/);
  assert.match(r3, /Garantía de seriedad/);
  assert.match(r3, /2026-12-01/);
  assert.match(r3, /¿Confirmas\?/);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 0, "pedir confirmación no guarda");

  const r4 = await continuarDocumentoWa("sí", c);
  const g = llamadas.filter((l) => l.accion === "guardar");
  assert.equal(g.length, 1);
  assert.equal(g[0].campos.codigo, "9991-12-LE26");
  assert.equal(g[0].campos.item_id, "101");
  assert.equal(g[0].campos.vence, "2026-12-01");
  assert.equal(g[0].campos.media_id, "ABCDEF123456");
  assert.match(r4, /Guardé «boleta\.pdf» en la carpeta de 9991-12-LE26 para «Garantía de seriedad de la oferta»/);
  assert.match(r4, /Validación: Vencido — Vence el 2026-12-01/);
  assert.match(r4, /sigue pendiente/);
  assert.equal(pendienteDe(c), null, "sin pendiente tras guardar");
  assert.equal(await continuarDocumentoWa("hola", c), null, "sin pendiente, el texto sigue al agente normal");
});

test("la carpeta mencionada en el caption (o única) salta la pregunta de licitación", async () => {
  instalarMock({ inspeccionar: { archivo: { nombre: "presupuesto.xlsx", avisos: [] }, carpetas: CARPETAS, sugerida: "9991-12-LE26" } });
  const r = await recibirArchivoWa({ type: "document", media: { ...MEDIA, file_name: "presupuesto.xlsx" }, text: "para la 9991-12-LE26" }, ctx());
  assert.match(r, /requisito de 9991-12-LE26/);
});

test("archivo peligroso: Licitapp lo rechaza al inspeccionar → se responde el motivo y no queda pendiente", async () => {
  const llamadas = instalarMock({ inspeccionar: { error: { codigo: "archivo_rechazado", mensaje: "Archivo rechazado: el PDF contiene JavaScript." } } });
  const r = await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  assert.match(r, /JavaScript/);
  assert.match(r, /No quedó guardado/);
  assert.equal(pendienteDe(ctx()), null);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 0);
});

test("sin consentimiento vigente: lo dice y no guarda", async () => {
  instalarMock({ inspeccionar: { status: 403, error: { codigo: "sin_consentimiento", mensaje: "Este número no tiene el consentimiento de WhatsApp vigente." } } });
  const r = await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  assert.match(r, /consentimiento/);
  assert.match(r, /No guardé/);
});

test("sin carpetas abiertas: lo dice y no queda pendiente", async () => {
  instalarMock({ inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: [], sugerida: null } });
  const r = await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  assert.match(r, /no tienes carpetas de oferta abiertas/);
  assert.equal(pendienteDe(ctx()), null);
});

test("cancelar descarta el archivo sin guardar", async () => {
  const llamadas = instalarMock({ inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" } });
  await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  const r = await continuarDocumentoWa("cancelar", ctx());
  assert.match(r, /descarté/);
  assert.equal(pendienteDe(ctx()), null);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 0);
});

test("respuesta que no se entiende: repite las opciones sin guardar; un 'no' en la confirmación cancela", async () => {
  const llamadas = instalarMock({ inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" } });
  await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  assert.match(await continuarDocumentoWa("el de la garantía", ctx()), /No entendí el requisito/);
  await continuarDocumentoWa("1", ctx());
  assert.match(await continuarDocumentoWa("quizás", ctx()), /Tengo pendiente/);
  assert.match(await continuarDocumentoWa("no", ctx()), /descarté/);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 0);
});

test("error del servidor al guardar: NO lo da por guardado y permite reintentar con 'sí'", async () => {
  let intentos = 0;
  const llamadas = instalarMock({
    inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" },
    guardar: () => (++intentos === 1 ? { status: 500, error: { codigo: "error_interno", mensaje: "Error interno" } } : RESULTADO),
  });
  await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  await continuarDocumentoWa("1", ctx());
  const r1 = await continuarDocumentoWa("si", ctx());
  assert.match(r1, /No quedó guardado/);
  assert.ok(pendienteDe(ctx()), "queda pendiente para reintentar");
  const r2 = await continuarDocumentoWa("sí", ctx());
  assert.match(r2, /Guardé/);
  assert.equal(llamadas.filter((l) => l.accion === "guardar").length, 2);
});

test("rechazo al guardar (4xx, p. ej. emisión futura): responde el motivo y no queda pendiente", async () => {
  instalarMock({
    inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" },
    guardar: { status: 400, error: { codigo: "archivo_rechazado", mensaje: "El vencimiento no puede ser anterior a la emisión." } },
  });
  await recibirArchivoWa({ type: "document", media: MEDIA }, ctx());
  await continuarDocumentoWa("1", ctx());
  const r = await continuarDocumentoWa("sí", ctx());
  assert.match(r, /No guardé «boleta\.pdf»: El vencimiento/);
  assert.equal(pendienteDe(ctx()), null);
});

test("aislamiento: el pendiente es por cuenta y número", async () => {
  instalarMock({ inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" } });
  await recibirArchivoWa({ type: "document", media: MEDIA }, ctx(admin, "56911111111"));
  assert.ok(pendienteDe(ctx(admin, "56911111111")));
  assert.equal(pendienteDe(ctx(admin, "56922222222")), null);
  assert.equal(pendienteDe({ ...ctx(admin, "56911111111"), accountId: 3 }), null);
});

test("textoResultado: válido con requisito listo y presupuesto incoherente", () => {
  const t = textoResultado({ ...RESULTADO, validacion: { estado: "valido", estado_nombre: "Válido", motivos: [] }, requisito_marcado: true,
    presupuesto: { estado: "incoherente", estado_nombre: "Incoherente", bloquean: ["Partida 2.4 «Relleno» se mide en m3, pero su precio unitario sale de APU!F25 (por kg)."] } });
  assert.match(t, /Validación: Válido\./);
  assert.match(t, /quedó listo/);
  assert.match(t, /Presupuesto: incoherente — Partida 2\.4/);
});

// ------------------------------------------------------------------ webhook de punta a punta (puerto efímero)

let server;
let base;
before(async () => {
  await new Promise((r) => { server = app.listen(0, "127.0.0.1", r); });
  base = `http://127.0.0.1:${server.address().port}`;
});
after(() => server?.close());

async function webhook(data) {
  const raw = JSON.stringify({ event_type: "message.received", session_id: process.env.QR_SESSION_ID, data: { from: "+56900000101", message_id: "m" + Math.random(), ...data } });
  const ts = Math.floor(Date.now() / 1000).toString();
  const firma = createHmac("sha256", process.env.WA_WEBHOOK_SECRET).update(`${ts}.${raw}`).digest("hex");
  const res = await realFetch(`${base}/wa/webhook`, { method: "POST", headers: { "Content-Type": "application/json", "X-WACRM-Timestamp": ts, "X-WACRM-Signature": `sha256=${firma}`, "X-WACRM-Event-Id": "ev" + Math.random() }, body: raw });
  return res.json();
}

test("webhook: un documento de una cuenta ofertante sin intake entra al flujo de la carpeta y el siguiente texto lo atiende el flujo (no el LLM)", async () => {
  const llamadas = instalarMock({ base, inspeccionar: { archivo: { nombre: "boleta.pdf" }, carpetas: CARPETAS, sugerida: "9991-12-LE26" }, guardar: RESULTADO });
  const r1 = await webhook({ type: "document", text: null, media: MEDIA });
  assert.equal(r1.ok, true);
  assert.match(r1.reply, /requisito de 9991-12-LE26/);
  const r2 = await webhook({ type: "text", text: "1" });
  assert.match(r2.reply, /¿Confirmas\?/);
  assert.equal(r2.documento_pendiente, true);
  const r3 = await webhook({ type: "text", text: "sí" });
  assert.match(r3.reply, /Guardé «boleta\.pdf»/);
  assert.equal(llamadas.filter((l) => l.url.includes("oportunidades")).length, 0, "el flujo no pasó por el agente de oportunidades");
});

test("webhook: documento demasiado grande (media null del puente) responde el motivo", async () => {
  instalarMock({ base });
  const r = await webhook({ type: "document", text: null, media: null });
  assert.match(r.reply, /No pude recibir el archivo/);
});
