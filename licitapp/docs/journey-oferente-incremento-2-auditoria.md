# Journey del oferente — Auditoría final de inadmisibilidad (brecha 4, la última)

Cierre de la **brecha 4** del journey del oferente (ver propuesta de diseño aprobada, 19 dic 2026, **paso 17**):
**auditoría final de inadmisibilidad previa al cierre**. Extensión **aditiva y reversible** sobre la instancia PHP
principal (http://localhost/licitapp-app/). No se tocó la copia `licitadorappcopia20261219` ni los respaldos del
Escritorio. Sin commits, sin push, sin PR. La migración `043` **no se aplicó** a la base real (solo queda el `.sql`); el
harness de tests sí la aplica a la base `*_test`. Se usa el número **043** (040/041/042 ya usados; **no se renumeró**).

## Qué resuelve

Hasta ahora la carpeta de oferta tenía checklist (`oferta_items`), datos/garantía (`oferta_datos`), viabilidad en 4 ejes
(incremento 1) y propuestas versionadas/aprobadas (incremento 2), pero **faltaba consolidar un informe previo al envío**
que dijera, de forma determinista, si la oferta corre riesgo de ser declarada **inadmisible**. Ahora, antes del cierre,
una **revisión integral** verifica el cumplimiento de los requisitos **OBLIGATORIOS** y **alerta** sobre las posibles
causales de inadmisibilidad, **reutilizando** lo que ya existe (no duplica el checklist, la viabilidad ni las
propuestas).

Causales que evalúa (cada una cita **qué** falta, **de dónde** sale y **por qué**):

- **Requisitos excluyentes pendientes** → documentos/anexos/declaraciones juradas obligatorias sin acreditar (`bloquea`).
- **Garantía de seriedad**: exigida por las bases pero no registrada (`revisar`); registrada pero que **vence antes del
  cierre** (`bloquea`).
- **Incoherencias** entre la propuesta económica y los anexos: monto a ofertar sin monto de garantía; propuesta económica
  sin monto en la carpeta (`revisar`).
- **Propuestas sin aprobar** (técnica/económica/administrativa existentes que no están `aprobada`) (`revisar`).
- **Plazo**: cierre vencido (`bloquea`); sin fecha de cierre o checklist sin requisitos cargados (`revisar`).

**Resultado determinista**: estado global `admisible` / `revisar` / `no_admisible`, la lista de causales con su severidad
(`bloquea` = haría inadmisible; `revisar` = verificar) y su cita de fuente, un resumen, y **trazabilidad** (versión de la
regla `v1`, foto de insumos y causales, fecha). El agente **explica** y **avisa**; no inventa números ni gobierna el
estado. Todo sale de `oferta_items` + `oferta_datos` + `oferta_propuestas`, filtrado por `account_id`.

## Migración (aditiva, reversible)

`sql/043_auditoria_inadmisibilidad.sql` — solo agrega columnas NULL a `oferta_datos` (mismo patrón que la viabilidad en
041; tabla chica, `ALTER` normal). No cambia columnas existentes (incluidas `viab_*`) ni el flujo de
`guardarDatosOferta`. Columnas: `audit_estado`, `audit_bloqueos`, `audit_causales_total`, `audit_resumen`,
`audit_regla_version`, `audit_inputs`, `audit_actualizado_por`, `audit_actualizado_at`.

**Rollback** (documentado en el encabezado del `.sql`):

```sql
ALTER TABLE oferta_datos
  DROP COLUMN audit_estado, DROP COLUMN audit_bloqueos, DROP COLUMN audit_causales_total,
  DROP COLUMN audit_resumen, DROP COLUMN audit_regla_version, DROP COLUMN audit_inputs,
  DROP COLUMN audit_actualizado_por, DROP COLUMN audit_actualizado_at;
```

**La migración 043 queda sin aplicar a la base real (la aplica el usuario).**

## Archivos tocados

**Nuevos**

- `sql/043_auditoria_inadmisibilidad.sql` — migración (columnas `audit_*` en `oferta_datos`).
- `config/auditoria_inadmisibilidad.php` — servicio determinista: `auditarInadmisibilidad()`, `guardarAuditoria()`,
  `auditoriaGuardada()`, `auditarYGuardarInadmisibilidad()`, `auditoriaParaApi()`, `auditoriaResumenAlerta()`,
  `auditoriaFuenteItem()`; consts `AUDITORIA_REGLA_VERSION='v1'`, `AUDITORIA_ESTADOS`, `AUDITORIA_SEVERIDAD`.
- `public/api/v1/auditoria.php` — GET (`cuentas:leer`): auditoría de solo lectura (no persiste) para el agente/MCP.
- `tests/auditoria_inadmisibilidad.php` — 22 verificaciones (verde).

**Modificados**

- `config/api_permisos.php` — ruta `auditoria.php` (GET, `cuentas:leer`).
- `public/panel/oferta.php` — recalcula y **persiste** la auditoría al abrir la carpeta, y muestra la sección
  **Auditoría de inadmisibilidad** (estado + causales con severidad y fuente).
- `public/assets/panel.css` — estilos de la sección de auditoría (reusa los semáforos de la viabilidad).
- `config/agente_wa.php` — `revisarAlertasWa()` adjunta la auditoría al **aviso de cierre próximo** (`motivo=proximo`) y
  la persiste. Cambio **estrictamente aditivo** (clave `auditoria` en el cambio; no altera `motivo`/`nueva_referencia`);
  si la auditoría falla, el aviso de cierre se envía igual.
- `agente-wa/src/herramientas.js` — herramienta de lectura `auditar_inadmisibilidad` (GET `auditoria.php`).
- `agente-wa/src/poller.js` — `construirMensajeAlerta()` agrega la línea de auditoría al aviso de cierre si viene
  adjunta; `lineaAuditoria()` (exportada y testeada).
- `agente-wa/test/herramientas.test.mjs` — 2 tests nuevos (ruteo de la tool + visibilidad por rol).
- `agente-wa/test/poller.test.mjs` — 2 tests nuevos (la auditoría en el aviso de cierre + `lineaAuditoria`).
- `tests/run.php` — registra `auditoria_inadmisibilidad.php`.

## Aislamiento y permisos

Todo filtra por `account_id`: la carpeta (items, datos, propuestas) siempre se lee de la cuenta, aunque el código sea de
una licitación pública compartida (el test cubre que otra empresa audita el mismo código sobre **su** carpeta, distinta).
La lectura por API exige key personal con `cuentas:leer`; el panel, sesión. El aviso proactivo de WhatsApp respeta el
**consentimiento vigente** por (cuenta, número) ya existente (la auditoría viaja dentro del aviso de cierre, que pasa por
ese gate). La auditoría es **de solo lectura**: no registra bitácora ni mueve el seguimiento; solo persiste la foto en
`audit_*` para trazabilidad.

## Cómo probarlo

**Panel** (http://localhost/licitapp-app/): abre la carpeta de una licitación desde Seguimiento/Buscar
(`panel/oferta.php?codigo=…`). Bajo la viabilidad aparece **Auditoría de inadmisibilidad** con el estado
(Admisible / Revisar / No admisible) y las causales, cada una con su severidad y la cita de su fuente. Carga un requisito
excluyente y déjalo pendiente → la auditoría pasa a **No admisible** y lo lista; márcalo listo → desaparece la causal.
Registra una garantía que vence antes del cierre → **No admisible** por garantía vencida. Deja una propuesta en borrador
→ aparece "sin aprobar"; apruébala → desaparece.

**API / agente**:

- `GET /api/v1/auditoria.php?codigo=1234-56-LE26` → estado, bloqueos, causales (con severidad y fuente) y resumen.
- WhatsApp: `auditar_inadmisibilidad` responde si la oferta está lista o con qué riesgo. Y el **aviso de cierre próximo**
  (poller) llega con la **alerta final**: p. ej. "⏰ … cierra pronto … ⛔ No admisible aún (1 causal que bloquea).
  Pendiente: Requisito excluyente pendiente: …".

## Tests (resultados reales)

- `tests/auditoria_inadmisibilidad.php` — **22/22 verde** (causales, estado global, severidad, trazabilidad/inputs,
  persistencia en `audit_*`, resumen del aviso, forma API, aislamiento entre empresas).
- `agente-wa`: `npm test` — **48/48 verde** (4 nuevos: ruteo y visibilidad de `auditar_inadmisibilidad`, la auditoría en
  el aviso de cierre, `lineaAuditoria`). Antes eran 44.
- Suite PHP completa (`tests/run.php`): pasa todo **salvo los 2 fallos PREEXISTENTES ya conocidos**, idénticos al baseline
  y no relacionados con este trabajo:
  - `compra_agil.php` (3/111): dependen de config de Google Chat / enlaces del panel.
  - `alertas.php` (3/37): mismas causas (Google Chat / enlaces del panel).
- `tests/agente_wa.php` sigue **50/50 verde** (el cambio aditivo de `revisarAlertasWa` no rompe el aviso de cierre) y
  `tests/permisos_api.php` **405/405** (la nueva ruta no abre permisos).

## Pendiente / fuera de alcance

- El servidor MCP (`mcp/src`) no se extendió; `auditoria.php` ya queda listo para exponerle una herramienta equivalente.
- La migración `043` queda sin aplicar a la base real (la aplica el usuario).
- El panel **muestra y alerta**; no **bloquea** por software el cambio de estado a "postulada" (se mantuvo aditivo y
  reversible). El guardarraíl de confirmación de las etapas de cierre sigue vigente.
