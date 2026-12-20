/**
 * Tests del poller de alertas (sin red ni teléfono): dependencias inyectadas.
 *  - Un cambio detectado => envía por el puente (mock) y marca la referencia (confirmar).
 *  - Si el envío al puente falla => NO marca la referencia (se reintenta) y NO crashea.
 */
import { test } from "node:test";
import assert from "node:assert/strict";

process.env.LICITAPP_API_BASE = "http://localhost:9/api-de-prueba";
process.env.AGENTE_WA_TOKEN = "token-de-servicio-de-prueba";
process.env.ALERTA_POLLER_MINUTOS = "0";
process.env.SEND_MODE = "dry";

const { crearPoller, construirMensajeAlerta, lineaAuditoria } = await import("../src/poller.js");

const cambioEstado = {
  id: 7,
  account_id: 2,
  numero: "56911111111",
  codigo: "1234-56-LE26",
  nombre: "Campaña de difusión",
  tipo: "estado",
  motivo: "cambio_estado",
  antes: "nueva",
  ahora: "interesa",
  nueva_referencia: { estado_referencia: "interesa" },
};

test("ciclo: detecta un cambio, envía al puente y marca la referencia", async () => {
  const enviados = [];
  const confirmados = [];
  const poller = crearPoller({
    revisar: async () => ({ cambios: [cambioEstado] }),
    enviar: async (payload) => {
      enviados.push(payload);
      return { mode: "dry", sent: false };
    },
    confirmar: async (args) => {
      confirmados.push(args);
      return { actualizada: true };
    },
    log: { log() {}, error() {} },
  });

  const resumen = await poller.tick();
  assert.equal(resumen.enviados, 1);
  assert.equal(resumen.fallidos, 0);
  assert.equal(enviados.length, 1);
  assert.equal(enviados[0].to, "56911111111");
  assert.match(enviados[0].text, /interesa/i);
  assert.equal(confirmados.length, 1);
  assert.equal(confirmados[0].id, 7);
  assert.deepEqual(confirmados[0].referencia, { estado_referencia: "interesa" });
});

test("si el envío al puente falla, NO marca la referencia y no crashea", async () => {
  const confirmados = [];
  const poller = crearPoller({
    revisar: async () => ({ cambios: [cambioEstado] }),
    enviar: async () => {
      throw new Error("puente caído");
    },
    confirmar: async (args) => confirmados.push(args),
    log: { log() {}, error() {} },
  });

  const resumen = await poller.tick();
  assert.equal(resumen.enviados, 0);
  assert.equal(resumen.fallidos, 1);
  assert.equal(confirmados.length, 0, "no debe marcar la referencia si el envío falló");
});

test("si la revisión falla, el ciclo no crashea", async () => {
  const poller = crearPoller({
    revisar: async () => {
      throw new Error("API caída");
    },
    log: { log() {}, error() {} },
  });
  const resumen = await poller.tick();
  assert.equal(resumen.revisados, 0);
  assert.equal(resumen.enviados, 0);
});

test("construirMensajeAlerta arma textos legibles por tipo/motivo", () => {
  assert.match(construirMensajeAlerta(cambioEstado), /cambió de estado/i);
  assert.match(
    construirMensajeAlerta({ tipo: "cierre", motivo: "proximo", codigo: "X", nombre: "L", ahora: "2027-01-10 15:00:00" }),
    /cierra pronto/i,
  );
  assert.match(
    construirMensajeAlerta({ tipo: "cierre", motivo: "cambio_fecha", codigo: "X", nombre: "L", antes: "2027-01-10 15:00:00", ahora: "2027-01-20 15:00:00" }),
    /cambió su fecha de cierre/i,
  );
});

test("el aviso de cierre próximo incluye la auditoría FINAL de inadmisibilidad cuando viene adjunta", () => {
  const sinAuditoria = construirMensajeAlerta({ tipo: "cierre", motivo: "proximo", codigo: "X", nombre: "L", ahora: "2027-01-10 15:00:00" });
  assert.doesNotMatch(sinAuditoria, /inadmisibilidad/i, "sin auditoría no agrega la línea");

  const bloquea = construirMensajeAlerta({
    tipo: "cierre", motivo: "proximo", codigo: "X", nombre: "L", ahora: "2027-01-10 15:00:00",
    auditoria: { estado: "no_admisible", bloqueos: 1, causales_total: 1, principales: ["Requisito excluyente pendiente: Experiencia"] },
  });
  assert.match(bloquea, /cierra pronto/i);
  assert.match(bloquea, /No admisible aún/i);
  assert.match(bloquea, /Requisito excluyente pendiente: Experiencia/);

  const admisible = construirMensajeAlerta({
    tipo: "cierre", motivo: "proximo", codigo: "X", nombre: "L", ahora: "2027-01-10 15:00:00",
    auditoria: { estado: "admisible", bloqueos: 0, causales_total: 0, principales: [] },
  });
  assert.match(admisible, /lista para presentar/i);
});

test("lineaAuditoria es determinista y vacía si no hay auditoría", () => {
  assert.equal(lineaAuditoria(undefined), "");
  assert.equal(lineaAuditoria(null), "");
  assert.match(lineaAuditoria({ estado: "revisar", bloqueos: 0, principales: ["Propuesta técnica sin aprobar"] }), /Revisar antes de presentar/i);
});
