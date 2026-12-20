/**
 * Recepción de documentos de la carpeta de oferta por WhatsApp (journey del oferente, incremento 5).
 *
 * Flujo conversacional DETERMINISTA (no depende del LLM) y con CONFIRMACIÓN:
 *   1. Llega un mensaje con media del qr-worker (data.media = { media_id, mime_type, file_name, size_bytes }; el texto
 *      o caption viene en data.text). Si data.media es null, el puente no pudo descargarlo (p. ej. > 16 MB): se dice.
 *   2. Prechequeo local (tipo y tamaño) y descarga AUTENTICADA del puente (Bearer + HMAC, qrworker.descargarMedia).
 *   3. Licitapp lo INSPECCIONA sin guardarlo (mismos controles que el panel: tipo real, macros, JavaScript, DDE…) y
 *      devuelve las carpetas abiertas con sus requisitos. Si se rechaza, se responde el motivo: NO queda guardado.
 *   4. El agente pregunta la carpeta (si hay más de una) y el REQUISITO al que corresponde; luego resume y pide "sí".
 *   5. Con el "sí", Licitapp lo guarda por el pipeline documental (044/045) y el agente responde el resultado de la
 *      validación (válido, vencido, no cubre el requisito, por revisar… y el presupuesto si es un XLSX).
 *
 * El archivo pendiente vive solo en memoria de este proceso (máx. PENDIENTE_TTL_MS y un archivo por número); si el
 * agente se reinicia, se pide reenviarlo. Permisos, consentimiento y aislamiento se validan en el backend en cada paso
 * (agente_wa_documentos.php); aquí solo se adelanta el rechazo para no descargar en vano.
 */
import { config } from "./config.js";
import { descargarMedia } from "./qrworker.js";

export const MAX_BYTES = 20 * 1024 * 1024; // igual que el panel (MAX_BYTES_DOCUMENTO)
export const EXTENSIONES = ["pdf", "docx", "xlsx", "png", "jpg", "jpeg"];
const EXT_POR_MIME = {
  "application/pdf": "pdf",
  "application/vnd.openxmlformats-officedocument.wordprocessingml.document": "docx",
  "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet": "xlsx",
  "image/png": "png",
  "image/jpeg": "jpg",
};
export const PENDIENTE_TTL_MS = 30 * 60 * 1000;

/** Archivos pendientes de confirmar, por cuenta+número. */
const pendientes = new Map();
const clave = (ctx) => `${ctx.accountId}:${ctx.numero}`;

function vigente(p) {
  return p && Date.now() - p.creado <= PENDIENTE_TTL_MS;
}

export function pendienteDe(ctx) {
  const p = pendientes.get(clave(ctx));
  if (p && !vigente(p)) {
    pendientes.delete(clave(ctx));
    return null;
  }
  return p || null;
}

export function _limpiarPendientes() {
  pendientes.clear();
}

function kb(n) {
  const num = Number(n) || 0;
  if (num < 1024 * 1024) return `${Math.max(1, Math.round(num / 1024))} KB`;
  return `${(num / (1024 * 1024)).toFixed(1).replace(".", ",")} MB`;
}

/** Extensión del archivo según su nombre o, si no trae, su MIME. */
export function extensionDe(nombre, mime) {
  const m = /\.([A-Za-z0-9]{1,5})$/.exec(String(nombre || ""));
  if (m) return m[1].toLowerCase();
  return EXT_POR_MIME[String(mime || "").toLowerCase()] || "";
}

/** Llamada al servicio de documentos (token AGENTE_WA_TOKEN). Lanza Error con apiCodigo/apiStatus. */
async function servicio({ metodo = "GET", query = {}, form = null }) {
  if (!config.agenteWaToken) throw Object.assign(new Error("Falta AGENTE_WA_TOKEN."), { apiCodigo: "sin_token" });
  const url = new URL(`${config.licitappApiBase}/api/v1/agente_wa_documentos.php`);
  for (const [k, v] of Object.entries(query)) if (v !== undefined && v !== null && v !== "") url.searchParams.set(k, String(v));
  let res;
  try {
    res = await fetch(url, { method: metodo, headers: { Authorization: `Bearer ${config.agenteWaToken}`, Accept: "application/json" }, body: form || undefined });
  } catch (err) {
    throw Object.assign(new Error(`No se pudo contactar Licitapp: ${String(err?.message || err)}`), { apiCodigo: "red", apiStatus: 0 });
  }
  const cuerpo = await res.json().catch(() => null);
  if (!res.ok || !cuerpo || cuerpo.ok !== true) {
    throw Object.assign(new Error(cuerpo?.error?.mensaje || `HTTP ${res.status}`), { apiCodigo: cuerpo?.error?.codigo || `http_${res.status}`, apiStatus: res.status });
  }
  return cuerpo.data ?? {};
}

