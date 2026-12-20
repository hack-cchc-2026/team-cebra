# agente-wa: agente de WhatsApp de Licitador.app

Servicio Node (Express) que conversa por WhatsApp, por **texto o nota de voz**, con el equipo de cada empresa cliente.
Solo atiende licitaciones de Mercado Público y licitaciones privadas.

Con las herramientas de Licitapp (API v1 y servicios `agente_wa_*`) puede:

- consultar oportunidades, fichas, seguimiento, competencia, precios y tareas;
- registrar interés y preparar y compartir el borrador comercial;
- asignar responsables y avisarles;
- recibir documentos para la carpeta de oferta;
- llevar la propuesta comercial por sus 3 fases;
- operar licitaciones privadas;
- enviar avisos proactivos.

> **No reimplementa WhatsApp.** El canal lo opera el **qr-worker de SocialShop** (Baileys, `:8787`), que es un repositorio
> externo. Este servicio recibe sus webhooks y responde a través de él.

La visión general del sistema está en el [README raíz](../../README.md). El detalle por incremento está en
`../docs/journey-oferente-incremento-*.md`. Las marcas **⚠ pendiente** indican algo que el código no deja claro.

---

## 1. Cómo funciona

```mermaid
sequenceDiagram
  participant U as Persona (WhatsApp)
  participant QR as qr-worker :8787
  participant AG as agente-wa :8790
  participant L as Licitapp (Apache, PHP)
  participant LLM as DeepSeek / Anthropic
  participant STT as ElevenLabs
  U->>QR: mensaje (texto, audio o archivo)
  QR->>AG: POST /wa/webhook (X-WACRM-Event-Id, firma HMAC opcional)
  AG->>L: GET agente_wa_resolver.php?numero= (Bearer AGENTE_WA_TOKEN)
  L-->>AG: usuario, cuenta, rol, tipo de cuenta, contexto y comportamiento, consentimiento
  AG->>L: GET agente_wa_conversacion.php (historial)
  opt nota de voz
    AG->>QR: descarga el audio
    AG->>STT: speech-to-text
  end
  alt «sí», «no», «solo avísale» o «reintentar» ante algo pendiente
    AG->>L: agente_wa_comercial.php (determinista, sin LLM)
  else turno normal
    AG->>LLM: prompt de sistema + historial + herramientas visibles para su rol y tipo
    LLM->>AG: llamadas a herramientas
    AG->>L: API v1 (Bearer api key de SU cuenta) o servicios agente_wa_*
  end
  AG->>QR: POST /sessions/:id/send (firmado; sin URLs internas)
  QR->>U: respuesta
  AG->>L: POST agente_wa_conversacion.php (memoria y auditoría)
```

### Enrutamiento número → cuenta y rol

1. El webhook trae `data.from`. El agente lo resuelve con `agente_wa_resolver.php`, un servicio con token compartido
   `AGENTE_WA_TOKEN` que busca en todas las cuentas por `usuarios.whatsapp_phone`.
2. **Si el número no está registrado o el agente está apagado para esa persona, se ignora**: no se responde nada.
3. Con la cuenta resuelta, el agente usa **la API key de esa cuenta** (`LICITAPP_API_KEYS`, mapa `account_id → lk_…`).
   La empresa sale siempre de la key. Si no hay key para esa cuenta, también se ignora (`cuenta_sin_credencial` en el log).
4. El **rol** decide qué puede hacer (`alcancePorRol()`):
   - `admin` y `superadmin` leen y escriben;
   - `miembro` solo lee, y ni siquiera ve las herramientas de acción.
5. El **tipo de cuenta** decide qué herramientas ve (`herramientasParaRol()`):
   - `ofertante`: propuesta comercial, flujo comercial, invitaciones privadas y ofertar;
   - `demandante`: crear, publicar, invitar y adjudicar privadas.
6. Los servicios PHP vuelven a validar en cada llamada que el número pertenezca a esa cuenta, el tipo de cuenta, el rol,
   el consentimiento y la visibilidad.

### Las 4 piezas del comportamiento

El prompt de sistema (`construirSystemPrompt()` en `src/agente.js`) se arma con una base común (dominio, guardarraíles y
uso de herramientas) más cuatro piezas por conversación:

