# Estudio de viabilidad: revisar PLANOS y COSTOS dentro del journey del oferente

**Esto es un ESTUDIO, no una implementación.** No se agregó ningún módulo al producto. Cada afirmación va marcada:

- **[HECHO]**: verificado hoy en esta máquina, abriendo los archivos reales.
- **[HIPÓTESIS]**: inferencia razonable, no comprobada.
- **[RECOMENDACIÓN]**: propuesta.

Fecha: 19 dic 2026. Máquina: macOS 13.7.8 x86_64.

## 0. Cómo se trabajó (datos no confiables)

- Dataset: `~/Downloads/Hack2026_CChC_Documentacion_Tipo/`. Se trató como **dato no confiable**: se copió a una carpeta
  de trabajo aparte (scratch de Orca) y los originales no se tocaron. Verifiqué con SHA-256 que la copia del
  Presupuesto B es idéntica al original.
- No ejecuté nada desde dentro del dataset. Scripts propios, fuera de esa carpeta, reciben las rutas como argumento y
  leen bytes:
  - `xlsx_celdas.php`: fórmula original + valor en caché, sin recalcular;
  - `presupuesto_chequeo.php`: chequeos deterministas;
  - `dxf_info.php` y `dxf_muros.php`: lector DXF ASCII mínimo;
  - el extractor de PDF/DOCX del incremento 3.
- Python solo se usó con `-I`, para leer JSON de PyPI. **No instalé nada.**
- `ObraBIM-MVP.zip`: solo se listó y leyó (`unzip -l`, `unzip -p`). No se ejecutó ni se construyó.
- Handoff `LICITADORAPP_Handoff_Arquitectura_Agentica_Hack2026.txt`: se usó como **referencia de lo ya analizado**.
  Cada cifra que cito de él la volví a verificar abajo.

## 1. Qué hay instalado hoy y qué faltaría

| Componente | Estado en esta máquina | Para qué |
|---|---|---|
| PHP 8.2.4 (XAMPP) con `zip`, `zlib`, `xmlreader`, `simplexml`, `gd`, `fileinfo` | **[HECHO] instalado** | Leer XLSX (fórmulas y caché), DOCX, PDF con texto, MS Project XML y DXF ASCII **sin dependencias**. Todo lo de este estudio se hizo con esto. |
| Python 3.9.6 (sistema) | **[HECHO] instalado, sin librerías** (ni openpyxl, ezdxf, shapely, pypdf, docx ni pandas) | — |
| LibreOffice 26.2.3 (`/usr/local/bin/soffice`) | **[HECHO] instalado** | Recalcular **copias** de XLSX en modo headless (escenarios). No probado aquí. |
| pdftotext/poppler, mutool, qpdf, tesseract, ghostscript | **[HECHO] NO instalados** | OCR y render de PDF |
| ezdxf 1.4.5 (MIT) | falta · wheel **1,3 MB** · **requiere Python ≥ 3.10** | DXF completo: bloques, INSERT, transformaciones, MTEXT, cotas |
| shapely 2.2.0 (BSD) | falta · wheel **1,7 MB** · **requiere Python ≥ 3.11** | Uniones y solapes de polígonos no rectangulares |
| openpyxl 3.1.5 (MIT) | falta · 0,24 MB · Py ≥ 3.8 | Alternativa Python al lector PHP de XLSX |
| pypdf 7.4.2 / pdfplumber 0.11.11 | falta · 0,42 MB / 0,06 MB | Texto de PDF con posiciones |
| python-docx 1.2.0 | falta · 0,24 MB | Tablas DOCX |
| ifcopenshell 0.9.0 (LGPL) | falta · wheel **43 MB** · Py 3.10–3.15 | Solo si se genera IFC (3D). No necesario para el incremento mínimo. |
| tesseract 5.5.5 (brew) | falta · arrastra cairo, pango, harfbuzz, icu4c, leptonica, glib… | OCR de escaneados. El tamaño total no se midió (no se instaló). |

**[HECHO]** Consecuencia: el Python del sistema (3.9) **no sirve** para las versiones actuales de ezdxf, shapely o
ifcopenshell. Hay dos caminos:
- instalar un Python ≥ 3.11 aparte (`brew install python@3.12`, del orden de cientos de MB con dependencias; el tamaño
  exacto no se midió) y un venv;
- fijar versiones antiguas compatibles con 3.9.

**[RECOMENDACIÓN]** Para el incremento mínimo (§5) **no hace falta instalar nada**: PHP basta.

## 2. Evidencia real: Presupuesto de Los Boldos (`01_Presupuesto_B_…xlsx`)

**[HECHO]** Estructura:

| Hoja | Celdas | Fórmulas | Rango |
|---|---|---|---|
| Resumen | 85 | 63 | A1:F27 |
| Presupuesto | 589 | 263 | A1:I78 |
| Cubicaciones | 314 | 54 | A1:E67 |
| APU | 178 | 30 | A1:F46 |
| Parámetros | 184 | 0 | A1:E41 |

Sin macros, sin vínculos externos y con 1 nombre definido. Todas las fórmulas traen su valor en caché.

**[HECHO]** Lo que se extrae hoy con PHP puro:
- **Parámetros** con código, valor, unidad y **fuente declarada**, por ejemplo `e_losa` C13 = 0,14 m "EST-01",
  `m_int` C20 = 62 ml "Medido en EST-01", `uf` C38 = 41.000.
- **Cubicaciones** con el criterio legible y la fórmula real. Ejemplo:
  `E24 = 'Parámetros'!C20*C15*C11*C9*C36` → **59,2875 m³** (partida 3.8).
- **Presupuesto**: cantidad = `Cubicaciones!E…`; PU escrito a mano o `=APU!F15/F25/F35/F46`; total = D×E.
  Además: totales por capítulo, GG 15 %, utilidad 8 % e IVA 19 %.
- **APU**: 4 análisis (HA m³, AC kg, MO m², TB m²) con recursos, cantidades y precios en CLP.

**[HECHO]** Chequeos deterministas ejecutados (`presupuesto_chequeo.php`):
- **Aritmética:** 54 partidas de B y 71 de A con cantidad × PU = total, **0 diferencias**. La suma de capítulos
  coincide con el costo directo: B **17.763,64 UF**, A **194.886,81 UF**.
- **Totales con IVA:** B = **26.000,64 UF** (el LEEME dice ≈26.000) y A = **278.298,36 UF** (el LEEME dice ≈278.000).
  Coinciden.
- **Incoherencia de unidades detectada en B:** la partida **2.4 "Relleno compactado bajo radier" [m³]** toma su PU de
  `=APU!$F$25`, que es el **APU "AC" (acero) en UF/kg** (0,04306). Resultado: 63 m³ × 0,0431 = **2,71 UF**.
  - Es un hallazgo de regla tipo "unidad de la partida ≠ unidad del APU referenciado". En el proyecto A **no** aparece.
  - **[HIPÓTESIS]** Si se valorizara como la partida análoga 2.3 del mismo libro (1,15 UF/m³), serían ≈72,45 UF
    (+69,7 UF). Es solo un orden de magnitud: el precio correcto lo define una persona.
  - El handoff **no** menciona este hallazgo.
- **Precios mixtos:** 3.7 y 3.8 usan el APU HA (4,239 UF/m³); 3.9 (losas) usa **4,4 UF/m³ escrito a mano**. No es un
  error, pero es un dato que conviene mostrar como "PU sin APU de respaldo".
- **Numeración:** la obra gruesa salta de 3.2 a 3.6 (no existen 3.3–3.5). Es una observación, no un error.

**[HECHO] Verificación de las cifras del handoff (caso B):**
- **Memoria (DOCX):** "Espesor losas / muros — 14 cm / 15 cm perimetrales, 15 cm interiores, 25 cm núcleo". ✓
- **Parámetros:** C15 = 0,15 y C20 = 62 ml "divisorios+pasillo+núcleo". ✓
- **Partida 3.8:** `Cubicaciones!E24` = C20·C15·C11·C9·C36 = 59,2875. `Presupuesto!D24 = Cubicaciones!E24` y
  `E24 = APU!F15`. ✓
- **Partida 3.9 (losas):** E25 = C16·C13·C9 = 315 × 0,14 × 3 = **132,3 m³**, PU 4,4 y F25 = **582,12 UF**. ✓
- **Escenario losa 16 cm** (aritmética sobre las fórmulas reales):
  - volumen 151,2 m³ (+18,9);
  - 665,28 UF (+**83,16 UF** = 3.409.560 CLP a 41.000);
  - la partida 3.13 (acero de losas, 75 kg/m³) sube **1.417,5 kg**.
  - Las cifras del handoff son correctas.

## 3. Evidencia real: planos DXF y PDF

**[HECHO]** DXF (lector PHP mínimo, ~1 s por archivo):
- Versión AC1032 (AutoCAD 2018) y `$INSUNITS = 6` (**metros**), con 25 capas en la tabla.
- **EST-01 B:** 112 entidades: 13 LWPOLYLINE, 10 HATCH, 52 TEXT, 22 LINE, 8 CIRCLE y 7 DIMENSION.
  - Capas: E-MURO, E-LOSA, E-TEXTO, A-EJES, A-MARCO.
  - Rótulos legibles: "M-1 e=15", "M-2 e=15", "M-4 e=25", "L-1 e=14 cm"… y las notas estructurales ("H30 (NCh170)").