function formArchivo(ctx, p, campos) {
  const form = new FormData();
  form.append("account_id", String(ctx.accountId));
  form.append("numero", String(ctx.numero));
  form.append("nombre", p.nombre);
  for (const [k, v] of Object.entries(campos)) if (v !== undefined && v !== null && v !== "") form.append(k, String(v));
  form.append("archivo", new Blob([p.bytes], { type: p.mime || "application/octet-stream" }), p.nombre);
  return form;
}

// ------------------------------------------------------------------------------------------------ mensajes

function textoCarpetas(p) {
  const lineas = p.carpetas.map((c, i) => `${i + 1}) ${c.codigo} · ${String(c.nombre || "").slice(0, 60)}${c.cierre ? ` (cierra ${String(c.cierre).slice(0, 10)})` : ""}`);
  return `¿A qué licitación corresponde «${p.nombre}»?\n${lineas.join("\n")}\nResponde con el número o el código, o "cancelar".`;
}

function textoRequisitos(p) {
  const c = p.carpetas.find((x) => x.codigo === p.codigo);
  const lineas = (c?.requisitos || []).map((r, i) => `${i + 1}) ${String(r.titulo).slice(0, 80)}${r.excluyente ? " (excluyente)" : ""} — ${r.situacion_nombre}`);
  return (
    `¿A qué requisito de ${p.codigo} corresponde «${p.nombre}»?\n${lineas.join("\n")}\n` +
    `0) Ninguno: solo guardarlo en la carpeta\nResponde con el número (puedes agregar "vence dd-mm-aaaa"), o "cancelar".`
  );
}

function requisitoElegido(p) {
  if (!p.itemId) return null;
  return p.carpetas.find((x) => x.codigo === p.codigo)?.requisitos.find((r) => Number(r.id) === Number(p.itemId)) || null;
}

function textoConfirmar(p) {
  const r = requisitoElegido(p);
  return (
    `Voy a guardar «${p.nombre}» (${kb(p.bytes.length)}) en la carpeta de ${p.codigo}` +
    (r ? ` como «${String(r.titulo).slice(0, 90)}»` : " sin asociarlo a un requisito") +
    (p.vence ? `, con vencimiento declarado ${p.vence}` : "") +
    `. ¿Confirmas? Responde "sí" o "no".`
  );
}

/** Respuesta final con el resultado de la validación (lo que devolvió Licitapp; no se inventa nada). */
export function textoResultado(d) {
  const partes = [];
  const req = d.requisito ? ` para «${String(d.requisito.titulo).slice(0, 90)}»` : "";
  partes.push(`${d.repetido ? "Ese archivo ya estaba guardado" : "Guardé"} «${d.documento.nombre}» en la carpeta de ${d.licitacion.codigo}${req}.`);
  if (d.validacion) {
    const m = d.validacion.motivos?.[0];
    partes.push(`Validación: ${d.validacion.estado_nombre}${m ? ` — ${m.texto}` : "."}`);
  } else if (!d.validacion_disponible) {
    partes.push("La validación documental aún no está activada en Licitapp: revísalo en el panel.");
  }
  if (d.requisito_marcado) partes.push("El requisito quedó listo (puedes deshacerlo en la bitácora del panel).");
  else if (d.requisito && d.requisito.estado === "pendiente") partes.push("El requisito sigue pendiente.");
  if (d.presupuesto) {
    partes.push(`Presupuesto: ${String(d.presupuesto.estado_nombre).toLowerCase()}${d.presupuesto.bloquean?.[0] ? ` — ${d.presupuesto.bloquean[0]}` : "."}`);
  }
  if (d.avisos?.length) partes.push(`Aviso: ${d.avisos.join(" ")}`);
  return partes.join(" ");
}