| Pieza | De dónde sale | Para qué |
|---|---|---|
| **1. Perfil comercial** | Perfil de la cuenta en Licitapp: servicios, exclusiones, rubros y RUT. No va en el prompt: el agente lo consulta con `ver_perfil`, y la afinidad de `buscar_oportunidades` y `analizar_licitacion` se calcula con él. | Saber qué le sirve a la empresa. |
| **2. Contexto de la empresa** | Panel → Configuración → Agente de WhatsApp, campo *contexto* (tabla `agente_config`), más el nombre de la cuenta. Para la propuesta comercial se usa además el contexto estructurado del panel *Contexto de la empresa* (migración 049). | Quién es la empresa. |
| **3. Comportamiento** | Mismo panel, campo *comportamiento* (`agente_config`). | Tono y reglas de respuesta propias de la cuenta. |
| **4. Rol de quien escribe** | Resolver: nombre, `admin` / `miembro` / `superadmin` y el tipo de cuenta (`ofertante` o `demandante`). | Qué puede pedir y qué herramientas ve. |

⚠ pendiente: el pedido original habla de «4 piezas» sin definirlas. Esta tabla las reconstruye a partir del código.

---

## 2. Herramientas

Columnas:

- **Cat.**: `lectura`, `acción` (escribe) o `alerta` (suscripción reversible).
- **Tipo**: el tipo de cuenta que la ve (`ambos`, `ofertante` o `demandante`).
- **«sí»**: si exige confirmación explícita en un turno posterior.

Un `miembro` solo ve las de lectura y alerta.

### Consulta (ambos tipos)

| Herramienta | Cat. | Qué hace |
|---|---|---|
| `buscar_oportunidades` | lectura | Licitaciones abiertas ordenadas por afinidad con el perfil (0–100; no es la probabilidad de ganar) |
| `buscar_licitaciones` | lectura | Busca en todo el índice por texto, organismo, región, comuna, zona de Santiago, monto o fechas |
| `ver_ficha_licitacion` | lectura | Ficha completa por código: datos, ítems, cambios y frescura del índice |
| `analizar_licitacion` | lectura | Afinidad, checklist, precio para ganar y viabilidad en 4 ejes con Go/No-Go |
| `ver_competencia` | lectura | Dónde competir con ventaja: un solo oferente, poca competencia, desiertas, contratos que vencen |
| `ver_precios` | lectura | Precio ganador como % del monto publicado, en el rubro |
| `ver_panorama` | lectura | Panorama del rubro en 12 meses frente a los 12 anteriores |
| `ver_seguimiento` | lectura | Licitaciones en curso con estado, cierre, responsable, carpeta y tareas |
| `ver_tareas` / `ver_agenda` | lectura | Tareas por vista (atrasadas, hoy, semana…) y agenda a 30 días |
| `ver_perfil` | lectura | Perfil comercial y señales de calibración (se edita en el panel, no por chat) |
| `ver_propuestas` | lectura | Propuestas técnica, económica y administrativa de la carpeta: estado y versiones |
| `revisar_documentos` | lectura | Documentos que faltan, vencidos o por vencer, y requisitos cubiertos |
| `revisar_presupuesto` | lectura | Coherencia del presupuesto XLSX consigo mismo y con el monto a ofertar, citando celda |
| `auditar_inadmisibilidad` | lectura | Auditoría final antes del cierre: excluyentes, garantía, coherencia |
| `ver_mis_alertas` | lectura | Alertas proactivas de este número |

### Acciones generales (ambos tipos, con «sí»)

| Herramienta | Qué hace |
|---|---|
| `mover_estado` | Mueve una licitación en Seguimiento (interesa, preparando, postulada, ganada, perdida, descartada) |
| `crear_o_editar_tarea` | Crea o edita una tarea (título, fecha, responsable, licitación o cuenta) |
| `registrar_nota` | Nota o contacto en el expediente de una cuenta objetivo (rechazado en ventana de silencio) |
| `guardar_propuesta` | Guarda una versión nueva de una propuesta técnica, económica o administrativa, en borrador |
| `cambiar_estado_propuesta` | En revisión, aprobada, borrador o descartada |

### Alertas (ambos tipos, sin «sí»)

