# Interfaz minimalista — 19 de diciembre de 2026

Instancia intervenida: `http://localhost/licitapp-app/` (PHP principal). No se modificaron copias, respaldos existentes ni los worktrees de WhatsApp.

## Resultado

- Gestionar muestra únicamente Seguimiento. Mercado, Tareas, Cuentas objetivo y Contratos por vencer no tienen entradas en el menú; se retiraron también sus accesos cruzados desde las pantallas principales.
- Se mantienen Descubrir y Configuración, incluidos los controles de conexión de IA, usuarios y cuenta con sus permisos. La navegación especial de cuentas demandantes sigue disponible.
- La cabecera conserva un acceso a Administración solo para superadministradores. Se retiraron sus duplicados, la campana redundante y los controles repetidos de operación del lateral; la actualización de datos sigue en Administración.
- Login y registro usan una columna, sin panel promocional ni enlaces al sitio. El registro conserva aprobación, selección de tipo de empresa, WhatsApp, CSRF y aceptación de condiciones. Términos y privacidad se trasladaron a la app conservando el texto existente.
- Se retiró `sitio/`: landing, blog, formularios, recursos, feed, sitemap y reglas de rutas. Se retiraron `public/contacto.php`, `public/boletin.php`, `public/panel/contactos.php` y `public/panel/boletin.php`, así como métricas, avisos y enlaces de esos módulos en Administración.
- La raíz principal antes respondía 403. Ahora dirige a `public/`, cuyo índice selecciona login o panel según la sesión. `.env`, `config/`, `storage/`, `sql/` y `tests/` continúan inaccesibles por HTTP.

## Datos y cambios previos

No se ejecutaron migraciones ni escrituras de negocio en la base principal. Los servicios de mercado, seguimiento, cuentas, tareas, contactos históricos y suscriptores permanecen; tampoco se modificaron los endpoints de IA, autenticación API, permisos o código MCP. Las funciones ocultas conservan su acceso autorizado por URL/API; ocultar el menú no concede ni revoca permisos.

Antes de retirar el sitio se guardó todo su estado local, incluidos cuatro archivos modificados sin commit y dos logos no versionados, en:

`$HOME/.local/share/licitapp-preservacion/20261219-minimalista/`

La carpeta está fuera del webroot, con acceso de su propietario. Contiene `sitio-local-completo.tar.gz`, `sitio-cambios.patch`, `estado-previo.txt` y `SHA256.txt`. Los artículos y recursos originales están dentro del archivo completo (52 entradas). Para recuperar trabajo, verificar SHA256 y extraer en una carpeta nueva fuera del directorio web; no desplegar automáticamente las rutas retiradas.

## Verificación

- HTTP principal: raíz y `public/` terminan en login sin sesión; la sesión existente llega a Oportunidades. Login, registro y condiciones responden 200; rutas de contactos, boletín y blog retiradas responden 404 en la app. La antigua URL local del sitio ya no sirve contenido (403). API de oportunidades sin clave responde 401; directorios internos responden 403.
- Navegador Orca sobre Apache principal: escritorio 1440×1000 y móvil 390×844; apertura/cierre del menú móvil y navegación a Seguimiento; cambio entre Tablero y Lista; entrada a Administración; login anónimo en `127.0.0.1`. Sin desbordamiento horizontal de página en los tamaños revisados. Consola de Administración sin errores.
- Nueva prueba `tests/navegacion_minimalista.php`: 29 verificaciones de navegación, acceso por rol, funciones ocultas y conexión de IA.
- Pruebas PHP afectadas: navegación, panel, seguimiento, administración, registro, contactos/suscriptores históricos, simulador y mercado. Los tests de funciones ocultas siguen ejerciendo su lógica. Las pruebas de endpoints, permisos, agente API, WhatsApp y licitaciones privadas se mantienen en la suite general.
- MCP: `npm test -- --reporter=dot`, 39 pruebas aprobadas.
- Suite PHP final: 38 archivos de pruebas, 1.570 comprobaciones correctas y los seis fallos previos descritos abajo. Sintaxis PHP válida en 188 archivos; `git diff --check` sin errores.
- Evidencias locales: subcarpeta `verificacion/` de la preservación, con capturas de login/Seguimiento en móvil y escritorio, salida final de PHP/MCP y reproducción de los fallos sobre HEAD.

## Limitaciones constatadas

La suite general conserva seis fallos preexistentes: tres en `tests/alertas.php` y tres en `tests/compra_agil.php`. Esperan el antiguo cuerpo `text` de Google Chat y el servicio actual genera `cardsV2`. Se reprodujeron los mismos seis fallos ejecutando esos tests sobre una extracción temporal de HEAD sin los cambios de esta tarea; no se alteró el servicio para acomodarlos.

No se invocaron servicios externos de IA ni se enviaron mensajes reales; continuidad comprobada mediante pruebas de API, permisos, MCP y acceso a la configuración. Los tests PHP usan exclusivamente `licitapp_mcp_test`. No se publicaron cambios, commits ni PR.

La administración muestra avisos existentes de actualización de datos con errores y registro abierto sin correo de aviso. No se alteraron esas configuraciones. Las condiciones legales conservan los marcadores de responsable originales si faltan sus variables de entorno.
