# Despliegue en cPanel

Requisitos del hosting: PHP 8.1 o superior con las extensiones pdo_mysql, curl, zip y mbstring; MySQL 5.7+ o MariaDB 10.3+;
Node.js 18.17 o superior en "Setup Node.js App" / Application Manager; cron; SSH o Terminal; HTTPS; salida HTTPS hacia
`api.mercadopublico.cl` y `transparenciachc.blob.core.windows.net`.

En los ejemplos, `USUARIO` es el usuario de cPanel y `tudominio.cl` el dominio.

## 1. Subdominios y TLS

| Dominio | Document root | Uso |
|---|---|---|
| `tudominio.cl` (y `www`) | Redirección al dominio de la aplicación | Entrada a login/panel; sin landing |
| `app.tudominio.cl` | `/home/USUARIO/licitapp/public` | Panel, login, registro y API REST |
| `mcp.tudominio.cl` | lo administra la Node App | Servidor MCP |

Activar AutoSSL o Let's Encrypt en los cuatro nombres (`tudominio.cl`, `www`, `app` y `mcp`).

## 2. Base de datos

En "MySQL Databases": crear la base (`USUARIO_licitapp`) y un usuario con permisos **solo sobre esa base**.

## 3. Subir licitapp (PHP)

1. Subir la carpeta `licitapp/` a `/home/USUARIO/licitapp`, **fuera de** `public_html`. Solo `public/` queda expuesta.
2. Crear `/home/USUARIO/licitapp/.env` a partir de `.env.example`, con DB_*, `CHILECOMPRA_TICKET` y las tasas `VALOR_*`. Permisos 600.
3. Dejar `storage/fuentes` y `storage/logs` con permiso de escritura para el usuario.
4. Por SSH:
   ```bash
   cd ~/licitapp
   php bin/migrate.php                       # aplica las pendientes (009 cuentas objetivo; 010 índice en línea; 011 señales y agenda; 012 Compra Ágil; 013 vocabulario de Compra Ágil; 014 competidores seguidos; 015 logos de compradores; 016 etapa de relación de las cuentas; 017 historial de las cuentas; 018 actualizaciones; 019 superadministrador; 020 empresas y registro de la plataforma; 021 permiso de mercado para la API; 022 limpieza de montos absurdos del ZIP; 023 contactos del sitio y aceptación de términos; 024 resumen de proveedores de todo el mercado)
   php bin/ingesta_zip.php --desde=2023-01    # histórico para la inteligencia de mercado (~2 min por mes, ~1 GB)
   php bin/ingesta_cot.php --desde=2025-10    # historial de Compra Ágil: precios ganadores y resultados (~1 min por mes)
   php bin/crear_cuenta.php --nombre="Cebra" --perfil=tests/fixtures/perfil_cebra.json
   ```
   La API key se muestra **una sola vez**: guardarla en un gestor de contraseñas.
   Primer usuario del panel (la contraseña inicial también se muestra una sola vez):
   ```bash
   php bin/crear_cuenta.php --cuenta=1 --usuario=ana@cebra.test --nombre-usuario="Ana" --rol=admin
   php bin/crear_cuenta.php --superadmin=ana@cebra.test   # dueño de la plataforma: menú Plataforma (Empresas, Datos, Registro)
   ```
   Panel: `https://app.tudominio.cl/login.php`. En `.env` definir además `APP_URL=https://app.tudominio.cl`,
   `MCP_PUBLIC_URL=https://mcp.tudominio.cl/mcp`, `APP_ENCRYPTION_KEY` (generar con
   `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`) y el correo (`MAIL_TRANSPORT=smtp` + `MAIL_SMTP_*`,
   o `sendmail` si el hosting lo permite).
5. Verificar desde fuera: `curl -H "Authorization: Bearer lk_…" https://app.tudominio.cl/api/v1/estado.php`
   Si responde `sin_credenciales` aunque se envíe la key, el servidor no está pasando el header Authorization:
   revisar que `public/.htaccess` se esté aplicando (AllowOverride) o pedir al proveedor `CGIPassAuth On`.

## 4. Crons (rutas absolutas)

Revisar la ruta del binario de PHP con `which php` (a veces es `/usr/local/bin/ea-php82`). Cada script toma
un lock, así que dos ejecuciones nunca se pisan. La cola recupera los trabajos que quedaron a medias si cPanel corta el proceso.

