# Journey del oferente — Incremento 2

Cierre de la **brecha 3** del journey del oferente (ver propuesta de diseño aprobada, 19 dic 2026, paso 15):
**versionado y aprobación de propuestas**. Extensión **aditiva y reversible** sobre la instancia PHP principal
(http://localhost/licitapp-app/). No se tocó la copia `licitadorappcopia20261219` ni los respaldos del Escritorio.
Sin commits, sin push, sin PR. La migración `042` **no se aplicó** a la base real (solo queda el `.sql`); el test
harness sí la aplica a la base `*_test`.

## Qué resuelve

Hasta ahora la carpeta de oferta tenía requisitos/criterios (`oferta_items`), datos (`oferta_datos`) y documentos
subidos (`cuenta_documentos tipo='propuesta'`), pero **no** un borrador de propuesta con versiones, estados y
aprobación. Ahora cada licitación puede tener hasta tres propuestas —**técnica, económica y administrativa**—, cada
una como un objeto con:

- **Estados**: `borrador → en_revision → aprobada` (y `descartada` desde cualquiera, con reapertura a `borrador`).
- **Versiones sucesivas**: cada guardado agrega una versión nueva; el **historial NO se sobrescribe** (tabla
  append-only). La "versión actual" es la última guardada.
- **Aprobación explícita del oferente**: aprobar exige confirmación (en WhatsApp/API, `confirmado:true`), fija la
  versión aprobada, quién aprobó y cuándo. **Editar el contenido tras aprobar crea una versión nueva y reabre la
  propuesta a `borrador`** (la aprobación era de un contenido concreto); la versión aprobada queda en el historial.
- **Trazabilidad**: cada versión guarda autor, fecha, número de versión, origen (panel/claude) y los **insumos** de los
  que sale el borrador (JSON libre: requisitos, criterios, notas que usó el agente).

Transiciones y validaciones son **deterministas** (PHP testeable); el agente explica y redacta, no gobierna el estado.

## Transiciones permitidas

```
borrador      → en_revision, descartada
en_revision   → aprobada (requiere confirmación), borrador, descartada
aprobada      → borrador (reabrir), descartada           [limpia la aprobación]
descartada    → borrador, en_revision
guardar versión (cualquier estado) → borrador            [sube version_actual, limpia la aprobación]
```

## Migración (aditiva, reversible)

`sql/042_propuestas_oferta.sql` — dos tablas nuevas, nada se altera de lo existente:

- `oferta_propuestas`: una fila por `(account_id, licitacion_id, tipo)` con estado, `version_actual`,
  `version_aprobada`, `aprobada_por`, `aprobada_at`. FKs `ON DELETE CASCADE` a `accounts` y `licitaciones`.
- `oferta_propuesta_versiones`: **append-only**; una fila por versión con `contenido`, `estado_al_crear`, `insumos`
  (JSON), autoría y origen. Único `(propuesta_id, version)`.

**Rollback** (en este orden, por la FK):

```sql
DROP TABLE IF EXISTS oferta_propuesta_versiones;
DROP TABLE IF EXISTS oferta_propuestas;
```

Idempotente (`CREATE TABLE IF NOT EXISTS`). Tablas nuevas y chicas: `ALTER` no aplica; no toca `licitaciones` (~500K).
Se usa el número **042** (040/041 ya usados; **043 reservado para otra brecha**, no se tocó).

## Archivos tocados

**Nuevos**

- `sql/042_propuestas_oferta.sql` — migración.
- `config/propuestas.php` — servicio: `propuestasDeOferta`, `propuestaPorId/PorTipo`, `versionesPropuesta`,
  `versionPropuesta`, `guardarVersionPropuesta`, `cambiarEstadoPropuesta`, `aplicarEstadoPropuesta`,
  `transicionPropuestaValida`, `propuestasParaApi`; consts `TIPOS_PROPUESTA`, `ESTADOS_PROPUESTA`.
- `public/api/v1/propuestas.php` — GET (`cuentas:leer`): lista estado/versión/aprobación; con `contenido=1` incluye el
  texto actual, insumos e historial.
- `public/api/v1/propuesta.php` — POST (`cuentas:escribir`): guarda una versión nueva o cambia de estado
  (`aprobada` exige `confirmado`).
- `tests/propuestas.php` — 27 verificaciones (verde).

**Modificados**

- `config/ofertas.php` — `sePuedeDeshacer` y `deshacerActividad` extendidos para la entidad `propuesta` (deshacer de
  cambios de estado; las versiones **no** se deshacen: el historial es permanente).
- `config/api_permisos.php` — rutas `propuestas.php` (GET) y `propuesta.php` (POST).
- `config/vistas_cuentas.php` — `textoActividadFila`: textos legibles para `propuesta.creado/version/cambio` y estados.
- `public/panel/oferta.php` — sección **Propuestas** (3 tipos) con estado, versión, aprobación, editor de versión
  nueva, botones de transición válidos e historial.
- `public/panel/oferta_accion.php` — acciones `guardar_propuesta` y `estado_propuesta` (en el panel actúa la persona:
  aprobar no pide otra confirmación).
- `public/assets/panel.css` — estilos de la sección Propuestas.
- `agente-wa/src/herramientas.js` — tres herramientas: `ver_propuestas` (lectura), `guardar_propuesta` (acción +
  confirmación), `cambiar_estado_propuesta` (acción + confirmación; aprobar incluido).
- `agente-wa/test/herramientas.test.mjs` — 6 tests nuevos de ruteo/permisos/confirmación.
- `tests/run.php` — registra `propuestas.php`.

## Aislamiento y permisos

Todo filtra por `account_id`. La escritura por API exige key personal con `cuentas:escribir` (`autorApi`); el panel,
sesión. En WhatsApp: un **miembro** solo lee (`ver_propuestas`); escribir/aprobar es de admin/superadmin, con
confirmación explícita (guardarraíles deterministas del agente). El test cubre que una empresa no ve ni lee por id la
propuesta de otra.

## Cómo probarlo

**Panel** (http://localhost/licitapp-app/): abre la carpeta de una licitación desde Seguimiento/Buscar
(`panel/oferta.php?codigo=…`). Baja a **Propuestas**: redacta la técnica → *Guardar versión* (queda v1, borrador);
vuelve a guardar → v2, y el *Historial* muestra ambas. *Enviar a revisión* → *Aprobar* (fija "Aprobada v2 · persona ·
fecha"). Edita y guarda otra vez → v3 en borrador (la aprobación se limpia, pero v2 sigue en el historial). Deshaz un
cambio de estado desde la **Bitácora**.

**API / agente**:

- `GET /api/v1/propuestas.php?codigo=1234-56-LE26&contenido=1` → estados, versión actual, aprobación e historial.
- `POST /api/v1/propuesta.php` con `{codigo,tipo,contenido,insumos}` guarda una versión; con `{codigo,tipo,estado}`
  cambia de estado (`estado:"aprobada"` exige `confirmado:true`).
- WhatsApp: `ver_propuestas`, `guardar_propuesta`, `cambiar_estado_propuesta` (validaciones sucesivas: el oferente
  revisa → corrige → aprueba, con "sí" explícito).

## Tests (resultados reales)

- `tests/propuestas.php` — **27/27 verde** (versiones append-only, estados, aprobación con confirmación, reapertura,
  deshacer, trazabilidad, aislamiento, validaciones).
- `agente-wa`: `npm test` — **44/44 verde** (6 nuevos de propuestas).
- Suite completa (`tests/run.php`): pasa todo **salvo los 2 fallos PREEXISTENTES ya conocidos**, idénticos al baseline y
  no relacionados con este trabajo:
  - `compra_agil.php` (3/111): dependen de config de Google Chat / enlaces del panel.
  - `alertas.php` (3/37): mismas causas (Google Chat / enlaces del panel).

## Pendiente / fuera de alcance

- El servidor MCP (`mcp/src`) no se extendió; los endpoints `propuestas.php`/`propuesta.php` ya quedan listos para
  exponerle herramientas equivalentes si se decide.
- La migración `042` queda sin aplicar a la base real (el usuario la aplica).