| Herramienta | Qué hace |
|---|---|
| `crear_alerta` | Suscribe el número a cambios de **estado** o de **cierre** de una licitación |
| `cancelar_alerta` | Cancela por id o por código |

### Propuesta comercial y flujo comercial (solo ofertante)

| Herramienta | Cat. | «sí» | Qué hace |
|---|---|---|---|
| `ver_borrador_comercial` | lectura | — | Borrador de propuesta comercial y costos (se genera al pasar a Preparando), con fuentes |
| `generar_borrador_comercial` | acción | sí | Nueva versión del borrador con los datos de hoy |
| `enlace_propuesta_comercial` | acción | sí | Enlace en vivo de solo lectura (1–90 días, 7 por defecto) con la URL pública vigente |
| `registrar_interes` | acción | no ¹ | «Vamos por esta» → **Interesado**, y ofrece preparar el borrador y enviar el enlace |
| `asignar_responsable` | acción | no ¹ | Asigna o reasigna el responsable. Solo si el usuario lo pidió, le avisa por WhatsApp o le comparte su propio enlace, con su mensaje textual. |
| `seguimiento_comercial` | lectura | — | Prioriza lo que está en Interesado o Preparar oferta y explica por qué. Si lo pide un admin, deja una tarea de seguimiento por licitación. |
| `preferencias_seguimiento` | alerta | — | Pausa o activa los avisos diarios y su horario (hora de Chile) |
| `fase_propuesta_comercial` | lectura | — | Fase (1, 2 o 3), rondas con nota, validación, observaciones y pieza final |
| `iterar_propuesta_comercial` | acción | no ² | Fase 1: ronda nueva con IA usando el **mensaje real** del usuario |
| `volver_ronda_propuesta_comercial` | acción | no ² | Fase 1: vuelve al texto de una ronda anterior (crea otra versión) |
| `enviar_maqueta_validacion` | acción | sí | Fase 1 → 2: congela la maqueta y crea el enlace de validación |
| `validar_propuesta_comercial` | acción | sí | Fase 2: validación interna, `aprobada` u `observaciones` (que vuelve a la Fase 1) |
| `producir_pieza_final` | acción | sí | Fase 2 → 3: pieza final con KV oficial, solo con validación aprobada y el texto idéntico (hash) |
| `volver_fase_propuesta_comercial` | acción | sí | Vuelve a la Fase 1 o 2 con un motivo; anula la validación y la pieza final vigentes |

¹ No piden «sí» al modelo, pero el código verifica contra el **texto real del usuario** que la intención exista. Ver los
guardarraíles.
² Son reversibles: crean una versión nueva y no borran nada.

### Licitaciones privadas

| Herramienta | Tipo | Cat. | «sí» | Qué hace |
|---|---|---|---|---|
| `ver_intake_privada` | demandante | lectura | — | Estado del intake en curso (datos y archivos) |
| `iniciar_licitacion_privada` | demandante | acción | no | Abre un intake para crear una privada por WhatsApp |
| `fijar_datos_privada` | demandante | acción | no | Nombre, mandante, tipo, moneda, monto y cierre |
| `adjuntar_documento_privado` | demandante | acción | no | Clasifica el último archivo recibido (bases, anexo, EETT, planos…) |
| `listar_documentos_privada` | demandante | lectura | — | Archivos del intake |
| `cancelar_intake_privada` | demandante | acción | no | Cancela el intake |
| `confirmar_y_crear_privada` | demandante | acción | sí | Crea la privada con sus documentos |
| `listar_mis_privadas` | demandante | lectura | — | Privadas propias con su estado y código `PRIV-…` |
| `ver_ofertas_recibidas` / `ver_ofertantes_invitables` | demandante | lectura | — | Ofertas recibidas y cuentas que se pueden invitar |
| `publicar_privada` / `cerrar_privada` / `invitar_ofertante` / `adjudicar_privada` | demandante | acción | sí | Ciclo de la privada |
| `ver_mis_invitaciones` / `ver_invitacion_privada` | ofertante | lectura | — | Invitaciones recibidas y su ficha (la marca como vista) |
| `ofertar_en_privada` | ofertante | acción | sí | Envía o actualiza la oferta (monto y mensaje) |

---

## 3. Guardarraíles

Están **en código**, no solo en el prompt.

