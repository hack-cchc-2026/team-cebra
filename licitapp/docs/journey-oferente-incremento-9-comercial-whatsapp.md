# Journey del oferente — incremento 9: flujo comercial por WhatsApp (voz y texto)

Fecha: 20-12-2026. Estado: **activo** en la instancia real (XAMPP + agente `com.licitapp.agente-wa`, motor deepseek, envío live).

## Qué hace

1. **«Vamos por esta» → Interesado.** Si un administrador de una cuenta ofertante dice que va por una licitación
   (texto o nota de voz), el agente la registra o recupera como **Interesado** en Seguimiento (el panel la muestra igual).
   No cambia nada por una consulta («¿y si vamos…?»), una negación ni una hipótesis. Tampoco duplica, no retrocede
   estados avanzados (Preparando, Postulada…) y no actúa sobre licitaciones cerradas. Si no queda claro a cuál se refiere
   («esta» con tres en la lista), pide solo esa aclaración.
2. **Oferta en el mismo turno:** «¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para
   revisarlo? Al enviártelo, la licitación pasará a «Preparar oferta».»
   - Con un **«sí»** a esa oferta (en esa conversación, de esa persona y cuenta, mientras siga vigente), el agente reutiliza
     el borrador vigente sin pisar ediciones, o lo genera con la funcionalidad del incremento 8 (sin precios inventados).
   - Luego crea un **enlace en vivo HTTPS** de solo lectura, que caduca en 7 días y se puede revocar desde el panel, con la URL
     pública vigente del túnel. Se lo envía al chat del solicitante.
   - **Solo cuando el puente confirma el envío** (`message_id`), la licitación pasa a **Preparar oferta**; queda en la
     bitácora y se le comunica.
   - Con un **«no»** sigue en Interesado y no se vuelve a ofrecer en 24 h.
   - Si el envío **falla**, no anuncia éxito y conserva el estado. Con «reintentar» reusa el mismo borrador, el mismo enlace
     y el mismo `client_message_id`, así que no hay duplicados.
3. **Seguimiento comercial activo** («¿cómo vamos?», «seguimiento»):
   - Prioriza las licitaciones abiertas en Interesado o Preparar oferta según cierre, ajuste al perfil, bases analizadas,
     excluyentes pendientes, tareas atrasadas, responsable, borrador, monto y riesgos.
   - Explica el porqué de cada prioridad y registra la próxima acción (`seguimiento_comercial`). Si quien lo pide es
     administrador, deja **una tarea de seguimiento por licitación** en Tareas del panel.
   - Esas tareas se mantienen solas: si hubo avance se cierran y nace la siguiente, se adelantan si el cierre se acerca y se
     cancelan si la licitación cerró o se presentó. Una tarea que la persona cerró no se reabre.
   - **Avisos proactivos:** máximo un resumen al día, solo con novedades (paso nuevo, cierre en ≤48/24 h, tarea atrasada),
     dentro del horario de cada persona (por defecto de 9 a 19 h).
   - La primera ronda toma solo la línea base, así que no hay avisos retroactivos. Cada persona recibe solo sus
     licitaciones o las que no tienen responsable. Se puede pausar o cambiar el horario hablándole al agente.
4. **Responsable:**
   - «asígnasela a Ana» asigna o reasigna a un miembro activo de **esa** cuenta y se refleja en el panel (decisión y
     bitácora). Si hay homónimos pide aclarar; nunca adivina ni ve personas de otras cuentas.
   - Si solo asigna, ofrece en una pregunta avisarle y compartirle el enlace («sí», «solo avísale» o «no»).
   - «asígnasela a Ana, avísale y mándale el borrador» lo hace todo en una instrucción. Ana recibe su **propio** enlace,
     revocable por separado.
   - Solo se contacta al tercero si quien pide lo dijo explícitamente, y solo si el tercero tiene número, agente activo y
     consentimiento de WhatsApp vigente.
   - Si aún no hay borrador, avisa igual y deja el enlace pendiente (no genera un borrador por su cuenta). Si el aviso
     falla, la asignación se conserva y se puede reintentar.
   - **Nunca** se presenta, aprueba ni envía nada al mandante.

## Guardarraíles en código (no solo en el prompt)

- El «sí», «no», «solo avísale» y «reintentar» los interpreta `agente-wa/src/comercialWa.js` **antes** del LLM, y solo
  valen contra la acción pendiente guardada en la base (`agente_wa_acciones`: cuenta, número, persona, licitación,
  caducidad de 2 h).
  - Si la conversación sigue con otro tema, la oferta caduca.
  - Las herramientas no tienen parámetro `confirmado`, así que un «confirmado» inventado por el modelo no hace nada.
