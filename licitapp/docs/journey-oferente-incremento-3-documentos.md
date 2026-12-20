# Journey del oferente — Incremento 3: carga y validación documental (paso 13)

Extensión **aditiva y reversible** sobre la instancia PHP principal (http://localhost/licitapp-app/). No se tocó la copia
`licitadorappcopia20261219` ni los respaldos. Sin commits. La migración **044 NO se aplicó** a la base real (solo queda
el `.sql`; el harness de tests la aplica a `licitapp_mcp_test`). El código **tolera la 044 sin aplicar**: la carpeta
funciona como antes y la API lo informa (`validacion_disponible: false`). Lo verifiqué contra la base real: la
carpeta demo `9991-12-LE26` (cuenta 2) carga con 200 y sin avisos.

## Qué había y qué se agregó (sin duplicar)

Ya existía la subida a la carpeta (`guardarDocumento`, en `config/expediente.php`) con nombre, MIME, bytes, SHA-256,
cuenta, licitación, quién subió y fecha. El archivo se guarda fuera del webroot
(`storage/expedientes/{empresa}/{sha256}`) y se descarga solo con sesión de la misma empresa (`panel/documento.php`,
con `CSP sandbox` y `nosniff`). El checklist ya tenía `oferta_items.documento_id`. Sobre eso se agregó:

1. **Seguridad del archivo** (`config/documentos_seguridad.php`, aplica a **toda** subida, también al expediente de cuentas):
   - Nombre saneado: sin directorios, `..`, bytes nulos, caracteres reservados ni bidi o zero-width (que disfrazan
     extensiones). En disco el archivo se llama por su sha256, así que no hay traversal posible.
   - Rechazo de ejecutables por firma (MZ, ELF, Mach-O, `#!`, OLE antiguo), aunque traigan otra extensión.
   - PDF: exige `%PDF-`. Rechaza `/JavaScript`, `/JS`, `/Launch`, `/EmbeddedFile(s)`, `/RichMedia`, `/XFA`,
     `/SubmitForm`, `/ImportData` y `/GoToE`, también escondidos con escapes `#xx` o dentro de object streams comprimidos.
     Se limita lo que se descomprime (120 MB). Si el PDF está cifrado, se avisa.
   - DOCX/XLSX: rutas internas con traversal, partes cifradas, bombas ZIP (por tamaño total y por razón de compresión),
     macros (`vbaProject.bin`, content-type *macroEnabled*), ActiveX, ejecutables incrustados, plantillas u objetos
     **externos** (`attachedTemplate`, `oleObject`, `file:`, `\\`), campos **DDE**, y un XLSX renombrado a .docx.
   - Imágenes: `getimagesize` coherente con la extensión, tope de dimensiones y rechazo de polyglots (`<?php`, `<script`).
2. **Extracción de texto en PHP puro** (zip + zlib, sin instalar nada):
   - PDF: recorre las páginas y aplica los mapas **ToUnicode**, así que funciona con fuentes en subconjunto de Word y
     LibreOffice. Lo verifiqué con la memoria PDF real del dataset Hack2026.
   - DOCX: párrafos, encabezados y pies.
   - XLSX: filas por hoja.
   - Imágenes y PDF escaneados quedan `no_soportado` o `vacio`, con el motivo "requiere OCR" (tesseract no está instalado).
     Un control de calidad descarta el texto basura de fuentes sin mapa.
3. **Validación de negocio determinista** (`config/documentos_oferta.php`, `validarDocumentoOferta`, regla `v1`):
   - **Vigencia respecto del cierre:** vencido si vence antes del cierre. *Por vencer* si vence menos de 30 días después.
     Si las bases piden una **vigencia mínima** de N días ("vigencia mínima de 90 días"), se exige hasta cierre + N.
     Si piden una **antigüedad máxima** de emisión ("no superior a 30 días"), un documento más antiguo queda vencido.
     Las fechas salen de lo **declarado** al subir o del **texto** ("vigente hasta…", "fecha de vencimiento…",
     "emitido el…", dd/mm/aaaa o "28 de diciembre de 2026").
   - **Coherencia con lo declarado:** si el vencimiento o la emisión declarados no coinciden con el documento, queda
     alerta y se usa la fecha más temprana. Si el documento cita RUTs válidos y ninguno es el de la empresa
     (`perfiles.rut_empresa`), también queda alerta.
   - **Cobertura del requisito:** combina dos señales:
     - las palabras clave del requisito encontradas en el texto o el nombre;
     - familias con evidencia obligatoria: garantía, declaración jurada, vigencia de la sociedad, F30/laboral,
       tributario, registro de proveedores y experiencia.

     El resultado es `cubre`, `parcial`, `no_cubre` o `no_verificable` (sin texto).
   - **Estado final:** `valido`, `por_vencer`, `revisar`, `vencido` o `no_cubre`. Cada motivo lleva severidad
     (`ok`/`revisar`/`bloquea`) y la **cita** del fragmento del documento.
4. **Trazabilidad:** `documento_validaciones` es **append-only**. Guarda versión de regla, huella SHA-256 del resultado,
   foto de insumos (declarado vs. extraído, plazos de las bases, cobertura) y quién validó. Revalidar sin cambios no
   agrega filas; un cambio agrega una fila nueva y conserva el historial.
5. **Integración con el journey:**
   - **Checklist:** al subir, el documento se asocia al requisito elegido. Si queda válido o por vencer y el requisito
     estaba pendiente, el requisito pasa a *listo*. Queda en la bitácora y se puede deshacer. Nunca se baja un requisito
     automáticamente: si el documento falla, lo señala la auditoría.
   - **Viabilidad 041** (`VIABILIDAD_REGLA_VERSION` → `v2`), eje documental:
     - un excluyente con documento válido no cuenta como pendiente;
     - un documento excluyente vencido deja el eje en **rojo**;
     - documentos por verificar, que no cubren o por vencer lo dejan en **amarillo**;
     - suma señales `documentos_vencidos`, `documentos_por_vencer`, `documentos_por_verificar` y
       `requisitos_cubiertos_por_documento`.
   - **Auditoría 043** (`AUDITORIA_REGLA_VERSION` → `v2`):
     - un requisito con documento **válido deja de ser causal**, aunque no se haya marcado listo;
     - `documento_vencido` **bloquea** en excluyentes, aunque estén marcados listos;
     - `documento_por_verificar` baja la causal a *revisar*;
     - `documento_por_vencer` queda como *revisar*;
     - si el documento no cubre un excluyente, se mantiene `requisito_excluyente_pendiente`, citando el documento.
     - El resumen documental va en `inputs.documental`.

     Sin la 044, ambas reglas se comportan como en v1.
6. **Agente de WhatsApp:**
   - Nueva herramienta de lectura `revisar_documentos` (todo rol), que consulta `GET /api/v1/documentos_oferta.php`
     (`cuentas:leer`). Devuelve `faltan`, `vencidos`, `por_vencer` y `cubiertos`, con motivos y citas cortas, nunca el
     texto completo.
   - El prompt indica que **no recibe archivos por WhatsApp** y que se suben en el panel. **Recibir archivos por
     WhatsApp queda PENDIENTE** para otro incremento.
   - El agente se reinició con `launchctl kickstart -k gui/$UID/com.licitapp.agente-wa`. `/health` responde OK
     (`deepseek`, `live`) y el qr-worker siguió arriba.

## Migración 044 (no aplicada)

`sql/044_validacion_documental.sql`:
- `cuenta_documentos` + `nombre_original`, `vence_declarado`, `emitido_declarado` (columnas NULL);
- tabla nueva `documento_textos`;
- tabla nueva `documento_validaciones`.

Rollback, documentado en el encabezado y en este orden:

```sql
DROP TABLE IF EXISTS documento_validaciones;
DROP TABLE IF EXISTS documento_textos;
ALTER TABLE cuenta_documentos DROP COLUMN nombre_original, DROP COLUMN vence_declarado, DROP COLUMN emitido_declarado;
DELETE FROM schema_migrations WHERE version = '044_validacion_documental';
```

Para aplicarla: `php bin/migrate.php`, que aplica las pendientes en orden. Los documentos subidos antes de la 044 se
extraen y validan solos la primera vez que se abre la carpeta.

## Archivos

**Nuevos:**
- `sql/044_validacion_documental.sql`
- `config/documentos_seguridad.php`
- `config/documentos_oferta.php`
- `public/api/v1/documentos_oferta.php`
- `tests/documentos_oferta.php`

**Modificados:**

| Archivo | Cambio |
|---|---|
| `config/expediente.php` | Inspección, nombre saneado y columnas 044 si existen; devuelve `avisos` |
| `config/viabilidad.php` | Eje documental v2 |
| `config/auditoria_inadmisibilidad.php` | Auditoría v2 |
| `config/api_permisos.php` | Ruta GET `cuentas:leer` |
| `public/panel/oferta.php` | Subida con requisito y vencimiento/emisión; estado por requisito; validación por documento (estado, motivo, cita, regla, cobertura, coherencia, SHA-256); botón *Volver a validar* |
| `public/panel/oferta_accion.php` | `subir_documento` valida y alimenta el checklist; nueva `revalidar_documento` |
| `public/assets/panel.css` | Estilos de la validación |
| `agente-wa/src/herramientas.js`, `agente-wa/src/agente.js` | Herramienta `revisar_documentos` y prompt |
| `agente-wa/test/herramientas.test.mjs` | Tests de la herramienta |
| `tests/run.php` | Registra el test nuevo |

## Tests (resultados reales)

- `tests/documentos_oferta.php`: **76/76 verde**. Cubre:
  - seguridad (18 casos de rechazo y aceptación);
  - extracción PDF/DOCX/XLSX/imagen;
  - reglas con fechas fijas: vigente, vencido, por vencer, vigencia mínima, antigüedad, coherencia declarada y RUT,
    cobertura, sin texto, sin vencimiento;
  - flujo completo con requisito → checklist → auditoría → viabilidad, y su corrección;
  - registro del original, almacenamiento fuera del webroot e historial append-only;
  - aislamiento entre empresas (validar, leer texto, descargar, API);
  - permisos de API y render del panel sin avisos.
- Suite PHP completa (`php tests/run.php`): todo verde **salvo los 2 fallos PREEXISTENTES**, idénticos al baseline que
  corrí antes de tocar nada (dependen de Google Chat y de los enlaces del panel):
  - `compra_agil.php`: 3/111;
  - `alertas.php`: 3/37.
- `permisos_api.php` sube de 405 a 417 verificaciones: la ruta nueva entra en su barrido y no abre permisos.
- `viabilidad.php` 19/19, `auditoria_inadmisibilidad.php` 22/22 y `expediente.php` 53/53 siguen verdes.
- `agente-wa` (`npm test`): **56/56 verde**, con 2 tests nuevos de `revisar_documentos`.

## Cómo probarlo

1. Aplica la 044.
2. Abre `panel/oferta.php?codigo=9991-12-LE26`.
3. En **Documentos**, sube un PDF, elige el requisito que acredita y, si aplica, su vencimiento.
4. La lista muestra el estado (Válido / Por vencer / Revisar / Vencido / No cubre), el motivo con cita, la regla y la
   huella. El requisito muestra su situación ("Cubierto por documento válido", "Documento vencido", "Falta el documento").
5. La viabilidad y la auditoría se recalculan al abrir la carpeta.
6. Por WhatsApp: "¿qué documentos me faltan para la 9991-12-LE26?" → `revisar_documentos`.

## Límites conocidos (honestos)

- La cobertura es léxica y determinista: no "entiende" el documento. Por eso tiene estados `parcial` y `no_verificable`
  y nunca bloquea por falta de lectura.
- Sin OCR, imágenes y PDF escaneados quedan en *revisar*.
- La extracción de PDF no cubre filtros LZW/ASCII85 ni fuentes Type3 sin ToUnicode.
- La inspección de PDF es estática por patrones; no reemplaza un antivirus. No hay antivirus instalado (ClamAV sería
  el siguiente paso si se requiere).
- Recibir archivos por WhatsApp: pendiente.
- El MCP (`mcp/src`) no se extendió; la API ya queda lista para exponérsela.