- **Dominio.** Solo licitaciones. Lo demás se rechaza con amabilidad y se reencauza (`SYSTEM_BASE`).
- **La fuente de verdad son las herramientas.** El agente nunca afirma un estado a partir del historial: lo vuelve a
  consultar en el turno.
- **Permiso por rol y tipo** (`ejecutarHerramienta()`):
  - un `miembro` que pide una acción recibe `permiso_insuficiente`;
  - una herramienta de otro tipo de cuenta devuelve `tipo_incorrecto`;
  - el backend lo vuelve a validar.
- **Confirmación.** Toda acción sin `sinConfirmacion` exige `confirmado: true`. Sin él, devuelve `necesita_confirmacion`
  con un resumen, y el agente describe la acción y espera el «sí». Nunca ejecuta en el mismo turno en que propone.
- **«sí», «no», «solo avísale» y «reintentar» deterministas.** `continuarComercialWa()` los interpreta **antes** del LLM.
  - Solo valen contra la acción pendiente guardada en `agente_wa_acciones` (cuenta, número, persona y licitación, con
    caducidad de 2 h). Si la conversación cambia de tema, la oferta caduca.
  - Las herramientas comerciales no tienen parámetro `confirmado`, así que un «confirmado» inventado por el modelo no
    ejecuta nada.
- **Verificación de intención.**
  - `registrar_interes` exige que el mensaje real exprese una decisión («vamos por esta», «quiero postular a la segunda»),
    sin negación ni hipótesis, y con la licitación identificada: un código, un ordinal sobre la última lista mostrada o un
    foco único.
  - `asignar_responsable` solo avisa o comparte si el texto lo pide. Si el turno es un «sí» a una propuesta del agente, se
    combina con el mensaje anterior del usuario de los últimos 30 min (`textoInstruccion()`).
  - `iterar_propuesta_comercial` usa el pedido literal del usuario.
- **Respuestas falsas.** Si en el turno no corrió ninguna acción comercial y el modelo dice que envió, avisó o movió algo,
  `cerrarTurnoComercial()` reemplaza la respuesta por una aclaración.
- **Audio y texto valen igual.** La nota de voz se transcribe (ElevenLabs) y sigue exactamente el mismo camino. Si la
  transcripción es ambigua (nombres, códigos, montos), el agente confirma antes de actuar.
- **Envíos reales.** Un envío solo cuenta como hecho con el `message_id` del puente. En `SEND_MODE=dry` nada se marca como
  enviado ni cambia de etapa. Los reintentos reusan el mismo `client_message_id`, así que no hay duplicados.
- **Filtro de URLs locales.** `qrworker.enviarTexto()` quita de todo mensaje saliente las direcciones internas: localhost,
  127.x, redes privadas, `.local` y nombres sin dominio. Los enlaces se arman solo con la URL pública HTTPS vigente; si no
  la hay, no se crea ni se envía el enlace y la licitación no avanza.
- **Consentimiento.** Los avisos proactivos y a terceros solo llegan a números con opt-in vigente
  (`whatsapp_consentimiento`, migración 040), agente activo y número registrado.
- **Nunca se presenta, aprueba ni envía nada al mandante.** Eso lo hace una persona en Mercado Público.

---

## 4. Flujo comercial (incremento 9)

```mermaid
flowchart LR
  A["«vamos por la 2002-2-LP26»"] --> B[registrar_interes<br/>→ Interesado]
  B --> C{"¿Preparo el borrador<br/>y te envío el enlace?"}
  C -- «no» --> B2[Sigue en Interesado<br/>no se reofrece en 24 h]
  C -- «sí» --> D[Reusa o genera el borrador]
  D --> E[Enlace en vivo HTTPS<br/>7 días, revocable]
  E --> F{¿El puente confirma<br/>el envío?}
  F -- sí --> G[Preparar oferta<br/>+ bitácora]
  F -- falla --> H[Sigue en Interesado<br/>«reintentar» reusa todo]
  G --> I[asignar_responsable<br/>avisar o compartir si se pidió]
  G --> J[seguimiento_comercial<br/>tareas + resumen diario]
```