// ------------------------------------------------------------------------------------------------ fechas

/** "vence 31-12-2027" / "vence el 31/12/2027" / "vence 2027-12-31" → "2027-12-31" (o null). */
export function venceEnTexto(texto) {
  const t = String(texto || "").toLowerCase();
  let m = /venc\w*\s*(?:el\s*)?(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})/.exec(t);
  if (m) return `${m[3]}-${m[2].padStart(2, "0")}-${m[1].padStart(2, "0")}`;
  m = /venc\w*\s*(?:el\s*)?(\d{4})-(\d{2})-(\d{2})/.exec(t);
  return m ? `${m[1]}-${m[2]}-${m[3]}` : null;
}

const FIN = String.raw`(?=$|[\s,.;:!¡¿?])`;
const SI = new RegExp(String.raw`^(s[ií]|confirmo|confirmar|dale|ok|okay|ya|de acuerdo|correcto|guard[aá]lo)` + FIN, "i");
const NO = new RegExp(String.raw`^(no|cancel(a|ar)|anul(a|ar)|descart(a|ar)|olv[ií]dalo)` + FIN, "i");

// ------------------------------------------------------------------------------------------------ entradas

/**
 * Llega un adjunto. Devuelve el texto a responder (siempre responde algo: nunca da por guardado lo que no se guardó).
 * contexto: { accountId, numero, tipo, alcance }.
 */
export async function recibirArchivoWa(data, contexto) {
  const media = data?.media || null;
  const tipo = data?.type || "";
  if (!contexto.alcance?.puedeEscribir) {
    return "Recibí tu archivo, pero subir documentos a la carpeta de oferta lo hace un administrador de la cuenta. No lo guardé; puedes subirlo en el panel.";
  }
  if (tipo === "audio" || tipo === "video") {
    return "Por aquí recibo documentos PDF, Word (.docx), Excel (.xlsx) o imágenes PNG/JPG para la carpeta de oferta. Ese archivo no lo guardé.";
  }
  if (!media?.media_id) {
    return "No pude recibir el archivo: WhatsApp no lo entregó al puente (puede superar 16 MB o falló la descarga). No quedó guardado; reenvíalo o súbelo en el panel.";
  }
  const nombre = String(media.file_name || `archivo.${extensionDe("", media.mime_type) || "bin"}`);
  const ext = extensionDe(nombre, media.mime_type);
  if (!EXTENSIONES.includes(ext)) {
    return `No puedo recibir «${nombre}»: solo PDF, Word (.docx), Excel (.xlsx), PNG o JPG. No quedó guardado.`;
  }
  if (Number(media.size_bytes) > MAX_BYTES) {
    return `«${nombre}» pesa ${kb(media.size_bytes)} y el máximo es 20 MB. No quedó guardado.`;
  }
  let archivo;
  try {
    archivo = await descargarMedia({ mediaId: media.media_id });
  } catch (err) {
    console.error(`[documentos-wa] descarga: ${String(err?.message || err)}`);
    return `No pude descargar «${nombre}» del puente de WhatsApp. No quedó guardado; reenvíalo en un momento.`;
  }
  if (!archivo?.bytes?.length || archivo.bytes.length > MAX_BYTES) {
    return `«${nombre}» llegó vacío o supera los 20 MB. No quedó guardado.`;
  }
  const previo = pendienteDe(contexto);
  const p = { nombre, mime: media.mime_type || archivo.mime, bytes: archivo.bytes, mediaId: media.media_id, creado: Date.now(), etapa: null, carpetas: [], codigo: null, itemId: null, vence: null };
  let insp;
  try {
    insp = await servicio({ metodo: "POST", form: formArchivo(contexto, p, { accion: "inspeccionar", caption: data?.text || data?.caption || "" }) });
  } catch (err) {
    if (err.apiCodigo === "archivo_rechazado" || err.apiCodigo === "archivo_invalido") {
      return `No puedo recibir «${nombre}»: ${err.message} No quedó guardado.`;
    }
    if (["sin_consentimiento", "permiso_insuficiente", "tipo_incorrecto", "usuario_no_coincide"].includes(err.apiCodigo)) {
      return `${err.message} No guardé el archivo.`;
    }
    console.error(`[documentos-wa] inspeccionar: ${String(err?.message || err)}`);
    return `No pude revisar «${nombre}» en Licitapp (${err.message}). No quedó guardado; inténtalo de nuevo en un momento.`;
  }
  p.nombre = insp.archivo?.nombre || nombre;
  p.carpetas = Array.isArray(insp.carpetas) ? insp.carpetas : [];
  const avisos = insp.archivo?.avisos?.length ? ` (Aviso: ${insp.archivo.avisos.join(" ")})` : "";
  const reemplazo = previo ? `Descarté «${previo.nombre}», que estaba pendiente. ` : "";
  if (!p.carpetas.length) {
    pendientes.delete(clave(contexto));
    return `${reemplazo}Recibí «${p.nombre}», pero no tienes carpetas de oferta abiertas con requisitos. Crea la carpeta de la licitación en el panel y vuelve a mandármelo. No quedó guardado.`;
  }
  if (insp.sugerida) {
    p.codigo = insp.sugerida;
    p.etapa = "requisito";
  } else {
    p.etapa = "carpeta";
  }
  pendientes.set(clave(contexto), p);
  const cuerpo = p.etapa === "carpeta" ? textoCarpetas(p) : textoRequisitos(p);
  return `${reemplazo}Recibí «${p.nombre}» (${kb(p.bytes.length)})${avisos}. Aún no está guardado.\n${cuerpo}`;
}