```cron
# Descargas masivas: mes actual y los dos anteriores; si el archivo no cambió, no se descarga
15 7,13,19 * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/ingesta_zip.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# API oficial: cada hora en la ventana nocturna recomendada por ChileCompra (22:00–07:00), hasta 600 detalles por corrida
0 22,23,0,1,2,3,4,5,6 * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/refrescar_api.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Pasada liviana al mediodía para lo recién publicado
30 12 * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/refrescar_api.php --max=200 >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Alertas: Google Chat con lo pendiente en cada corrida; correo con el resumen diario a la hora de cada cuenta
*/15 * * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/enviar_alertas.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Inteligencia de mercado: recalcula el rubro de las cuentas que cambiaron su perfil (lo nuevo ya se suma al final de cada ingesta)
40 * * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/calcular_mercado.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Compra Ágil: cada 15 minutos de 07:00 a 23:00 (cierran en uno o dos días; los avisos de Chat dependen de esto)
*/15 7-23 * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/sincronizar_compra_agil.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Historial de Compra Ágil: ZIP mensual de cotizaciones (sin ticket); solo procesa si el archivo cambió
30 6 * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/ingesta_cot.php >> /home/USUARIO/licitapp/storage/logs/cron.log 2>&1

# Botón "Actualizar ahora" del panel: toma el pedido si el servidor no pudo lanzarlo (o con ACTUALIZAR_LANZAR=0)
*/5 * * * * /usr/local/bin/php /home/USUARIO/licitapp/bin/actualizar.php --pedidos >> /home/USUARIO/licitapp/storage/logs/actualizar.log 2>&1
```

**Actualizar a mano, sin duplicados.** `php bin/actualizar.php` corre todo en orden (descarga masiva del mes, API de
licitaciones abiertas, Compra Ágil, historial de Compra Ágil y mercado de cada cuenta) y deja la corrida en la tabla
`actualizaciones`; `--pasos=zip,api` corre solo esos pasos. Se puede ejecutar cuando se quiera, también junto a los
crons: cada script toma su lock (si otro está corriendo, se salta) y escribe con *upsert* por código (`codigo_externo`
en licitaciones, `codigo` en Compra Ágil), así que repetir una carga solo actualiza lo que cambió. Desde el panel, el
administrador de la plataforma (`--superadmin`; no el de cada empresa, porque los datos son comunes) lo pide en la
página **Sistema** o en la tarjeta **Mercado Público** del menú lateral (**Actualizar ahora**, como máximo una vez cada
15 minutos porque la cuota diaria del ticket es compartida); el avance se ve ahí mismo.

**Compra Ágil.** `sincronizar_compra_agil.php` usa la API v2 (`api2.mercadopublico.cl`) con el mismo ticket y el mismo
tope diario (`CHILECOMPRA_TOPE_DIARIO`) que la API de licitaciones. Es lenta (10 a 30 s por consulta) y se cae con
páginas de más de 10 resultados, así que lee por ventanas de 30 minutos de publicación y pide el detalle solo de las
Compras Ágiles que calzan con algún perfil: unas 600 a 900 consultas al día. Si la API responde 401, 403 o 429, la
Compra Ágil se detiene hasta el día siguiente sin afectar a las licitaciones. `ingesta_cot.php` baja el ZIP mensual de
cotizaciones (~80 MB) y guarda solo las Compras Ágiles del rubro de alguna empresa, o donde cotizó la empresa: con su
RUT en el perfil (`perfiles.rut_empresa`), sus resultados quedan registrados solos. También aprende el vocabulario del
rubro que usa la sincronización: cargar al menos los tres últimos meses (`php bin/ingesta_cot.php` sin opciones). Al
sumar una empresa de otro rubro (o cambiar mucho un perfil), correr `php bin/ingesta_cot.php --forzar` para que se
carguen su historial y su vocabulario.

La inteligencia de mercado (compradores, competidores, contratos por vencer) usa las ofertas y la duración del contrato
que trae el ZIP mensual. Con 36 meses de histórico la base crece a ~1 GB; si el hosting limita el espacio, cargar menos
meses con `--desde` (el análisis usa los últimos 36 meses disponibles). Los ZIP de meses antiguos se pueden borrar después de
ingresarlos: `INGESTA_ZIP_CONSERVAR=1`.