- `registrar_interes` verifica contra el **texto real del usuario** que sea una decisión, sin negación ni hipótesis.
  También verifica que el código coincida con lo escrito, con el ordinal sobre la última lista mostrada o con el foco único.
- `asignar_responsable` solo avisa o comparte si el texto del usuario lo pide, aunque el modelo marque `avisar`/`compartir`.
  Sin un verbo de asignar, solo comparte con quien **ya** es responsable.
- Si en el turno no corrió ninguna acción comercial y el modelo afirma que envió, avisó o pasó algo a Preparar oferta, esa
  respuesta se reemplaza por una aclaración.
- En `SEND_MODE=dry` nada cuenta como enviado ni cambia de estado.
- Licitapp valida en cada paso:
  - el número de la cuenta (aislamiento);
  - cuenta ofertante;
  - consentimiento de WhatsApp vigente;
  - rol administrador para escribir;
  - visibilidad de las licitaciones privadas;
  - licitación abierta;
  - URL pública **HTTPS** que responde (si no, no crea ni envía nada).
- El token del enlace se guarda **cifrado** (APP_ENCRYPTION_KEY) solo para poder reenviar el mismo enlace en un reintento.

## Archivos

- `sql/050_comercial_whatsapp.sql`: migración aditiva con 4 tablas nuevas (rollback documentado en la cabecera).
- `config/comercial_wa.php`: lógica de negocio.
- `public/api/v1/agente_wa_comercial.php`: servicio con token `AGENTE_WA_TOKEN`.
- `config/vistas_cuentas.php`: textos de bitácora para enlace enviado por WhatsApp, responsable asignado y aviso al
  responsable.
- `agente-wa/src/comercialWa.js`: respuesta determinista a lo pendiente, herramientas `registrar_interes`,
  `asignar_responsable`, `seguimiento_comercial` y `preferencias_seguimiento`, memoria de la última lista y ciclo proactivo.
- `agente-wa/src/index.js`, `agente.js` y `herramientas.js`: integración, prompt y gancho de pruebas.
- Pruebas:
  - `tests/comercial_wa.php` (98 verificaciones);
  - `tests/_seed_comercial_e2e.php`;
  - `agente-wa/test/comercial_e2e.test.mjs` (10 escenarios de extremo a extremo);
  - `agente-wa/test/comercialWa.test.mjs`.

## Pruebas

- **PHP** `tests/comercial_wa.php`: 98/98 en la base de tests.
  - `tests/run.php` completo: sin fallas nuevas.
  - Siguen las fallas previas de `compra_agil` y `alertas` (Google Chat), ajenas a este cambio.
  - `permisos_api`: 456/456, con la ruta nueva registrada como servicio del agente.
- **Node** `npm test`: 100/100 (las 85 anteriores más las nuevas).
- **Extremo a extremo** (`agente-wa/test/comercial_e2e.test.mjs`):
  - Montaje: webhook firmado → agente → PHP real (`php -S` sobre `licitapp_mcp_test`) → puente qr-worker **simulado**
    (falla a pedido y desduplica por `client_message_id`) y ElevenLabs simulado para las notas de voz.
  - El LLM se reemplaza por un guion que llama las mismas herramientas, incluso mal a propósito: con `confirmado: true`
    en una hipótesis, y marcando siempre avisar y compartir.
  - Cubre: confirmaciones, ambigüedad, negación, licitación cerrada, permisos (miembro), fallo y reintento sin
    duplicados, asignación con y sin aviso o enlace, homónimos, otra cuenta, voz, seguimiento, avisos proactivos y una
    respuesta mentirosa del modelo.
  - No hubo ningún envío real.

### Conversación de la prueba de extremo a extremo (textual)

