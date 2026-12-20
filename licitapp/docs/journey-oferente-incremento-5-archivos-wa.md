# Journey del oferente — Incremento 5: recibir documentos por WhatsApp

Un documento que el oferente envía por WhatsApp entra por **el mismo pipeline 044** que la subida del panel: seguridad,
extracción de texto, validación de negocio, checklist y, si es XLSX, la validación de presupuesto del incremento 4.
Cambios aditivos, sin commits. **No hace falta migración 046:** el archivo pendiente de confirmar vive en la memoria
del agente y todo lo persistente ya tiene tabla (`cuenta_documentos`, `documento_validaciones`, `presupuesto_validaciones`).

## Flujo

```
qr-worker :8787 ──webhook message.received──► agente-wa :8790 (index.js → documentosWa.js)
   data: {from, type: document|image, text (caption), media: {media_id, mime_type, file_name, size_bytes} | null}
1. Filtros baratos ANTES de descargar: tipo de cuenta, rol, audio/video, media nula (>16 MB o falló en el puente),
   extensión fuera de PDF/DOCX/XLSX/PNG/JPG, más de 20 MB.
2. Descarga autenticada: GET /sessions/:id/media/:media_id, con Bearer QR_WORKER_TOKEN y firma HMAC (descargarMedia).
3. POST agente_wa_documentos.php accion=inspeccionar  → mismos controles del panel (validarArchivoEntrante), SIN guardar.
   Si rechaza: responde el motivo y "No quedó guardado".
4. Pregunta la carpeta (si hay más de una; si el caption menciona un código, la sugiere) y luego el requisito
   (número; 0 = sin requisito; opcional "vence dd-mm-aaaa").
5. Muestra el resumen y pide CONFIRMACIÓN (sí/no). Hasta ahí no se guardó nada.
6. POST accion=guardar → subirDocumentoOferta (origen 'claude', autor = el usuario del número) → responde el
   resultado real: estado de la validación con su motivo, si el requisito quedó listo, presupuesto (estado + primer
   hallazgo) y avisos.
```

**Errores.**
- Un 5xx o un corte de red al guardar **conserva** el pendiente y pide reintentar. Nunca se da por guardado.
- Un 4xx (archivo rechazado, requisito ajeno) lo descarta y explica el motivo.
- Si el agente cae a mitad de la conversación, el pendiente se pierde y el usuario debe reenviar el archivo. Esto se
  avisa en el mensaje.
- Un reintento del mismo archivo (mismo SHA-256, carpeta, requisito y usuario, dentro de 15 min) devuelve el documento
  ya guardado, `repetido: true`, y no duplica.

## Seguridad y permisos

- **Token de servicio** `AGENTE_WA_TOKEN` (igual que el resolver y el intake). La ruta quedó registrada entre las rutas
  de servicio en `tests/permisos_api.php`, que exige `autenticarAgenteWa()`.
- **Aislamiento.** El endpoint resuelve el usuario por su número y exige que pertenezca al `account_id` indicado. Si no
  pertenece, responde 404 `usuario_no_coincide`, sin revelar usuarios. Las carpetas y los requisitos se buscan siempre
  acotados a esa cuenta: un `item_id` de otra carpeta o de otra empresa se rechaza.
- **Consentimiento vigente** (`tieneConsentimientoWaVigente`). Sin él, 403 `sin_consentimiento`.
- **Permiso por número/rol.** Subir es escritura, así que solo pueden admin o superadmin. Un miembro recibe 403
  `permiso_insuficiente` y el agente se lo explica sin descargar nada.
- **Tipo de cuenta.** Las cuentas *demandante* siguen usando su intake de licitaciones privadas (sin cambios). Este flujo
  es solo para ofertantes.
- **Contenido.** Se aplica el mismo `validarArchivoEntrante` del panel, extraído de `guardarDocumento` sin cambiar su
  comportamiento:
  - tope de 20 MB;
  - nombre saneado;
  - extensión y MIME reales (finfo) contra `FORMATOS_DOCUMENTO`;
  - `inspeccionarArchivo`: PDF con JavaScript o acciones, macros, DDE, ejecutables disfrazados, bombas ZIP, polyglots.
- **Almacenamiento.** El archivo queda fuera del webroot con su SHA-256, quién lo subió y la validación con origen
  `claude`, para la trazabilidad.