- **ARQ-01 B:** 250 entidades. Capas A-MURO-HA, A-TABIQUE (30 polilíneas), A-VENTANA, A-PUERTA, A-NUCLEO y A-EJES.
  Textos de recintos con superficie ("Dormitorio 2 7,8 m²", "DEPTO X01 · 3D2B · 58,5 m²").
- **Capas del handoff:** coinciden en los archivos revisados.
- **Áreas de muros, reproducidas exactamente** (todos los muros son rectángulos alineados a ejes, así que la unión
  exacta se calcula sin shapely):

  | EST-01 | Polígonos | Suma | Unión |
  |---|---|---|---|
  | B | 10 | **21,905 m²** | **18,830 m²** |
  | A | 17 | **50,6475 m²** | **46,3325 m²** |

  Las cifras del handoff son correctas.
- **Medición de muros en EST-01 B:**
  - perímetro 2 × 30,15 + 2 × 9,15 = **78,6 ml**, contra `fach` = 78 ml (coherente);
  - muros interiores de 0,15 m: 4 × 9,15 = **36,6 ml**;
  - muros de **0,25 m (núcleo): 2 × 9,25 = 18,5 ml**;
  - total interior bruto 55,1 ml, contra `m_int` = 62 ml declarado.
- **[HIPÓTESIS] Núcleo de 25 cm cubicado a 15 cm:** si esos 18,5 ml están dentro de los 62 ml cubicados a 0,15 m,
  faltarían 18,5 × 0,10 × 2,5 × 3 × 0,85 ≈ **11,8 m³** de H30 (≈50 UF a 4,239 UF/m³) y ≈1.000 kg de acero (≈43 UF).
  En total ≈ 0,5 % del costo directo.
  - **No está demostrado:** la diferencia de 55,1 a 62 ml puede ser muros de pasillo no dibujados en E-MURO, y los
    encuentros pueden ser intencionales.
  - Es un **hallazgo potencial a revisar por un profesional**, igual que lo califica el handoff.
- **[HECHO] Límite del lector simple:** asociar cada rótulo "M-x e=NN" a su muro por cercanía **falló**: los dos muros
  de 0,25 m quedaron junto al rótulo "M-2 e=15". El espesor confiable sale de la **geometría**, no del texto más cercano.

**[HECHO]** PDF de planos (ARQ-01 y ELE-02 de B): una página, contenido vectorial de ~1 MB descomprimido y **0
operadores de texto** (BT/Tj). Los textos están convertidos en trazos. **No hay texto extraíble**: sin OCR solo sirven
para visualizar. El DXF es la fuente geométrica. En cambio, la **memoria PDF sí** tiene texto: se extrajo con ToUnicode,
igual que el DOCX.

**[HECHO]** MS Project XML de B: 34 tareas y 39 vínculos de predecesoras, sin DOCTYPE ni entidades externas, legible
con XMLReader (`LIBXML_NONET`).

**[HECHO]** ObraBIM-MVP.zip:
- 22 entradas y 120 KB.
- `package.json` declara three 0.175.0, @thatopen/components ~3.3.0, web-ifc 0.0.75, pdfjs-dist 4.10.38 y vite ^6.1.0.
- `public/api.php` guarda el proyecto en `$_SESSION`.
- `engine.js` tiene `openPDF`, `createThree` y `createIfc`; **ninguna referencia a DXF**.
- No hay `node_modules`: nunca se construyó aquí.
- Esto coincide con lo que dice el handoff: es un prototipo sin persistencia multiempresa y no lee DXF. **No lo probé
  en el navegador.**

## 4. Precisión esperable, qué es viable y qué NO

**Viable hoy, con alta precisión (determinista, sin instalar nada):**
- Leer cantidades, PU, totales, fórmulas, valores en caché y fuentes declaradas de un presupuesto XLSX bien formado.
  La precisión es **exacta** respecto del archivo: se leen los mismos números.
- Chequeos de coherencia interna del presupuesto (aritmética, sumas, unidad partida vs. APU, PU sin respaldo, GG,
  utilidad e IVA). **Exactos**; el dataset ya dio un hallazgo real (2.4).
- **Contrastar el presupuesto con lo declarado en la oferta:**
  - monto ofertado vs. total con IVA del presupuesto;
  - moneda y UF de referencia;
  - partidas exigidas por las bases vs. partidas presentes;
  - plazo del Gantt vs. el de la oferta.

  Exacto, si el oferente sube su presupuesto en XLSX.
