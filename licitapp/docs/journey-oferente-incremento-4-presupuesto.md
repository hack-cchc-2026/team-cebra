# Journey del oferente — Incremento 4: validación del presupuesto (XLSX / APU)

Extensión **aditiva y reversible** sobre la instancia PHP principal (http://localhost/licitapp-app/). No se tocó la copia
`licitadorappcopia20261219` ni los respaldos. Sin commits. La migración **045 NO se aplicó** a la base real (solo queda
el `.sql`; el harness de tests la aplica a `licitapp_mcp_test`). El código **tolera la 045 sin aplicar**: la carpeta y
la viabilidad funcionan como antes y la API responde `disponible: false`. Lo verifiqué contra la base real (cuenta 2,
carpeta `9991-12-LE26`): carga sin avisos.

## Qué hace

Una regla **determinista** (sin LLM) lee el XLSX del presupuesto subido por el flujo documental 044 (panel o WhatsApp)
y lo contrasta consigo mismo y con la oferta. Archivo: `config/presupuesto_oferta.php`, `validarPresupuestoXlsx()`,
versión de regla `PRESUPUESTO_REGLA_VERSION = 'v1'`.

**Lectura.** PHP puro (zip + XML), sin recalcular fórmulas. Se usan los **valores en caché** que guardó Excel o LibreOffice.
- Se traducen las fórmulas compartidas.
- Se leen `sharedStrings`, `inlineStr` y los nombres definidos.
- Se cuentan los vínculos externos.
- Topes: 60 hojas y 400.000 celdas.
- Antes de leer, el archivo pasa por la misma inspección de seguridad del 044 (macros, DDE, objetos externos, bombas ZIP).

**Estructura detectada sola, sin coordenadas fijas.**
- El encabezado del itemizado se busca por rótulos: Ítem / Descripción / Unidad / Cantidad / P.U. / Total.
- Los capítulos y las partidas salen del código. Los códigos son **texto**: `3.10 ≠ 3.1`.
- El pie se reconoce por rótulos: costo directo, gastos generales, utilidades, neto, IVA y total. Se ignoran los "por m2".
- La moneda sale de los rótulos (`[UF]`, `($)`) o de las notas.
- El valor UF sale del propio libro, citado.

**Dinero.** Todo el cálculo usa decimales exactos con `bcmath` (escala 12). Nunca se usa float. El redondeo es
half-up y solo se aplica para mostrar.

**Dato desconocido.** Un dato que no se conoce queda `null` y genera un hallazgo de dato faltante. Nunca se convierte en 0.

## Reglas y hallazgos

Cada hallazgo trae `regla` (P1–P5), `codigo`, `severidad` (`ok` / `revisar` / `bloquea`), un texto legible y
**citas exactas**: hoja, celda, código de ítem y el valor leído.

| Regla | Qué detecta | Códigos |
|---|---|---|
| P1 aritmética | cantidad × P.U. ≠ total de la partida; suma de capítulo; costo directo; GG/utilidades → neto; IVA; total | `aritmetica_partida`, `suma_capitulo`, `suma_costo_directo`, `aritmetica_neto`, `tasa_iva`, `aritmetica_total` |
| P2 unidades | la unidad de la partida no coincide con la del P.U. referido (rótulo de la celda o bloque `[kg]` del APU) | `unidad_incoherente`, `pu_sin_respaldo` (ok, informativo) |
| P3 moneda | UF y CLP mezclados en una misma suma o columna; moneda no declarada | `moneda_mezclada`, `moneda_no_declarada` |
| P4 datos | precio, cantidad o total faltante; texto donde va un número; celdas con `#REF!`/`#DIV/0!`…; referencia a hoja o celda inexistente; fórmula sin valor calculado; `INDIRECT`/`OFFSET`; vínculo externo; código duplicado; sin itemizado o sin totales | `precio_faltante`, `cantidad_faltante`, `total_faltante`, `valor_no_numerico`, `celda_error`, `celda_error_libro`, `referencia_no_resuelta`, `formula_sin_valor`, `formula_no_soportada`, `vinculo_externo`, `codigo_duplicado`, `sin_itemizado`, `sin_totales`, `no_legible` |
| P5 contraste | total del presupuesto vs. **monto a ofertar** declarado en la carpeta (y vs. monto estimado) | `monto_coincide`, `monto_redondeo`, `monto_no_coincide`, `monto_oferta_faltante`, `no_contrastable`, `supera_estimado` |

**Contraste P5.** El total se compara en la moneda de la oferta y se prueba en este orden:
1. Si la moneda es la misma, se compara directo.
2. Si el libro trae una columna en la moneda de la oferta (p. ej. "Total ($)"), se usa esa columna.
3. Si no, se convierte con el valor UF **declarado en el propio libro**, citando la celda.

La comparación se hace contra el total con IVA y contra el neto.
- La tolerancia es 1 CLP, o 0,005 UF si hubo conversión.
- Una diferencia de hasta 0,1 % cuenta como `redondeo`.
- Si nada permite contrastar, el resultado es `no_contrastable` y no se toma como coincidencia.

**Estado del presupuesto:**
- `incoherente`: algún hallazgo bloquea.
- `revisar`: algún hallazgo es para revisar.
- `coherente`: no hay hallazgos que bloqueen ni que revisar.
- `no_legible`: no hay itemizado o el archivo no se pudo leer.

**Trazabilidad.** La tabla `presupuesto_validaciones` (045) es **append-only**. Cada fila guarda:
- totales en `DECIMAL`;
- contraste y diferencia;
- hallazgos en JSON;
- huella SHA-256 del resultado;
- versión de regla;
- foto de insumos (monto a ofertar, moneda, estimado, sha256 del archivo);
- quién validó y el origen (`panel` / `claude` / `sistema`).

Revalidar sin cambios no agrega filas.

## Resultado con el dataset real (Hack2026 CChC), sin hardcodear

- **Los Boldos (B):** se leen 54 partidas en 7 capítulos y la aritmética cuadra. Total con IVA: 26.000,64 UF, y
  1.066.026.360,52 CLP en su columna en pesos (UF 41.000 en `Parámetros!C38`). El **único hallazgo que bloquea** sale solo:
  > Partida **2.4** «Relleno compactado bajo radier» se mide en **m3**, pero su precio unitario sale de **APU!F25**, que
  > es un precio **por kg** («Total por kg (UF)», bloque `[kg]` en APU!B17).

  Estado: `incoherente`.
- **Los Aromos (A):** 71 partidas, sin hallazgos de unidades ni de aritmética. Estado `revisar`, solo porque la carpeta
  de prueba no declara el monto a ofertar.
- La carta Gantt y la planilla de evaluación del dataset quedan `no_legible`. No son itemizados, así que no compiten
  como presupuesto de la carpeta.

El test copia el dataset a una carpeta temporal, nunca ejecuta nada desde ella y al final comprueba que los SHA-256 de
los originales no cambiaron. Para cubrir cada regla genera variantes mutadas de esas copias y libros sintéticos.

## Integración

- **Subida (044)** (`subirDocumentoOferta`): cuando el archivo es XLSX, se valida el presupuesto y se guarda la
  validación.
  - Un requisito **económico** (por tipo, o por título: presupuesto, itemizado, precios unitarios, APU) **no** se marca
    *listo* si el presupuesto sale `incoherente` o `no_legible`.
  - El flash del panel muestra el estado.
  - "Revalidar" también revalida el presupuesto.
- **Viabilidad 041, eje ECONÓMICO** (`VIABILIDAD_REGLA_VERSION` → `v3`):
  - `incoherente` o `no_legible` → **rojo**; `revisar` → **amarillo**.
  - El motivo cita el documento y el primer hallazgo.
  - Quedan las señales `presupuesto_estado`, `presupuesto_contraste`, `presupuesto_hallazgos_bloquean` y
    `presupuesto_documento`, más los insumos para la traza.
- **Auditoría** (`AUDITORIA_REGLA_VERSION` → `v3`): agrega dos causales.
  - `presupuesto_monto_no_coincide` (bloquea).
  - `presupuesto_incoherente` (revisar), con la fuente.
- **Carpeta de oferta** (`panel/oferta.php#presupuesto`): sección "Validación del presupuesto" debajo de la viabilidad
  y la auditoría. Muestra totales, contraste, hallazgos con su cita (`Hoja!Celda · ítem`), versión de regla y huella.
- **API** `GET /api/v1/presupuesto_oferta.php?codigo=` (permiso `cuentas:leer`, aislada por empresa).
- **Agente de WhatsApp:** nueva herramienta de lectura `revisar_presupuesto`. El prompt indica usarla y citar
  hoja, celda e ítem.

## Cómo probarlo

**Navegador.**
1. Aplicar la 045 (abajo).
2. Entrar a http://localhost/licitapp-app/ con la cuenta 2.
3. Abrir la carpeta `9991-12-LE26` (Panel → Oferta).
4. En "Datos de la oferta", declarar el monto a ofertar.
5. En el requisito *"DEMO — Anexo economico: desglose de precios unitarios"*, subir **una copia** de
   `B_*/01_Presupuesto_*.xlsx`. El flash dice *Presupuesto: Incoherente*, el requisito queda pendiente y en
   **Validación del presupuesto** aparece la partida 2.4 con `APU!F25`.

   La viabilidad pasa a rojo en el eje económico y la auditoría muestra la causal.
6. Repetir con la copia de Los Aromos (A): queda Coherente o Revisar, según el monto declarado.

**WhatsApp** (número con consentimiento, de un admin de la cuenta 2):
- Preguntar *"¿cómo está el presupuesto de la 9991-12-LE26?"*. El agente usa `revisar_presupuesto` y cita la celda.
- Enviar el XLSX por WhatsApp (incremento 5): el resultado del presupuesto llega en la misma respuesta.

**Tests.**
- `php tests/presupuesto_oferta.php` (78 verificaciones). Usa `PRESUPUESTO_DATASET_DIR` si el dataset no está en
  `~/Downloads`.
- `php tests/run.php` para la suite completa.

## Migración 045 (no aplicada)

`sql/045_validacion_presupuesto.sql` crea solo la tabla `presupuesto_validaciones`, con FK a `cuenta_documentos`
`ON DELETE CASCADE`. Las migraciones 040–044 se aplicaron a mano y `schema_migrations` llega solo a 039, así que
**no** se debe correr `bin/migrate.php` contra la base real. Hay que aplicarla con mysql:

```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root licitapp_mcp < sql/045_validacion_presupuesto.sql
```

Rollback (también en la cabecera del .sql):

```sql
DROP TABLE IF EXISTS presupuesto_validaciones;
DELETE FROM schema_migrations WHERE version = '045_validacion_presupuesto';
```

## Límites conocidos

- No se recalcula: si el libro se guardó sin valores en caché, la regla lo informa (`formula_sin_valor`) en vez de
  inventar el valor.
- La coherencia de unidades (P2) se evalúa cuando el P.U. es una referencia directa a una celda. Un P.U. tecleado o
  calculado con una expresión no tiene de dónde sacar la unidad y no se marca.
- La detección se basa en rótulos en español. Un formato de itemizado muy distinto puede quedar `no_legible`, con su
  motivo.
