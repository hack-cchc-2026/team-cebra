/** URL pública vigente (relectura del archivo del túnel) y red de seguridad contra enlaces internos. */
import { test } from "node:test";
import assert from "node:assert/strict";
import { writeFileSync, mkdtempSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";

const dir = mkdtempSync(path.join(tmpdir(), "urlpub-"));
const archivo = path.join(dir, "url.txt");
process.env.URL_PUBLICA_ARCHIVO = archivo;
process.env.URL_PUBLICA = "";
const u = await import("../src/urlPublica.js");

test("solo HTTPS con host público", () => {
  for (const x of ["https://abc.tunel.example.com", "https://app.licitador.app/base", "https://8.8.8.8"]) assert.ok(u.esUrlPublica(x), x);
  for (const x of ["http://abc.tunel.example.com", "https://localhost", "https://127.0.0.1:8081", "https://192.168.0.2", "https://10.1.2.3", "https://172.20.0.1", "https://mac.local", "https://intranet", ""]) {
    assert.ok(!u.esUrlPublica(x), x);
  }
});

test("relee el archivo del túnel en cada consulta: un cambio de URL se ve sin reiniciar", () => {
  writeFileSync(archivo, "https://primera.tunel.example.com\n");
  assert.equal(u.urlPublicaVigente(), "https://primera.tunel.example.com");
  writeFileSync(archivo, "https://segunda.tunel.example.com/");
  assert.equal(u.urlPublicaVigente(), "https://segunda.tunel.example.com");
  writeFileSync(archivo, "http://localhost:8081");
  assert.equal(u.urlPublicaVigente(), "", "una URL interna no cuenta");
  rmSync(archivo);
  assert.equal(u.urlPublicaVigente(), "", "sin archivo, sin URL");
});

test("ningún texto saliente conserva URLs internas", () => {
  const t = "Mira http://localhost/experimentacion%20licitacion/public/propuesta.php?t=abc y http://127.0.0.1:8081/panel o https://192.168.1.5/x; la buena: https://ok.tunel.example.com/propuesta.php?t=z";
  const r = u.sinUrlsLocales(t);
  assert.ok(r.cambiado);
  assert.doesNotMatch(r.texto, /localhost|127\.0\.0\.1|192\.168/);
  assert.match(r.texto, /https:\/\/ok\.tunel\.example\.com\/propuesta\.php\?t=z/);
  assert.equal(u.sinUrlsLocales("sin enlaces").cambiado, false);
});