- **Responsables.**
  - «asígnasela a Ana» asigna o reasigna a un miembro activo de **esa** cuenta. Si hay homónimos, pide aclarar.
  - Si solo se asignó, ofrece avisarle o compartirle el enlace («sí», «solo avísale» o «no»).
  - «asígnasela a Ana, avísale y mándale el borrador» hace todo de una vez: Ana recibe **su propio** enlace.
  - Si se le pidió decirle algo («dile que…»), el mensaje se pasa textual.
  - Si no se puede avisar, la asignación se conserva y el agente da el motivo real: sin número, agente apagado o sin
    consentimiento.
- **Seguimiento y resumen diario.** `cicloSeguimiento()` corre cada `ALERTA_POLLER_MINUTOS`.
  - Como máximo envía un resumen al día por persona, y solo si hay novedades: un paso nuevo, un cierre en 48 o 24 h, o una
    tarea atrasada.
  - Solo dentro del horario de cada persona, de 9 a 19 h por defecto.
  - La primera ronda solo toma la línea base, así que no hay avisos retroactivos.
  - Cada persona recibe sus licitaciones y las que no tienen responsable.

---

## 5. Propuesta comercial en 3 fases por WhatsApp (incremento 10)

| Fase | Por WhatsApp |
|---|---|
| 1. Borrador e iteración con IA | Pides el cambio: «hazla más corta», «refuerza la experiencia en obras viales». El agente crea una ronda con la nota de qué cambió. Para volver: «vuelve a la ronda 5». |
| 2. Maqueta y validación | «envíala a validación», luego «sí»: maqueta y enlace de validación para el cliente o el equipo. Un admin valida con `validar_propuesta_comercial`. |
| 3. Pieza final con KV oficial | «produce la pieza final», luego «sí», solo con validación aprobada. El texto queda congelado y se verifica por hash. |

- La IA solo reescribe la **redacción**: no toca costos, evidencia ni fuentes, y una ronda con cifras inventadas se rechaza
  en PHP.
- El redactor es este mismo servicio, en `POST /propuesta/redactar`. Lo llama Licitapp tanto desde el panel como desde
  WhatsApp.
- **Avisos de fase** (`cicloAvisosFase()`, cada minuto):
  - cuando el cliente valida u observa por el enlace, avisa a quien creó ese enlace;
  - cuando se produce la pieza final, avisa a quien envió la maqueta, con su enlace en vivo.

---

## 6. Otros flujos

- **Documentos para la carpeta de oferta** (incremento 5, `src/documentosWa.js`), solo ofertante:
  1. Se envía un PDF, Word, Excel, PNG o JPG, de hasta 20 MB.
  2. Licitapp lo inspecciona sin guardarlo.
  3. El agente pregunta la carpeta y el requisito, resume y pide «sí».
  4. Licitapp lo guarda y el agente responde el resultado de la validación.

  El archivo pendiente vive en memoria: si el agente se reinicia, hay que reenviarlo.
- **Licitaciones privadas por WhatsApp** (demandante, `src/intake.js`): el intake recolecta los datos y los archivos, y
  luego se confirma la creación.
- **Alertas por licitación** (`src/poller.js`, cada `ALERTA_POLLER_MINUTOS`):
  - revisa las suscripciones, envía el aviso y recién después marca la referencia;
  - si falla el puente o la API, reintenta en el ciclo siguiente;
  - la ventana de «cierre próximo» es `AGENTE_WA_ALERTA_CIERRE_HORAS` (48 por defecto), en el `.env` del PHP.

---

## 7. Endpoints

### De este servicio (`:8790`)

| Ruta | Método | Acceso | Para qué |
|---|---|---|---|
| `/health` | GET | libre | `{"ok":true,"motor":"deepseek:deepseek-chat","send_mode":"live"}` |
| `/wa/webhook` | POST | firma HMAC si `WA_WEBHOOK_SECRET` está definido | Entrada de eventos del qr-worker (ver el contrato abajo) |
| `/url-publica` | GET | **solo local** (127.0.0.1 / ::1) | URL pública vigente del túnel, releída del archivo en cada llamada (503 si no hay) |
| `/propuesta/redactar` | POST | **solo local** + `Bearer AGENTE_WA_TOKEN` | Redactor con IA de la Fase 1 de la propuesta (no guarda nada) |

### De Licitapp que usa (`LICITAPP_API_BASE/api/v1/…`)