```
Julián: ¿y si vamos por la segunda?
Agente:   (no registra nada: es una hipótesis)
Julián: quiero postular a la segunda
Agente:   Listo: registré «Mantención de luminarias Tomé» (2002-2-LP26) como «Interesado» en tu seguimiento (ya se ve en el panel). ¿Quieres que prepare el borrador comercial y de costos y te envíe el enlace para revisarlo? Al enviártelo, la licitación pasará a «Preparar oferta».
Julián: sí
Agente:   📄 Borrador de propuesta comercial y costos de «Mantención de luminarias Tomé» (2002-2-LP26) — versión 1 (BORRADOR sin aprobar):
          https://<túnel>/propuesta.php?t=…
          Solo lectura, válido hasta 27-12-2026 00:32. Revisa cifras y argumentos: cada dato dice de dónde sale; lo que falta aparece como «Dato faltante». Nada se presenta ni se envía al mandante desde aquí.
Agente:   Te envié el enlace del borrador de «Mantención de luminarias Tomé» (2002-2-LP26). La licitación pasó a «Preparar oferta» (ya se ve así en el panel). El borrador está sin aprobar: revísalo y apruébalo en el panel cuando esté listo.

Julián: vamos por 2001-1-LE26   →  (registra + ofrece)
Julián: dale                    →  [el puente falla]
Agente:   No pude enviarte el enlace por WhatsApp (el envío falló). «Construcción de empalmes Penco» (2001-1-LE26) sigue en «Interesado» y el borrador quedó guardado. Responde «reintentar» para volver a intentarlo.
Julián: reintentar              →  mismo enlace y mismo client_message_id; ahora sí pasa a «Preparar oferta».

Julián: vamos por esta          →  (con 3 en la lista) pide cuál; no registra.
Julián: vamos por 2009-9-LE26   →  «Obra ya cerrada» (2009-9-LE26) ya cerró (…): no la registro ni preparo oferta.

Julián: asígnale la 2002-2-LP26 a Ana
Agente:   Hay 2 personas que coinciden con «Ana»: Ana Pérez, Ana Rojas. ¿A cuál se la asigno? Dime el nombre completo.
Julián: asígnale la 2002-2-LP26 a Ana Pérez
Agente:   Listo: Ana Pérez quedó como responsable de «Mantención de luminarias Tomé» (2002-2-LP26); ya se ve en el panel. ¿Quieres que le avise a Ana Pérez por WhatsApp y le comparta el enlace del borrador? (Responde «sí», «solo avísale» o «no».)
Julián: solo avísale
→ Ana:    👋 Hola Ana: Julián Contreras te asignó como responsable de «Mantención de luminarias Tomé» (2002-2-LP26), cierre …. Estado: «Preparando oferta». La ves en Licitapp → Seguimiento.
Agente:   Le avisé a Ana Pérez por WhatsApp.

Julián: asígnale la 2001-1-LE26 a Ana Pérez, avísale y mándale el borrador
→ Ana:    aviso + su propio enlace del borrador
Agente:   Listo: Ana Pérez quedó como responsable de «Construcción de empalmes Penco» (2001-1-LE26); ya se ve en el panel. Le avisé a Ana Pérez y le compartí su propio enlace del borrador (revocable desde el panel) por WhatsApp.

Julián (nota de voz): «quiero postular a la 2003-3-LR26»  →  registra + ofrece
Julián (nota de voz): «Sí, por favor.»                    →  envía el enlace y pasa a «Preparar oferta»

Julián: ¿cómo vamos con el seguimiento?
Agente:   Seguimiento comercial (3 en curso, por prioridad):
          1. «Mantención de luminarias Tomé» (2002-2-LP26) — Preparando oferta, a cargo de Ana Pérez.
             Próximo paso: Analizar las bases (requisitos, criterios y fechas) (para el 20-12-2026).
             Por qué: cierra en 2 días (…); sin bases analizadas no se sabe qué piden.
          …
          Registré la próxima acción de cada una en Tareas del panel (3 tareas nuevas).
```

## Despliegue realizado

- **Respaldo previo:** `storage/backups-incremento9/` con el esquema completo, los datos de las tablas afectadas y el
  `.env`. Está fuera de git y con permisos 600.
- **050 aplicada** en `licitapp_mcp` con `mysql`. Como hizo el dueño con la 049, no se registró en `schema_migrations`:
  la 050 usa `CREATE TABLE IF NOT EXISTS` y no choca si después corre `migrate.php`.
- `.env`: `URL_PUBLICA_ARCHIVO=$HOME/.local/var/licitapp-url-publica.txt`. Los enlaces usan la URL vigente del
  túnel, que cambia al reiniciar.
- **Recarga:** solo el agente, con `launchctl kickstart -k gui/$UID/com.licitapp.agente-wa`.
- **Verificado después de recargar:**
  - agente `/health` ok (deepseek, live);
  - qr-worker 200, web8081 200, Apache 200;
  - túnel: `/propuesta.php` sin token da 404, como corresponde;
  - el servicio nuevo responde por la ruta de Apache con el token.
- Sin datos comerciales reales modificados, sin envíos de prueba reales y sin avisos retroactivos.

## Límites conocidos

- El borrador se genera con la funcionalidad del incremento 8. Si el borrador vigente se editó a mano como texto, no se
  reemplaza: el agente pide compartirlo o regenerarlo desde el panel.
