# Journey del oferente — Incremento 1

Cierre de 2 brechas del journey del oferente (ver propuesta de diseño aprobada, 19 dic 2026) como extensiones
**aditivas y reversibles** sobre la instancia PHP principal. No se tocó la copia ni los respaldos. Sin commits.

## 1) Consentimiento explícito de WhatsApp (paso 2, P0)

El consentimiento era implícito (dejar el número encendía el agente). Ahora queda un registro **append-only** de
opt-in/opt-out por número y cuenta, con fecha, origen y versión del texto (Ley 21.719). El consentimiento *vigente*
de un número es su último evento. **El agente solo envía notificaciones proactivas a números con opt-in vigente**:
el gate es determinista y server-side, en `revisarAlertasWa()` (lo consume el poller del agente Node).

- Migración: `sql/040_consentimiento_wa.sql` — tabla nueva `whatsapp_consentimiento`. Rollback: `DROP TABLE whatsapp_consentimiento`.
- Servicio: `config/agente_wa.php` — `registrarConsentimientoWa()`, `consentimientoWaVigente()`, `tieneConsentimientoWaVigente()`,
  `historialConsentimientoWa()`, const `CONSENTIMIENTO_WA_VERSION`. Gate añadido en `revisarAlertasWa()`.
- Alta: `config/plataforma.php` (`crearEmpresa`) registra el opt-in al crear la empresa con WhatsApp (origen registro/plataforma).
- UI: `public/panel/agente_wa.php` — encender el agente deja opt-in; apagarlo o quitar el número, opt-out; columna
  "Consentimiento" (otorgado/revocado + fecha y origen) en la tabla de números. CSS en `public/assets/panel.css`.
- Agente: integra sin cambios de lógica; el gate server-side protege cualquier cliente.

## 2) Viabilidad en 4 ejes (paso 9, P1)

Diagnóstico **determinista** por ejes técnico / económico / operativo / documental, con semáforo (verde/amarillo/rojo),
motivo citado por eje y **Go/No-Go** derivado (un eje rojo → no_go; algún amarillo → revisar; todos verdes → go). Cruza
el perfil de la cuenta (afinidad), la licitación y la carpeta de oferta. El agente lo explica; no inventa números. Se
persiste con trazabilidad (versión de regla + foto de insumos y señales por eje).

- Migración: `sql/041_viabilidad_oferta.sql` — columnas `viab_*` en `oferta_datos`. Rollback: `ALTER TABLE oferta_datos DROP COLUMN ...`.
- Servicio: `config/viabilidad.php` — `diagnosticarViabilidad()`, `guardarViabilidad()`, `viabilidadGuardada()`,
  `diagnosticarYGuardarViabilidad()`, const `VIABILIDAD_REGLA_VERSION='v1'`.
- UI: `public/panel/oferta.php` recalcula y persiste al abrir la carpeta y muestra el semáforo de 4 ejes + Go/No-Go. CSS en `public/assets/panel.css`.
- API: `public/api/v1/analizar.php` incluye `viabilidad` (lectura; lo ve el agente WA y el MCP vía `analizar_licitacion`).
  `public/api/v1/viabilidad.php` (POST, `cuentas:escribir`) calcula y persiste; ruta en `config/api_permisos.php`.
- Agente: descripción de `analizar_licitacion` (agente-wa/src/herramientas.js) actualizada para explicar el Go/No-Go.

## Aislamiento y permisos

Todo filtra por `account_id`/número (consentimiento y viabilidad por cuenta; el gate de alertas evalúa por cuenta+número).
La escritura por API exige `cuentas:escribir`; el panel, sesión. Migraciones aditivas con rollback simple.

## Cómo probarlo en el navegador (http://localhost/licitapp-app/)

Consentimiento: Configuración → Agente de WhatsApp. Asigna un número y **Enciende** el agente a una persona → la
columna "Consentimiento" muestra *Otorgado* con fecha/origen; **Apaga** o quita el número → *Revocado*. Solo los
números *Otorgado* reciben avisos proactivos del poller.

Viabilidad: abre la carpeta de una licitación afín desde Seguimiento/Buscar (`panel/oferta.php?codigo=…`). Arriba de la
carpeta aparece **Viabilidad en 4 ejes** con el semáforo por eje y el Go/No-Go. Carga requisitos/garantía y vuelve a
abrir: el eje documental y el Go/No-Go cambian (p. ej. excluyente pendiente con cierre cercano → documental rojo → No-Go).
Por WhatsApp/Claude, `analizar_licitacion`/`analizar.php` devuelven la misma viabilidad para que el agente la explique.

## Tests

- `tests/consentimiento_wa.php` (12), `tests/viabilidad.php` (19) — nuevos, verdes. Añadidos a `tests/run.php`.
- `tests/agente_wa.php` — ampliado con el gate de consentimiento (50 verificaciones, verde).
- Suite completa: solo quedan 2 fallos **preexistentes** no relacionados (`compra_agil.php`, `alertas.php`: dependen de
  config de Google Chat / enlaces del panel), idénticos al baseline antes de este trabajo.
- Node (`agente-wa`): `npm test` 38/38 verde.