| Endpoint | Auth | Para qué |
|---|---|---|
| `agente_wa_resolver.php?numero=` | `AGENTE_WA_TOKEN` | Número → usuario, cuenta, rol, tipo, configuración y consentimiento (404 = ignorar) |
| `agente_wa_conversacion.php` | `AGENTE_WA_TOKEN` | Historial (GET) y registro (POST) |
| `agente_wa_alertas.php` | `AGENTE_WA_TOKEN` | Crear, listar, cancelar, revisar y confirmar alertas |
| `agente_wa_comercial.php` | `AGENTE_WA_TOKEN` | Flujo comercial, seguimiento, preferencias y avisos de fase |
| `agente_wa_documentos.php` | `AGENTE_WA_TOKEN` | Inspección y guardado de documentos recibidos |
| `agente_wa_intake.php` / `agente_wa_mercado.php` | `AGENTE_WA_TOKEN` | Intake y mercado de licitaciones privadas |
| `oportunidades.php`, `licitaciones.php`, `licitacion.php`, `analizar.php`, `competencia.php`, `precios.php`, `panorama.php`, `seguimiento.php`, `tareas.php`, `agenda.php`, `perfil.php`, `propuestas.php`, `propuesta.php`, `propuesta_comercial*.php`, `auditoria.php`, `documentos_oferta.php`, `presupuesto_oferta.php`, `estado_licitacion.php`, `tarea.php`, `registrar_nota.php` | `Bearer lk_…` de la cuenta | Lectura y acciones de la API v1 |

### Contrato del webhook entrante

- **Headers:**
  - `Content-Type: application/json`;
  - `X-WACRM-Event-Id`: idempotencia (un evento repetido devuelve `{"duplicado":true}`);
  - opcionales `X-WACRM-Timestamp` y `X-WACRM-Signature: sha256=<HMAC(WA_WEBHOOK_SECRET, "ts.body")>`.
- **Cuerpo:**

  ```json
  {
    "event_type": "message.received",
    "session_id": "<uuid de la sesión del puente>",
    "data": {
      "from": "569XXXXXXXX",
      "type": "text",
      "text": "¿qué oportunidades tengo?",
      "message_id": "<id>",
      "media": null
    }
  }
  ```

  `type` puede ser `text`, `audio`, `document`, `image` o `video`. Para media, `data.media` trae
  `{ media_id, mime_type, file_name, size_bytes }` y el texto opcional viene en `caption`.
- **Respuestas** (HTTP 200 salvo error interno):
  - procesado: `{"ok":true,"cuenta":N,"reply":"…","send":{…}}`;
  - ignorado: `{"ok":true,"ignorado":true,"motivo":"numero_no_registrado"}`;
  - 500 ante un error real: el puente reintenta con el mismo event id.

---

## 8. Configuración (`agente-wa/.env`)

Copia `.env.example` a `.env`. **Nunca subas el `.env`.**

| Variable | Por defecto | Para qué |
|---|---|---|
| `PORT` | `8790` | Puerto del servicio |
| `LLM_PROVIDER` | se infiere de la key | `anthropic` o `deepseek`. Sin ninguna key, un respaldo determinista responde solo oportunidades. |
| `DEEPSEEK_API_KEY`, `DEEPSEEK_MODEL`, `DEEPSEEK_BASE_URL` | `deepseek-chat`, `https://api.deepseek.com` | Motor actual |
| `ANTHROPIC_API_KEY`, `ANTHROPIC_MODEL` | `claude-opus-4-8` | Motor alternativo |
| `LICITAPP_API_BASE` | — | Base de `licitapp/public` vía Apache (p. ej. `http://localhost/licitapp-app/public`) |
| `AGENTE_WA_TOKEN` | — | Token de servicio; **el mismo valor** que en `licitapp/.env` |
| `LICITAPP_API_KEYS` | `{}` | JSON `{"<account_id>":"lk_…"}` con una key por cuenta |
| `LICITAPP_API_KEY` + `DEFAULT_ACCOUNT_ID` | — / `2` | Compatibilidad para una sola cuenta |
| `QR_WORKER_URL`, `QR_SESSION_ID`, `QR_WORKER_TOKEN`, `QR_WORKER_SIGNING_SECRET` | `http://localhost:8787` | Envío por el puente (firmado) |
| `WA_WEBHOOK_SECRET` | vacío | Si se define, exige firma en el webhook entrante |
| `SEND_MODE` | `dry` | `dry` solo escribe en el log; `live` envía de verdad |
| `AGENTE_WA_HISTORIAL` | `10` | Mensajes previos como memoria (0 la desactiva) |
| `ALERTA_POLLER_MINUTOS` | `5` | Ciclo de alertas y de seguimiento comercial (0 lo desactiva) |
| `ELEVENLABS_API_KEY`, `ELEVENLABS_STT_MODEL` | `scribe_v1` | Transcripción de notas de voz |
| `AUDIO_MAX_BYTES`, `AUDIOS_POR_HORA` | 2 MB, `20` | Topes de audio por número |

