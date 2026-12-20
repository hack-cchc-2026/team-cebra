/**
 * Mercado privado por WhatsApp (Fase 4): enrutado de herramientas por TIPO de cuenta y ruteo de las tools nuevas al
 * servicio agente_wa_mercado.php. Sin red real: se mockea global.fetch. El aislamiento duro lo cubre el test PHP
 * del endpoint; aquí verificamos que el agente muestre/ejecute solo lo de su tipo y llame al endpoint correcto.
 *
 * Correr: npm test
 */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";

const { ejecutarHerramienta, herramientasParaRol, alcancePorRol } = await import("../src/herramientas.js");

const admin = { id: 10, nombre: "Ana", rol: "admin", es_superadmin: false };
const miembro = { id: 11, nombre: "Beto", rol: "miembro", es_superadmin: false };

function ctx(usuario, tipo, extra = {}) {
  return { apiKey: "lk_test_cuenta_2", accountId: 2, cuenta: "Empresa", numero: "56911111111", usuario, tipo, alcance: alcancePorRol(usuario), ...extra };
}
function mockFetch(data = {}) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    llamadas.push({ url: String(url), metodo: opciones.method || "GET", body: opciones.body ? JSON.parse(opciones.body) : null });
    return { ok: true, status: 200, json: async () => ({ ok: true, data, meta: {} }) };
  };
  return llamadas;
}

test("herramientasParaRol por tipo: el DEMANDANTE ve publicar/invitar/adjudicar e intake, no las de ofertante", () => {
  const n = herramientasParaRol(alcancePorRol(admin), "demandante").map((h) => h.name);
  for (const t of ["listar_mis_privadas", "publicar_privada", "invitar_ofertante", "ver_ofertas_recibidas", "adjudicar_privada", "iniciar_licitacion_privada"]) {
    assert.ok(n.includes(t), `demandante admin debe ver ${t}`);
  }
  for (const t of ["ofertar_en_privada", "ver_mis_invitaciones", "ver_invitacion_privada"]) {
    assert.ok(!n.includes(t), `demandante NO debe ver ${t}`);
  }
});

test("herramientasParaRol por tipo: el OFERTANTE ve sus invitaciones y ofertar, no las de demandante ni intake", () => {
  const n = herramientasParaRol(alcancePorRol(admin), "ofertante").map((h) => h.name);
  for (const t of ["ver_mis_invitaciones", "ver_invitacion_privada", "ofertar_en_privada"]) {
    assert.ok(n.includes(t), `ofertante admin debe ver ${t}`);
  }
  for (const t of ["publicar_privada", "invitar_ofertante", "adjudicar_privada", "iniciar_licitacion_privada", "confirmar_y_crear_privada"]) {
    assert.ok(!n.includes(t), `ofertante NO debe ver ${t}`);
  }
  // Las herramientas comunes de lectura siguen disponibles para ambos tipos.
  assert.ok(n.includes("ver_ficha_licitacion"));
});

test("un miembro demandante NO ve las tools de acción del mercado (solo lectura)", () => {
  const n = herramientasParaRol(alcancePorRol(miembro), "demandante").map((h) => h.name);
  assert.ok(n.includes("listar_mis_privadas") && n.includes("ver_ofertas_recibidas"), "las de lectura sí");
  assert.ok(!n.includes("publicar_privada") && !n.includes("adjudicar_privada"), "las de acción no");
});

test("guardarraíl por tipo: un demandante que fuerza ofertar_en_privada recibe tipo_incorrecto y NO llama a la API", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("ofertar_en_privada", { licitacion_id: 1, monto_oferta: 100, confirmado: true }, ctx(admin, "demandante")));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "tipo_incorrecto");
  assert.equal(llamadas.length, 0);
});

test("guardarraíl por tipo: un ofertante que fuerza publicar_privada recibe tipo_incorrecto y NO llama a la API", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("publicar_privada", { licitacion_id: 1, confirmado: true }, ctx(admin, "ofertante")));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "tipo_incorrecto");
  assert.equal(llamadas.length, 0);
});

test("publicar_privada SIN confirmar pide confirmación y NO llama a la API", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("publicar_privada", { licitacion_id: 7 }, ctx(admin, "demandante")));
  assert.equal(salida.ok, false);
  assert.equal(salida.necesita_confirmacion, true);
  assert.equal(llamadas.length, 0);
});

test("publicar_privada CON confirmado llama a agente_wa_mercado.php accion=publicar", async () => {
  const llamadas = mockFetch({ licitacion: { id: 7, estado_publicacion: "publicada" } });
  const salida = JSON.parse(await ejecutarHerramienta("publicar_privada", { licitacion_id: 7, confirmado: true }, ctx(admin, "demandante")));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /agente_wa_mercado\.php/);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.accion, "publicar");
  assert.equal(llamadas[0].body.licitacion_id, 7);
  assert.equal(llamadas[0].body.account_id, 2);
  assert.equal(llamadas[0].body.numero, "56911111111");
});

test("un miembro demandante que fuerza publicar_privada recibe permiso_insuficiente y NO llama a la API", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("publicar_privada", { licitacion_id: 7, confirmado: true }, ctx(miembro, "demandante")));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "permiso_insuficiente");
  assert.equal(llamadas.length, 0);
});

test("listar_mis_privadas (lectura) llama al servicio por GET accion=mis_privadas", async () => {
  const llamadas = mockFetch({ privadas: [] });
  const salida = JSON.parse(await ejecutarHerramienta("listar_mis_privadas", {}, ctx(miembro, "demandante")));
  assert.equal(salida.ok, true);
  assert.equal(llamadas[0].metodo, "GET");
  assert.match(llamadas[0].url, /accion=mis_privadas/);
  assert.match(llamadas[0].url, /account_id=2/);
});

test("ver_mis_invitaciones (ofertante) llama al servicio por GET accion=mis_invitaciones", async () => {
  const llamadas = mockFetch({ invitaciones: [] });
  const salida = JSON.parse(await ejecutarHerramienta("ver_mis_invitaciones", {}, ctx(miembro, "ofertante")));
  assert.equal(salida.ok, true);
  assert.match(llamadas[0].url, /accion=mis_invitaciones/);
});

test("ofertar_en_privada CON confirmado llama accion=ofertar con monto y resumen", async () => {
  const llamadas = mockFetch({ oferta: { monto_oferta: 5000000 } });
  const salida = JSON.parse(await ejecutarHerramienta("ofertar_en_privada", { licitacion_id: 3, monto_oferta: 5000000, resumen: "hola", confirmado: true }, ctx(admin, "ofertante")));
  assert.equal(salida.ok, true);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.accion, "ofertar");
  assert.equal(llamadas[0].body.licitacion_id, 3);
  assert.equal(llamadas[0].body.monto_oferta, 5000000);
  assert.equal(llamadas[0].body.resumen, "hola");
});
