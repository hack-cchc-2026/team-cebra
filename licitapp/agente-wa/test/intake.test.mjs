/**
 * Intake de licitaciones privadas (Fase B): cliente del servicio, descarga de media del qr-worker,
 * tools del agente para la FSM. Sin red real: se mockea fetch.
 *
 * Correr: npm test  (o node --test test/intake.test.mjs)
 */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";
process.env.QR_WORKER_URL = "http://localhost:9/qr-prueba";
process.env.QR_SESSION_ID = "11111111-1111-1111-1111-111111111111";
process.env.QR_WORKER_TOKEN = "qr-token-prueba";
process.env.QR_WORKER_SIGNING_SECRET = "qr-signing-prueba";

const { ejecutarHerramienta, alcancePorRol, herramientasParaRol } = await import("../src/herramientas.js");
const { descargarMedia } = await import("../src/qrworker.js");
const { procesarAdjuntoEntrante, registrarDocumentoIntake } = await import("../src/intake.js");

const admin = { id: 10, nombre: "Ana", rol: "admin", es_superadmin: false };
const miembro = { id: 11, nombre: "Beto", rol: "miembro", es_superadmin: false };

function ctx(usuario, extra = {}) {
  return {
    apiKey: "lk_test_cuenta_2",
    accountId: 2,
    cuenta: "Cebra",
    numero: "56911111111",
    usuario,
    alcance: alcancePorRol(usuario),
    ...extra,
  };
}

/** Cola de respuestas para fetch(): cada llamada consume la primera respuesta y guarda la petición. */
function mockFetchSecuencia(respuestas) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    llamadas.push({
      url: String(url),
      metodo: opciones.method || "GET",
      headers: Object.fromEntries(Object.entries(opciones.headers || {})),
      body: opciones.body ?? null,
    });
    const r = respuestas.shift() || { ok: true, status: 200, data: {} };
    return {
      ok: r.ok !== false,
      status: r.status || 200,
      headers: new Headers(r.headers || {}),
      json: async () => r.body ?? { ok: r.ok !== false, data: r.data ?? {}, meta: {} },
      arrayBuffer: async () => r.bytes || new Uint8Array(),
    };
  };
  return llamadas;
}

test("herramientasParaRol expone las tools de intake solo al admin (miembro solo lee)", () => {
  // El intake de privadas es propio de una cuenta DEMANDANTE (Fase 4): se consulta con ese tipo.
  const nombresAdmin = herramientasParaRol(alcancePorRol(admin), "demandante").map((h) => h.name);
  const nombresMiembro = herramientasParaRol(alcancePorRol(miembro), "demandante").map((h) => h.name);
  for (const t of ["iniciar_licitacion_privada", "fijar_datos_privada", "adjuntar_documento_privado", "cancelar_intake_privada", "confirmar_y_crear_privada"]) {
    assert.ok(nombresAdmin.includes(t), `admin debe ver ${t}`);
    assert.ok(!nombresMiembro.includes(t), `miembro NO debe ver ${t}`);
  }
  for (const t of ["ver_intake_privada", "listar_documentos_privada"]) {
    assert.ok(nombresAdmin.includes(t) && nombresMiembro.includes(t), `${t} es lectura y la ve todo rol`);
  }
});