## Archivos

- `config/documentos_wa.php`: autorización, carpetas abiertas (con requisitos, cierre no vencido, máximo 8), sugerencia
  por caption, inspección sin guardar, guardado idempotente y resumen corto.
- `public/api/v1/agente_wa_documentos.php`: `GET accion=carpetas` y `POST multipart accion=inspeccionar|guardar`.
- `config/expediente.php`: se extrajo `validarArchivoEntrante()` (la reutilizan el panel y WhatsApp).
- `agente-wa/src/documentosWa.js`: conversación con estado (carpeta → requisito → confirmar → guardar), TTL de 30 min,
  un pendiente por número.
- `agente-wa/src/index.js`:
  - un adjunto de una cuenta ofertante va a `recibirArchivoWa`;
  - un texto con un pendiente abierto va a `continuarDocumentoWa`, antes del LLM;
  - las cuentas demandantes siguen igual.
- `agente-wa/src/agente.js`: el prompt ya no dice "no recibo archivos". Explica el flujo y prohíbe afirmar que algo se
  guardó sin la confirmación del flujo.

## Cómo probarlo

**WhatsApp (real).** Usar el número de un **admin** de la cuenta 2 con consentimiento vigente (opt-in) y el agente
encendido.
1. Enviar a la línea del agente un PDF (p. ej. una boleta de garantía), con o sin caption *"para la 9991-12-LE26"*.
2. El agente responde que **aún no está guardado** y lista los requisitos de la carpeta (o primero pide la carpeta, si
   hay varias).
3. Responder el número del requisito. Opcionalmente, *"2 vence 30-06-2027"*.
4. El agente muestra el resumen y pregunta *"¿Confirmas?"*. Responder **sí**.
5. Llega *"Guardé «…» … Validación: Válido / Vencido / Revisar …"*, con el motivo. Si el requisito es económico y el
   archivo es el XLSX del presupuesto, también llega el estado del presupuesto (con la 2.4 en Los Boldos).
6. Casos para comprobar:
   - responder **no** → "descarté el archivo";
   - enviar un audio → no se procesa;
   - escribir desde el número de un miembro → explica que hace falta un admin;
   - enviar un PDF con JavaScript → rechazado con el motivo.

**Navegador.** El documento aparece en la carpeta `9991-12-LE26` (Panel → Oferta), en su requisito, subido por el
usuario del número. Su validación se ve en el historial y, si es XLSX, en "Validación del presupuesto".

**Tests.**
- `php tests/documentos_wa.php`, 33 verificaciones:
  - HTTP multipart **real** contra un `php -S` efímero sobre la base de tests;
  - **E2E** con el módulo real del agente (Node) y un puente qr-worker falso que **exige** Bearer + HMAC.

  El E2E corre con un cwd temporal, para no cargar el `.env` real del agente, y con `SEND_MODE=dry`.
- `cd agente-wa && npm test`: 74/74, incluye `test/documentos_wa.test.mjs` (17).

## Estado al cerrar

- Suite completa (`php tests/run.php`): todo OK salvo las **2 fallas preexistentes** conocidas, que no tienen relación
  con este trabajo (envío a Google Chat):
  - `compra_agil.php`: 3 de 111;
  - `alertas.php`: 3 de 37.
- El agente se recargó con `launchctl kickstart -k gui/$(id -u)/com.licitapp.agente-wa` y `/health` responde ok. El
  qr-worker y el túnel no se tocaron.
- Pendiente para el dueño: aplicar la 045 (incremento 4) para que el presupuesto quede persistido. Sin ella, el
  documento se guarda y valida igual y la respuesta de WhatsApp trae el resultado del presupuesto, pero no queda
  historial y la carpeta, la viabilidad y la API informan "no disponible".

## Límites conocidos

- El pendiente vive en memoria: un reinicio del agente lo pierde y hay que reenviar el archivo. Como no se guarda
  nada antes de confirmar, nunca queda un documento a medias.
- Solo un archivo pendiente por número. Si llega uno nuevo antes de confirmar, reemplaza al anterior y se avisa.
- Las imágenes y los PDF escaneados se guardan, pero su validación queda *no verificable* (no hay OCR).
- El intake de privadas (demandantes) no se migró a `validarArchivoEntrante`. Su ruta no llama a `inspeccionarArchivo`
  y queda como mejora pendiente.
