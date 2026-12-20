/**
 * URL pública vigente para los enlaces que el agente comparte por WhatsApp, y red de seguridad para que ningún mensaje
 * saliente lleve una dirección interna (localhost, 127.x, redes privadas, .local), que no abre desde el teléfono.
 *
 * La URL del túnel cambia en cada reinicio y el túnel la escribe en un archivo. Este proceso corre como el usuario del
 * Mac y lo relee EN CADA consulta (sin caché), así que un cambio de URL se refleja sin reiniciar nada. Licitapp (Apache
 * corre como «daemon» y no puede leer el home) la pide a GET /url-publica de este servicio.
 */
import { readFileSync } from "node:fs";
import { homedir } from "node:os";
import path from "node:path";

export function archivoUrlPublica() {
  return process.env.URL_PUBLICA_ARCHIVO || path.join(homedir(), ".local/var/licitapp-url-publica.txt");
}

/** HTTPS y host público (no localhost, IP privada/reservada, .local ni nombres sin dominio). */
export function esUrlPublica(u) {
  const m = /^https:\/\/([^/\s:"<>]+)(:\d+)?(\/[^\s"<>]*)?$/i.exec(String(u || "").trim());
  if (!m) return false;
  const host = m[1].toLowerCase();
  if (host === "localhost" || host.endsWith(".localhost") || host.endsWith(".local") || !host.includes(".")) return false;
  const ip = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(host);
  if (ip) {
    const [a, b] = [Number(ip[1]), Number(ip[2])];
    if (a === 10 || a === 127 || a === 0 || (a === 169 && b === 254) || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168) || a >= 224) return false;
  }
  return true;
}

/** URL pública vigente ('' si no hay): URL_PUBLICA fija si se definió y es pública; si no, el archivo del túnel. */
export function urlPublicaVigente() {
  const fija = String(process.env.URL_PUBLICA || "").trim().replace(/\/+$/, "");
  if (fija && esUrlPublica(fija)) return fija;
  try {
    const u = readFileSync(archivoUrlPublica(), "utf8").slice(0, 300).trim().replace(/\/+$/, "");
    return esUrlPublica(u) ? u : "";
  } catch {
    return "";
  }
}

const RE_URL_LOCAL =
  /\bhttps?:\/\/(?:localhost|[\w.-]+\.localhost|[\w.-]+\.local|127(?:\.\d{1,3}){3}|0\.0\.0\.0|10(?:\.\d{1,3}){3}|192\.168(?:\.\d{1,3}){2}|172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2}|169\.254(?:\.\d{1,3}){2}|\[::1\])(?::\d+)?[^\s"<>]*/gi;

export const AVISO_ENLACE_NO_DISPONIBLE = "(enlace no disponible: no hay una dirección pública activa; pídeme «reintentar» en un rato)";

export function urlsLocalesEn(texto) {
  return String(texto || "").match(RE_URL_LOCAL) || [];
}

/** Reemplaza cualquier URL interna por un aviso. Devuelve { texto, cambiado }. */
export function sinUrlsLocales(texto) {
  const t = String(texto ?? "");
  const limpio = t.replace(RE_URL_LOCAL, AVISO_ENLACE_NO_DISPONIBLE);
  return { texto: limpio, cambiado: limpio !== t };
}