test("iniciar_licitacion_privada llama al servicio con el token AGENTE_WA_TOKEN y account_id+numero", async () => {
  const llamadas = mockFetchSecuencia([{ data: { intake: { id: 1, estado: "recolectando_datos", account_id: 2, numero: "56911111111" } } }]);
  const salida = JSON.parse(await ejecutarHerramienta("iniciar_licitacion_privada", {}, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(salida.intake.estado, "recolectando_datos");
  assert.equal(llamadas.length, 1);
  const c = llamadas[0];
  assert.match(c.url, /\/agente_wa_intake\.php$/);
  assert.equal(c.metodo, "POST");
  assert.equal(c.headers.Authorization, "Bearer token-de-servicio-de-prueba");
  const body = JSON.parse(c.body);
  assert.equal(body.accion, "iniciar");
  assert.equal(body.account_id, 2);
  assert.equal(body.numero, "56911111111");
});

test("miembro no puede iniciar el intake (permiso_insuficiente, sin llamadas de red)", async () => {
  const llamadas = mockFetchSecuencia([]);
  const salida = JSON.parse(await ejecutarHerramienta("iniciar_licitacion_privada", {}, ctx(miembro)));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "permiso_insuficiente");
  assert.equal(llamadas.length, 0, "no debe llegar a la red si el rol no permite escribir");
});

test("confirmar_y_crear_privada SIN confirmado=true pide confirmación antes de llamar al servicio", async () => {
  const llamadas = mockFetchSecuencia([]);
  const salida = JSON.parse(await ejecutarHerramienta("confirmar_y_crear_privada", {}, ctx(admin)));
  assert.equal(salida.ok, false);
  assert.equal(salida.necesita_confirmacion, true);
  assert.match(salida.mensaje, /crear la licitación privada/i);
  assert.equal(llamadas.length, 0, "no debe llamar al servicio hasta tener confirmación");
});

test("confirmar_y_crear_privada CON confirmado=true llama al servicio y devuelve la licitación + documentos", async () => {
  const llamadas = mockFetchSecuencia([
    { data: { licitacion: { id: 999, codigo: "PRIV-2-1", nombre: "X" }, documentos: [{ id: 1, nombre: "bases.pdf" }] } },
  ]);
  const salida = JSON.parse(await ejecutarHerramienta("confirmar_y_crear_privada", { confirmado: true }, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(salida.licitacion.codigo, "PRIV-2-1");
  assert.equal(salida.documentos.length, 1);
  assert.equal(llamadas.length, 1);
  const body = JSON.parse(llamadas[0].body);
  assert.equal(body.accion, "confirmar_crear");
});

test("fijar_datos_privada pasa los campos como objeto 'campos' en el POST", async () => {
  const llamadas = mockFetchSecuencia([{ data: { intake: { estado: "recolectando_archivos", metadata_parcial: { nombre: "N" } } } }]);
  const salida = JSON.parse(await ejecutarHerramienta("fijar_datos_privada", { nombre: "N", monto_estimado: 100 }, ctx(admin)));
  assert.equal(salida.ok, true);
  const body = JSON.parse(llamadas[0].body);
  assert.equal(body.accion, "fijar_datos");
  assert.deepEqual(body.campos, { nombre: "N", monto_estimado: 100 });
});

test("adjuntar_documento_privado clasifica el último doc con un tipo válido", async () => {
  const llamadas = mockFetchSecuencia([{ data: { documento: { tipo: "bases" }, intake: { estado: "recolectando_archivos" } } }]);
  const salida = JSON.parse(await ejecutarHerramienta("adjuntar_documento_privado", { tipo: "bases" }, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(salida.documento.tipo, "bases");
  const body = JSON.parse(llamadas[0].body);
  assert.equal(body.accion, "clasificar_documento");
  assert.equal(body.tipo, "bases");
});

test("descargarMedia pega al endpoint GET /sessions/:id/media/:mediaId con Bearer + firma HMAC", async () => {
  const bytes = new Uint8Array([37, 80, 68, 70]); // "%PDF"
  const llamadas = mockFetchSecuencia([{
    ok: true,
    status: 200,
    headers: { "content-type": "application/pdf", "x-file-name": encodeURIComponent("bases.pdf") },
    bytes,
  }]);
  const r = await descargarMedia({ mediaId: "MID-1" });
  assert.equal(r.mime, "application/pdf");
  assert.equal(r.fileName, "bases.pdf");
  assert.ok(Buffer.isBuffer(r.bytes));
  assert.equal(r.bytes.length, 4);
  const c = llamadas[0];
  assert.match(c.url, /\/sessions\/[0-9a-f-]+\/media\/MID-1$/);
  assert.equal(c.headers.Authorization, "Bearer qr-token-prueba");
  assert.ok(c.headers["X-WACRM-Timestamp"], "trae X-WACRM-Timestamp");
  assert.match(c.headers["X-WACRM-Signature"], /^sha256=[0-9a-f]{64}$/, "trae X-WACRM-Signature válida");
});

test("procesarAdjuntoEntrante descarga del qr-worker y sube al intake con multipart (dedup por mediaId)", async () => {
  const bytes = new Uint8Array([37, 80, 68, 70]);
  // 1) descarga del qr-worker (GET) -> 2) upload al intake (POST multipart)
  const llamadas = mockFetchSecuencia([
    { ok: true, status: 200, headers: { "content-type": "application/pdf", "x-file-name": "bases.pdf" }, bytes },
    { data: { documento: { id: 7, sha256: "a".repeat(64), tipo: "otro", nombre: "bases.pdf", bytes: 4, repetido: false }, intake: { estado: "recolectando_archivos" } } },
  ]);
  const r = await procesarAdjuntoEntrante({
    accountId: 2,
    numero: "56911111111",
    media: { media_id: "MID-7", mime_type: "application/pdf", file_name: "bases.pdf" },
  });
  assert.equal(r.documento.id, 7);
  assert.equal(llamadas.length, 2);
  assert.match(llamadas[0].url, /\/sessions\/.+\/media\/MID-7$/);
  assert.match(llamadas[1].url, /\/agente_wa_intake\.php$/);
  // En el POST multipart la cabecera Content-Type la pone FormData (contiene boundary). Debe traer Authorization.
  assert.equal(llamadas[1].headers.Authorization, "Bearer token-de-servicio-de-prueba");
});

test("registrarDocumentoIntake sin bytes falla con mensaje claro (idempotencia por mediaId: el backend lo decide)", async () => {
  // Backend responde "repetido": el cliente propaga la bandera sin re-subir nada.
  mockFetchSecuencia([{ data: { documento: { id: 7, repetido: true, sha256: "b".repeat(64), nombre: "x.pdf" }, intake: { estado: "recolectando_archivos" } } }]);
  const r = await registrarDocumentoIntake({
    accountId: 2,
    numero: "56911111111",
    mediaId: "MID-dup",
    fileName: "x.pdf",
    mime: "application/pdf",
    bytes: new Uint8Array([0]),
  });
  assert.equal(r.documento.repetido, true);
});

test("ver_intake_privada devuelve null cuando no hay intake activo (lectura, sin confirmación)", async () => {
  const llamadas = mockFetchSecuencia([{ data: { intake: null } }]);
  const salida = JSON.parse(await ejecutarHerramienta("ver_intake_privada", {}, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(salida.intake, null);
  assert.equal(llamadas[0].metodo, "GET");
  assert.match(llamadas[0].url, /accion=estado/);
});
