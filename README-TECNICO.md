# Licitador.app (licitapp): CRM de ventas al Estado sobre Mercado Público

## En pocas líneas

**El problema.** ChileCompra publica miles de licitaciones al mes. Una empresa constructora o de servicios que quiere
venderle al Estado tiene que encontrar las que le sirven, decidir rápido si va o no, reunir documentos, cuadrar el
presupuesto y redactar una propuesta antes del cierre.

**Cómo se hace hoy.** Sin Licitador.app, esa persona:

- revisa a mano Mercado Público o boletines por correo;
- copia los datos a planillas;
- arma la carpeta y la propuesta en Word, Excel y PowerPoint;
- coordina al equipo por WhatsApp sin un registro de quién decidió qué.

**La escala, en cifras** (todas verificables):

| Cifra | Fuente |
|---|---|
| **8.142 licitaciones** en un solo mes (agosto de 2026) | ZIP oficial de datos abiertos de ChileCompra, medido en `licitapp/docs/etapa1_reporte.md` |
| **4.638 licitaciones abiertas** al mismo tiempo (4-10-2026) | API oficial de Mercado Público, mismo documento |
| **495.587 licitaciones** publicadas desde enero de 2023 | Índice local de este sistema (`licitapp_mcp`, consulta del 20-12-2026) |
| **31.785 Compras Ágiles** | Índice local de este sistema (`licitapp_mcp`, consulta del 20-12-2026) |

⚠ pendiente: no tenemos una cifra verificable del **tiempo que toma preparar una oferta**. No se cita hasta tener una
fuente oficial o una medición propia.

**Propuesta de valor.** *Licitador.app convierte el flujo de licitaciones de ChileCompra en un pipeline comercial: te dice
cuáles calzan con tu empresa, te ayuda a preparar la oferta y la propuesta con IA, y deja que el equipo lo opere desde
WhatsApp, con una persona aprobando cada paso que importa.*

