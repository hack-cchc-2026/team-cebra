# Cabecera fotográfica de Oportunidades (item 24)

Fecha: 2026-12-19. Página: `public/panel/oportunidades.php` (bloque `div.cabecera.hero-marca`, ahora con la clase `hero-foto`).

## Alcance final aprobado por el dueño

El banner final es **foto + logo + textos + dos botones**. El dueño revirtió la variante de solo imagen: esa variante queda descartada y no describe la implementación vigente. Se conserva el encabezado completo y sus destinos de navegación.

## Qué cambió

- El bloque azul de puro texto ahora es un banner con foto: dos profesionales de la construcción, una mujer y un hombre, con casco blanco y chaleco reflectante, revisan planos y una carpeta de bases en la oficina técnica de una obra.
- Se mantienen todos los textos ("Tu próxima oportunidad empieza aquí", "Encuentra dónde crecer", la descripción con el nombre de la cuenta) y los dos botones, que apuntan a los mismos destinos de antes (`buscar.php` y `perfil.php`).
- El logo de la CChC va en una placa blanca con margen de resguardo, a su tamaño y proporción originales, sin cambios de color.
- Diseño:
  - **Banner ancho** (el contenedor mide 860 px o más): el texto ocupa el 50 % izquierdo sobre el azul de marca; la foto comienza en el 50 % derecho, fundida con una máscara de degradado. La foto no queda detrás del texto, incluso en el extremo de su descripción.
  - **Banner angosto** (escritorio angosto, tablet o móvil): la foto va arriba y debajo el texto y los botones, sobre azul sólido.
  - **Móvil (700 px o menos)**: la foto se recorta a 16:9 y los botones ocupan todo el ancho, apilados.
  - Se usa una container query, así que el cambio de diseño depende del ancho real del banner y no solo del de la ventana (el menú lateral le quita espacio).
- CSS: bloque nuevo al final de `public/assets/modulos.css`. Los selectores llevan el prefijo `body` para ganarle a los ajustes anteriores de `.hero-marca` que hay en `panel.css` y en `modulos.css`. No se borró ninguna regla anterior.

## Imagen

- Generada con la herramienta de generación de imágenes de Canva (IA). Prompt: foto editorial fotorrealista, dos profesionales chilenos de la construcción (mujer y hombre) con casco blanco y chaleco reflectante, revisando planos y una carpeta de licitación en la oficina técnica de una obra, sin texto ni logos.
- La generación entregó una imagen de 2880×1440. Como Canva solo devuelve una miniatura por esa vía, la exporté a través de un diseño de Canva (Facebook Cover), lo que dejó la imagen en 1640×624 (JPG de 333 KB).
- Optimizada a WebP (calidad 72, con Pillow):
  - `public/assets/img/banner-oportunidades-foto.webp`: 1640×624, **54,7 KB** (escritorio).
  - `public/assets/img/banner-oportunidades-foto-movil.webp`: 820×312, **20,1 KB** (lo sirve `<picture>` en pantallas de 700 px o menos).
- Texto alternativo: "Una profesional y un profesional de la construcción, con casco blanco y chaleco reflectante, revisan los planos y la carpeta de bases de una licitación en la oficina técnica de una obra."

## Logo CChC

- La fuente oficial original fue el archivo referenciado como `logoSrc` en el HTML de https://cchc.cl/:
  https://contenido-api.cchc.cl/api/portal/files/images/banners/cchc-logo-color-210x55-.webp
- El archivo original permanece como `public/assets/img/cchc-logo.webp`. El HTML vigente usa `public/assets/img/cchc-logo.png`, de 210×55, con el mismo sello **75 años**; se muestra a 34 px de alto (28 px en móvil).
- La referencia del dueño corresponde al logo estándar **sin el 75**. La revisión de portada, Contacto y sus recursos JavaScript en cchc.cl encontró `images/icons/logo-75-anos-principal-horizontal.webp` y el WebP del CMS, pero **no un PNG estándar verificable**. La búsqueda pública tampoco lo localizó y `old.cchc.cl` no fue accesible. Se conserva la versión actual según la instrucción recibida; no se afirma que el estándar no exista en ningún recurso del sitio.
- Texto alternativo: "Cámara Chilena de la Construcción (CChC)".

## Accesibilidad y contraste

- El fondo final usa `--degradado-banda`: `#004A9C → #0067D8`. Título, eyebrow y descripción son blancos: **mínimo 5,34:1**, que pasa AA de texto normal y grande. La foto queda fuera del área del texto; ya no depende de un overlay sobre fotografía.
- Botón principal: `#0055B3` sobre blanco, **7,12:1**; hover sobre `#EAF3FD`, **6,35:1**. Botón secundario: blanco sobre la banda, **mínimo 5,34:1**; hover `#0055B3`, **7,12:1**. El borde y el foco son blancos y superan 3:1 contra la banda.
- Los anteriores ratios de 12–13:1 describían la paleta azul marino retirada y no son válidos para la nueva. La medición completa, correcciones y tabla están en [paleta-marca.md](paleta-marca.md).
- La foto declara `width` y `height` y tiene `fetchpriority="high"` para que la página no salte mientras carga.

## Verificación

- Sintaxis: `php -l public/panel/oportunidades.php` no da errores.
- Capturas de la revisión inicial en el navegador de Orca, con sesión iniciada en http://localhost/licitapp-app/public/panel/oportunidades.php (cuenta Constructora Demo S.A.); son evidencia histórica del layout, **no de la paleta final**:
  - `docs/capturas/cabecera-oportunidades-escritorio-1440.png`: escritorio a 1440 px, banner de 1129×340, diseño lado a lado.
  - `docs/capturas/cabecera-oportunidades-intermedio-1000.png`: 1000 px, diseño apilado.
  - `docs/capturas/cabecera-oportunidades-movil-390.png`: móvil a 390×844. Se carga la imagen móvil y los dos botones caben dentro del ancho (34 a 356 px). El último botón termina en y=624, sin salirse de la pantalla.
- Revisión posterior a la auditoría de la re-paleta: `docs/capturas/paleta-oportunidades.png` (1440 px) y `docs/capturas/paleta-oportunidades-movil.png` (390 px). Los resultados de estilos calculados están en `docs/contraste/oportunidades-despues.json`, `oportunidades-movil-despues.json` y los archivos de hover del banner.
- Los servicios (launchd) no se tocaron: qr-worker, agente-wa, web8081 y cloudflared permanecieron funcionando.
