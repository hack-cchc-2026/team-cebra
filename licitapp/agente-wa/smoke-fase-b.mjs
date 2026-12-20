/**
 * Smoke end-to-end de Fase B (licitaciones privadas por WhatsApp), SIN teléfono real y SIN LLM.
 *
 * Qué prueba (todo in-process, contra el backend PHP real):
 *   1) iniciar_licitacion_privada  -> crea el intake.
 *   2) fijar_datos_privada         -> guarda nombre y organismo (avanza a recolectando_archivos).
 *   3) procesarAdjuntoEntrante     -> descarga bytes del qr-worker (STUB) y los sube al intake.
 *   4) adjuntar_documento_privado  -> clasifica el último doc como "bases".
 *   5) confirmar_y_crear_privada   -> crea la privada real y materializa los docs.
 *
 * Variables (las carga smoke-fase-b.sh):
 *   LICITAPP_API_BASE     URL pública del backend PHP (Apache sirviendo /licitapp/public).
 *   AGENTE_WA_TOKEN       token de servicio (igual que en licitapp/.env).
 *   SMOKE_ACCOUNT_ID      cuenta de prueba.
 *   SMOKE_NUMERO          número en E.164 de un admin de esa cuenta con whatsapp_activo=1.
 *   QR_SESSION_ID         (requerido por descargarMedia aunque la red se stubbea).
 *
 * El qr-worker se STUBBEA: el script sobreescribe global.fetch SOLO para URLs que empiezan por el prefijo
 * de /sessions/.../media; el resto (API v1 del backend) va al PHP real.
 */
import assert from "node:assert/strict";

const BASE = process.env.LICITAPP_API_BASE;
const TOKEN = process.env.AGENTE_WA_TOKEN;
const ACCOUNT_ID = Number(process.env.SMOKE_ACCOUNT_ID || 0);
const NUMERO = process.env.SMOKE_NUMERO;
const SESSION_ID = process.env.QR_SESSION_ID || "11111111-1111-1111-1111-111111111111";

assert.ok(BASE, "Falta LICITAPP_API_BASE");
assert.ok(TOKEN, "Falta AGENTE_WA_TOKEN");
assert.ok(ACCOUNT_ID, "Falta SMOKE_ACCOUNT_ID (admin con whatsapp activo)");
assert.ok(NUMERO, "Falta SMOKE_NUMERO");

process.env.QR_WORKER_URL = process.env.QR_WORKER_URL || "http://localhost:9/qr-stub";
process.env.QR_SESSION_ID = SESSION_ID;
process.env.QR_WORKER_TOKEN = process.env.QR_WORKER_TOKEN || "qr-token-stub";
process.env.QR_WORKER_SIGNING_SECRET = process.env.QR_WORKER_SIGNING_SECRET || "qr-signing-stub";
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";
process.env.LICITAPP_API_KEYS = process.env.LICITAPP_API_KEYS || "{}";

// Stub del qr-worker: solo intercepta /sessions/.../media/..., el resto pasa a la red real.
const fetchReal = globalThis.fetch;
const CONTENIDO_PDF = Buffer.from("%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\n%%EOF", "utf8");
globalThis.fetch = async (input, init = {}) => {
  const url = String(input);
  if (/\/sessions\/[0-9a-f-]+\/media\//i.test(url)) {
    return new Response(CONTENIDO_PDF, {
      status: 200,
      headers: { "content-type": "application/pdf", "x-file-name": encodeURIComponent("smoke-bases.pdf") },
    });
  }
  return fetchReal(input, init);
};

const { ejecutarHerramienta, alcancePorRol } = await import("./src/herramientas.js");
const { procesarAdjuntoEntrante } = await import("./src/intake.js");

const usuarioAdmin = { id: 0, nombre: "Smoke Admin", rol: "admin", es_superadmin: false };
const ctx = {
  accountId: ACCOUNT_ID,
  cuenta: "Smoke",
  apiKey: null,
  numero: NUMERO,
  usuario: usuarioAdmin,
  alcance: alcancePorRol(usuarioAdmin),
  config: {},
  historial: [],
};

let fallos = 0;
function ok(cond, desc, extra = "") {
  console.log(`${cond ? "  ✓" : "  ✗"} ${desc}${extra ? ` — ${extra}` : ""}`);
  if (!cond) fallos++;
}

console.log(`\n== Smoke Fase B — licitaciones privadas por WhatsApp (cuenta ${ACCOUNT_ID}, número ${NUMERO}) ==\n`);

// Limpieza previa: cancela cualquier intake vivo del número.
await ejecutarHerramienta("cancelar_intake_privada", {}, ctx).catch(() => {});

console.log("1) iniciar_licitacion_privada");
const r1 = JSON.parse(await ejecutarHerramienta("iniciar_licitacion_privada", {}, ctx));
ok(r1.ok && r1.intake.estado === "recolectando_datos", "abre intake en recolectando_datos", `estado=${r1.intake?.estado}`);

console.log("2) fijar_datos_privada");
const nombre = `Smoke privada ${new Date().toISOString().slice(0, 16)}`;
const r2 = JSON.parse(await ejecutarHerramienta("fijar_datos_privada", {
  nombre,
  organismo_nombre: "Cliente Smoke",
  monto_estimado: 1500000,
  moneda: "CLP",
}, ctx));
ok(r2.ok && r2.intake.estado === "recolectando_archivos" && r2.intake.metadata_parcial.nombre === nombre,
  "guarda datos y avanza a recolectando_archivos");

console.log("3) procesarAdjuntoEntrante (stub qr-worker)");
const r3 = await procesarAdjuntoEntrante({
  accountId: ACCOUNT_ID,
  numero: NUMERO,
  media: { media_id: `SMOKE-${Date.now()}`, mime_type: "application/pdf", file_name: "smoke-bases.pdf" },
});
ok(r3?.documento?.sha256 && r3.documento.bytes > 0, "descargó del stub y subió al intake",
  `sha256=${r3?.documento?.sha256?.slice(0, 8)}… bytes=${r3?.documento?.bytes}`);

console.log("4) adjuntar_documento_privado tipo=bases");
const r4 = JSON.parse(await ejecutarHerramienta("adjuntar_documento_privado", { tipo: "bases" }, ctx));
ok(r4.ok && r4.documento.tipo === "bases", "clasificó el último documento como bases");

console.log("5) confirmar_y_crear_privada (pide confirmación primero)");
const previa = JSON.parse(await ejecutarHerramienta("confirmar_y_crear_privada", {}, ctx));
ok(previa.necesita_confirmacion === true, "pide confirmación antes de escribir");

const r5 = JSON.parse(await ejecutarHerramienta("confirmar_y_crear_privada", { confirmado: true }, ctx));
ok(r5.ok && r5.licitacion?.codigo && /^PRIV-\d+-\d+$/.test(r5.licitacion.codigo),
  "creó la licitación privada", `codigo=${r5?.licitacion?.codigo}`);
ok(Array.isArray(r5.documentos) && r5.documentos.length >= 1 && r5.documentos[0].tipo === "bases" && r5.documentos[0].origen === "whatsapp",
  "materializó el documento como fila de licitacion_documentos con origen=whatsapp");

console.log(`\n${fallos === 0 ? "OK" : `FALLARON ${fallos}`}: smoke Fase B\n`);
process.exit(fallos ? 1 : 0);