- La memoria de la «última lista» (para «la segunda») vive en el proceso. Tras un reinicio se reconstruye del historial
  guardado.
- Si un enlace se creó y el túnel cambia de URL antes del reintento, el enlace anterior se revoca y se crea uno con la URL
  nueva. El `client_message_id` cambia, pero el anterior nunca llegó.
- El seguimiento prioriza con las señales disponibles. Si las bases no se analizaron, el primer paso sugerido es
  analizarlas.
- Los avisos proactivos corren cada `ALERTA_POLLER_MINUTOS` (5), en horario de Chile.

## Corrección 20-12-2026: enlaces con localhost

**Síntoma:** el enlace del borrador llegó como `http://localhost/...` y no abría desde el teléfono. Lo generó la
herramienta `enlace_propuesta_comercial` del incremento 8.

**Causa:** Apache corre como usuario `daemon` y no puede leer `$HOME/...` (el home es 750). Por eso
`URL_PUBLICA_ARCHIVO` fallaba en silencio y se usaba `APP_URL=http://localhost/...`.

**Arreglo:**
- El agente expone `GET /url-publica` (solo local). Relee en cada consulta el archivo donde el túnel escribe su URL, así
  que un cambio de túnel se refleja sin reiniciar.
- `urlPublicaBase()` la consulta en el momento del envío. Orden: URL_PUBLICA fija → servicio del agente → archivo →
  APP_URL → host del request.
- Solo acepta HTTPS con host público, nunca localhost ni IP privada.
- Sin URL pública no se crea el enlace: error claro, sin borrador ni enlace nuevos. En el flujo de WhatsApp la licitación
  queda en Interesado y se puede reintentar.
- Vale para todos los enlaces: el del solicitante, el del responsable y el de la herramienta del incremento 8.

**Red de seguridad:** `qrworker.enviarTexto` reemplaza cualquier URL interna (localhost, 127.x, redes privadas, .local)
antes de enviar.

**Enlaces ya enviados con localhost:** el token sigue siendo válido. Con «reintentar» o «el enlace no abre», el agente
toma el token del historial de esa conversación y reenvía el mismo enlace con la URL vigente, sin crear otro
(`reparar_enlace`).

**Pruebas:**
- PHP `comercial_wa` 115/115.
- Node 107/107, con 14 escenarios de extremo a extremo: URL del túnel cambiada en vivo, túnel caído o con URL interna,
  reintento, reparación del enlace localhost, modelo que escribe un enlace interno y verificación de que ningún mensaje
  saliente contiene localhost o 127.0.0.1.

## Corrección 20-12-2026: «asígnasela a Jairo» rechazada tras el «sí»

**Logs (cuenta 2, Benjamin, 01:43–01:44):**
- La transcripción del audio sí quedó registrada: «Quiero que esto se lo asignes a Jairo, eh, y mándale la propuesta».
- El modelo, en vez de llamar `asignar_responsable`, pidió «¿Confirmas?».
- Con el «Sí, por favor» llamó la herramienta, pero el guardarraíl solo miraba ese mensaje, no encontró la instrucción y
  rechazó la acción (dos veces).

**Arreglo:**
- **Instrucción confirmada en dos mensajes:** el guardarraíl lee la instrucción del mensaje actual y, si este es una
  confirmación a una propuesta del agente, también la del mensaje anterior del usuario (texto o transcripción de audio,
  hasta 30 minutos antes). Queda pendiente en el historial y un «sí» de la misma conversación la ejecuta. Un «sí» sin
  instrucción previa del usuario no ejecuta nada.
- **Prompt:** la herramienta se llama en el mismo turno, sin «¿confirmas?», y no se sugiere ir al panel.
- **Asignar y compartir:** asignar + mandar el borrador implica avisarle. «pásale la licitación a X» y «se lo pases a X»
  cuentan como asignar; «pásale el enlace a X» solo comparte.
- **Mensaje personalizado:** «dile que …» se transmite textual: «💬 Mensaje de <quien pide>: «…»».
- **Fallos:** se explica el motivo real (sin número registrado, agente desactivado o sin consentimiento) y se confirma que
  la asignación quedó hecha.

**Pruebas de extremo a extremo:** audio + «sí» por audio, texto + «Si» separado, mensaje personalizado, responsable sin
WhatsApp y «sí» sin instrucción.

**Dato real:** Jairo (usuario 13) hoy no tiene número de WhatsApp. Si se repite la petición, queda asignado y el agente
explica que no se le pudo avisar hasta que registre su número y acepte los avisos.
