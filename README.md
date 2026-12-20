<div align="center">

# Licitador.app

### Tu equipo comercial para ganarle licitaciones al Estado, desde WhatsApp.

**Encuentra las licitaciones que calzan con tu empresa, decide en minutos si vas o no, arma la oferta y la
propuesta con IA, y opera todo el equipo desde WhatsApp. Una persona aprueba cada paso que importa.**

Hack CChC 2026 · Cámara Chilena de la Construcción · Track: Track 1 - Agentes para el desarrollo de proyectos

</div>

---

## ▶ Video demo

> ### ▶ [Ver el video demo de Licitador.app en YouTube](https://www.youtube.com/watch?v=kfOce1zV_xE)
>
> [![Video demo de Licitador.app: agente de IA por WhatsApp para licitaciones públicas en Chile](https://img.youtube.com/vi/kfOce1zV_xE/maxresdefault.jpg)](https://www.youtube.com/watch?v=kfOce1zV_xE)
>
> *Haz clic en la imagen para ver el video con voz en YouTube.*

---

## El problema

ChileCompra publica **más de 8.000 licitaciones al mes** (8.142 en agosto de 2026, según los datos abiertos oficiales) y
en un día cualquiera hay **más de 4.600 abiertas** al mismo tiempo. Para una empresa mediana o una pyme
contratista, venderle al Estado hoy significa:

- 🔎 **Revisar a mano** Mercado Público o boletines por correo, y perder oportunidades que sí le servían.
- 📋 **Copiar datos a planillas** para decidir si postula, sin un criterio común en el equipo.
- 📁 **Armar la carpeta** (garantías, F30, experiencia, presupuesto) y la propuesta en Word, Excel y PowerPoint, a
  contrarreloj y con riesgo de quedar **inadmisible** por un documento vencido.
- 💬 **Coordinar todo por WhatsApp**, sin registro de quién decidió qué ni de qué versión se envió.

**¿Para quién es?** Constructoras, inmobiliarias, contratistas de obras menores y empresas de servicios a la construcción que venden o
quieren vender al sector público: Estado, municipalidades, servicios de salud, MOP, gobiernos regionales. También para
mandantes que quieren publicar **licitaciones privadas** e invitar a oferentes.

## La solución

**Licitador.app convierte el flujo de licitaciones de Mercado Público en un pipeline comercial.**

| | Qué hace | Por qué importa |
|---|---|---|
| 🎯 **Oportunidades con afinidad explicada** | Lee todas las licitaciones y te muestra las que calzan con el perfil de tu empresa (rubro, región, monto), con la evidencia de por qué. | Dejas de revisar miles de fichas. Ves 10 que sí te sirven. |
| 📍 **Búsqueda por ubicación real** | Filtros por región, provincia y comuna con el catálogo oficial (16 regiones, 56 provincias, 346 comunas). | «Pavimentación en la Región de Valparaíso» en un clic. |
| 🧭 **Pipeline comercial** | Nueva → Interesa → Preparando oferta → Postulada → Ganada / Perdida, con responsable, tareas y radar de cierres. | Todo el equipo ve lo mismo. Nada se cae por un plazo. |
| 📁 **Carpeta de oferta inteligente** | Requisitos, criterios, fechas y riesgos citando las bases. Viabilidad Go/No-Go, validación de documentos, del presupuesto y auditoría de inadmisibilidad. | Llegas al cierre sabiendo que la oferta es admisible. |
| ✍️ **Propuesta comercial en 3 fases** | Para los oferentes borrador con IA, validación interna por enlace, y pieza final (Documento y página web) con el texto aprobado verificado. | Una propuesta profesional en minutos, sin inventar cifras. |
| 💬 **Agente de WhatsApp** | Consulta, mueve etapas, asigna responsables, recibe documentos y notas de voz. Siempre pide un «sí» antes de escribir. | El equipo en terreno opera desde el teléfono que ya usa. |
| 🏛️ **Licitaciones privadas** | Un mandante publica, invita, recibe ofertas y adjudica, sin ChileCompra ni gestionar correos independientes. | El mismo sistema sirve a quien compra y a quien vende. |
| 🤖 **Conexión con Claude (MCP)** | Los mismos datos y acciones desde Claude Desktop o Claude Code. | Análisis avanzados sin exportar planillas. |

## Capturas

> ✍️ COMPLETAR: reemplaza cada imagen por una captura real tomada **con los datos de ejemplo** (nunca con datos de clientes).
> Sugerencia: guárdalas en `docs/capturas/` y cambia la URL de cada imagen.

## Equipo

| Integrante | Rol en el proyecto | Contacto |
|---|---|---|
| Jonathant Cerna | Desarrollo, Jefe de proyecto | jonathant.c@cebra.com |
| Jairo Andrade | Desarrollo| jairo.a@cebra.com |
| Nicolás Martínez | QA, investigador y validador de producto | nicolas.m@cebra.com|
| Benjamín Lara | QA, investigador y validador de producto | benjamin.l@cebra.com|
|Catalina Olivares | Estrategia y lifecycle | catalina.o@cebra.com|

**Empresa u organización detrás del proyecto:** Team Cebra

**Track de la Hack CChC 2026:** Track 1 Desarrollo del proyecto. Ahorra tiempo invertido en la revisión de viabilidad de una postulación o de la administración de una licitación privada a través de WhatsApp.

---

## 🚀 Pruébalo en 5 minutos (con datos ficticios)

No necesitas claves de ChileCompra ni Mercado Publico, de IA ni de WhatsApp. La demo usa **solo datos inventados**: una constructora
ficticia, organismos ficticios y licitaciones ficticias (códigos `999x-…`).

**Requisitos:** PHP 8.2 con `pdo_mysql`, `mbstring`, `zip` y `curl`; MariaDB 10.4+ o MySQL 8 (XAMPP sirve); Node 18+ solo
si quieres correr las pruebas del agente.

```bash
cd licitapp
cp .env.example .env
# Edita en .env: DB_NAME=licitapp_demo y, si hace falta, DB_USER / DB_PASS
php bin/migrate.php --crear-db          # crea la base y aplica las migraciones
php bin/sembrar_demo_jurado.php         # carga los datos de ejemplo (ficticios)
php -S 127.0.0.1:8080 -t public         # levanta el panel
```

Abre <http://127.0.0.1:8080/login.php> y entra con:

| Usuario | Contraseña | Qué ves |
|---|---|---|
| `demo.admin@quillay-andino.test` | `LicitadorDemo2026!` | Constructora ficticia, **administradora** (puede todo) |
| `demo.miembro@quillay-andino.test` | `LicitadorDemo2026!` | La misma constructora, rol **miembro** |
| `demo.mandante@valle-verde.test` | `LicitadorDemo2026!` | Municipalidad ficticia, cuenta **demandante** (licitaciones privadas) |

> La contraseña es solo de demostración y está documentada a propósito. Puedes cambiarla con `DEMO_CLAVE=... php bin/sembrar_demo_jurado.php`.

**Recorrido sugerido (3 minutos):**

1. **Oportunidades**: las obras que calzan con el perfil del oferente, con su puntaje de afinidad y la evidencia de
   por qué aparecen. El «Servicio de aseo» (fuera del rubro) no se cuela y quedó descartado en Seguimiento.
2. **Seguimiento**: el pipeline con casos en *Interesa*, *Preparando oferta* y *Perdida*, con responsables y tareas.
3. **Caso demo de pavimentación**: abre `panel/oferta.php?codigo=9991-12-LE26` («Mejoramiento y pavimentación de calle
   Los Aromos, Valle Verde»): requisitos con su cita en las bases, criterios con autoevaluación, fechas clave,
   riesgos y viabilidad.
4. **Propuesta comercial**: `panel/propuesta_comercial.php?codigo=9991-12-LE26`, el borrador v1 generado al decidir
   «Go», listo para iterar, validar y producir la pieza final (PPT).
5. **Agente de WhatsApp sin teléfono**: `cd agente-wa && npm install && npm test` reproduce la conversación completa
   (consultar, «vamos por esta», «sí», asignar, voz, fases de la propuesta) con WhatsApp y LLM simulados.
   La prueba de extremo a extremo usa PHP y MariaDB locales (por defecto las rutas de XAMPP en macOS; el PHP se cambia
   con `PHP_BIN`) y la base de pruebas `licitapp_mcp_test`, que vacía en cada corrida.

**Datos de ejemplo incluidos** (`licitapp/bin/sembrar_demo_jurado.php`):

- 2 cuentas: *Constructora Quillay Andino SpA (ficticia)*, ofertante, y *Municipalidad Ficticia de Valle Verde*, mandante.
- 3 usuarios demo (arriba).
- 7 licitaciones inventadas de 3 organismos inventados, entre ellas la demo de pavimentación **9991-12-LE26**.
- Carpeta de oferta completa del caso demo, pipeline en 4 etapas, 3 tareas, contexto de empresa ficticio y un borrador de
  propuesta comercial.

---

## Arquitectura

```mermaid
flowchart LR
  CC[(Datos abiertos y API<br/>de ChileCompra)] --> CRON[Crons PHP<br/>ingesta, afinidad, alertas]
  CRON --> DB[(MariaDB)]
  WEB[Panel web + API v1<br/>PHP 8.2] <--> DB
  WA((WhatsApp)) <--> PUENTE[Puente WhatsApp<br/>externo]
  PUENTE <--> AG[Agente WhatsApp<br/>Node 18]
  AG -- API v1 con token --> WEB
  AG <--> LLM[LLM<br/>DeepSeek o Anthropic]
  AG --> STT[Voz a texto<br/>ElevenLabs]
  CLAUDE[Claude Desktop / Code] --> MCP[Servidor MCP<br/>Node/TypeScript] -- API v1 --> WEB
  NAV((Navegador<br/>y teléfono)) --> WEB
```

| Pieza | Tecnología | Carpeta |
|---|---|---|
| Panel web, API v1 y crons | PHP 8.2 sin framework + MariaDB | `licitapp/` |
| Agente de WhatsApp | Node 18 + Express | `licitapp/agente-wa/` ([README técnico](licitapp/agente-wa/README.md)) |
| Servidor MCP para Claude | Node + TypeScript | `mcp/` |
| Migraciones | SQL numerado + `bin/migrate.php` | `licitapp/sql/` |
| Pruebas | PHP plano (base `*_test`) y `node --test` | `licitapp/tests/`, `licitapp/agente-wa/test/`, `mcp/test/` |

Toda consulta de un usuario sale del índice local: solo los crons hablan con ChileCompra, con un único controlador de
cuota. La cuenta de cada petición sale siempre de la API key o del número de WhatsApp, nunca de un parámetro.
El detalle completo (flujos, variables, operación, escalabilidad) está en [README-TECNICO.md](README-TECNICO.md).

## Propio vs. terceros

| Construido por el equipo | De terceros |
|---|---|
| Todo `licitapp/`: panel, API v1, crons, migraciones, motor de afinidad, carpeta de oferta, validaciones, propuesta en 3 fases, generador de PPT y enlaces | PHP, MariaDB, Apache, Node.js |
| Todo `licitapp/agente-wa/`: herramientas, guardarraíles, flujo comercial, voz y documentos | Librerías Node: `express`, `dotenv`, `@anthropic-ai/sdk`, `@modelcontextprotocol/sdk`, `zod` (y `typescript`, `tsx`, `vitest` para desarrollo) |
| Servidor MCP (`mcp/src/`) | Servicios: DeepSeek y Anthropic (LLM), ElevenLabs (voz), Cloudflare Tunnel, SMTP y Google Chat (alertas) |
| Diseño de interfaz, logo e ilustraciones de Licitador.app | Puente de WhatsApp (qr-worker sobre Baileys): **repositorio externo, no incluido** |
| Datos de ejemplo ficticios | Datos públicos: ChileCompra (datos abiertos, API de Mercado Público y Compra Ágil), catálogo CUT (SUBDERE/INE), logos de organismos desde Wikidata/Wikimedia |
| — | Tipografías Nunito Sans e Inter (SIL OFL), fuente de íconos IcoMoon, logo de la CChC (marca de su titular) |

## Qué funciona hoy y qué falta

**Funciona hoy (probado en una instancia local con datos reales de ChileCompra):**

- ✅ Ingesta de datos abiertos y de la API oficial: cerca de 500.000 licitaciones indexadas desde 2023, más Compra Ágil.
- ✅ Afinidad explicada, búsqueda con filtros de ubicación e inteligencia de mercado (compradores, montos, competidores).
- ✅ Pipeline comercial con tablero, responsables, tareas y bitácora con deshacer.
- ✅ Carpeta de oferta: Go/No-Go, validación documental, presupuesto XLSX y auditoría de inadmisibilidad.
- ✅ Propuesta comercial en 3 fases con PPT, enlace en vivo, validación del cliente y pieza final verificada por hash.
- ✅ Licitaciones privadas (mandante y oferentes).
- ✅ Agente de WhatsApp en vivo: texto y voz, flujo comercial, documentos, fases de la propuesta y alertas.

**Lo que falta (lista honesta):**

- ⏳ Despliegue en un servidor con dominio fijo (hoy corre en local con un túnel temporal).
- ⏳ Migrar de WhatsApp Web (Baileys) a la API oficial de WhatsApp Business.
- ⏳ Corrección de montos de origen: la API entrega el monto en cerca del 20 % de los casos y algunos vienen mal.
- ⏳ Marca propia por cuenta (logo y colores de cada empresa en la propuesta).
- ⏳ Respaldos programados, SMTP real y aviso cuando se agota el saldo del proveedor de IA.
- ⏳ Medir el tiempo real que ahorra en la preparación de una oferta (aún no tenemos una cifra verificable).
- ⚠️ Pruebas con fallas conocidas y previas: `tests/compra_agil.php` (3 de 111) y `tests/alertas.php` (3 de 37, Google Chat).

## Supervisión humana

**La IA propone, una persona decide.**

- ✋ **Nada se escribe sin un «sí».** Por WhatsApp, el agente describe la acción y espera la confirmación en otro mensaje.
  El «sí», el «no» y el «reintentar» los procesa código determinista, no el modelo de lenguaje.
- 👤 **Roles.** Solo un administrador de la cuenta puede pedir acciones que escriben; un miembro solo consulta.
- 🔢 **Sin cifras inventadas.** La IA solo redacta; el sistema rechaza cualquier cifra que no esté en los datos.
- ✅ **Validación con huella.** La propuesta pasa por validación (interna, con su nombre) y la pieza final
  solo se produce si el texto es idéntico al validado (SHA-256).
- 🏛️ **La oferta la presenta siempre una persona en Mercado Público.** El sistema nunca envía nada al organismo.
- 📜 **Todo queda registrado** en la bitácora de la cuenta, con deshacer desde el panel.

## Roadmap

| Horizonte | Qué |
|---|---|
| **Próximos 3 meses** | Servidor con dominio fijo, API oficial de WhatsApp Business, piloto con ✍️ COMPLETAR: N constructoras socias de la CChC, medición del tiempo ahorrado por oferta |
| **6 meses** | Marca propia por cuenta, lectura automática de bases (PDF) para llenar la carpeta, alertas por rubro de la construcción, integración con planillas de costos (APU) |
| **12 meses** | Recomendación de precio con historial de adjudicaciones, panel para gremios y mandantes privados|

---

## Seguridad y datos de este repositorio

- Este repositorio **no contiene datos reales**: ni licitaciones descargadas, ni datos de clientes, ni claves. Los datos
  de ejemplo son ficticios y se generan con `bin/sembrar_demo_jurado.php`.
- Todas las variables están en `licitapp/.env.example`, `licitapp/agente-wa/.env.example` y `mcp/.env.example`, con
  valores de ejemplo. **Nunca subas un `.env` real.**
- Antes de cada publicación se corre `python3 licitapp/bin/escanear_secretos.py .` (claves, correos, teléfonos, RUT,
  túneles temporales y rutas personales).

## Licencia

✍️ COMPLETAR: ver [LICENSE](LICENSE). Mientras no se elija una licencia, el código se publica solo para la evaluación
del jurado de la Hack CChC 2026.
