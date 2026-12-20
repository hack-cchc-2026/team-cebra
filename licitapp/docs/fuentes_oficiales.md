# Accesos desde la ficha

La ficha enlaza a bases y adjuntos, foro, historial y etapas de Mercado Público. CSV, JSON y OCDS se explican aparte como descargas de datos; no se presentan como documentos de bases.

La ficha se renderiza con datos locales, sin consultas externas. Al pulsar adjuntos, preguntas o historial, `panel/fuente_oficial.php` exige sesión activa y una licitación indexada, limita las consultas por empresa y globalmente, y consulta una única ficha pública por código. No utiliza el ticket de la API ni envía claves, cookies o información de la empresa. No altera decisiones ni seguimientos.

Los enlaces cifrados se obtienen al hacer clic, sin guardarlos ni construirlos a partir de identificadores internos. Solo se aceptan controles habilitados de la licitación solicitada y rutas HTTPS oficiales conocidas para cada recurso. Se admite una sola redirección al mismo dominio y ruta de ficha, porque el portal transforma `idlicitacion` en `qs`. Cada respuesta se limita a 2 MB y ambas consultas comparten un máximo de 7 segundos. No se ejecuta JavaScript de la página.

Si el portal cambia, bloquea la consulta, no responde o no habilita el acceso, se muestra una explicación y un enlace estable a la ficha oficial. «Descarga bases» y los iconos CSV/JSON/OCDS utilizan formularios del portal: deben activarse allí; no se simulan enlaces de descarga. Se verificaron los controles y fragmentos `Ficha3` y `btnOCDS` en la ficha pública 9993-8-LE26 el 2026-10-04.

El acceso a adjuntos pasa por la verificación del navegador de Mercado Público. Licitapp dirige al control oficial `ViewAttachment.aspx`, sin eludir esa validación ni descargar los archivos por cuenta del usuario.

Verificación sin red ni base de datos: `php tests/fuentes_oficiales.php`.
