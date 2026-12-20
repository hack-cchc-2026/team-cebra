# Journey del oferente — incremento 10: la propuesta comercial en 3 fases

Fecha: 20-12-2026 · Instancia: `licitapp` (http://localhost/licitapp-app/public/) · Estado: **activo** (052 aplicada, agente recargado).

Extiende el incremento 8 (borrador comercial, PPT, enlace en vivo, versiones y aprobación) y el 9 (flujo comercial por
WhatsApp). No reemplaza nada: las versiones siguen siendo `oferta_propuesta_versiones` (append-only), los enlaces siguen
siendo `propuesta_enlaces` y el estado `borrador/en_revision/aprobada` se mantiene coherente con la fase.

## El proceso

| Fase | Qué es | Cómo se avanza |
|---|---|---|
| **1 · Borrador e iteración con IA** | La persona pide cambios a la IA («hazla más corta», «refuerza la experiencia en obras viales»). Cada ronda es una versión nueva con una **nota breve de qué cambió y por qué**. Se puede volver a cualquier ronda (crea otra versión; nada se borra). | «Enviar a validación» (panel) o `enviar_maqueta_validacion` (WhatsApp, con «sí»). |
| **2 · Maqueta y validación** | Se congela **una versión** y el **SHA-256 de su texto**. Maqueta sobria (sin KV: blanco y negro, una columna, imprimible a PDF). Valida un administrador (panel o WhatsApp) o el cliente por un **enlace de validación**. | Validación **aprobada** → queda quién y cuándo; recién entonces se habilita la Fase 3. **Observaciones** → vuelve sola a la Fase 1 (registrado). |
| **3 · Pieza final con KV oficial** | PPT y página con el KV oficial y el sello «Versión final vN · Validada por X el …». **Texto congelado.** | «Producir pieza final» (solo administradores). Para cambiar texto hay que volver a la Fase 1 o 2 (con motivo) y validar de nuevo. |

- **La fase se ve** en la carpeta de oferta, en la página de la propuesta (pasos 1-2-3 y «qué sigue»), en el enlace en vivo
  (sello de fase) y por WhatsApp (`fase_propuesta_comercial`).
- **Avanzar siempre es una acción explícita.** Volver queda en `propuesta_fase_eventos` (desde, hacia, tipo, motivo, quién,
  cuándo) y en la bitácora de la cuenta («Propuesta comercial: Fase 2 → Fase 1 (observaciones)»).
- En las Fases 2 y 3 **no se puede** iterar, volver a una ronda ni regenerar: el sistema pide volver primero a la Fase 1.

## Decisiones de producto (no obvias) que tomé

1. **Quién valida.** Internamente, solo **administradores** de la cuenta (rol `admin`). Externamente, el **cliente** por el
   enlace de validación, dejando su nombre (obligatorio) y su correo (opcional). Un administrador puede validar una
   propuesta que él mismo iteró (los equipos son chicos); queda registrado quién fue.
2. **Quién itera.** En el panel, cualquier persona de la cuenta (igual que hoy cualquiera edita la carpeta). Por WhatsApp,
   solo administradores (regla vigente del agente: los miembros solo leen).
3. **Quién produce la pieza final o reabre una Fase 3.** Solo administradores. Volver de la 2 a la 1 lo puede hacer
   cualquiera de la cuenta (no anula nada aprobado).
4. **Una decisión por enlace de validación.** El formulario va ligado al enlace, a la versión y al hash del texto que se
   mostró (clave HMAC). Si la propuesta cambió de versión o de fase, el enlace lo dice y ya no acepta decisiones.
5. **La validación no avanza sola a la Fase 3.** Validada, la propuesta queda «aprobada» en la Fase 2 hasta que un
   administrador produce la pieza final.
6. **KV oficial = el de Licitadorapp** (azul `#0067D8`, naranja `#E64101`, logo aprobado; `docs/paleta-marca.md`). Las cuentas
   aún no tienen marca propia cargada (no hay logo ni paleta por cuenta en la base). Si se agrega, `KV_OFICIAL` y el render
   final son el punto de extensión.
7. **Qué es el «texto aprobado».** El texto completo del borrador (`textoBorradorComercial`): redacción, criterios con sus
   argumentos, costos y referencias (precios/condiciones), supuestos y faltantes. Su SHA-256 se guarda al enviar a
   validar, en cada validación y en la pieza final.
8. **Qué toca la IA.** Solo la **redacción**: título, resumen ejecutivo, propuesta de valor (1-6 frases), enfoque, alcance,
   cierre y el argumento de cada criterio. No toca costos, evidencia, fuentes ni datos de la licitación. **Una ronda que trae
   cifras que no están en los datos se rechaza** y no se guarda (control en PHP, además de la instrucción al modelo).
9. **Por WhatsApp el pedido a la IA es el mensaje real del usuario**, no la paráfrasis del modelo (si el mensaje no pide un
   cambio concreto, no se itera).
10. **Compatibilidad con los botones del incremento 8.** Con la 052, «Pedir revisión» = enviar a validación, «Aprobar» =
    validación interna (y desde la Fase 1 se niega: primero la maqueta), «Volver a borrador» = volver a la Fase 1 con motivo
    registrado. En la UI se reemplazaron por las acciones de fase; «Descartar» sigue igual.

## Texto congelado (Fase 3)

`producirPiezaFinal()` solo produce si:
1. hay una validación **aprobada** y **vigente** de la versión actual;
2. el hash del texto de esa versión es **idéntico** al validado;
3. cada párrafo aprobado (redacción + argumento de cada criterio) aparece **íntegro** en el texto extraído del PPT final y
   en el de la página final (en la pieza final no se recorta nada; en el PPT de trabajo sí se resume).

El resultado (hashes, párrafos verificados, faltantes) queda en `propuesta_finales.verificacion`. La descarga del PPT final
(`propuesta_pptx.php?final=1`) **vuelve a verificar** en cada descarga y responde 409 si algo cambió. Los tests alteran el
texto en la base por fuera del flujo y comprueban que la Fase 3 se niega.

## IA (redactor)

Licitapp (PHP) no tiene LLM. Cada ronda la redacta el **agente de WhatsApp** en `POST /propuesta/redactar` (solo desde la
misma máquina y con `AGENTE_WA_TOKEN`), con el mismo proveedor que usa el agente (hoy DeepSeek). Así el panel y WhatsApp
usan la misma IA y la misma regla. Licitapp vuelve a validar la respuesta (largos, tipos, cifras) y recién ahí guarda.
`PROPUESTA_IA_SERVICIO` permite cambiar la URL (`0` lo desactiva; en la base `_test` se usa un redactor simulado).

## WhatsApp

| Herramienta | Tipo | Notas |
|---|---|---|
| `fase_propuesta_comercial` | lectura | Fase, rondas con nota y pedido, validación, observaciones, pieza final, qué sigue. |
| `iterar_propuesta_comercial` | acción sin «sí» (reversible) | Usa el mensaje real del usuario. Respuesta armada por el sistema con la nota de la ronda. |
| `volver_ronda_propuesta_comercial` | acción sin «sí» (reversible) | Solo si el usuario pidió volver a una ronda/versión. |
| `enviar_maqueta_validacion` | acción con «sí» | Fase 1 → 2 + enlace de validación; entrega la URL pública vigente (nunca localhost: si no hay túnel, no cambia de fase). |
| `validar_propuesta_comercial` | acción con «sí» | Validación interna (aprobada u observaciones). |
| `producir_pieza_final` | acción con «sí» | Fase 2 → 3; entrega la URL pública de la pieza final. |
| `volver_fase_propuesta_comercial` | acción con «sí» | Con motivo; anula validación y pieza final vigentes. |

Todas son solo para cuentas **ofertantes**; un miembro solo ve la de lectura. **Avisos proactivos** (cada minuto, `cicloAvisosFase`):
cuando el **cliente** valida u observa por el enlace, se avisa a quien creó ese enlace; cuando un administrador produce la
pieza final en el panel, se avisa a quien envió la maqueta a validar (si es otra persona), **con su enlace en vivo creado una
sola vez** (token cifrado para reintentar sin duplicar). Solo a quien tiene número, agente activo y consentimiento vigente;
solo cuenta como avisado con `message_id` del puente; en `SEND_MODE=dry` nada se marca.

Ejemplo (respuestas armadas por el sistema):
```
Julián: en la 7001-1-LE26 hazla más corta
Agente:   ✏️ Ronda 6 de la propuesta de 7001-1-LE26 lista (Fase 1). Qué cambió: Acorté el resumen…
          La ronda 5 quedó en el historial: si prefieres volver a ella, dime «vuelve a la ronda 5». …
Julián: envíala a validación   →  (pide «sí»)  →  🧾 Maqueta … (Fase 2, versión 6):  https://<túnel>/propuesta.php?t=…
[el cliente aprueba en el enlace]
Agente:   ✅ Marta Cliente validó la maqueta de … (versión 6). Ya puedes producir la pieza final con el KV oficial…
Julián: produce la pieza final →  (pide «sí»)  →  🎨 Pieza final de 7001-1-LE26 lista (Fase 3, versión 6, KV oficial; texto idéntico al aprobado): https://<túnel>/propuesta.php?t=…
```

## API (`propuesta_comercial_accion.php`, `cuentas:escribir`)

Nuevas acciones: `iterar {instruccion}`, `restaurar {version}`, `a_validacion {dias?}` (devuelve `url` del enlace de
validación), `enlace_validacion {dias?}`, `validar {decision, observaciones?}`, `final` (devuelve `url` de la pieza final),
`volver_fase {hacia, motivo}`. `propuesta_comercial.php` (GET) suma `fases`. Servicio del agente
(`agente_wa_comercial.php`, token): `revisar_avisos_fase` y `confirmar_aviso_fase {evento_id, ok}`.

## Migración 052 (aditiva)

`sql/052_propuesta_comercial_fases.sql`: tablas `propuesta_comercial_flujo`, `propuesta_fase_eventos`, `propuesta_rondas`,
`propuesta_validaciones`, `propuesta_finales` y la columna `propuesta_enlaces.proposito` (`lectura` por defecto). La 051 quedó
reservada para «montos trazables» (otro worker). Rollback en la cabecera del archivo. Sin la 052 el código sigue como en el
incremento 8 (todo tolera su ausencia).

## Archivos

- **Nuevos:** `config/propuesta_fases.php`, `public/panel/propuesta_maqueta.php`, `public/assets/propuesta-maqueta.css`,
  `agente-wa/src/propuestaFases.js`, `agente-wa/src/redaccionPropuesta.js`, `tests/propuesta_fases.php`,
  `agente-wa/test/propuestaFases.test.mjs`, `sql/052_propuesta_comercial_fases.sql`, este documento.
- **Modificados:** `config/propuesta_comercial.php` (capa de redacción, ronda al generar, regenerar solo en Fase 1),
  `config/vistas_propuesta_comercial.php` (resumen ejecutivo, modos borrador/maqueta/final, sello de fase y de validación),
  `config/pptx_propuesta.php` (lámina de resumen ejecutivo, modo final sin recortes y criterios paginados),
  `config/propuesta_enlaces.php` (`proposito`), `config/vistas_cuentas.php` (bitácora), `public/propuesta.php` (maqueta +
  formulario de validación, final con KV), `public/panel/propuesta_comercial.php` (fases, IA, rondas, validaciones),
  `public/panel/oferta.php`, `public/panel/oferta_accion.php`, `public/panel/propuesta_pptx.php` (`final=1`),
  `public/api/v1/propuesta_comercial*.php`, `public/api/v1/agente_wa_comercial.php`, `public/assets/propuesta-vivo.css`,
  `agente-wa/src/{index,herramientas,agente}.js`, `tests/propuesta_comercial.php` (10 láminas; regenerar exige Fase 1),
  `tests/run.php`, `.env.example`, `../.gitignore` (respaldo).

## Pruebas

- `tests/propuesta_fases.php`: **72/72**. Transiciones (solo explícitas, bloqueos por fase), rondas con nota y pedido, volver a
  una ronda, cifras inventadas rechazadas, miembro no valida ni produce, observaciones → Fase 1 registrado, validación del
  cliente por enlace (clave ligada a versión y hash, una decisión, confirmación de revisión, IP como HMAC, 405 en enlaces de
  lectura), Fase 3 bloqueada sin validación, texto alterado → no produce, párrafos íntegros en PPT y página, sello final,
  reabrir con motivo, panel, API, aislamiento entre cuentas y avisos de WhatsApp (URL pública, sin duplicar enlace, sin
  envíos reales).
- `tests/propuesta_comercial.php`: 90/90 (ajustado: 10 láminas; regenerar una propuesta aprobada exige volver a la Fase 1).
- `tests/run.php`: sin fallas nuevas; siguen las preexistentes de `compra_agil.php` (3/111) y `alertas.php` (3/37).
- Agente `npm test`: **117/117** (10 nuevas: herramientas, permisos, confirmación, pedido real, URL pública, redactor,
  endpoint con token y ciclo de avisos). LLM y puente simulados.

## Despliegue realizado (20-12-2026)

- **Respaldo:** `storage/backups-incremento10/` (esquema completo, datos de `oferta_propuestas`, `oferta_propuesta_versiones`,
  `propuesta_enlaces`, `propuesta_enlace_accesos`, `actividad`, y `.env`), permisos 600, fuera de git.
- **052 aplicada** en `licitapp_mcp` con `mysql` (como la 049 y la 050, sin fila en `schema_migrations`; usa `IF NOT EXISTS`).
- **Recarga:** solo el agente (`launchctl kickstart -k gui/$UID/com.licitapp.agente-wa`). Apache no se recargó (opcache
  revalida cada 2 s). No se tocó qr-worker, web8081 ni el túnel.
- **Verificado:** agente `/health` ok (deepseek, live); `/url-publica` 200; `/propuesta/redactar` 401 sin token y, con token,
  una ronda real con datos ficticios devolvió JSON válido sin cifras nuevas; Apache 200; `/propuesta.php` sin token 404;
  la página de la propuesta real (9992-21-LP26) se renderiza en Fase 1 con IA, rondas y resumen ejecutivo (solo lectura:
  no se creó ninguna versión, fase ni enlace en la base real).

## Límites conocidos

- La maqueta en PDF es «Guardar como PDF» del navegador (sin generador de PDF en el servidor).
- Las versiones anteriores a la 052 no tienen nota de ronda: el historial lo dice. Su redacción se arma desde los datos.
- La fase de las propuestas existentes se deduce del estado la primera vez (borrador/descartada = 1, en revisión/aprobada = 2);
  una aprobada antes de la 052 **no** cuenta como validación para la Fase 3 (no tiene hash ni validador registrado).
- Los avisos de fase dejan de insistir tras 10 intentos fallidos o 7 días.
