/**
 * E2E del incremento 5 (lo lanza tests/documentos_wa.php): el módulo REAL del agente (agente-wa/src/documentosWa.js)
 * contra el backend PHP REAL (servidor embebido sobre la base de tests) y un puente qr-worker FALSO que exige
 * Bearer + firma HMAC al descargar el adjunto, igual que el real. Se ejecuta con cwd en una carpeta temporal para que
 * dotenv NO cargue el .env real del agente.
 *
 * Uso: node _e2e_documentos_wa.mjs <ruta_archivo> <file_name> <mime> <account_id> <numero> '<respuestas JSON>'
 * Imprime JSON: { respuestas: [texto, ...], descargas: n, rechazos_puente: n }.
 */
import { createServer } from "node:http";
import { createHmac, timingSafeEqual } from "node:crypto";
import { readFileSync } from "node:fs";

const [ruta, fileName, mime, accountId, numero, respuestasJson] = process.argv.slice(2);
const bytes = readFileSync(ruta);
const TOKEN = "tok-puente-e2e";
const FIRMA = "firma-puente-e2e";
const SID = "22222222-2222-2222-2222-222222222222";
let descargas = 0;
let rechazos = 0;

const puente = createServer((req, res) => {
  const ts = req.headers["x-wacrm-timestamp"] || "";
  const firma = String(req.headers["x-wacrm-signature"] || "").replace(/^sha256=/, "");
  const esperada = createHmac("sha256", FIRMA).update(`${ts}.`).digest("hex");
  const ok = req.headers.authorization === `Bearer ${TOKEN}` && firma.length === esperada.length && timingSafeEqual(Buffer.from(firma), Buffer.from(esperada));
  if (!ok || req.url !== `/sessions/${SID}/media/MEDIAE2E001`) {
    rechazos++;
    res.writeHead(401, { "content-type": "application/json" });
    return res.end(JSON.stringify({ error: "Invalid signature" }));
  }
  descargas++;
  res.writeHead(200, { "content-type": mime, "x-file-name": encodeURIComponent(fileName) });
  res.end(bytes);
});
await new Promise((r) => puente.listen(0, "127.0.0.1", r));

process.env.QR_WORKER_URL = `http://127.0.0.1:${puente.address().port}`;
process.env.QR_SESSION_ID = SID;
process.env.QR_WORKER_TOKEN = TOKEN;
process.env.QR_WORKER_SIGNING_SECRET = FIRMA;
process.env.SEND_MODE = "dry";
const raiz = new URL("../agente-wa/src/", import.meta.url);
const { recibirArchivoWa, continuarDocumentoWa } = await import(new URL("documentosWa.js", raiz));
const { alcancePorRol } = await import(new URL("herramientas.js", raiz));

const ctx = { accountId: Number(accountId), numero, tipo: "ofertante", usuario: { id: 1, rol: "admin" }, alcance: alcancePorRol({ rol: "admin" }) };
const respuestas = [];
respuestas.push(await recibirArchivoWa({ type: "document", text: null, media: { media_id: "MEDIAE2E001", mime_type: mime, file_name: fileName, size_bytes: bytes.length } }, ctx));
for (const t of JSON.parse(respuestasJson || "[]")) respuestas.push(await continuarDocumentoWa(t, ctx));
puente.close();
console.log(JSON.stringify({ respuestas, descargas, rechazos_puente: rechazos }));