/**
 * Llega un texto. Si hay un archivo pendiente, lo atiende y devuelve la respuesta; si no, devuelve null (sigue el
 * flujo normal del agente).
 */
export async function continuarDocumentoWa(texto, contexto) {
  const p = pendienteDe(contexto);
  if (!p) return null;
  const t = String(texto || "").trim();
  if (NO.test(t)) {
    pendientes.delete(clave(contexto));
    return `Listo, descarté «${p.nombre}». No se guardó.`;
  }
  if (p.etapa === "carpeta") {
    const n = /^\s*(\d{1,2})\b/.exec(t);
    const porCodigo = p.carpetas.find((c) => t.toUpperCase().includes(String(c.codigo).toUpperCase()));
    const elegida = porCodigo || (n ? p.carpetas[Number(n[1]) - 1] : null);
    if (!elegida) return `No entendí la licitación. ${textoCarpetas(p)}`;
    p.codigo = elegida.codigo;
    p.etapa = "requisito";
    return textoRequisitos(p);
  }
  if (p.etapa === "requisito") {
    const n = /^\s*(\d{1,2})\b/.exec(t);
    const reqs = p.carpetas.find((c) => c.codigo === p.codigo)?.requisitos || [];
    if (!n || Number(n[1]) > reqs.length) return `No entendí el requisito. ${textoRequisitos(p)}`;
    p.itemId = Number(n[1]) === 0 ? null : reqs[Number(n[1]) - 1].id;
    p.vence = venceEnTexto(t) || p.vence;
    p.etapa = "confirmar";
    return textoConfirmar(p);
  }
  // etapa confirmar
  if (!SI.test(t)) return `Tengo pendiente «${p.nombre}». ${textoConfirmar(p)}`;
  p.vence = venceEnTexto(t) || p.vence;
  try {
    const d = await servicio({
      metodo: "POST",
      form: formArchivo(contexto, p, { accion: "guardar", codigo: p.codigo, item_id: p.itemId || "", vence: p.vence || "", media_id: p.mediaId }),
    });
    pendientes.delete(clave(contexto));
    return textoResultado(d);
  } catch (err) {
    if (err.apiStatus >= 400 && err.apiStatus < 500) {
      pendientes.delete(clave(contexto));
      return `No guardé «${p.nombre}»: ${err.message}`;
    }
    console.error(`[documentos-wa] guardar: ${String(err?.message || err)}`);
    return `No pude guardar «${p.nombre}» por un error de Licitapp (${err.message}). No quedó guardado. Responde "sí" para reintentar o "cancelar".`;
  }
}
