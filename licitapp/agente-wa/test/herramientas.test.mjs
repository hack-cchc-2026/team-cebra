/**
 * Tests deterministas del set de herramientas (sin red ni LLM): permisos por rol, confirmación de acciones,
 * ruteo de cada tool al endpoint correcto y alertas. Se mockea global.fetch para capturar las llamadas.
 *
 * Correr: npm test  (o node --test test/)
 */
import { test } from "node:test";
import assert from "node:assert/strict";

// El entorno debe fijarse ANTES de importar los módulos (config.js lee env al evaluarse).
process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.LICITAPP_API_KEYS = JSON.stringify({ 2: "lk_test_cuenta_2" });
process.env.LLM_PROVIDER = "";
process.env.SEND_MODE = "dry";
process.env.ALERTA_POLLER_MINUTOS = "0";

const { ejecutarHerramienta, herramientasParaRol, alcancePorRol } = await import("../src/herramientas.js");

const admin = { id: 10, nombre: "Ana", rol: "admin", es_superadmin: false };
const miembro = { id: 11, nombre: "Beto", rol: "miembro", es_superadmin: false };

function ctx(usuario) {
  return {
    apiKey: "lk_test_cuenta_2",
    accountId: 2,
    cuenta: "Cebra",
    numero: "56911111111",
    usuario,
    alcance: alcancePorRol(usuario),
  };
}

/** Instala un mock de fetch que registra las llamadas y devuelve una respuesta {ok,data}. */
function mockFetch(data = {}) {
  const llamadas = [];
  global.fetch = async (url, opciones = {}) => {
    llamadas.push({ url: String(url), metodo: opciones.method || "GET", body: opciones.body ? JSON.parse(opciones.body) : null });
    return { ok: true, status: 200, json: async () => ({ ok: true, data, meta: {} }) };
  };
  return llamadas;
}

test("ver_ficha_licitacion llama a licitacion.php con el código y la api key de la cuenta", async () => {
  const llamadas = mockFetch({ codigo_externo: "1234-56-LE26", nombre: "Campaña" });
  const salida = JSON.parse(await ejecutarHerramienta("ver_ficha_licitacion", { codigo: "1234-56-LE26" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /licitacion\.php/);
  assert.match(llamadas[0].url, /codigo=1234-56-LE26/);
  assert.equal(llamadas[0].metodo, "GET");
});

test("mover_estado SIN confirmar NO escribe: pide confirmación", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("mover_estado", { codigo: "1234-56-LE26", estado: "interesa" }, ctx(admin)));
  assert.equal(salida.ok, false);
  assert.equal(salida.necesita_confirmacion, true);
  assert.match(salida.mensaje, /interesa/);
  assert.equal(llamadas.length, 0, "no debe llamar a la API sin confirmación");
});

test("mover_estado CON confirmado=true (admin) llama a estado_licitacion.php por POST", async () => {
  const llamadas = mockFetch({ codigo: "1234-56-LE26", estado: "interesa" });
  const salida = JSON.parse(await ejecutarHerramienta("mover_estado", { codigo: "1234-56-LE26", estado: "interesa", confirmado: true }, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /estado_licitacion\.php/);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.codigo, "1234-56-LE26");
  assert.equal(llamadas[0].body.estado, "interesa");
  assert.equal(llamadas[0].body.confirmado, true);
});

test("mover_estado como MIEMBRO se niega por permisos y NO escribe", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("mover_estado", { codigo: "1234-56-LE26", estado: "interesa", confirmado: true }, ctx(miembro)));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "permiso_insuficiente");
  assert.equal(llamadas.length, 0, "un miembro no debe tocar la API de escritura");
});

