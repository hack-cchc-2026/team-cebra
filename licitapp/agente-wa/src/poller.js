/**
 * Poller de alertas proactivas (Fase 2).
 *
 * Cada N minutos (ALERTA_POLLER_MINUTOS) revisa las suscripciones activas vía el servicio de Licitapp, y por
 * cada cambio detectado ENVÍA un WhatsApp proactivo por el puente (qr-worker) y recién entonces marca la
 * referencia (para no repetir el aviso). Es robusto: si el puente o la API fallan, NO marca la referencia y
 * NO crashea; el cambio se reintenta en el siguiente ciclo.
 *
 * Las dependencias se inyectan para poder probar el ciclo sin red ni teléfono (mockeando el envío del puente).
 */
import { config } from "./config.js";
import { revisarAlertasServicio, confirmarAlertaServicio } from "./licitapp.js";
import { enviarTexto } from "./qrworker.js";

const ESTADO_NOMBRE = {
  nueva: "Nueva",
  interesa: "Interesa",
  preparando: "Preparando oferta",
  postulada: "Postulada",
  ganada: "Ganada",
  perdida: "Perdida",
  descartada: "Descartada",
};

/** Fecha 'AAAA-MM-DD HH:MM:SS' -> 'DD-MM-AAAA HH:MM' legible. */
function fechaLegible(f) {
  if (!f) return "sin fecha";
  const m = String(f).match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/);
  if (!m) return String(f);
  return `${m[3]}-${m[2]}-${m[1]}${m[4] ? ` ${m[4]}:${m[5]}` : ""}`;
}

/** Texto del WhatsApp proactivo para un cambio detectado. */
export function construirMensajeAlerta(cambio) {
  const lic = `${cambio.nombre ? `"${cambio.nombre}" (${cambio.codigo})` : cambio.codigo}`;
  if (cambio.tipo === "estado") {
    const antes = ESTADO_NOMBRE[cambio.antes] || cambio.antes || "Nueva";
    const ahora = ESTADO_NOMBRE[cambio.ahora] || cambio.ahora;
    return `🔔 Aviso de licitación: ${lic} cambió de estado en Seguimiento: de "${antes}" a "${ahora}".`;
  }
  // tipo cierre
  if (cambio.motivo === "cambio_fecha") {
    return `🔔 Aviso de cierre: ${lic} cambió su fecha de cierre a ${fechaLegible(cambio.ahora)} (antes ${fechaLegible(cambio.antes)}).`;
  }
  // Cierre próximo: aviso base + auditoría FINAL de inadmisibilidad (journey, paso 17) si el servicio la adjuntó.
  return `⏰ Aviso de cierre: ${lic} cierra pronto, el ${fechaLegible(cambio.ahora)}. Revisa si vas a postular.${lineaAuditoria(cambio.auditoria)}`;
}

/** Línea de auditoría de inadmisibilidad para el aviso de cierre (o "" si no viene). Determinista, no inventa. */
export function lineaAuditoria(a) {
  if (!a || !a.estado) return "";
  if (a.estado === "admisible") {
    return "\n✅ Auditoría de inadmisibilidad: sin causales. La oferta está lista para presentar.";
  }
  const etiqueta = a.estado === "no_admisible" ? `⛔ No admisible aún (${a.bloqueos || 0} causal${(a.bloqueos || 0) === 1 ? "" : "es"} que bloquea${(a.bloqueos || 0) === 1 ? "" : "n"})` : "⚠️ Revisar antes de presentar";
  const detalle = Array.isArray(a.principales) && a.principales.length ? ` Pendiente: ${a.principales.join("; ")}.` : "";
  return `\n${etiqueta}.${detalle}`;
}

/**
 * Crea un poller. Dependencias inyectables para testear.
 * @param {object} deps { revisar, enviar, confirmar, mensaje, log }
 */
export function crearPoller(deps = {}) {
  const revisar = deps.revisar || (() => revisarAlertasServicio());
  const enviar = deps.enviar || enviarTexto;
  const confirmar = deps.confirmar || confirmarAlertaServicio;
  const mensaje = deps.mensaje || construirMensajeAlerta;
  const log = deps.log || console;

  /** Un ciclo: revisa, envía por cada cambio y marca la referencia solo si el envío no falló. */
  async function tick() {
    let cambios;
    try {
      const r = await revisar();
      cambios = Array.isArray(r?.cambios) ? r.cambios : [];
    } catch (err) {
      log.error(`[poller] No se pudo revisar las alertas: ${String(err?.message || err)}`);
      return { revisados: 0, enviados: 0, fallidos: 0 };
    }

    let enviados = 0;
    let fallidos = 0;
    for (const cambio of cambios) {
      try {
        const texto = mensaje(cambio);
        const envio = await enviar({ to: cambio.numero, text: texto, clientMessageId: `alerta-${cambio.id}-${cambio.motivo}-${Date.now()}` });
        // Si el envío lanzó, no llegamos aquí: la referencia queda intacta y se reintenta luego.
        await confirmar({ id: cambio.id, accountId: cambio.account_id, numero: cambio.numero, referencia: cambio.nueva_referencia || {} });
        enviados++;
        log.log?.(`[poller] Aviso enviado (alerta ${cambio.id}, ${cambio.tipo}/${cambio.motivo}) a ${cambio.numero} [${envio?.mode || "?"}].`);
      } catch (err) {
        fallidos++;
        log.error(`[poller] Falló el aviso de la alerta ${cambio.id}; se reintentará: ${String(err?.message || err)}`);
      }
    }
    return { revisados: cambios.length, enviados, fallidos };
  }

  let timer = null;
  function iniciar() {
    const minutos = config.alertaPollerMinutos;
    if (!minutos) {
      log.log?.("[poller] Desactivado (ALERTA_POLLER_MINUTOS=0).");
      return null;
    }
    const ms = minutos * 60 * 1000;
    log.log?.(`[poller] Activo: revisa alertas cada ${minutos} min.`);
    // No bloquea el arranque; el primer ciclo corre al cumplirse el intervalo.
    timer = setInterval(() => {
      tick().catch((err) => log.error(`[poller] Error no controlado en el ciclo: ${String(err?.message || err)}`));
    }, ms);
    if (timer.unref) timer.unref();
    return timer;
  }
  function detener() {
    if (timer) clearInterval(timer);
    timer = null;
  }

  return { tick, iniciar, detener };
}
