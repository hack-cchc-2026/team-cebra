/**
 * Cliente del servicio de mercado de licitaciones privadas (Fase 4).
 *
 * Como el resolver/intake/alertas, usa el token de servicio AGENTE_WA_TOKEN contra
 *   {LICITAPP_API_BASE}/api/v1/agente_wa_mercado.php
 * El backend resuelve el usuario por su número, exige que el account_id coincida, que la cuenta sea del TIPO
 * correcto (demandante/ofertante) y rol admin para las escrituras, y mantiene el aislamiento (un ofertante solo
 * ve su oferta y sus invitaciones; un demandante solo sus privadas y las ofertas recibidas de ellas).
 */
import { config } from "./config.js";

async function mercadoPeticion({ metodo = "GET", query = {}, body = null } = {}) {
  if (!config.agenteWaToken) throw new Error("Falta AGENTE_WA_TOKEN para el servicio de mercado.");
  const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_mercado.php`);
  for (const [k, v] of Object.entries(query)) {
    if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
  }
  const opciones = {
    method: metodo,
    headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" },
  };
  if (metodo === "POST") {
    opciones.headers["Content-Type"] = "application/json";
    opciones.body = JSON.stringify(body ?? {});
  }
  const res = await fetch(url, opciones);
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    const codigo = cuerpo?.error?.codigo || `http_${res.status}`;
    const e = new Error(cuerpo?.error?.mensaje || `HTTP ${res.status}`);
    e.apiCodigo = codigo;
    e.apiStatus = res.status;
    throw e;
  }
  return cuerpo.data ?? {};
}

// --- Demandante ---
export async function misPrivadas({ accountId, numero }) {
  return mercadoPeticion({ query: { accion: "mis_privadas", account_id: accountId, numero } });
}
export async function invitablesPrivada({ accountId, numero, licitacionId }) {
  return mercadoPeticion({ query: { accion: "invitables", account_id: accountId, numero, licitacion_id: licitacionId } });
}
export async function ofertasRecibidasPrivada({ accountId, numero, licitacionId }) {
  return mercadoPeticion({ query: { accion: "ofertas_recibidas", account_id: accountId, numero, licitacion_id: licitacionId } });
}
export async function publicarPrivada({ accountId, numero, licitacionId }) {
  return mercadoPeticion({ metodo: "POST", body: { accion: "publicar", account_id: accountId, numero, licitacion_id: licitacionId } });
}
export async function cerrarPrivada({ accountId, numero, licitacionId }) {
  return mercadoPeticion({ metodo: "POST", body: { accion: "cerrar", account_id: accountId, numero, licitacion_id: licitacionId } });
}
export async function invitarOfertantePrivada({ accountId, numero, licitacionId, ofertanteAccountId }) {
  return mercadoPeticion({ metodo: "POST", body: { accion: "invitar", account_id: accountId, numero, licitacion_id: licitacionId, ofertante_account_id: ofertanteAccountId } });
}
export async function adjudicarPrivada({ accountId, numero, licitacionId, ofertanteAccountId }) {
  return mercadoPeticion({ metodo: "POST", body: { accion: "adjudicar", account_id: accountId, numero, licitacion_id: licitacionId, ofertante_account_id: ofertanteAccountId } });
}

// --- Ofertante ---
export async function misInvitaciones({ accountId, numero }) {
  return mercadoPeticion({ query: { accion: "mis_invitaciones", account_id: accountId, numero } });
}
export async function verInvitacion({ accountId, numero, licitacionId }) {
  return mercadoPeticion({ query: { accion: "ver_invitacion", account_id: accountId, numero, licitacion_id: licitacionId } });
}
export async function ofertarPrivada({ accountId, numero, licitacionId, montoOferta, resumen }) {
  return mercadoPeticion({ metodo: "POST", body: { accion: "ofertar", account_id: accountId, numero, licitacion_id: licitacionId, monto_oferta: montoOferta, resumen } });
}