test("crear_alerta usa el servicio de alertas (token de servicio) por POST accion=crear", async () => {
  const llamadas = mockFetch({ alerta: { id: 1, codigo: "1234-56-LE26", tipo: "estado" }, licitacion: { codigo: "1234-56-LE26", nombre: "Campaña" } });
  const salida = JSON.parse(await ejecutarHerramienta("crear_alerta", { codigo: "1234-56-LE26", tipo: "estado" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /agente_wa_alertas\.php/);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.accion, "crear");
  assert.equal(llamadas[0].body.codigo, "1234-56-LE26");
  assert.equal(llamadas[0].body.tipo, "estado");
  assert.equal(llamadas[0].body.numero, "56911111111");
});

test("herramientasParaRol: el miembro NO ve herramientas de acción; el admin sí", () => {
  const nombresMiembro = herramientasParaRol(alcancePorRol(miembro)).map((h) => h.name);
  const nombresAdmin = herramientasParaRol(alcancePorRol(admin)).map((h) => h.name);
  assert.ok(!nombresMiembro.includes("mover_estado"), "miembro no debe ver mover_estado");
  assert.ok(!nombresMiembro.includes("registrar_nota"), "miembro no debe ver registrar_nota");
  assert.ok(nombresMiembro.includes("ver_ficha_licitacion"), "miembro sí ve las de lectura");
  assert.ok(nombresMiembro.includes("crear_alerta"), "miembro sí puede crear alertas");
  assert.ok(nombresAdmin.includes("mover_estado"), "admin ve mover_estado");
  assert.ok(nombresAdmin.includes("crear_o_editar_tarea") && nombresAdmin.includes("registrar_nota"));
});

test("ver_propuestas llama a propuestas.php por GET con contenido=1", async () => {
  const llamadas = mockFetch({ propuestas: [] });
  const salida = JSON.parse(await ejecutarHerramienta("ver_propuestas", { codigo: "1234-56-LE26" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /propuestas\.php/);
  assert.match(llamadas[0].url, /codigo=1234-56-LE26/);
  assert.match(llamadas[0].url, /contenido=1/);
  assert.equal(llamadas[0].metodo, "GET");
});

test("auditar_inadmisibilidad llama a auditoria.php por GET con el código (solo lectura)", async () => {
  const llamadas = mockFetch({ estado: "no_admisible", bloqueos: 1, causales: [] });
  const salida = JSON.parse(await ejecutarHerramienta("auditar_inadmisibilidad", { codigo: "1234-56-LE26" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /auditoria\.php/);
  assert.match(llamadas[0].url, /codigo=1234-56-LE26/);
  assert.equal(llamadas[0].metodo, "GET");
});

test("herramientasParaRol: auditar_inadmisibilidad la ve todo rol (lectura)", () => {
  const nombresMiembro = herramientasParaRol(alcancePorRol(miembro)).map((h) => h.name);
  assert.ok(nombresMiembro.includes("auditar_inadmisibilidad"), "miembro ve auditar_inadmisibilidad (lectura)");
});

test("revisar_documentos llama a documentos_oferta.php por GET con el código (solo lectura)", async () => {
  const llamadas = mockFetch({ faltan: ["Boleta de garantía"], vencidos: [], por_vencer: [], cubiertos: ["Declaración jurada"] });
  const salida = JSON.parse(await ejecutarHerramienta("revisar_documentos", { codigo: "1234-56-LE26" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /documentos_oferta\.php/);
  assert.match(llamadas[0].url, /codigo=1234-56-LE26/);
  assert.equal(llamadas[0].metodo, "GET");
});

test("herramientasParaRol: revisar_documentos la ve todo rol (lectura)", () => {
  const nombresMiembro = herramientasParaRol(alcancePorRol(miembro)).map((h) => h.name);
  assert.ok(nombresMiembro.includes("revisar_documentos"), "miembro ve revisar_documentos (lectura)");
});

test("revisar_presupuesto llama a presupuesto_oferta.php por GET y devuelve los hallazgos citados tal cual (solo lectura)", async () => {
  const llamadas = mockFetch({ estado: "incoherente", contraste: { estado: "no_coincide" }, totales: { con_iva: "26000.6429394495" },
    bloquean: [{ severidad: "bloquea", clave: "unidad_incoherente", texto: "Partida 2.4 …", citas: ["Presupuesto!E18 (partida 2.4) =APU!$F$25 → 0.0430585365853659"] }] });
  const salida = JSON.parse(await ejecutarHerramienta("revisar_presupuesto", { codigo: "9991-12-LE26" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /presupuesto_oferta\.php/);
  assert.match(llamadas[0].url, /codigo=9991-12-LE26/);
  assert.equal(llamadas[0].metodo, "GET");
  assert.equal(salida.totales.con_iva, "26000.6429394495", "el monto exacto llega como texto, sin redondear");
  assert.match(salida.bloquean[0].citas[0], /partida 2\.4/);
  assert.ok(herramientasParaRol(alcancePorRol(miembro)).map((h) => h.name).includes("revisar_presupuesto"), "miembro la ve (lectura)");
});

test("guardar_propuesta SIN confirmar pide confirmación y NO escribe", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("guardar_propuesta", { codigo: "1234-56-LE26", tipo: "tecnica", contenido: "Borrador" }, ctx(admin)));
  assert.equal(salida.necesita_confirmacion, true);
  assert.equal(llamadas.length, 0);
});

test("guardar_propuesta CON confirmado llama a propuesta.php por POST sin el flag confirmado en el cuerpo", async () => {
  const llamadas = mockFetch({ propuesta: { id: 1, tipo: "tecnica", estado: "borrador", version_actual: 1 } });
  const salida = JSON.parse(await ejecutarHerramienta("guardar_propuesta", { codigo: "1234-56-LE26", tipo: "tecnica", contenido: "Borrador", confirmado: true }, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /propuesta\.php/);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.tipo, "tecnica");
  assert.equal(llamadas[0].body.contenido, "Borrador");
  assert.equal(llamadas[0].body.confirmado, undefined, "el flag de confirmación del chat no se envía como contenido");
});

test("cambiar_estado_propuesta (aprobar) con confirmación llama a propuesta.php con estado y confirmado=true", async () => {
  const llamadas = mockFetch({ propuesta: { id: 1, tipo: "tecnica", estado: "aprobada", version_actual: 2 } });
  const salida = JSON.parse(await ejecutarHerramienta("cambiar_estado_propuesta", { codigo: "1234-56-LE26", tipo: "tecnica", estado: "aprobada", confirmado: true }, ctx(admin)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.match(llamadas[0].url, /propuesta\.php/);
  assert.equal(llamadas[0].metodo, "POST");
  assert.equal(llamadas[0].body.estado, "aprobada");
  assert.equal(llamadas[0].body.confirmado, true);
});

test("cambiar_estado_propuesta como MIEMBRO se niega por permisos", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("cambiar_estado_propuesta", { codigo: "1234-56-LE26", tipo: "tecnica", estado: "aprobada", confirmado: true }, ctx(miembro)));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "permiso_insuficiente");
  assert.equal(llamadas.length, 0);
});

test("herramientasParaRol: ver_propuestas la ve todo rol; las de escribir solo el admin", () => {
  const nombresMiembro = herramientasParaRol(alcancePorRol(miembro)).map((h) => h.name);
  const nombresAdmin = herramientasParaRol(alcancePorRol(admin)).map((h) => h.name);
  assert.ok(nombresMiembro.includes("ver_propuestas"), "miembro ve ver_propuestas (lectura)");
  assert.ok(!nombresMiembro.includes("guardar_propuesta"), "miembro no ve guardar_propuesta");
  assert.ok(!nombresMiembro.includes("cambiar_estado_propuesta"), "miembro no ve cambiar_estado_propuesta");
  assert.ok(nombresAdmin.includes("guardar_propuesta") && nombresAdmin.includes("cambiar_estado_propuesta"), "admin ve las de propuesta");
});

test("herramienta desconocida devuelve error controlado", async () => {
  mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("borrar_todo", {}, ctx(admin)));
  assert.equal(salida.ok, false);
  assert.equal(salida.error, "herramienta_desconocida");
});

test("buscar_licitaciones pasa la zona de Santiago tal como la dijo la persona (la API la resuelve) y devuelve sus comunas y avisos", async () => {
  const llamadas = mockFetch({ resultados: [], zona: { slug: "oriente", nombre: "Oriente", comunas: ["Las Condes"] }, avisos: ["La comuna «Maipú» no es de la zona Oriente"] });
  const salida = JSON.parse(await ejecutarHerramienta("buscar_licitaciones", { q: "aseo", zona: "sector oriente", comuna: "Maipú" }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  const url = new URL(llamadas[0].url);
  assert.match(url.pathname, /licitaciones\.php$/);
  assert.equal(url.searchParams.get("zona"), "sector oriente");
  assert.equal(url.searchParams.get("q"), "aseo");
  assert.match(JSON.stringify(salida), /Las Condes/);
  assert.match(JSON.stringify(salida), /no es de la zona Oriente/);
  const def = herramientasParaRol(alcancePorRol(miembro)).find((h) => h.name === "buscar_licitaciones");
  // Filtro de zona apagado por defecto (ZONAS_SANTIAGO): el esquema no lo ofrece; si llega igual, se pasa y la API lo ignora.
  assert.equal(def.input_schema.properties.zona, undefined, "sin ZONAS_SANTIAGO=1 el esquema no expone zona");
  assert.doesNotMatch(def.description, /zona de Santiago/);
});

// ----------------------------- Propuesta comercial (incremento 8) -----------------------------
test("ver_borrador_comercial llama a propuesta_comercial.php por GET (todo rol)", async () => {
  const llamadas = mockFetch({ borrador: { estado: "borrador", version: 1 } });
  const salida = JSON.parse(await ejecutarHerramienta("ver_borrador_comercial", { codigo: "1234-56-LE26", version: 2 }, ctx(miembro)));
  assert.equal(salida.ok, true);
  assert.equal(llamadas.length, 1);
  assert.equal(llamadas[0].metodo, "GET");
  assert.match(llamadas[0].url, /propuesta_comercial\.php\?/);
  assert.match(llamadas[0].url, /codigo=1234-56-LE26/);
  assert.match(llamadas[0].url, /version=2/);
});

test("enlace_propuesta_comercial pide confirmación y no llama a la API sin ella", async () => {
  const llamadas = mockFetch({});
  const salida = JSON.parse(await ejecutarHerramienta("enlace_propuesta_comercial", { codigo: "1234-56-LE26", dias: 3 }, ctx(admin)));
  assert.equal(salida.necesita_confirmacion, true);
  assert.match(salida.resumen, /3 días/);
  assert.equal(llamadas.length, 0);
});

test("enlace_propuesta_comercial confirmado llama a propuesta_comercial_accion.php accion=enlace y devuelve la URL", async () => {
  const llamadas = mockFetch({ url: "https://ejemplo.test/propuesta.php?t=abc", enlace: { version: 2 } });
  const salida = JSON.parse(await ejecutarHerramienta("enlace_propuesta_comercial", { codigo: "1234-56-LE26", dias: 14, confirmado: true }, ctx(admin)));
  assert.equal(llamadas.length, 1);
  assert.equal(llamadas[0].metodo, "POST");
  assert.match(llamadas[0].url, /propuesta_comercial_accion\.php/);
  assert.deepEqual(llamadas[0].body, { codigo: "1234-56-LE26", accion: "enlace", dias: 14 });
  assert.equal(salida.url, "https://ejemplo.test/propuesta.php?t=abc", "la URL llega tal cual para entregarla por WhatsApp");
});

test("generar_borrador_comercial: un miembro no puede; el admin con confirmación llama accion=generar", async () => {
  let llamadas = mockFetch({});
  const negado = JSON.parse(await ejecutarHerramienta("generar_borrador_comercial", { codigo: "1234-56-LE26", confirmado: true }, ctx(miembro)));
  assert.equal(negado.error, "permiso_insuficiente");
  assert.equal(llamadas.length, 0);
  llamadas = mockFetch({ borrador: { version: 3 } });
  await ejecutarHerramienta("generar_borrador_comercial", { codigo: "1234-56-LE26", confirmado: true }, ctx(admin));
  assert.equal(llamadas.length, 1);
  assert.deepEqual(llamadas[0].body, { codigo: "1234-56-LE26", accion: "generar" });
});

test("las herramientas de propuesta comercial son del ofertante, no del demandante", () => {
  const ofertante = herramientasParaRol(alcancePorRol(admin), "ofertante").map((h) => h.name);
  const demandante = herramientasParaRol(alcancePorRol(admin), "demandante").map((h) => h.name);
  for (const n of ["ver_borrador_comercial", "generar_borrador_comercial", "enlace_propuesta_comercial"]) {
    assert.ok(ofertante.includes(n), `${n} visible al ofertante`);
    assert.ok(!demandante.includes(n), `${n} oculta al demandante`);
  }
});