Contenido: [Qué es](#1-qué-es-y-para-quién) · [Arquitectura](#2-arquitectura) ·
[Cómo lo construimos](#3-cómo-lo-construimos-y-por-qué) · [Propio vs. terceros](#4-propio-vs-terceros) ·
[Módulos](#5-módulos-funcionales) · [Qué funciona y qué falta](#6-qué-funciona-hoy-y-qué-está-pendiente) ·
[Supervisión humana](#7-supervisión-humana) · [Prueba rápida](#8-prueba-rápida-y-datos-de-ejemplo) ·
[Puesta en marcha](#9-puesta-en-marcha-local) · [Pruebas](#10-pruebas) · [Operación](#11-operación) ·
[Escalabilidad](#12-escalabilidad) · [Carpetas](#13-estructura-de-carpetas) · [Docs](#14-índice-de-docs)

---

## Qué hace el sistema

Licitador.app (código: `licitapp`) encuentra, prioriza y ayuda a trabajar licitaciones de ChileCompra según el perfil de
cada empresa. Tiene cuatro piezas que se usan juntas:

- un **panel web** para el equipo;
- una **API v1** con API keys por empresa;
- un **servidor MCP** para Claude Desktop o Claude Code;
- un **agente de WhatsApp** que conversa por texto o voz con el equipo.

Este README es la entrada para alguien nuevo, sea desarrollador u operador. El detalle de cada funcionalidad está en
[`licitapp/docs/`](#14-índice-de-docs) y el del agente en [`licitapp/agente-wa/README.md`](licitapp/agente-wa/README.md).

> Las marcas **⚠ pendiente** señalan algo que el código no deja claro o que falta decidir. Confírmalo antes de darlo por hecho.

---

## 1. Qué es y para quién

**Cuentas.** Cada empresa es una **cuenta** (`accounts`), con usuarios con rol `admin` o `miembro`. Aparte existe el
`superadmin`, que es el operador de la plataforma. Todo dato de negocio pertenece a una cuenta, y ninguna cuenta ve los
datos de otra.

**Tipo de cuenta, o rol de mercado** (migración 037). Cada cuenta tiene un solo tipo:

| Tipo | Quién es | Qué hace en Licitador.app |
|---|---|---|
| `ofertante` (por defecto) | Empresa que vende al Estado | Busca licitaciones de Mercado Público, las sigue en un pipeline y prepara la oferta (carpeta, documentos, presupuesto, propuesta comercial). También oferta en licitaciones privadas a las que la invitan. |
| `demandante` | Organización que compra | Publica **licitaciones privadas** (sin ChileCompra), invita a ofertantes, ve las ofertas y adjudica. |

**Rubros.** El rubro de una empresa no es una lista cerrada. Lo define su **perfil comercial**: servicios, exclusiones,
rubros, regiones, presupuesto y RUT, en JSON. Un ejemplo es `licitapp/tests/fixtures/perfil_cebra.json`, de una agencia de
marketing. La **afinidad** (0–100) mide qué tanto calza una licitación con ese perfil. No mide la probabilidad de ganar.

La marca pública es **Licitador.app**: el acceso es por invitación y el sitio comercial está retirado (ver
`licitapp/docs/interfaz_minimalista.md`). Las cuentas de demostración usan empresas **ficticias**.

---

## 2. Arquitectura

| Componente | Tecnología | Dónde | Puerto / URL local |
|---|---|---|---|
| App web y API v1 | PHP 8.2 (XAMPP), web root `licitapp/public/` | `licitapp/` | Apache: `http://localhost/licitapp-app/public/` (enlace simbólico `htdocs/licitapp-app` → `licitapp/`) |
| Servidor web secundario | `php -S 0.0.0.0:8081 -t public` (servicio `web8081`) | `licitapp/` | `http://localhost:8081/` (es lo que publica el túnel) |
| Base de datos | MariaDB (XAMPP) | `licitapp_mcp` (real) y `licitapp_mcp_test` (tests) | `127.0.0.1:3306` |
| Migraciones | SQL numerado + `bin/migrate.php` | `licitapp/sql/` | — |
| Crons de datos | PHP CLI | `licitapp/bin/` | — |
| Agente de WhatsApp | Node 18+ (Express) | `licitapp/agente-wa/` | `:8790` (`/health`, `/wa/webhook`, `/url-publica`, `/propuesta/redactar`) |
| Puente de WhatsApp | qr-worker de SocialShop (Baileys), **repositorio externo** | fuera de este repo | `:8787` |
| Túnel público | `cloudflared tunnel --url http://localhost:8081` (Quick Tunnel `*.tunel.example.com`) | servicio `tunel` | URL **dinámica**: cambia en cada reinicio |
| LLM | DeepSeek (`deepseek-chat`) hoy; Anthropic soportado | lo usa el agente | — |
| Voz | ElevenLabs Speech-to-Text (`scribe_v1`) | lo usa el agente | — |
| Servidor MCP | Node/TypeScript (Streamable HTTP) | `mcp/` | `:3001/mcp` |

```mermaid
flowchart LR
  subgraph ChileCompra
    ZIP[ZIP mensual<br/>licitaciones y cotizaciones]
    API[API Mercado Público<br/>ticket + cuota]
  end
  subgraph Mac["Servidor (Mac del dueño)"]
    CRON["bin/*.php<br/>ingesta, refresco, afinidad,<br/>mercado, alertas"]
    DB[(MariaDB<br/>licitapp_mcp)]
    APACHE["Apache :80<br/>licitapp/public<br/>panel + API v1"]
    W8081["web8081 :8081<br/>php -S public"]
    AG["agente-wa :8790<br/>Node"]
    QR["qr-worker :8787<br/>SocialShop / Baileys"]
    TUN["cloudflared<br/>túnel"]
    URLF[["~/.local/var/<br/>licitapp-url-publica.txt"]]
  end
  LLM[DeepSeek / Anthropic]
  STT[ElevenLabs STT]
  WA((WhatsApp))
  CLAUDE[Claude Desktop / Code]
  MCP["mcp/ :3001"]
  NAV((Navegador / teléfono))

  ZIP --> CRON
  API --> CRON
  CRON --> DB
  APACHE <--> DB
  W8081 <--> DB
  WA <--> QR
  QR -- "webhook message.received" --> AG
  AG -- "POST /sessions/:id/send" --> QR
  AG -- "API v1 + servicios agente_wa_* (Bearer)" --> APACHE
  AG <--> LLM
  AG --> STT
  APACHE -- "GET /url-publica y POST /propuesta/redactar" --> AG
  TUN --> W8081
  TUN -- escribe URL --> URLF
  AG -- lee en cada consulta --> URLF
  NAV -- "https://*.tunel.example.com<br/>enlaces mágicos, login" --> TUN
  NAV -- localhost --> APACHE
  CLAUDE --> MCP -- "API v1 (Bearer)" --> APACHE
```

### Flujos clave

- **Datos de ChileCompra.** Las consultas de usuarios nunca llaman a ChileCompra: todo sale del índice local. Solo los
  crons llaman a ChileCompra, siempre a través de un único controlador de cuota (`config/cuota.php`).
  - `bin/ingesta_zip.php`: ZIP mensual, sin ticket, sin licitaciones abiertas.
  - `bin/refrescar_api.php`: licitaciones abiertas, con ticket y una pausa de unos 5 s entre llamadas.
  - `bin/sincronizar_compra_agil.php` y `bin/ingesta_cot.php`: Compra Ágil.
  - `bin/calcular_afinidad.php` y `bin/calcular_mercado.php`: cálculos sobre los datos ya cargados.
- **API v1** (`licitapp/public/api/v1/*.php`): REST JSON con `Authorization: Bearer lk_…`.
  - La cuenta sale **siempre de la key**, nunca de un parámetro.
  - Cada key tiene permisos explícitos (`config/api_permisos.php`) y una política común rechaza rutas desconocidas.
  - Las escrituras exigen una key **personal** con `cuentas:escribir`, quedan en la bitácora y se deshacen desde el panel.
  - Ver `licitapp/docs/seguridad_api.md`.
- **Servicios del agente** (`agente_wa_*.php`): se autentican con el token de servicio `AGENTE_WA_TOKEN`.
  - Resuelven número → usuario/cuenta/rol y validan aislamiento, tipo de cuenta, rol y consentimiento en cada paso.
  - Tienen límite por minuto: `AGENTE_WA_RATE_LIMIT_MINUTO`, 300 por defecto.
- **Enlaces mágicos** (`config/propuesta_enlaces.php`, página `public/propuesta.php?t=…`): enlaces en vivo de solo
  lectura para una propuesta comercial, o para validarla en la Fase 2.
  - El token se guarda cifrado, caduca (7 días por defecto, de 1 a 90) y se revoca desde el panel.
  - Están ligados a una versión, y los de validación también al hash del texto.
  - Para que abran en el teléfono necesitan una **URL pública HTTPS**; ver [URL pública dinámica](#url-pública-dinámica).
- **IA en la propuesta.** Licitapp (PHP) no tiene LLM propio: cada ronda de la Fase 1 la redacta el agente en
  `POST /propuesta/redactar`. Esa ruta responde solo en local y con `AGENTE_WA_TOKEN`, y la URL se cambia con
  `PROPUESTA_IA_SERVICIO`.

### URL pública dinámica

El Quick Tunnel de Cloudflare entrega una URL distinta en cada reinicio. `~/.local/bin/licitapp-tunel.sh` la captura del
log y la escribe en `~/.local/var/licitapp-url-publica.txt`.

Apache corre como `daemon` y no puede leer el home del usuario, así que PHP pide la URL al agente. `urlPublicaBase()`
la resuelve **en cada envío**, en este orden:

1. `URL_PUBLICA`, si está definida y es pública;
2. `GET http://127.0.0.1:8790/url-publica` (`URL_PUBLICA_SERVICIO`); el agente relee el archivo en cada llamada;
3. el archivo `URL_PUBLICA_ARCHIVO`;
4. `APP_URL`;
5. el host de la petición.

Solo se acepta **HTTPS con host público**. Si no hay ninguna, el enlace no se crea ni se envía, y la licitación no cambia
de etapa. Además, el agente borra cualquier URL interna (localhost, 127.x, redes privadas, `.local`) de todo mensaje
saliente.

---

## 3. Cómo lo construimos y por qué

| Pieza | Qué usamos | Por qué |
|---|---|---|
| App y API | PHP 8.2 sin framework + MariaDB, sobre XAMPP | El equipo trabaja en PHP y cPanel, y así el despliegue es un hosting compartido común (`licitapp/docs/despliegue.md`). Sin dependencias de Composer: menos superficie que mantener. |
| Datos | Datos abiertos de ChileCompra (ZIP mensual) + API oficial de Mercado Público con ticket | El ZIP trae el historial completo sin cuota, pero no trae licitaciones abiertas. La API sí las trae, con cuota y límite de velocidad. Se combinan y **toda consulta de usuario sale del índice local**, así se respeta la cuota oficial con un único controlador. |
| Afinidad | Reglas explicables, en código propio | Cada puntaje muestra su evidencia y se calibró con licitaciones reales: un modelo opaco no deja explicar por qué una licitación aparece o no. |
| Ubicación | Catálogo oficial CUT (SUBDERE/INE), local | Las bases escriben comunas y regiones de muchas formas. El CUT las normaliza sin consultar internet en tiempo de ejecución. |
| Agente | Node 18 + Express, aislado en `agente-wa/` | El ecosistema de WhatsApp y de LLM está en Node. Aislado, se puede extraer como servicio propio sin tocar el PHP. |
| LLM | **DeepSeek** (`deepseek-chat`) hoy; Anthropic soportado | Costo bajo por conversación y *function calling* compatible con OpenAI. El proveedor se cambia por variable de entorno, con las mismas herramientas y guardarraíles. Sin key, un respaldo determinista permite probar el pipeline. |
| Voz | **ElevenLabs** Speech-to-Text (`scribe_v1`) | En obra la gente manda audios. ElevenLabs detecta el idioma solo, y el audio transcrito sigue exactamente el mismo camino que el texto. |
| WhatsApp | **qr-worker de SocialShop** (Baileys), repositorio aparte | Ya existía y estaba probado en otro producto (SocialShop). ⚠ pendiente: confirmar la autoría y la licencia del qr-worker. Permite operar con un número normal mientras se gestiona la API oficial de Meta. Solo cambia el borde (`src/index.js`). |
| Acceso público | **Cloudflare Quick Tunnel** (`cloudflared`) | Publica la instancia local con HTTPS sin abrir puertos ni contratar servidor, para que los enlaces abran en el teléfono. La URL cambia en cada reinicio, así que se resuelve en cada envío. |
| Propuesta y PPT | Generación propia de PPTX (`ZipArchive` + XML) y página en vivo | Control total del KV y verificación por hash de que el texto aprobado sale íntegro en la pieza final. |
| IA en la propuesta | El agente redacta y PHP valida | Un solo proveedor de IA para el panel y WhatsApp. PHP rechaza rondas con cifras que no están en los datos. |
| Claude / MCP | `@modelcontextprotocol/sdk` en `mcp/` | Permite usar los mismos datos y escrituras (con bitácora) desde Claude Desktop o Claude Code. |

---

## 4. Propio vs. terceros

| Construido por el equipo | De terceros |
|---|---|
| Todo `licitapp/`: config, panel, API v1, crons, migraciones, tests y documentación | **Lenguajes y servidores:** PHP, MariaDB y Apache (XAMPP), Node.js |
| Motor de afinidad, calibración, inteligencia de mercado, cuentas objetivo y señales | **Librerías Node del agente:** `express`, `dotenv`, `@anthropic-ai/sdk` |
| Carpeta de oferta, validación documental, presupuesto XLSX y auditoría de inadmisibilidad | **Librerías del MCP:** `@modelcontextprotocol/sdk`, `express`, `zod`; para desarrollo `typescript`, `tsx`, `vitest` |
| Propuesta comercial en 3 fases, generador de PPTX y enlaces mágicos | **Servicios:** DeepSeek y Anthropic (LLM), ElevenLabs (voz), Cloudflare Tunnel, Google Chat y SMTP (alertas) |
| `agente-wa/` completo: herramientas, guardarraíles, flujo comercial, voz, documentos y fases | **qr-worker** (Baileys), del proyecto SocialShop, **fuera de este repositorio** (⚠ pendiente: confirmar autoría); Baileys es una librería de terceros |
| Servidor MCP (`mcp/src/`) | **Datos:** ChileCompra (ZIP de datos abiertos, API de Mercado Público y API de Compra Ágil), catálogo CUT (SUBDERE/INE), logos de compradores desde Wikidata/Wikimedia |
| Diseño de interfaz, logo e ilustraciones SVG de Licitador.app | **Tipografías e íconos:** Nunito Sans e Inter (Google Fonts, SIL OFL), Google Sans Code, fuente de íconos IcoMoon «StreamlineTotallum» (`public/assets/fonts/ORIGEN-new-icos.txt`) |
| — | **Imágenes:** foto de cabecera generada con IA en Canva (`docs/cabecera-oportunidades.md`) y logo de la CChC (marca de la Cámara Chilena de la Construcción) |
| — | **Referencia:** `ejemplo sass de eventos-asistencia/`, que se usó solo para copiar patrones y no forma parte del producto |

⚠ pendiente:

- Confirmar la licencia de uso de la fuente de íconos IcoMoon.
- Confirmar la autorización para usar el logo de la CChC.

---

## 5. Módulos funcionales

La interfaz principal muestra **Descubrir**, **Seguimiento** y **Configuración**. Otras páginas (Mercado y el resto de
Gestionar) siguen existiendo con sus permisos, pero no están en el menú.

| Módulo | Qué hace | Código principal | Doc |
|---|---|---|---|
| **Oportunidades** | Licitaciones abiertas por afinidad, con evidencia, datos faltantes, 👍/👎 con motivo y paso a seguimiento | `config/oportunidades.php`, `config/afinidad.php`, `public/panel/oportunidades.php` | `docs/cabecera-oportunidades.md` |
| **Búsqueda y filtros de ubicación** | Todo el índice (abiertas e histórico), con filtros de región, provincia, comuna y zonas del Gran Santiago. Usa el catálogo oficial **CUT**: 16 regiones, 56 provincias y 346 comunas. | `config/busqueda_panel.php`, `config/geo_chile.php` (+ `geo_chile_datos.php`), `config/zonas_geo.php` | incrementos 6 y 7 |
| **Compradores y montos** | Organismos que compran tu rubro, gasto, en qué meses compran, competidores, contratos por vencer, precios de referencia y limpieza de montos absurdos | `config/inteligencia.php`, `config/precios.php`, `bin/limpiar_montos.php` | `docs/estrategia_competencia_abm.md` |
| **Perfil y afinidad** | Editor del perfil, vista previa en vivo, calibración (precisión por tramo, motivos de descarte, omisiones) y contexto de la empresa para propuestas | `config/afinidad.php`, `config/calibracion.php`, `config/contexto_empresa.php`, `public/panel/perfil.php` | incremento 8 |
| **Pipeline comercial** | Etapas Nueva → Interesa (en WhatsApp «Interesado») → Preparando oferta («Preparar oferta») → Postulada → Ganada / Perdida, más Descartada. Incluye tablero con arrastre y deshacer, responsable, pasos para ofertar, radar de cierres y tareas. | `config/decisiones.php` (`SEGUIMIENTO`), `config/seguimiento.php`, `config/tareas.php` | — |
| **Carpeta de oferta** | Requisitos, criterios, fechas y riesgos citando las bases. También viabilidad Go/No-Go, carga y validación documental, validación del presupuesto (XLSX/APU) y auditoría final de inadmisibilidad. | `config/ofertas.php`, `config/viabilidad.php`, `config/documentos_oferta.php`, `config/presupuesto_oferta.php`, `config/auditoria_inadmisibilidad.php` | incrementos 1 a 5 |
| **Propuesta comercial en 3 fases** | Fase 1: borrador e iteración con IA. Fase 2: maqueta y validación (interna o del cliente por enlace). Fase 3: pieza final con el KV oficial y texto congelado, verificado por hash. Genera PPT y enlace en vivo. | `config/propuesta_comercial.php`, `config/propuesta_fases.php`, `config/pptx_propuesta.php`, `config/propuesta_enlaces.php` | incrementos 8 y 10 |
| **Licitaciones privadas** | Una cuenta demandante crea una privada (en el panel o por WhatsApp), la publica, invita, recibe ofertas, la cierra y la adjudica. Las ofertantes ven solo sus invitaciones y su propia oferta. | `config/licitaciones_privadas.php`, `public/panel/licitaciones_privadas.php`, `invitaciones_privadas.php` | migraciones 035, 038 y 039 |
| **Rol de mercado** | Tipo de cuenta `ofertante` o `demandante`: define el menú, los permisos y las herramientas del agente | migración 037, `config/cuentas.php`, `config/agente_wa.php` | — |
| **Compra Ágil** | Cotizaciones de hasta 100 UTM: abiertas para ti, buscador, ficha, alertas y resultados propios por RUT | `config/compra_agil.php`, `bin/sincronizar_compra_agil.php`, `bin/ingesta_cot.php` | ver [§ Compra Ágil](#compra-ágil) |
| **Cuentas objetivo (ABM)** | Puntaje de cuenta, expediente, ventana de silencio (art. 35 ter), señales de re-licitación y agenda | `config/cuentas.php`, `config/senales.php`, `config/expediente.php` | `docs/estrategia_competencia_abm.md` |
| **Alertas** | Correo con resumen diario y Google Chat inmediato. Avisan de nuevas oportunidades, cierres próximos y cambios. Por WhatsApp: suscripciones por licitación y seguimiento comercial diario. | `config/alertas.php`, `config/google_chat.php`, `bin/enviar_alertas.php` (cron cada 15 min) | — |
| **Correo / SMTP** | `MAIL_TRANSPORT`: `log` (escribe `.eml` en `storage/correos`), `smtp`, `sendmail` o `mail` | `config/correo.php` | — |
| **Permisos y aislamiento** | Roles `admin` / `miembro` / `superadmin` en el panel y el agente (el miembro solo lee por WhatsApp), permisos por API key y cuenta derivada de la key o del número de WhatsApp | `config/api_auth.php`, `config/api_permisos.php`, `config/web.php` | `docs/seguridad_api.md` |
| **Agente de WhatsApp** | Consulta, flujo comercial, documentos, voz, privadas y propuesta en 3 fases | `licitapp/agente-wa/`, `config/agente_wa*.php`, `config/comercial_wa.php` | [agente-wa/README.md](licitapp/agente-wa/README.md) |

---

## 6. Qué funciona hoy y qué está pendiente

**Funciona hoy en la instancia local, con datos reales de ChileCompra:**

- Ingesta del ZIP mensual y de la API: 495.587 licitaciones indexadas desde enero de 2023.
- Compra Ágil, afinidad explicada, búsqueda con filtros de ubicación (CUT y zonas de Santiago) e inteligencia de mercado.
- Pipeline comercial con tablero, responsable, tareas y bitácora con deshacer.
- Carpeta de oferta: viabilidad Go/No-Go, validación documental, presupuesto XLSX y auditoría de inadmisibilidad.
- Propuesta comercial en 3 fases, con PPT, enlace en vivo, validación por enlace y pieza final verificada por hash.
- Licitaciones privadas y rol de mercado (ofertante y demandante).
- Agente de WhatsApp en vivo con un número real: texto y voz, flujo comercial completo, documentos por WhatsApp, fases de
  la propuesta, alertas y resumen diario.
- Acceso del equipo por el túnel con HTTPS.

**Pruebas:**

- Node del agente: 122/122.
- PHP: suites del agente, el flujo comercial, la propuesta y los permisos, todas OK.
- **Fallas conocidas y previas:**
  - `tests/compra_agil.php`: 3 de 111.
  - `tests/alertas.php`: 3 de 37, en la parte de Google Chat.

  No vienen de los cambios recientes. Están sin resolver.

**Limitaciones y pendientes (lista honesta):**

| Tema | Estado |
|---|---|
| Túnel | Es un **Quick Tunnel temporal**: la URL cambia en cada reinicio y depende de que el Mac del dueño esté encendido. Los enlaces viejos dejan de abrir. Falta un túnel con nombre y dominio fijo, o un servidor. |
| Montos | La API trae el monto solo en alrededor del 20 % de los detalles, y hay montos absurdos en origen. Hay limpieza (`bin/limpiar_montos.php`, migración 022), pero **la corrección de montos sigue en curso**. |
| Migraciones | En la base real, 045 y 047 no están aplicadas. 049, 050 y 052 se aplicaron a mano, sin quedar en `schema_migrations`. |
| Despliegue | No está desplegado en un servidor; corre en local con launchd. `docs/despliegue.md` describe el camino a cPanel, pero no se ha ejecutado para esta versión. |
| WhatsApp | Usa Baileys (WhatsApp Web) y no la API oficial de Meta. Si la sesión se cae, hay que escanear el QR otra vez. |
| Correo y Google Chat | En local el correo se escribe a archivo (`MAIL_TRANSPORT=log`). Falta configurar el SMTP real y el webhook de Google Chat. |
| Marca por cuenta | El KV final es el de Licitador.app. Las cuentas aún no pueden cargar su propio logo ni su paleta. |
| Respaldos | Son manuales: no hay un respaldo programado. |
| Límite de uso del LLM | Si se acaba el saldo del proveedor, el agente responde un error genérico. No hay un aviso específico. |
| Tiempo de preparación de una oferta | No está medido (ver [En pocas líneas](#en-pocas-líneas)). |

---

## 7. Supervisión humana

La IA propone y una persona decide. Esta tabla muestra dónde, y dónde queda registrado:

| Momento | Quién decide | Cómo | Dónde queda registrado |
|---|---|---|---|
| Acciones que escriben por WhatsApp (mover etapa, tareas, notas, propuestas, privadas) | Un **administrador** de la cuenta; un miembro solo consulta | El agente describe la acción y espera un **«sí»** en otro mensaje. El «sí», el «no» y el «reintentar» los procesa código determinista, no el LLM. | `agente_conversacion` (cada mensaje), `agente_wa_acciones` (oferta pendiente) y bitácora de la cuenta (`actividad`) |
| «Vamos por esta» → Interesado, y «sí» → borrador, enlace y Preparar oferta | La persona, con su mensaje real | El código verifica que sea una decisión y no una hipótesis. La etapa cambia solo cuando WhatsApp confirma el envío. | `decisiones`, `decisiones_historial` y bitácora |
| Asignar responsable y avisarle | La persona que lo pide | Solo se avisa o se comparte si se pidió explícitamente, y solo a quien tiene consentimiento vigente | `decisiones` (responsable), bitácora (`licitacion.responsable`, `licitacion.aviso_wa`) y `whatsapp_consentimiento` |
| Fase 1: iterar la propuesta | La persona pide cada cambio | La IA solo reescribe la redacción. PHP rechaza cifras que no están en los datos. | `propuesta_rondas`: cada ronda con su nota de qué cambió y por qué; nada se borra |
| **Fase 2: validación** | Un **administrador** o el **cliente** por el enlace de validación (con su nombre) | Se aprueba o se observa. Con observaciones, vuelve a la Fase 1. | `propuesta_validaciones`: quién, cuándo y **SHA-256 del texto validado**, más `propuesta_fase_eventos` |
| **Fase 3: pieza final con KV** | Un **administrador** | Solo con validación aprobada y texto idéntico (hash). La descarga se vuelve a verificar. | `propuesta_finales.verificacion` (hashes y párrafos verificados) |
| Volver de fase | Cualquiera (de 2 a 1) o un admin (desde la 3) | Con motivo obligatorio | `propuesta_fase_eventos` y bitácora |
| Presentar la oferta al organismo | **Siempre una persona, en Mercado Público** | El sistema nunca presenta, aprueba ni envía nada al mandante | — |
| Escrituras desde Claude (MCP) | La persona dueña de la key personal | Las etapas postulada, ganada y perdida exigen confirmación | Bitácora con deshacer desde el panel |

---

## 8. Prueba rápida y datos de ejemplo

Hay tres formas de verlo sin montar todo desde cero:

1. **La demo con datos ficticios** (recomendada): ver «Pruébalo en 5 minutos» en [README.md](README.md).
   `bin/sembrar_demo_jurado.php` crea la cuenta ficticia **«Constructora Quillay Andino SpA»** y la licitación
   inventada **9991-12-LE26 «Mejoramiento y pavimentación de calle Los Aromos, Valle Verde (DEMO)»**, en
   *Preparando oferta*, con carpeta y borrador de propuesta comercial.
2. **La base de tests con datos de demo**, en local y sin tocar la base real:

   ```bash
   cd licitapp
   /Applications/XAMPP/xamppfiles/bin/php bin/sembrar_demo.php          # vacía licitapp_mcp_test y siembra 16 licitaciones, usuarios, cuentas, tareas
   DB_NAME=licitapp_mcp_test /Applications/XAMPP/xamppfiles/bin/php -S 127.0.0.1:8093 -t public
   # entra en http://127.0.0.1:8093/login.php con el usuario y la contraseña que imprime la siembra (cambia en cada siembra)
   ```

3. **Las pruebas de extremo a extremo del agente**, sin teléfono, sin LLM y sin envíos reales. Con
   `cd licitapp/agente-wa && npm test` se ve la conversación completa (`test/comercial_e2e.test.mjs`, con la semilla
   `tests/_seed_comercial_e2e.php`). La transcripción está en `licitapp/docs/journey-oferente-incremento-9-comercial-whatsapp.md`.

### Demo recomendada, de punta a punta (unos 8 minutos)

| # | Paso | Dónde | Plan B si falla |
|---|---|---|---|
| 1 | Oportunidades por afinidad: por qué aparece cada una (evidencia) | Panel → Oportunidades | Capturas en `licitapp/docs/capturas*/` |
| 2 | Buscar por ubicación: «pavimentación» en Valparaíso o Catemu | Panel → Buscar | Mismo paso en la base de tests (opción 2) |
| 3 | Abrir 9991-12-LE26: ficha, viabilidad y carpeta de oferta | `panel/oferta.php?codigo=9991-12-LE26` | Capturas del incremento 8 (`docs/capturas-incremento-8/`) |
| 4 | Por WhatsApp: «¿cómo vamos con el seguimiento?» y luego «en la 9991-12-LE26 hazla más corta» | Teléfono con un número registrado | Si WhatsApp o el túnel fallan, `npm test` en `agente-wa` y mostrar la transcripción del incremento 9 |
| 5 | «envíala a validación» → «sí» → abrir el enlace en el teléfono y aprobar como cliente | WhatsApp + enlace | Validar desde el panel: `panel/propuesta_comercial.php?codigo=9991-12-LE26` |
| 6 | «produce la pieza final» → «sí» → PPT y página con KV y sello de validación | WhatsApp o panel | Descargar `panel/propuesta_pptx.php?codigo=9991-12-LE26` |
| 7 | Mostrar el registro: rondas, validación con hash y bitácora | Panel → carpeta → propuesta | — |

Antes de la demo, verifica:

- `curl localhost:8790/health`
- `curl localhost:8787/health`
- que la URL del túnel abra `login.php`

Ver [§ 9.5](#5-urls-locales-y-verificación).

---

## 9. Puesta en marcha local

### Requisitos

- macOS con **XAMPP** (Apache + MariaDB + PHP 8.2). PHP de línea de comandos: `/Applications/XAMPP/xamppfiles/bin/php`.
- **Node 18+** (`/usr/local/bin/node`) para el agente y el servidor MCP.
- `cloudflared` (`/usr/local/bin/cloudflared`) si se necesitan enlaces públicos.
- El **qr-worker de SocialShop**, que vive en otro repositorio, para enviar y recibir WhatsApp de verdad.
- Un ticket de la API de Mercado Público, que es personal y se obtiene con Clave Única, para traer licitaciones abiertas.

### 1) Variables de entorno del PHP (`licitapp/.env`)

Copia `licitapp/.env.example` a `licitapp/.env`. **Nunca subas el `.env`.** Estas son las variables principales; los
valores se completan en local:

| Grupo | Variables |
|---|---|
| Base de datos | `DB_HOST`, `DB_PORT`, `DB_NAME` (`licitapp_mcp`), `DB_USER`, `DB_PASS` |
| ChileCompra | `CHILECOMPRA_TICKET`, `CHILECOMPRA_TOPE_DIARIO`, `CHILECOMPRA_TOPE_REINTENTOS`, `CHILECOMPRA_PAUSA_MS`, `CHILECOMPRA_DETALLES_POR_CORRIDA`, `CHILECOMPRA_CA_*` (Compra Ágil) |
| Ingesta | `INGESTA_MESES_HISTORICO`, `INGESTA_ZIP_CONSERVAR`, `VALOR_UF`, `VALOR_UTM`, `VALOR_USD`, `VALOR_EUR` |
| API | `API_RATE_LIMIT_MINUTO`, `API_SOLICITUDES_DETALLE_DIA` |
| App y enlaces | `APP_URL`, `URL_PUBLICA`, `URL_PUBLICA_SERVICIO`, `URL_PUBLICA_ARCHIVO`, `PROPUESTA_IA_SERVICIO`, `APP_ENCRYPTION_KEY` (cifra el webhook de Google Chat y los tokens de enlace) |
| Agente | `AGENTE_WA_TOKEN` (el mismo valor que en el agente), `AGENTE_WA_ALERTA_CIERRE_HORAS`, `AGENTE_WA_RATE_LIMIT_MINUTO`, `ENLACE_WA_VERIFICAR` |
| Correo | `MAIL_TRANSPORT`, `MAIL_FROM`, `MAIL_FROM_NAME`, `MAIL_SMTP_HOST`, `MAIL_SMTP_PORT`, `MAIL_SMTP_SECURITY`, `MAIL_SMTP_USER`, `MAIL_SMTP_PASS` |
| Varios | `MCP_PUBLIC_URL`, `LOGOS_WIKIMEDIA`, `ACTUALIZAR_LANZAR`, `PHP_CLI`, `LOG_DIR`, `LOG_SILENCIOSO`, `SITIO_*` |

⚠ pendiente: `AGENTE_WA_TOKEN`, `AGENTE_WA_RATE_LIMIT_MINUTO` y `ENLACE_WA_VERIFICAR` se leen en el código pero no
aparecen en `.env.example`.

Para generar la clave de cifrado:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

### 2) Levantar Apache y MariaDB

Usa el panel de XAMPP (`manager-osx`) o la línea de comandos:

```bash
sudo /Applications/XAMPP/xamppfiles/xampp startapache
sudo /Applications/XAMPP/xamppfiles/xampp startmysql
```

### 3) Base de datos y migraciones

```bash
cd licitapp
/Applications/XAMPP/xamppfiles/bin/php bin/migrate.php --crear-db   # aplica sql/NNN_*.sql en orden y registra en schema_migrations
/Applications/XAMPP/xamppfiles/bin/php bin/ingesta_zip.php --historico
/Applications/XAMPP/xamppfiles/bin/php bin/crear_cuenta.php --nombre="Empresa Demo SpA" --perfil=tests/fixtures/perfil_cebra.json
/Applications/XAMPP/xamppfiles/bin/php bin/crear_cuenta.php --cuenta=1 --usuario=tu@correo.test --nombre-usuario="Tu nombre" --rol=admin
/Applications/XAMPP/xamppfiles/bin/php bin/refrescar_api.php        # abiertas (ventana nocturna 22:00–07:00)
/Applications/XAMPP/xamppfiles/bin/php bin/enviar_alertas.php       # en producción, cron cada 15 min
```

Las migraciones son **aditivas**. Antes de migrar la base real, respalda primero (ver [§ 11](#11-operación)).

⚠ pendiente: en la instancia local, 049, 050 y 052 se aplicaron a mano con `mysql`, sin registrarse en
`schema_migrations`. Usan `IF NOT EXISTS`, así que `migrate.php` no choca. 045 y 047 **aún no están aplicadas** en
`licitapp_mcp`. 046 y 051 no existen (números reservados o saltados).

### 4) Agente de WhatsApp, qr-worker, túnel y web8081

En el Mac del dueño, cuatro servicios corren bajo **launchd**, en `~/Library/LaunchAgents/com.licitapp.*.plist`. Cada
uno lanza un script de `~/.local/bin/`:

| Servicio launchd | Script | Qué ejecuta | Log |
|---|---|---|---|
| `com.licitapp.agente-wa` | `licitapp-agente-wa.sh` | `node src/index.js` en `licitapp/agente-wa` | `~/.local/var/log/licitapp-agente-wa.log` |
| `com.licitapp.qr-worker` | `licitapp-qr-worker.sh` | `node src/index.js` del qr-worker de SocialShop (carga su propio `.env`) | `~/.local/var/log/licitapp-qr-worker.log` |
| `com.licitapp.web8081` | `licitapp-web8081.sh` | `php -S 0.0.0.0:8081 -t public` (8 workers) | `~/.local/var/log/licitapp-web8081.out.log` |
| `com.licitapp.tunel` | `licitapp-tunel.sh` | Espera a `:8081`, lanza `cloudflared` y guarda la URL en `~/.local/var/licitapp-url-publica.txt` | `~/.local/var/log/licitapp-tunel.log` |

> **Regla de operación:** no detengas estos servicios mientras haya gente del equipo entrando por el túnel. Para recargar
> solo el agente después de cambiar su código:
> `launchctl kickstart -k gui/$(id -u)/com.licitapp.agente-wa`

En una máquina nueva, sin launchd:

```bash
cd licitapp/agente-wa && cp .env.example .env && npm install && npm start        # ver agente-wa/README.md
cd licitapp && /Applications/XAMPP/xamppfiles/bin/php -S 0.0.0.0:8081 -t public  # web8081
cloudflared tunnel --url http://localhost:8081                                     # túnel (copia la URL a URL_PUBLICA_ARCHIVO)
```

**caffeinate.** ⚠ pendiente: hoy no hay un servicio que impida que el Mac se suspenda. Si el equipo necesita acceso
continuo por el túnel, se puede correr `caffeinate -dimsu &` o crear un servicio launchd. Esa decisión es del dueño.

**Servidor MCP** (opcional):

```bash
cd mcp && cp .env.example .env && npm install && npm run build && npm start   # http://localhost:3001/mcp
```

Las instrucciones para conectar Claude están en el panel → **Conexión con Claude**.

### 5) URLs locales y verificación

- Panel (Apache): <http://localhost/licitapp-app/public/> (login en `/login.php`).
- Panel (web8081): <http://localhost:8081/>.
- Público: la URL vigente del túnel, que se obtiene con `cat ~/.local/var/licitapp-url-publica.txt`.

```bash
curl -s -o /dev/null -w "%{http_code}\n" http://localhost/licitapp-app/public/login.php   # 200
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8081/login.php                  # 200
curl -s http://localhost:8790/health        # {"ok":true,"motor":"deepseek:deepseek-chat","send_mode":"live"}
curl -s http://localhost:8790/url-publica   # {"ok":true,"url":"https://….tunel.example.com"} (solo desde la misma máquina)
curl -s http://localhost:8787/health        # {"ok":true,"uptime":…} (qr-worker)
curl -s -o /dev/null -w "%{http_code}\n" "$(cat ~/.local/var/licitapp-url-publica.txt)/login.php"   # 200 por el túnel
launchctl list | grep com.licitapp          # los 4 servicios con PID
/Applications/XAMPP/xamppfiles/bin/php licitapp/bin/estado_sistema.php   # diagnóstico global (operador)
```

---

## 10. Pruebas

```bash
# PHP: tests en PHP plano sobre la base licitapp_mcp_test (no tocan la base real)
/Applications/XAMPP/xamppfiles/bin/php licitapp/tests/run.php            # todas las suites
/Applications/XAMPP/xamppfiles/bin/php licitapp/tests/comercial_wa.php   # una suite

# Node: agente de WhatsApp (sin red, sin LLM, sin teléfono; fetch y puente simulados)
cd licitapp/agente-wa && npm test

# Node: servidor MCP
cd mcp && npm test
```

- Las pruebas usan `URL_PUBLICA=https://licitapp-pruebas.example.test` y desactivan el servicio y el archivo de URL
  pública (`tests/_base.php`). Nunca hacen envíos reales.
- Las pruebas de extremo a extremo del agente (`agente-wa/test/comercial_e2e.test.mjs`) levantan `php -S` sobre la base de
  tests, con un puente y ElevenLabs simulados.
- **Fallas conocidas y previas,** ajenas a los cambios recientes:
  - `tests/compra_agil.php`: 3 de 111.
  - `tests/alertas.php`: 3 de 37, en la parte de Google Chat.
- Última corrida conocida (20-12-2026):
  - Node `npm test`: 122/122.
  - PHP: `comercial_wa` 115, `propuesta_comercial` 90, `permisos_api` 456 y `agente_wa` 50, todas OK.

---

## 11. Operación

### Respaldos y restauración

- Antes de una migración o de una limpieza de datos, respalda las tablas afectadas, o la base entera, en
  `licitapp/storage/backups-*/` o `licitapp/storage/respaldos/`. Esas carpetas están fuera de git.

  ```bash
  /Applications/XAMPP/xamppfiles/bin/mysqldump -u root licitapp_mcp > licitapp/storage/respaldos/licitapp_mcp-$(date +%Y%m%d-%H%M%S).sql
  ```

  En esta instalación `--routines` falla por una diferencia en `mysql.proc`. Respalda sin esa opción.
- Para restaurar:

  ```bash
  /Applications/XAMPP/xamppfiles/bin/mysql -u root licitapp_mcp < archivo.sql
  ```

- Respaldos existentes: `backups-incremento9/`, `backups-incremento10/` y `backups-limpieza-pipeline-20261220-030245/`.
- ⚠ pendiente: no hay un respaldo automático programado.

### Logs

| Qué | Dónde |
|---|---|
| App PHP | `licitapp/storage/logs/` (o `LOG_DIR`) |
| Correos en modo `log` | `licitapp/storage/correos/*.eml` |
| Agente | `~/.local/var/log/licitapp-agente-wa.log` |
| qr-worker | `~/.local/var/log/licitapp-qr-worker.log` |
| Túnel | `~/.local/var/log/licitapp-tunel.log` (de ahí sale la URL) |
| web8081 | `~/.local/var/log/licitapp-web8081.out.log` |

### Problemas frecuentes

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| Un enlace llega como `http://localhost/...` o no llega | Sin URL pública: el túnel está caído o el agente no responde `/url-publica` | `curl localhost:8790/url-publica`. Si da 503, revisa el túnel y el archivo de URL. Luego responde «reintentar» en WhatsApp: se reenvía el mismo enlace con la URL vigente. |
| La URL del túnel cambió y los enlaces viejos no abren | Quick Tunnel: la URL cambia en cada reinicio | Es normal. Los enlaces nuevos toman la URL vigente sin reiniciar nada. Para una URL fija haría falta un túnel con nombre y dominio propio (⚠ pendiente de decisión). |
| WhatsApp no responde | qr-worker desconectado o sesión de Baileys cerrada (pide QR) | `curl localhost:8787/health` y revisa `licitapp-qr-worker.log`. Si pide QR, hay que escanearlo con el teléfono del número del agente. El procedimiento está en el README del qr-worker, en el repositorio de SocialShop. |
| El agente ignora a alguien | El número no está registrado, el agente está apagado para esa persona o falta la API key de su cuenta | Panel → Configuración → Agente de WhatsApp. Revisa también `LICITAPP_API_KEYS` del agente y el log (`numero_no_registrado` o `cuenta_sin_credencial`). |
| HTTP 429 de ChileCompra | Límite de **velocidad** («peticiones simultáneas»), no el cupo diario | El cliente espera y reintenta solo; con 3 seguidos pausa 30 min. Solo se detiene el día si el ticket es rechazado (401/403). |
| HTTP 429 de la API v1 o de los servicios del agente | `API_RATE_LIMIT_MINUTO` (120 por defecto) o `AGENTE_WA_RATE_LIMIT_MINUTO` (300) | Espera un minuto (`Retry-After: 60`) o ajusta el límite. |
| Una nota de voz recibe «escríbeme» | Sin `ELEVENLABS_API_KEY`, audio sobre `AUDIO_MAX_BYTES` o más de `AUDIOS_POR_HORA` por número | Revisa el `.env` del agente. |
| Límite de uso del LLM | Saldo o cuota del proveedor (DeepSeek o Anthropic) | ⚠ pendiente: el código no distingue este caso. Aparece como error en el log del agente y el usuario recibe un mensaje genérico. |

---

## 12. Escalabilidad

| Hoy funciona con | El siguiente paso es |
|---|---|
| Una instancia en el Mac del dueño (XAMPP + launchd), con acceso por un Quick Tunnel | Desplegar en un servidor o cPanel con un dominio fijo (`docs/despliegue.md`) y un túnel con nombre, para que los enlaces no caduquen al reiniciar |
| Un índice de ~495 mil licitaciones y ~32 mil Compras Ágiles en una MariaDB local, con búsqueda FULLTEXT | Mover la base a un servidor administrado con respaldos programados, y medir los tiempos de búsqueda con más cuentas activas |
| Un ticket de ChileCompra y un único controlador de cuota: carga inicial de ~4.600 detalles en ventana nocturna | Mantener el mismo patrón: las consultas salen del índice local y no consumen cuota, así que más cuentas no significan más llamadas a ChileCompra |
| Pocas cuentas (la de demostración y la de pruebas) con aislamiento por cuenta en cada consulta | Sumar cuentas piloto reales del rubro de la construcción y revisar el rendimiento por cuenta |
| Un número de WhatsApp por Baileys (qr-worker) y un proceso del agente | Pasar a la API oficial de WhatsApp de Meta (solo cambia el borde, `src/index.js`) y mover el estado que hoy vive en memoria (archivo pendiente, última lista) a la base |
| DeepSeek como LLM, intercambiable por variable de entorno | Medir costo y calidad por conversación antes de elegir el proveedor definitivo; manejar explícitamente el límite de uso |
| Un rubro calibrado a fondo (construcción, más una agencia de marketing de piloto) | Calibrar perfiles de otros rubros con el feedback 👍/👎 del panel |

---

## 13. Estructura de carpetas

```
.
├── README.md                    este archivo
├── licitapp/                    el producto (PHP + agente)
│   ├── public/                  web root: login, propuesta.php (enlaces mágicos), panel/, api/v1/, assets/
│   ├── config/                  lógica de negocio (afinidad, seguimiento, ofertas, propuestas, agente, alertas…)
│   ├── bin/                     CLI y crons (migrate, ingesta_zip, refrescar_api, enviar_alertas, sembrar_demo…)
│   ├── sql/                     migraciones numeradas 001–052 (aditivas)
│   ├── tests/                   suites PHP sobre licitapp_mcp_test (run.php) y semillas
│   ├── agente-wa/               agente de WhatsApp en Node (src/, test/, README propio)
│   ├── docs/                    documentación funcional, incrementos y capturas
│   └── storage/                 logs, correos, expedientes, archivos y respaldos (fuera de git)
├── mcp/                         servidor MCP en TypeScript para Claude Desktop o Code
├── wt-*/                        worktrees de trabajo anteriores (no son parte del producto)
└── ejemplo sass de eventos-asistencia/   referencia de patrones (no es parte del producto)
```

---

## 14. Índice de docs

Todos los documentos están en `licitapp/docs/`.

| Documento | De qué trata |
|---|---|
| `etapa1_reporte.md` | Validación de fuentes de ChileCompra: ZIP, API, cuota y límite de velocidad |
| `etapa1_mapa_campos.md` | Mapa de campos del ZIP y de la API hacia el índice local |
| `fuentes_oficiales.md` | Accesos desde la ficha a las fuentes oficiales |
| `seguridad_api.md` | Autorización de la API y del MCP: keys, permisos y política común |
| `despliegue.md` | Despliegue en cPanel: document root, crons y HTTPS |
| `estrategia_competencia_abm.md` | Competencia en Chile y estrategia ABM (fases A, B y C) |
| `referentes_eeuu.md` | Qué hace el mercado de EE.UU. y qué conviene traer |
| `interfaz_minimalista.md` | Interfaz minimalista del 19-12-2026: menú reducido y sitio comercial retirado |
| `cabecera-oportunidades.md` | Cabecera fotográfica de Oportunidades (ítem 24) |
| `paleta-marca.md` | Paleta de marca de Licitador.app y auditoría de contraste |
| `diagnostico-qa-11-puntos.md` | Diagnóstico QA/UX de los 11 puntos del dueño |
| `pr-qa-11-puntos.md` | PR de QA/UX: 8 de los 11 puntos resueltos |
| `estudio-planos-costos.md` | Estudio de viabilidad: revisar planos y costos dentro del journey |
| `demo-journey-oferente.md` | Demo del journey del oferente, control de calidad y estado de WhatsApp de extremo a extremo |
| `journey-oferente-incremento-1.md` | Incremento 1: consentimiento explícito de WhatsApp (opt-in/opt-out) y viabilidad en 4 ejes |
| `journey-oferente-incremento-2-propuestas.md` | Incremento 2: versionado y aprobación de propuestas (técnica, económica, administrativa) |
| `journey-oferente-incremento-2-auditoria.md` | Auditoría final de inadmisibilidad antes del cierre |
| `journey-oferente-incremento-3-documentos.md` | Incremento 3: carga y validación documental (paso 13) |
| `journey-oferente-incremento-4-presupuesto.md` | Incremento 4: validación del presupuesto (XLSX / APU) |
| `journey-oferente-incremento-5-archivos-wa.md` | Incremento 5: recibir documentos de la carpeta por WhatsApp |
| `journey-oferente-incremento-6-filtro-ubicacion.md` | Incremento 6: filtro por ubicación (catálogo CUT) |
| `journey-oferente-incremento-7-zonas-santiago.md` | Incremento 7: zonas del Gran Santiago |
| `journey-oferente-incremento-8-propuesta-comercial.md` | Incremento 8: contexto de la empresa, borrador comercial y de costos, PPT y enlace en vivo |
| `journey-oferente-incremento-9-comercial-whatsapp.md` | Incremento 9: flujo comercial por WhatsApp (interés, borrador, enlace, responsable, seguimiento) |
| `journey-oferente-incremento-10-propuesta-fases.md` | Incremento 10: la propuesta comercial en 3 fases |

---

## 15. Referencia (detalle conservado de la versión anterior)

### Panel

- **Oportunidades**: licitaciones abiertas por afinidad, con evidencia, datos faltantes y botones 👍 / 👎 (con motivo)
  y seguimiento. Lo que se marca como no relevante desaparece de la lista, de las alertas y del MCP.
- **Ficha**: análisis por factor, fórmula del puntaje, checklist antes de ofertar, nota interna e historial de decisiones.
  Muestra además las ofertas recibidas y los precios de referencia de licitaciones parecidas.
- **Seguimiento**: el pipeline va de Interesa a Preparando, luego a Postulada y termina en un resultado (ganada o no ganada).
  - Arriba, un resumen de lo que está en juego, la tasa de adjudicación, el monto ganado y un radar de cierres.
  - Las tarjetas se arrastran entre etapas, con Deshacer.
  - El panel lateral asigna responsable, marca los 7 pasos para ofertar en Mercado Público y guarda la nota.
  - Resultado muestra los más recientes; el resto está en **Resultados**, con filtros y CSV.
- **Buscar**: todo el índice, desde enero de 2023.
  - Filtros por región o comuna (CUT), tamaño, plazo de cierre, fecha de publicación y organismo.
  - Selector entre Licitaciones y Compras Ágiles.
  - **Me sirve** registra una omisión, es decir, una licitación relevante que no apareció.
- **Perfil y calibración**: editor del perfil, precisión por tramo de puntaje, motivos de descarte y omisiones.
- **Alertas**: correo y Google Chat, sin avisar dos veces lo mismo. El webhook se guarda cifrado. Hay un botón
  **Revisar ahora**.
- **Conexión con Claude** (API keys), **Usuarios**, **Mi cuenta** y **Agente de WhatsApp** (números del equipo, contexto
  de la empresa y comportamiento).

### Afinidad v2 (calibrada el 4-10-2026)

La fórmula es **puntaje = servicios + contexto × (servicios / 40)**. El contexto (sector, región, presupuesto y
capacidades) solo pesa en proporción a qué tan fuerte coincide el servicio. Además:

- Los términos genéricos («curso», «taller») solo suman junto a un tema del perfil.
- Las etiquetas UNSPSC no cuentan como palabras del comprador.
- Las frases contenidas en otras cuentan una sola vez.

### Inteligencia de mercado y cuentas objetivo

- **Compradores, competidores y contratos por vencer.** Salen de las ofertas y de la duración del contrato que trae el
  ZIP mensual, con 36 meses de historia.
- **Tipo de comprador.** Se deduce del nombre del organismo (`tipoComprador()`).
- **Puntaje de cuenta** (0–100) y sus componentes:

  | Componente | Puntos |
  |---|---|
  | Billetera | 30 |
  | Frecuencia | 15 |
  | Intención | 25 |
  | Competencia | 15 |
  | Calidad | 10 |
  | Relación | 5 |

- **Ventana de silencio automática.** Mientras el organismo tiene una licitación del rubro en curso, solo se usa el foro
  (art. 35 ter).
- **Señales.** Contratos por vencer a 9 meses. Si el organismo publica dentro de la ventana, la licitación pasa a Interesa
  con origen «señal». Desde el 20-12-2026 las señales **no son una columna de Seguimiento** (el tablero empieza en
  Interesa): se confirman o descartan en el **Plan de cuenta**. Para volver a mostrarlas en el tablero, poner
  `SENALES_EN_SEGUIMIENTO = true` en `licitapp/config/senales.php`.

### Compra Ágil

Son cotizaciones de hasta 100 UTM que se deciden en uno o dos días.

- **Abiertas para ti** usa la misma afinidad que las licitaciones.
- Botones Cotizar, Ya cotizamos, Ganamos / No ganamos y Descartar.
- Tiene buscador propio, ficha con precios de Compras Ágiles parecidas y alertas.
- Los datos vienen de:
  - `sincronizar_compra_agil.php`: cada 15 min, API v2 en páginas de 10.
  - `ingesta_cot.php`: ZIP mensual de cotizaciones.
- La carga mensual aprende qué palabras anticipan el rubro de cada empresa.

### Herramientas MCP (`mcp/`)

| Herramienta | Resultado |
|---|---|
| `buscar_licitaciones` / `obtener_licitacion` | Índice y ficha con líneas UNSPSC, criterios y cambios |
| `oportunidades_empresa` / `analizar_oportunidad` | Abiertas por afinidad y análisis por factor, con decisión |
| `estado_actualizacion` | Frescura del índice y del refresco |
| `panorama_mercado` / `donde_competir` / `precios_para_ganar` | Inteligencia de mercado |
| `ver_perfil` / `simular_perfil` | Perfil y simulación sin guardar |
| `ver_seguimiento` / `ver_oferta` / `ver_tareas` / `ver_cuentas` / `ver_cuenta` | Pipeline, carpeta, tareas y expediente |
| `completar_oferta` ✎ / `actualizar_item_oferta` ✎ / `cambiar_estado_licitacion` ✎ / `guardar_tarea` ✎ / `registrar_nota` ✎ | Escrituras con key personal: bitácora y deshacer |

✎ = escribe. Prompts del servidor: `preparar_oferta`, `revisar_pendientes`, `registrar_reunion` y `debrief_licitacion`.

### Etapa 1: resultados (4-10-2026)

- **Descarga masiva**: `https://transparenciachc.blob.core.windows.net/lic-da/{AAAA}-{M}.zip`, regenerada a diario. No
  trae licitaciones abiertas: esas salen **solo de la API**.
- **API con ticket**: `estado=activas` devuelve unas 4.600 abiertas en una llamada. El detalle trae el monto solo en
  alrededor del 20 % de los casos.
- **Límite de velocidad**: ráfagas cortas y luego HTTP 429. El cliente deja 5 s entre llamadas.

### Pendiente del producto

1. Configurar el correo real (SMTP) y el webhook de Google Chat en **Alertas**.
2. Desplegar en cPanel siguiendo `licitapp/docs/despliegue.md`.
3. Fase C de la estrategia ABM: pipeline hasta el cobro (garantías, contrato y pago) y OAuth en el MCP. HubSpot queda fuera
   por ahora.
4. ⚠ pendiente: definir un túnel con URL fija (dominio `licitador.app`) en lugar del Quick Tunnel.