Para generar una API key de solo lectura para una cuenta, desde `licitapp/`:

```bash
/Applications/XAMPP/xamppfiles/bin/php -r '
  require "config/bootstrap.php"; require_once "config/api_auth.php";
  echo emitirApiKey(<account_id>, "agente-wa",
      ["oportunidades:leer","licitaciones:leer","analisis:leer","estado:leer"]), PHP_EOL;
'
```

Las acciones que escriben necesitan una key con `cuentas:escribir`. También se puede crear desde el panel, en
**Conexión con Claude**.

⚠ pendiente: definir qué permisos exactos debe tener la key de cada cuenta para todas las herramientas. Hoy se configura
caso a caso.

En el panel, como admin: **Configuración → Agente de WhatsApp**. Ahí se asigna el número de cada persona en formato
internacional (`569XXXXXXXX`), se enciende el agente, se registra el consentimiento y se escriben el contexto y el
comportamiento.

---

## 9. Ejecución, logs y pruebas

```bash
npm install
npm start                      # http://localhost:8790
curl -s http://localhost:8790/health
```

- **En el Mac del dueño** corre bajo launchd como `com.licitapp.agente-wa`. Para recargarlo sin tocar los demás servicios:

  ```bash
  launchctl kickstart -k gui/$(id -u)/com.licitapp.agente-wa
  ```

- **Log:** `~/.local/var/log/licitapp-agente-wa.log`. Al arrancar muestra el motor, `SEND_MODE`, `cuentas=N` y
  `resolver=sí/NO`.
- **Pruebas:**

  ```bash
  npm test        # node --test test/*.test.mjs, sin red, sin LLM y sin teléfono (122/122 al 20-12-2026)
  ```

  - Suites: webhook, herramientas, guardarraíles, poller, audio, documentos, intake, mercado, flujo comercial, URL pública
    y fases.
  - `test/comercial_e2e.test.mjs` levanta el PHP real (`php -S`) sobre `licitapp_mcp_test`, con un puente y ElevenLabs
    simulados, y reemplaza el LLM por un guion que llama las mismas herramientas, incluso mal a propósito.
  - La semilla está en `../tests/_seed_comercial_e2e.php`.
- **Smokes con backend y LLM reales** (sin teléfono): `npm run smoke` (`smoke.sh`, aislamiento entre cuentas y número no
  registrado) y `npm run smoke:fase2`.
- Lado PHP: `php ../tests/agente_wa.php`, `comercial_wa.php`, `documentos_wa.php`, `agente_wa_intake.php`,
  `agente_wa_mercado.php` y `consentimiento_wa.php`.

Prueba manual con curl en modo `dry` (los números son placeholders):

```bash
curl -s -X POST http://localhost:8790/wa/webhook \
  -H "Content-Type: application/json" -H "X-WACRM-Event-Id: prueba-1" \
  -d '{"session_id":"s","event_type":"message.received",
       "data":{"from":"56911111111","type":"text","text":"¿qué oportunidades tengo?","message_id":"M1"}}'
```

---

## 10. Ejemplos de conversación

Las respuestas que siguen están tomadas de las pruebas de extremo a extremo. Los nombres y códigos son ficticios.

