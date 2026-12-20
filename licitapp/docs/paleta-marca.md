# Paleta de marca y auditoría de contraste

Fecha: 19 de diciembre de 2026 (America/Santiago). Se auditó la re-paleta ya aplicada en la aplicación, y se corrigieron los usos que no cumplían. Los colores de marca se conservan; los tonos funcionales oscuros se asignan por uso.

## Método y alcance

Se midieron los estilos calculados en Chromium, mediante el navegador integrado de Orca, en las páginas reales de `http://localhost/licitapp-app/public/`: Oportunidades, Agente de WhatsApp, Configuración (`panel/perfil.php`), Invitaciones privadas y Oferta. Login se revisó en `http://127.0.0.1/licitapp-app/public/login.php`, sin cerrar la sesión de localhost. No se enviaron formularios ni se alteraron datos.

El cálculo usa luminancia relativa sRGB: canal lineal `c/12.92` si `c <= 0.04045`, o `((c+0.055)/1.055)^2.4`; `L = 0.2126 R + 0.7152 G + 0.0722 B`; contraste `(L_mayor + 0.05)/(L_menor + 0.05)`. Transparencias compuestas sobre su fondo; para degradados se registra el extremo de menor contraste. La aprobación se hace con el valor sin redondear: **4.5:1 para texto normal**, **3:1 para texto grande** (24 px, o 18.67 px en negrita) y **3:1 para iconos/contornos que identifican controles o estados**. Los rótulos de 10–15 px se tratan como texto normal aunque estén en negrita. Referencias: [texto WCAG](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html) y [contraste no textual](https://www.w3.org/WAI/WCAG22/Understanding/non-text-contrast.html).

El lector reproducible está en `docs/contraste-dom.js`. Los resultados antes/después se guardan en `docs/contraste/*-{antes,despues}.json`, con selector, colores, tamaño, umbral y ratio, sin datos de usuarios. También se midieron hover y foco reales del buscador, botones de banner, tarjeta destacada, menú activo, botón primario, campo de Configuración y controles de Login. Las capturas nuevas están en `docs/capturas/paleta-*.png`.

La tabla se recalcula con `python3 docs/contraste-tabla.py`: verifica los **59 pares finales** contra su umbral sin redondear y guarda los valores completos en `docs/contraste/pares-verificados.json`. Se conservan **20 informes finales** de páginas/estados y **9 capturas nuevas**. Para cambios futuros hay que volver a leer los estilos del DOM: el cálculo de la tabla por sí solo no detecta cambios en CSS.

No se confunde el barrido de texto con una certificación de toda la aplicación: las flechas SVG de selects, puntos/bordes de semáforos, degradados y el área de la foto se revisan aparte. Los selects se marcan como revisión manual por su imagen de flecha; el texto ocupa el fondo blanco sin solaparse con ella. Los estados deshabilitados no entran en el criterio WCAG. Invitaciones estaba vacía en la cuenta disponible; sus badges de estados se verificaron además contra las constantes de `config/licitaciones_privadas.php`, sin crear invitaciones. Los tres colores de viabilidad/auditoría se calcularon desde las reglas CSS, aunque la oferta de muestra no presenta todos simultáneamente.

## Paleta final y variables CSS

Los tokens están en `public/assets/panel.css`. `modulos.css` ajusta los neutros del contenido. Los alias históricos se conservan para compatibilidad; `--marino` ya resuelve al azul primario nuevo.

| Variables | Valor final | Uso |
|---|---|---|
| `--cchc-azul`, `--marca`, `--marino`, `--g-azul` | `#0067D8` | Barra, botones, indicador activo |
| `--cchc-naranja`, `--acento` | `#E64101` | Acento/indicador sobre fondos claros; no texto pequeño |
| `--cchc-celeste`, `--violeta-marca` | `#019CEC` | Identidad y decoración; no texto normal blanco |
| **`--secundario-tinta` (nuevo)** | `#0076B3` | Celeste oscurecido para gráficos informativos sobre fondos claros y texto sobre blanco |
| `--marca-activo`, `--marca-tinta` | `#0055B3` | Hover, texto de botones secundarios, menú activo, enlaces destacados |
| `--marino-profundo`, `--indigo` | `#004A9C` | Extremo oscuro de bandas y hover del buscador |
| `--marca-contenedor` / `--marca-sobre` | `#D9EAFC` / `#003A7A` | Chips y botón tonal |
| `--marca-suave` | `#EAF3FD` | Fondo activo y hover claro |
| `--borde-marca` | `#0067D8` | Borde activo; antes `#9CC4F0` no alcanzaba 3:1 |
| **`--control-borde` (nuevo)** | `#78869F` | Bordes de campos, checks e iconos neutros |
| **`--texto-secundario` (nuevo)** | `#52677B` | Placeholders, contadores y texto auxiliar |
| `--acento-texto` / `--acento-fondo` | `#B83400` / `#FFF0E8` | Badges naranjas legibles |
| `--degradado-marca` | `#0067D8 → #0055B3`, 135° | Superficies de marca |
| `--degradado-banda` | `#004A9C → #0067D8`, 135° | Banner y barra de administración |
| `--tonal-fuerte` / `--tonal-fuerte-sobre` | `#CFE3FA` / `#003A7A` | Superficies tonales |
| `--senal` | `#FFFFFF` | Texto sobre bandas |
| `--tinta` / `--titulo` | `#142333` / `#1A2B42` | Texto principal y títulos |
| `--suave` / `--tenue` | `#464E6B` / `#5D6683` | Texto auxiliar base |
| `--tinta`, `--suave`, `--tenue` en `.modulos` | `#2A333D`, `#52677B`, `#5B6D80` | Texto del contenido |
| `--lienzo`, `--papel` / `--superficie`, `--blanco` | `#F3F7FC` / `#FFFFFF` | Fondo general y tarjetas |
| `--superficie-2`, `--tonal`, `--tonal-alto` | `#F0F5FB`, `#E6EFFA`, `#D5E4F6` | Fondos auxiliares |
| `--verde` / `--verde-f` | `#0E7A4A` / `#E2F6EC` | Pill positiva |
| `--ambar` / `--ambar-f` | `#9A5800` / `#FFF3D9` | Pill de advertencia |
| `--rojo` / `--rojo-f` | `#C42B2F` / `#FDEAEA` | Error |
| **`--sem-verde` / `--sem-verde-fondo` (nuevos)** | `#0D6B38` / `#DCF3E6` | Texto/fondo de viabilidad y auditoría |
| **`--sem-amarillo` / `--sem-amarillo-fondo` (nuevos)** | `#92650A` / `#FDF0D2` | Texto/fondo y puntos/bordes de revisión |
| **`--sem-rojo` / `--sem-rojo-fondo` (nuevos)** | `#A12020` / `#FBE0E0` | Texto/fondo de bloqueo |

Verde y rojo mantienen los indicadores gráficos `#12A150` y `#D64545` sobre blanco: ambos superan 3:1. El indicador amarillo anterior no lo hacía, por lo que ahora usa `--sem-amarillo`. Los colores semánticos no sustituyen los nombres visibles de cada estado.

## Dónde estaba hardcodeado

Comparación con el respaldo persistente indicado por el dueño: `~/Desktop/licitadorappcopia20261219/css-antes-paleta-20261219/`. Ese respaldo precede a la re-paleta; la columna «antes» de la tabla de contraste de abajo describe en cambio el estado vivo recibido para esta auditoría.

| Archivo | Valores/selectores anteriores | Solución final |
|---|---|---|
| `panel.css` | `#002A84`, `#001A5E`, `#001038`, `#295EFF`, degradados a violeta; `.hero-marca`, tokens y controles | Tokens de marca; tonos específicos para texto, bordes y estados. Banner genérico sin fotografía azul marino incrustada |
| `estilos-referencias.css` | `.barra #002884`, `.vista-estilos .btn.primario #295EFF → #1448FF` | Variables de marca de la re-paleta |
| `header.css` | Barra `#002884`, avatar `#295EFF`, nombres/enlaces `#002884`/`#174BD8`; buscador con blanco al 10–16 % | Variables; buscador sólido oscuro con texto y contorno blancos, foco claro |
| `sidebar.css` | Activo `#2475CC`, badge `#388FED`, contador `#5F708E`, icono `#8B9AB1` | Texto activo `--marca-tinta`, badge `--marca`, neutros oscuros; tooltip con azul nuevo |
| `modulos.css` | Títulos/primarios repetidos, bordes `#CED7E0`, gráficos celestes, overlay marino en móvil | Variables, borde funcional, celeste oscurecido; foto comienza al 50 % en banner ancho |
| `login.css` | Fondo historia `#043B76` + raster anterior, placeholder `#8390A7`, borde `#DCE5EF` | Fondo de marca por compatibilidad, placeholder `--texto-secundario`, borde `--control-borde`; login actual es el formulario minimalista |
| `ofertas.css` | Títulos `#002884`, code `#1F49D6`, check `#A7B4C4`, iconos `#8B9AB1` | Variables de marca y neutros de contraste |
| `plataforma.css` | Barra `#0B1A4D → #10236A` en respaldo, aún `#0B2B4D → #103B6A` tras primera re-paleta | `--degradado-banda`, borde blanco y etiqueta con fondo `--marca-activo` |
| `pipeline.css` | Tokens locales `#295EFF`/`#002884`, primario `#5583FF → #295EFF` | Tokens CChC de la re-paleta |
| `seguimiento.css` | Día actual y título del cajón `#002884` | Variables de marca/título |
| `cuentas.css` | Relación `#295EFF`, enlace `#174BD8`, avatar/títulos `#002884` | Variables de marca/título |

La búsqueda final de los antiguos hex de marca en CSS no encuentra declaraciones activas: solo quedan menciones históricas en comentarios. Los PNG/SVG de logotipos mantienen su identidad original; el logo de Licitadorapp del login no se recoloreó. Los morados de «Privada»/«Adjudicada» son estados semánticos y sus ratios se verifican abajo.

## Tabla de contraste

En cada par se expresa **texto o indicador / fondo**. «Sin cambio» significa que ya pasaba; «No» nunca se considera aceptable para ese uso. Las filas de identidad explican por qué el naranja/celeste original se reserva a usos concretos. Las filas siguientes registran componentes reales y la corrección aplicada.

<!-- TABLA_CONTRASTE -->

| Componente / uso | Par antes | Ratio antes · pasa | Par final | Ratio final · pasa | Umbral | Acción |
|---|---|---|---|---|---|---|
| Barra superior, texto blanco | `#FFFFFF` / `#0067D8` | 5.34:1 · Sí | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Sin cambio |
| Buscador superior, texto | `#FFFFFF` / `≈ #1A76DC` | 4.49:1 · **No** | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Fondo sólido más oscuro |
| Buscador, placeholder | `#D6EAFF` / `≈ #1A76DC` | 3.65:1 · **No** | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Texto blanco y fondo oscuro |
| Buscador, atajo kbd | `#E5F2FF` / `≈ #1A76DC` | 3.95:1 · **No** | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Texto blanco y fondo oscuro |
| Buscador hover, placeholder | `#D6EAFF` / `≈ #297FDE` | 3.28:1 · **No** | `#FFFFFF` / `#004A9C` | **8.54:1 · Sí** | 4.5:1 | Hover oscurecido |
| Buscador foco, placeholder | `#5B6D80` / `#FFFFFF` | 5.32:1 · Sí | `#5B6D80` / `#FFFFFF` | **5.32:1 · Sí** | 4.5:1 | Sin cambio |
| Buscador, borde exterior | `≈ #247CDD` / `#0067D8` | 1.28:1 · **No** | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 3:1 | Borde blanco opaco |
| Administración, botón hover | `#FFFFFF` / `≈ #1F79DD` | 4.33:1 · **No** | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Hover sólido oscuro |
| Menú lateral, texto | `#4F607C` / `#FFFFFF` | 6.37:1 · Sí | `#4F607C` / `#FFFFFF` | **6.37:1 · Sí** | 4.5:1 | Sin cambio |
| Menú lateral, activo (peor extremo) | `#2475CC` / `#EAF3FD` | 4.17:1 · **No** | `#0055B3` / `#EAF3FD` | **6.35:1 · Sí** | 4.5:1 | Texto de marca oscuro |
| Menú, contador activo | `#FFFFFF` / `#388FED` | 3.32:1 · **No** | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Azul primario en fondo |
| Menú, contador inactivo | `#5F708E` / `#EDF2F8` | 4.45:1 · **No** | `#52677B` / `#EDF2F8` | **5.20:1 · Sí** | 4.5:1 | Neutro más oscuro |
| Menú, flecha desplegable | `#8B9AB1` / `#FFFFFF` | 2.86:1 · **No** | `#78869F` / `#FFFFFF` | **3.68:1 · Sí** | 3:1 | Icono oscurecido |
| Menú, acento activo | `#E64101` / `#EAF3FD` | 3.66:1 · Sí | `#E64101` / `#EAF3FD` | **3.66:1 · Sí** | 3:1 | Sin cambio; indicador, no texto |
| Botón primario, extremo claro | `#FFFFFF` / `#0067D8` | 5.34:1 · Sí | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Sin cambio |
| Botón primario hover | `#FFFFFF` / `#0055B3` | 7.12:1 · Sí | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Sin cambio |
| Botón secundario de contorno | `#0067D8` / `#FFFFFF` | 5.34:1 · Sí | `#0055B3` / `#FFFFFF` | **7.12:1 · Sí** | 4.5:1 | Texto oscurecido para también cubrir presionado |
| Secundario presionado sobre lienzo | `#0067D8` / `≈ #D8E8FA` | 4.29:1 · **No** | `#0055B3` / `≈ #D8E8FA` | **5.72:1 · Sí** | 4.5:1 | Texto oscurecido |
| Botón tonal, texto | `#003A7A` / `#D9EAFC` | 9.08:1 · Sí | `#003A7A` / `#D9EAFC` | **9.08:1 · Sí** | 4.5:1 | Sin cambio; agregado borde de marca para identificar control |
| Botón tonal, borde exterior | `#D9EAFC` / `#FFFFFF` | 1.23:1 · **No** | `#0067D8` / `#FFFFFF` | **5.34:1 · Sí** | 3:1 | Antes borde transparente; añadido contorno |
| Enlaces sobre blanco | `#0067D8` / `#FFFFFF` | 5.34:1 · Sí | `#0067D8` / `#FFFFFF` | **5.34:1 · Sí** | 4.5:1 | Sin cambio |
| Enlaces sobre lienzo | `#0067D8` / `#F5FAFF` | 5.09:1 · Sí | `#0067D8` / `#F5FAFF` | **5.09:1 · Sí** | 4.5:1 | Sin cambio |
| Chip de afinidad | `#003A7A` / `#D9EAFC` | 9.08:1 · Sí | `#003A7A` / `#D9EAFC` | **9.08:1 · Sí** | 4.5:1 | Sin cambio |
| Badge neutro de resultados | `#52677B` / `#EEF2F7` | 5.21:1 · Sí | `#52677B` / `#EEF2F7` | **5.21:1 · Sí** | 4.5:1 | Sin cambio |
| Badge naranja | `#B83400` / `#FFF0E8` | 5.35:1 · Sí | `#B83400` / `#FFF0E8` | **5.35:1 · Sí** | 4.5:1 | Ya usa naranja oscuro |
| Badge tipo de oportunidad | `#0055B3` / `#EAF3FD` | 6.35:1 · Sí | `#0055B3` / `#EAF3FD` | **6.35:1 · Sí** | 4.5:1 | Sin cambio |
| Métrica, cifra oscura | `#1A2B42` / `#FFFFFF` | 14.30:1 · Sí | `#1A2B42` / `#FFFFFF` | **14.30:1 · Sí** | 3:1 | Sin cambio |
| Métrica, descripción | `#52677B` / `#FFFFFF` | 5.86:1 · Sí | `#52677B` / `#FFFFFF` | **5.86:1 · Sí** | 4.5:1 | Sin cambio |
| Métrica destacada, cifra y texto (peor extremo) | `#FFFFFF` / `#0067D8` | 5.34:1 · Sí | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Se conserva fondo azul también en hover |
| Acento naranja si se usa como texto normal | `#E64101` / `#FFFFFF` | 4.10:1 · **No** | `#B83400` / `#FFFFFF` | **5.95:1 · Sí** | 4.5:1 | Usar --acento-texto; original solo decoración/grande |
| Celeste si se usa como texto normal | `#019CEC` / `#FFFFFF` | 3.01:1 · **No** | `#0076B3` / `#FFFFFF` | **4.95:1 · Sí** | 4.5:1 | Usar --secundario-tinta; original solo decoración |
| Gráficos celestes sobre pista | `#019CEC` / `#EDF3F9` | 2.70:1 · **No** | `#0076B3` / `#EDF3F9` | **4.43:1 · Sí** | 3:1 | Líneas, puntos y barras oscurecidos |
| Borde activo de campo/pestaña | `#9CC4F0` / `#FFFFFF` | 1.82:1 · **No** | `#0067D8` / `#FFFFFF` | **5.34:1 · Sí** | 3:1 | --borde-marca oscurecido |
| Campos de configuración/agente, borde | `#CED7E0` / `#FFFFFF` | 1.46:1 · **No** | `#78869F` / `#FFFFFF` | **3.68:1 · Sí** | 3:1 | --control-borde |
| Filtros, borde | `#D5E0EB` / `#FFFFFF` | 1.34:1 · **No** | `#78869F` / `#FFFFFF` | **3.68:1 · Sí** | 3:1 | --control-borde |
| Login, texto ingresado | `#14304E` / `#F9FBFE` | 12.96:1 · Sí | `#14304E` / `#F9FBFE` | **12.96:1 · Sí** | 4.5:1 | Sin cambio |
| Login, placeholder | `#8390A7` / `#F9FBFE` | 3.11:1 · **No** | `#52677B` / `#F9FBFE` | **5.65:1 · Sí** | 4.5:1 | Texto secundario oscuro |
| Login, borde de campo | `#DCE5EF` / `#F9FBFE` | 1.23:1 · **No** | `#78869F` / `#F9FBFE` | **3.55:1 · Sí** | 3:1 | Borde oscurecido |
| Login, Mostrar contraseña hover | `#3477BF` / `#EDF6FF` | 4.24:1 · **No** | `#0055B3` / `#EDF6FF` | **6.52:1 · Sí** | 4.5:1 | Texto de marca oscuro |
| Login, botón ingresar | `#FFFFFF` / `#0067D8` | 5.34:1 · Sí | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Sin cambio |
| Viabilidad y auditoría, texto verde | `#0D6B38` / `#DCF3E6` | 5.67:1 · Sí | `#0D6B38` / `#DCF3E6` | **5.67:1 · Sí** | 4.5:1 | Centralizado en tokens; pasa |
| Viabilidad y auditoría, texto amarillo | `#92650A` / `#FDF0D2` | 4.54:1 · Sí | `#92650A` / `#FDF0D2` | **4.54:1 · Sí** | 4.5:1 | Centralizado en tokens; 4.5428 sin redondear, pasa |
| Viabilidad y auditoría, texto rojo | `#A12020` / `#FBE0E0` | 6.14:1 · Sí | `#A12020` / `#FBE0E0` | **6.14:1 · Sí** | 4.5:1 | Centralizado en tokens; pasa |
| Semáforo, punto verde | `#12A150` / `#FFFFFF` | 3.37:1 · Sí | `#12A150` / `#FFFFFF` | **3.37:1 · Sí** | 3:1 | Sin cambio |
| Semáforo, punto amarillo | `#E2A500` / `#FFFFFF` | 2.18:1 · **No** | `#92650A` / `#FFFFFF` | **5.14:1 · Sí** | 3:1 | Oscurecido |
| Viabilidad/auditoría, borde amarillo | `#D98F00` / `#FFFFFF` | 2.67:1 · **No** | `#92650A` / `#FFFFFF` | **5.14:1 · Sí** | 3:1 | Oscurecido |
| Semáforo, punto/borde rojo | `#D64545` / `#FFFFFF` | 4.38:1 · Sí | `#D64545` / `#FFFFFF` | **4.38:1 · Sí** | 3:1 | Sin cambio |
| Semáforo sin datos, punto | `#A3B1C2` / `#FFFFFF` | 2.18:1 · **No** | `#78869F` / `#FFFFFF` | **3.68:1 · Sí** | 3:1 | Neutro oscurecido |
| Check de oferta, icono | `#A7B4C4` / `#FFFFFF` | 2.11:1 · **No** | `#78869F` / `#FFFFFF` | **3.68:1 · Sí** | 3:1 | Neutro oscurecido y borde visible |
| Oferta, icono fuente | `#8B9AB1` / `#FAFCFE` | 2.78:1 · **No** | `#52677B` / `#FAFCFE` | **5.70:1 · Sí** | 3:1 | Neutro oscurecido |
| Invitación: Privada / Adjudicada | `#FFFFFF` / `#4B1D87` | 11.51:1 · Sí | `#FFFFFF` / `#4B1D87` | **11.51:1 · Sí** | 4.5:1 | Sin cambio; estado semántico |
| Invitación: Borrador | `#FFFFFF` / `#64748B` | 4.76:1 · Sí | `#FFFFFF` / `#64748B` | **4.76:1 · Sí** | 4.5:1 | Sin cambio |
| Invitación: Publicada | `#FFFFFF` / `#1D7A46` | 5.35:1 · Sí | `#FFFFFF` / `#1D7A46` | **5.35:1 · Sí** | 4.5:1 | Sin cambio |
| Invitación: Cerrada | `#FFFFFF` / `#92400E` | 7.09:1 · Sí | `#FFFFFF` / `#92400E` | **7.09:1 · Sí** | 4.5:1 | Sin cambio |
| Invitación: Anulada | `#FFFFFF` / `#B42318` | 6.57:1 · Sí | `#FFFFFF` / `#B42318` | **6.57:1 · Sí** | 4.5:1 | Sin cambio |
| Banner, título y párrafo (extremo claro) | `#FFFFFF` / `#0067D8` | 5.34:1 · Sí | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 4.5:1 | Foto desplazada fuera del área de texto; ratio garantizado por CSS |
| Banner, botón principal | `#0055B3` / `#FFFFFF` | 7.12:1 · Sí | `#0055B3` / `#FFFFFF` | **7.12:1 · Sí** | 4.5:1 | Sin cambio |
| Banner, botón secundario hover | `#FFFFFF` / `≈ #1F79DD` | 4.33:1 · **No** | `#FFFFFF` / `#0055B3` | **7.12:1 · Sí** | 4.5:1 | Fondo oscuro en hover |
| Banner, anillo de foco | `#0067D8` / `#0067D8` | 1.00:1 · **No** | `#FFFFFF` / `#0067D8` | **5.34:1 · Sí** | 3:1 | Foco blanco específico; evitada sobrescritura azul de .modulos |

<!-- FIN_TABLA_CONTRASTE -->

## Revisión visual y límites de cobertura

- Se revisaron visualmente Agente de WhatsApp, Perfil de empresa, Invitaciones privadas y Login a 1440 px; se midió todo el DOM visible de cada página, también fuera del primer viewport. Sus capturas llevan el prefijo `paleta-`.
- Oportunidades se revisó a 1440 px y 390 px; Login también a 390 px. El banner final conserva **foto, logo, textos y dos botones**, y el texto ya no cruza el área de la foto. En escritorio la foto comienza en el 50 %; en móvil se apila sobre el texto.
- Se revisó la oferta `9991-12-LE26` y sus semáforos. Los textos de los tres estados pasan 4.5:1; sus puntos y bordes pasan 3:1. No se ejecutó ningún recálculo de negocio para provocar estados.
- El barrido final tiene cero fallos de texto/iconos medibles en las seis páginas y en los estados hover/foco registrados. Es evidencia de esas pantallas y estados, no de todos los datos, diálogos o páginas posibles. Los pares de la tabla incluyen controles y estados verificados numéricamente aparte.
- No se reinició ni detuvo ningún servicio: qr-worker `:8787`, agente-wa `:8790`, web8081 `:8081` y cloudflared quedaron intactos.

## Logo CChC

Se mantiene `public/assets/img/cchc-logo.png`, versión **75 años**. La portada y Contacto de [cchc.cl](https://cchc.cl/) publican `images/icons/logo-75-anos-principal-horizontal.webp`; la portada también referencia el [WebP del CMS](https://contenido-api.cchc.cl/api/portal/files/images/banners/cchc-logo-color-210x55-.webp). Se revisaron esos HTML y los recursos JavaScript enlazados: no se encontró un PNG estándar sin el 75 verificable. La búsqueda pública tampoco proporcionó uno; `old.cchc.cl` no resultó accesible. Esto documenta lo encontrado, no afirma que el archivo no exista en ningún lugar del sitio. Se conserva el logo conforme a la instrucción del dueño.