- DXF limpio en metros con muros rectangulares: largos, áreas y uniones **exactas** respecto del dibujo.

**Viable con reservas (precisión media; requiere revisión humana):**
- Comparar cubicaciones del XLSX contra mediciones del DXF. Los números se reproducen bien, pero la **atribución**
  (qué muro va en qué partida, qué incluye "m_int") es interpretativa. Hay que mostrarlo como *hallazgo potencial*.
- DXF con bloques, polilíneas curvas o polígonos no rectangulares: necesita ezdxf + shapely (Python ≥ 3.11).
- Leer XLSX de terceros con otra estructura: hay que mapear columnas (ítem, unidad, cantidad, PU, total) por
  encabezados. **[HIPÓTESIS]** La precisión cae con formatos libres; el dataset Hack2026 es inusualmente ordenado.

**NO viable (o no recomendable ahora):**
- "Leer" planos PDF vectoriales o escaneados para obtener cantidades: no traen texto ni semántica. Haría falta
  calibración y reconstrucción, y OCR no da geometría.
- Certificar cubicaciones o cumplimiento normativo (OGUC, NCh, RIC): el sistema solo puede **señalar**.
- Reconstrucción 3D o IFC como parte del journey de licitación: costo alto (ifcopenshell, That Open, build JS) y nulo
  efecto en la admisibilidad de la oferta.
- DWG, que el dataset no trae.
- Validar precios contra "mercado": los precios del dataset son ficticios; no son un catálogo.

## 5. Incremento mínimo útil dentro del journey

**[RECOMENDACIÓN]** "**Validación económica del presupuesto de la oferta**", como una validación más del paso 13 y
**reusando lo construido en el incremento 3**: misma subida, misma seguridad, mismas tablas de validación append-only y
mismo estado documental.

1. El oferente sube su **presupuesto XLSX** a la carpeta de oferta, asociado al requisito "Anexo económico" o
   "Itemizado".
2. Un lector PHP (ya probado en este estudio) extrae partidas, cantidades, PU, totales, GG, utilidad, IVA y la UF de
   referencia, conservando celda y fórmula como evidencia.
3. Reglas deterministas versionadas, cada una con su cita "hoja!celda":
   - R1 aritmética (cantidad × PU = total; suma de capítulos = costo directo);
   - R2 unidad de la partida vs. unidad del APU referenciado (el caso 2.4);
   - R3 PU sin APU de respaldo (aviso);
   - R4 **total del presupuesto vs. `monto_oferta` de la carpeta y vs. la propuesta económica aprobada** (incremento 2);
   - R5 monto vs. tope o estimado de la licitación;
   - R6 garantía de seriedad coherente con el monto (ya existe en la auditoría).
4. El resultado alimenta el **eje económico** de la viabilidad y la **auditoría**: la incoherencia entre el anexo
   económico y la oferta es causal de revisión, o de bloqueo si el monto difiere.
5. El agente lo explica por WhatsApp con la misma herramienta de lectura.

Esfuerzo estimado **[HIPÓTESIS]**: chico. Son PHP + 1 tabla o columnas nuevas y no requieren instalaciones.

**Siguiente paso (P1), solo si el anterior aporta:** contraste DXF ↔ cubicaciones, con ezdxf + shapely en un Python
≥ 3.11 aislado, como proceso CLI con entrada y salida JSON. Los hallazgos se muestran como "potenciales" (caso núcleo
25 cm). El 3D/IFC queda fuera del journey de licitación.

## 6. Resumen de verificación del handoff

| Afirmación del handoff | Resultado |
|---|---|
| 38 archivos técnicos (20 A + 18 B) + LEEME | ✓ verificado |
| Hojas del Presupuesto | ✓ |
| DXF en metros, capas A-/E- | ✓ |
| Planos PDF sin texto extraíble | ✓ (sin operadores de texto) |
| Áreas EST-01 (21,905/18,830; 50,6475/46,3325) | ✓ exactas |
| Caso 3.8 (C15, C20, E24 = 59,2875, memoria 25 cm núcleo) | ✓; además medí 18,5 ml de muro 0,25 en EST-01 (sigue siendo potencial) |
| Escenario 3.9 (+83,16 UF; +1.417,5 kg en 3.13) | ✓ aritmética correcta |
| ObraBIM: sesión PHP, sin DXF, deps declaradas | ✓ por lectura; build y navegador **no probados** |
| (no estaba en el handoff) partida 2.4 valorizada con PU de acero por kg | **nuevo hallazgo** |