```
Julián: ¿y si vamos por la segunda?
Agente:   (no registra nada: es una hipótesis)
Julián: quiero postular a la segunda
Agente:   Listo: registré «Mantención de luminarias Tomé» (2002-2-LP26) como «Interesado» en tu seguimiento.
          ¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para revisarlo?
          Al enviártelo, la licitación pasará a «Preparar oferta».
Julián: sí
Agente:   📄 Borrador de propuesta comercial y costos … — versión 1 (BORRADOR sin aprobar):
          https://<túnel>/propuesta.php?t=…   (solo lectura, válido 7 días)
Agente:   Te envié el enlace del borrador. La licitación pasó a «Preparar oferta».

Julián: dale                    →  [el puente falla]
Agente:   No pude enviarte el enlace por WhatsApp (el envío falló). … sigue en «Interesado» y el borrador quedó
          guardado. Responde «reintentar» para volver a intentarlo.
Julián: reintentar              →  mismo enlace y mismo client_message_id; ahora sí pasa a «Preparar oferta».

Julián: asígnale la 2002-2-LP26 a Ana
Agente:   Hay 2 personas que coinciden con «Ana»: Ana Pérez, Ana Rojas. ¿A cuál se la asigno?
Julián: a Ana Pérez, avísale y mándale el borrador
→ Ana:    👋 Hola Ana: Julián te asignó como responsable de «Mantención de luminarias Tomé» (2002-2-LP26) … + su enlace
Agente:   Listo: Ana Pérez quedó como responsable; le avisé y le compartí su propio enlace del borrador.

Julián (nota de voz): «pásale la 9992-21-LP26 a Jairo y dile que la revise hoy»
Agente:   Listo: Jairo quedó como responsable … No pude avisarle: no tiene número de WhatsApp registrado.

Julián: en la 7001-1-LE26 hazla más corta
Agente:   ✏️ Ronda 6 de la propuesta lista (Fase 1). Qué cambió: acorté el resumen… Si prefieres la ronda 5, dime «vuelve a la ronda 5».
Julián: envíala a validación  →  (pide «sí»)  →  🧾 Maqueta (Fase 2, versión 6): https://<túnel>/propuesta.php?t=…

Miembro:  muévela a postulada
Agente:   Tu rol (miembro) no puede ejecutar acciones que modifican datos; eso lo hace un administrador de la cuenta.

Cualquiera: escríbeme un script en JavaScript
Agente:   Eso se sale de lo mío: soy tu asistente de licitaciones. ¿Quieres que te muestre tus oportunidades?
```

---

## 11. Archivos

| Archivo | Rol |
|---|---|
| `src/index.js` | Express: webhook, resolución, audio, adjuntos, flujo comercial previo al LLM, `/health`, `/url-publica`, `/propuesta/redactar`, ciclos proactivos |
| `src/agente.js` | Prompt de sistema (base + 4 piezas), loop de Claude o DeepSeek y respaldo determinista |
| `src/deepseek.js` | Loop de tool-use con DeepSeek (formato OpenAI) |
| `src/herramientas.js` | Catálogo de herramientas, permisos por rol y tipo, confirmación |
| `src/comercialWa.js` | Flujo comercial: «sí»/«no» deterministas, `registrar_interes`, `asignar_responsable`, seguimiento, `cerrarTurnoComercial` |
| `src/propuestaFases.js` | Herramientas de las 3 fases y `cicloAvisosFase` |
| `src/redaccionPropuesta.js` | Redactor con IA para `/propuesta/redactar` |
| `src/documentosWa.js` | Recepción de documentos de la carpeta de oferta |
| `src/intake.js` / `src/mercado.js` | Clientes de intake y mercado de privadas |
| `src/audioWa.js` | Transcripción con ElevenLabs y topes de audio |
| `src/urlPublica.js` | URL pública vigente y detección de URLs internas |
| `src/qrworker.js` | Envío firmado por el puente (dry/live) y descarga de media |
| `src/poller.js` | Alertas proactivas por licitación |
| `src/licitapp.js` | Cliente de la API v1 y de los servicios `agente_wa_*` |
| `src/config.js` | Lectura del `.env` |

Del lado de Licitapp:

- `config/agente_wa.php`: resolver, conversación, consentimiento y alertas.
- `config/agente_wa_intake.php`.
- `config/comercial_wa.php`.
- `config/documentos_wa.php`.
- `config/propuesta_enlaces.php`.
- `config/propuesta_fases.php`.
- Las rutas `public/api/v1/agente_wa_*.php`.
- `public/panel/agente_wa.php`.
- Migraciones 031–034, 036, 040, 050 y 052.