**Memoria de la base para la carga histórica.** Con la caché de InnoDB por defecto de XAMPP (`innodb_buffer_pool_size=16M`)
cada mes tarda ~17 min cuando la base pasa los 500 MB; con 1 GB tarda ~2 min. En un VPS o en local, subirla en `my.cnf`
(o temporalmente con `SET GLOBAL innodb_buffer_pool_size = 1073741824;`). En un hosting compartido, donde no se puede
cambiar, cargar el histórico por tramos (`--desde=2024-01 --hasta=2024-06`) en horas de poco tráfico.

La primera noche se cargan todas las licitaciones abiertas, una llamada por licitación (4.638 el 4 oct 2026).
La API acepta ráfagas cortas y luego responde 429 "peticiones simultáneas"; el ritmo sostenido seguro ronda 1 llamada cada
4–5 s, así que `CHILECOMPRA_PAUSA_MS=5000`. Cada corrida de 600 detalles dura unos 55 min y las 9 corridas nocturnas suman
~5.400, suficiente para la carga inicial. Las licitaciones que coinciden con algún perfil se atienden primero. Desde ahí
solo se piden las nuevas y las que cambiaron (unos pocos cientos al día). Si la API responde 429, el cliente espera y baja
el ritmo; con 3 seguidos pausa 30 min y la corrida siguiente retoma sola. El tope interno (`CHILECOMPRA_TOPE_DIARIO=8000`) nunca se supera, aunque haya varios procesos.
Ajustar la frecuencia con lo que muestre `php bin/estado_sistema.php` desde la terminal del servidor (cuota usada y cola).

## 5. Servidor MCP (Node)

1. Subir `mcp/` a `/home/USUARIO/licitapp-mcp`, **sin** `node_modules` ni `.env`. Incluir `dist/`, o compilar en el servidor.
2. En "Setup Node.js App": crear la app con Node 20 o 22, application root `licitapp-mcp`, URL `mcp.tudominio.cl`,
   startup file `dist/index.js`.
3. Variables de entorno de la app: `LICITAPP_API_URL=https://app.tudominio.cl/api/v1` y `LICITAPP_TIMEOUT_MS=15000`.
   `PORT` lo asigna Passenger.
4. Botón "Run NPM Install" y luego "Restart". Si no hay `dist/`, ejecutar `npm run build` en la terminal del entorno virtual.
5. Verificar:
   ```bash
   curl https://mcp.tudominio.cl/health
   curl -X POST https://mcp.tudominio.cl/mcp -H "Content-Type: application/json" \
     -H "Accept: application/json, text/event-stream" -H "Authorization: Bearer lk_…" \
     -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
   ```
   El servidor no usa SSE ni sesiones: cada POST responde JSON y termina, así que no depende de que el proxy mantenga conexiones abiertas.

## 6. Conectar clientes

Claude Code:
```bash
claude mcp add --transport http licitapp https://mcp.tudominio.cl/mcp --header "Authorization: Bearer lk_…"
```

Claude Desktop (`claude_desktop_config.json`), usando el puente `mcp-remote` para enviar el header:
```json
{
  "mcpServers": {
    "licitapp": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://mcp.tudominio.cl/mcp", "--header", "Authorization:${LICITAPP_AUTH}"],
      "env": { "LICITAPP_AUTH": "Bearer lk_…" }
    }
  }
}
```

claude.ai web/móvil y ChatGPT exigen OAuth: queda para una etapa posterior.

## 7. Operación

- Logs: `licitapp/storage/logs/licitapp-AAAA-MM-DD.log`. Nunca contienen el ticket (se redacta antes de registrar).
- Respaldo: incluir la base en el backup diario de cPanel y probar una restauración en una base aparte.
  Los ZIP de `storage/fuentes` se pueden volver a descargar, así que no necesitan respaldo.
- Revocar una key: `php bin/crear_cuenta.php --revocar-key=lk_xxxxxxxx` (prefijo de 11 caracteres).
- Si la cuota queda detenida (429 o ticket rechazado), el motivo se consulta con `php bin/estado_sistema.php` desde la terminal del servidor y se reanuda solo al día siguiente.
  Mientras tanto la API responde con los datos guardados y su antigüedad.

### No delatar la tecnología (sitio y app)

El código ya quita `X-Powered-By` (PHP y `.htaccess`), apaga la firma de Apache en las páginas de error y responde
los errores con textos propios. Falta lo que solo se configura en el servidor:

- **PHP**: cPanel → MultiPHP INI Editor → `expose_php = Off` en ambos dominios.
- **Apache**: la cabecera `Server` muestra versiones (Apache, OpenSSL, PHP). En un VPS con WHM: Service Configuration →
  Apache Configuration → Global Configuration → `ServerTokens = ProductOnly` y `ServerSignature = Off`. En hosting
  compartido, pedirlo al proveedor (muchos ya lo tienen así).
- Verificar: `curl -sI https://tudominio.cl/ | grep -iE "server|powered"` debe mostrar a lo más `Server: Apache` (o el
  nombre del proxy, como LiteSpeed o cloudflare) y nada de `X-Powered-By`.

## Actualización de permisos y estado de la API

Aplicar la migración `016_etapa_cuentas` antes de publicar el código de Cuentas objetivo como pipeline (tablero y lista por etapa de relación): sin la columna `etapa`, la página falla. La migración deja en "Primer contacto" las cuentas que ya registran una interacción hecha; el resto parte en "Identificada".

**Después de la migración 024:** correr una vez `php bin/limpiar_montos.php` (limpia los montos absurdos en UF, UTM, USD
y EUR, que la migración 022 no podía convertir, y los que superan el tope de su tipo de licitación) y que deja calculado
el resumen de proveedores de "Competidores → Todo Mercado Público". Tarda unos 2 minutos; `--simular` muestra cuántos
montos cambiaría sin tocarlos. El resumen se recalcula solo cada 12 horas con el cron de `calcular_mercado.php`.

**Orden con `021_permiso_mercado`: publicar primero el código y después aplicar la migración.** Una clave con un permiso que el código aún no conoce queda sin acceso (por diseño), así que aplicarla antes cortaría las conexiones con Claude hasta publicar. Después, compilar y reiniciar el MCP (`cd mcp && npm run build`) para las herramientas `panorama_mercado`, `donde_competir` y `precios_para_ganar`.

Aplicar la migración `005_permisos_api` antes de publicar el código que lee los permisos. Las claves existentes conservan sus consultas habituales. Compilar y reiniciar el MCP después de desplegar. `estado.php` ya no entrega diagnósticos globales; consultar [seguridad_api.md](seguridad_api.md) para el contrato y las reglas de nuevas operaciones.

## Plataforma (superadministrador)

Con `php bin/crear_cuenta.php --superadmin=correo` ese usuario ve el grupo **Plataforma** del menú:

- **Empresas**: todas las cuentas con su estado (activa, pendiente, suspendida), plan, equipo, uso y último acceso.
  Crear una empresa con su primer administrador, aprobar las que se registraron solas, suspender o reactivar. La
  ficha de cada empresa permite dar soporte sin entrar a su cuenta: contraseñas nuevas, accesos, roles y API keys.
- **Datos y actualización**: estado de los datos de Mercado Público y "Actualizar ahora".
- **Registro y ajustes**: abre o cierra el registro público (`registro.php`), exige o no aprobación, plan con que
  nacen las empresas registradas y correo que recibe el aviso de cada registro. Por defecto el registro está cerrado.

Una empresa pendiente o suspendida no entra al panel ni a la API y los crons la ignoran (todo filtra por
`estado = 'activa'`); sus datos se conservan. Nadie puede suspender su propia empresa.

## Entrada y condiciones de registro

La landing, el blog y los módulos administrativos de Contactos y Boletín se retiraron. No desplegar la antigua carpeta `sitio/` ni sus reglas de reescritura. El dominio principal debe redirigir a la aplicación; `public/index.php` resuelve login o panel según sesión. En instalaciones en subdirectorio, la raíz usa `index.php` para dirigir a `public/`, sin exponer configuración ni almacenamiento.

El registro continúa controlado por Registro y ajustes. Términos y privacidad se sirven dentro de la aplicación (`terminos.php`, `privacidad.php`); sus textos se conservaron. Los datos del responsable se configuran ahora en el `.env` de la app (`SITIO_RAZON_SOCIAL`, `SITIO_RUT`, `SITIO_DOMICILIO`, `SITIO_CORREO`).

Las tablas y servicios históricos de contactos y suscriptores se conservan, sin rutas web para captación o administración. Detalles y verificación local: [interfaz minimalista](interfaz_minimalista.md).
