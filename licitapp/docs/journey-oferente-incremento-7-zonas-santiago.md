# Journey del oferente — Incremento 7: zonas del Gran Santiago

Se puede buscar licitaciones por **zona** de Santiago ("zona oriente", "sector sur", "barrio alto", "oeste") en el
buscador del panel, en la API y por WhatsApp. Se monta sobre el filtro de comuna del incremento 6, sin duplicarlo:
una zona es un conjunto de comunas, siempre dentro de la Región Metropolitana.

Sin commits. La **migración 048 NO se aplicó** a la base real. Mientras no se aplique, el selector de zona no aparece
y la API responde `zona_invalida` con el aviso "falta aplicar la migración 048". El resto de la búsqueda no cambia.

## Las siete zonas: qué decidí y por qué

El texto del dueño dice **siete** zonas, pero lista **seis** bloques. Dos de ellos ya vienen dobles: "Oriente y
Nororiente" y "Poniente y Norponiente". Separar los dos daría ocho zonas; no separar ninguno, seis. La única lectura
que da siete es que **uno** de esos bloques cuenta como dos zonas.

**Decisión: separo Nororiente dentro de Oriente**, como **subzona**. Las siete zonas quedan así:

1. Centro
2. Norte
3. Oriente
4. Nororiente (parte de Oriente)
5. Suroriente
6. Sur
7. Poniente

Razones:
- "Sector nororiente" es una denominación de uso corriente en Santiago (comercio, inmobiliarias, prensa) para Las Condes,
  Vitacura y Lo Barnechea. "Norponiente" se usa mucho menos como zona propia.
- No invento ninguna zona: Nororiente la nombra el propio dueño.
- **Subzona, no partición.** Quien pide "zona oriente" casi siempre espera Las Condes. Por eso:
  - **Oriente** conserva las 6 comunas del bloque del dueño;
  - **Nororiente** es el subconjunto Las Condes, Vitacura y Lo Barnechea;
  - cada comuna tiene una sola zona *principal*, así que los totales por zona no se duplican.
- **Norponiente** queda como sinónimo de Poniente.

Si el dueño prefiere otra lectura, se cambia en la base sin tocar el programa. Por ejemplo, para crear Norponiente
como subzona de Poniente:

```sql
INSERT INTO zonas_geo (slug, nombre, contenida_en, orden) VALUES ('norponiente', 'Norponiente', 'poniente', 8);
INSERT INTO zonas_geo_comunas (zona, comuna) VALUES ('norponiente', 'Renca'), ('norponiente', 'Cerro Navia'), ('norponiente', 'Pudahuel');
UPDATE zonas_geo_alias SET zona = 'norponiente' WHERE alias IN ('norponiente', 'nor poniente', 'noroeste');
```

## Mapa final

Gran Santiago = las 32 comunas de la provincia de Santiago más Puente Alto y San Bernardo: **34 comunas**. Cada una
está en **una sola** zona principal. Lo verifica un test.

Las cifras de licitaciones son las de la base real (RM, 19-dic-2026), calculadas con el mismo mapa.

| Zona | Comunas | Licitaciones |
|---|---|---|
| **Centro** (1) | Santiago (incluye el valor "Santiago Centro" de ChileCompra) | 46.069 |
| **Norte** (5) | Conchalí, Huechuraba, Independencia, Quilicura, Recoleta | 8.324 |
| **Oriente** (6) | La Reina, Las Condes, Lo Barnechea, Ñuñoa, Providencia, Vitacura | 26.796 |
| · **Nororiente** (3, subzona de Oriente) | Las Condes, Lo Barnechea, Vitacura | 12.612 |
| **Suroriente** (4) | La Florida, Macul, Peñalolén, Puente Alto | 10.630 |
| **Sur** (10) | El Bosque, La Cisterna, La Granja, La Pintana, Lo Espejo, Pedro Aguirre Cerda, San Bernardo, San Joaquín, San Miguel, San Ramón | 16.501 |
| **Poniente** (8) | Cerrillos, Cerro Navia, Estación Central, Lo Prado, Maipú, Pudahuel, Quinta Normal, Renca | 14.656 |

**Zona Sur completada.** El dueño nombró San Bernardo, La Pintana y El Bosque y dijo "cerca de 9". Se agregaron las 7
comunas de la provincia de Santiago que no estaban en ninguna zona:
- La Cisterna, La Granja, Lo Espejo, Pedro Aguirre Cerda, San Joaquín, San Miguel y San Ramón;
- quedan 10.

La dudosa es **San Joaquín**, que limita con Macul y podría ir a Suroriente (así Sur quedaría en 9). La dejé en Sur
porque se la agrupa habitualmente con San Miguel. Moverla es un `UPDATE zonas_geo_comunas`.

### Resto de la Región Metropolitana (fuera del mapa de Santiago)

Zona aparte, `rm-resto`, "Resto de la RM (fuera del Gran Santiago)". **No es una de las siete** (`ambito = 'rm_resto'`).
Agrupa 18 comunas, con 15.450 licitaciones:

| Provincia | Comunas |
|---|---|
| Chacabuco | Colina, Lampa, Tiltil |
| Cordillera | Pirque, San José de Maipo |
| Maipo | Buin, Calera de Tango, Paine |
| Melipilla | Alhué, Curacaví, María Pinto, Melipilla, San Pedro |
| Talagante | El Monte, Isla de Maipo, Padre Hurtado, Peñaflor, Talagante |

Se pide con "resto de la RM", "zona rural" o "periferia". Padre Hurtado, Pirque y Colina (Chicureo) están en el borde de
la conurbación: el dueño puede pasarlas a una zona de Santiago si las considera parte del Gran Santiago.

### Comunas sin zona asignada (cruce contra la base real)

En la base, la RM tiene 151.561 licitaciones con 86 valores distintos de comuna:
- **las 52 comunas de la RM aparecen y todas tienen zona**: 34 en el Gran Santiago y 18 en el resto de la RM;
- quedan **sin zona 34 valores (859 licitaciones, 0,6 %)**, y **todos son comunas de otras regiones**. Son unidades
  centrales con dirección fuera de la RM que figuran en la RM (la particularidad documentada en el incremento 6):

  Talca (125), San Felipe (103), Iquique (94), Viña del Mar (72), Puerto Montt (60), Arica (58), Temuco (57),
  Valparaíso (47), Concepción (41), Aysén (39), Panguipulli (31), San Antonio (17), Castro (16), La Serena (16),
  Rancagua (15), Punta Arenas (14), Paillaco (12), Antofagasta (9), Concón (6), Valdivia (6), Los Andes (5),
  Puerto Varas (2), Ranquil (2), Copiapó (2), Bulnes (1), Limache (1), Corral (1), Osorno (1), Casablanca (1),
  La Ligua (1), Coinco (1), San Fabián (1), Chillán (1), Isla De Pascua (1).

  No se forzaron a ninguna zona.
- además hay **12.276 licitaciones de la RM sin comuna informada**. No entran en ninguna zona, igual que pasa con el
  filtro de comuna.

Cuadre: 122.976 del Gran Santiago + 15.450 del resto de la RM + 859 de comunas foráneas + 12.276 sin comuna = 151.561.

### Comunas del resto de Chile

Una zona exige siempre la **Región Metropolitana** (`l.region = 'Región Metropolitana de Santiago'`). Por eso no entran:
- "Santiago" del Biobío o de Magallanes, ni "Las Condes" de Valparaíso (unidades centrales);
- comunas de otras regiones que se parecen a una de Santiago, como "San Pedro de la Paz": el match es por nombre
  completo, no por parecido.

Los tests lo verifican.

## Dónde vive: dato, no código (migración 048)

`sql/048_zonas_santiago.sql` es aditiva: crea cuatro tablas nuevas con datos y no toca las existentes.

| Tabla | Qué guarda |
|---|---|
| `zonas_geo` | Una fila por zona: `slug`, `nombre`, `ambito` (gran_santiago / rm_resto), `region`, `contenida_en` (subzona), `orden` y `descripcion` |
| `zonas_geo_comunas` | Zona ↔ comuna, con el nombre canónico (oficial, con tildes) |
| `zonas_geo_variantes` | Variante normalizada → comuna canónica. Por ejemplo: `estacion central`, `santiago centro` → Santiago, `til til` / `tiltil` → Tiltil, `nunoa`, `pac` → Pedro Aguirre Cerda, `stgo` |
| `zonas_geo_alias` | Cómo se pide una zona: `barrio alto`, `este`, `oeste`, `sur oriente`, `norponiente`, `rural`… |

Corregir el mapa es un `INSERT`, `UPDATE` o `DELETE` en esas tablas. El programa lee el catálogo en cada petición, sin
caché persistente.

**Aplicar** (a mano, como la 047; no usar `bin/migrate.php` contra la base real):

```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root licitapp_mcp < sql/048_zonas_santiago.sql
```

**Rollback:**

```sql
DROP TABLE IF EXISTS zonas_geo_alias, zonas_geo_variantes, zonas_geo_comunas, zonas_geo;
DELETE FROM schema_migrations WHERE version = '048_zonas_santiago';
```

## Estandarización de nombres

- Todo se compara normalizado (`normalizarTexto`): minúsculas, sin tildes, ñ → n, signos → espacio y espacios simples.
  Así calzan "ESTACIÓN CENTRAL", "Estacion  Central", "estación central" y "Nor-oriente".
- En SQL, las variantes guardadas normalizadas se comparan con `licitaciones.comuna` bajo la colación
  `utf8mb4_unicode_ci`, que ignora mayúsculas y tildes y trata ñ = n (verificado en la base real). Una variante como
  "Til Til" frente a "Tiltil" se cubre con su fila en `zonas_geo_variantes`.
- La zona pedida se reconoce, en este orden:
  1. por slug (`rm-resto`);
  2. por alias exacto;
  3. por nombre;
  4. quitando palabras de relleno ("la zona … de Santiago", "sector", "región metropolitana").
- Una comuna sola no es una zona: "Santiago", "Melipilla" o un texto cualquiera no se interpretan como zona.
- De paso, el filtro de comuna del incremento 6 ahora colapsa espacios de más. Su semántica no cambia: sigue exacto, y
  "Santiago" ≠ "Santiago Centro" cuando se filtra por **comuna**. Por **zona**, ambos son Centro.

## Uso

### Zona combinada con comuna o región (coherencia)

`conciliarZona()` (`config/zonas_geo.php`) lo resuelve igual en el panel y en la API:

| Consulta | Resultado |
|---|---|
| Zona sola | Se fija la región Metropolitana |
| Zona + comuna de esa zona (Oriente + Las Condes) | Resultado = la comuna, sin aviso |
| Zona + comuna de otra zona (Oriente + Maipú) | Se busca en la zona y se avisa: "La comuna «Maipú» no es de la zona Oriente (es de la zona Poniente)" |
| Zona + otra región (Sur + Biobío) | Manda la región explícita, la zona se descarta y se avisa |
| Zona + "Metropolitana" / "RM" / "Santiago" | Compatibles |
| Zona desconocida | Error con la lista de zonas. Nunca se ignora en silencio ni se filtra por otra cosa |

### Buscador del panel (Buscar)

- Nuevo selector **"Zona de Santiago"**. Aparece con "Todo Chile" o con la Metropolitana y se oculta con otra región.
- Al elegir una zona:
  - se fija la región Metropolitana;
  - el selector de comuna se acota a las comunas de esa zona;
  - aparece el chip "Zona: Oriente".
- Quitar la región quita también zona y comuna. "Limpiar" quita todo.
- Si la URL trae una comuna fuera de la zona, se descarta y se muestra el aviso.
- La URL acepta sinónimos: `?zona=barrio alto` funciona.
- Conteos de las 4 pestañas, conteos diferidos por JavaScript y paginación salen del mismo `condicionesBusqueda()`, así
  que siempre coinciden con el listado.

### API

`GET /api/v1/licitaciones.php?zona=…`, combinable con `q`, `estado`, `comuna`, `region` y los demás filtros.

- La respuesta trae `data.zona` (slug, nombre y comunas que abarca) y, si algo se ajustó, `data.avisos`.
- Una zona puesta por error en `region` ("zona sur") o en `comuna` ("sector poniente") se toma como zona.
- Zona desconocida: **400 `zona_invalida`**, con `meta.zonas`.

```bash
curl -H "Authorization: Bearer <api key>" \
  "http://localhost/licitapp-app/api/v1/licitaciones.php?zona=sector%20oriente&q=aseo&estado=todas"
```

### Agente de WhatsApp

La herramienta `buscar_licitaciones` acepta `zona`, con una descripción que lista zonas y sinónimos. El agente pasa la
frase tal como la dijo la persona y la API la resuelve. La respuesta le devuelve las comunas de la zona y los avisos,
para que explique, por ejemplo, que Maipú no es de la zona oriente.

Ejemplos: *"licitaciones de aseo en la zona oriente"*, *"qué hay en el sector sur"*, *"licitaciones en el barrio alto"*.

Después de aplicar la 048, recargar el agente:

```bash
launchctl kickstart -k gui/$(id -u)/com.licitapp.agente-wa
```

## Rendimiento

En la base real, la consulta equivalente al filtro de una zona (región = RM y comuna IN (variantes)) responde en
≈0,07 s para el conteo de Oriente (26.796 filas) y en 0,02 s con abiertas. No hace falta un índice nuevo; la 047, cuando
se aplique, también ayuda.

## Archivos

| Archivo | Cambio |
|---|---|
| `sql/048_zonas_santiago.sql` | Tablas y datos. No aplicada |
| `config/zonas_geo.php` | Catálogo, normalización, reconocimiento de zona, conciliación y condición SQL |
| `config/licitaciones_repo.php` | Filtro `zona` en `condicionesBusqueda`; espacios colapsados en `comuna` |
| `config/busqueda_panel.php`, `public/panel/buscar.php` | Selector, validación, URL, chip y avisos |
| `public/api/v1/licitaciones.php` | Parámetro `zona`, campos mal usados, `data.zona` / `data.avisos`, error 400 |
| `agente-wa/src/herramientas.js` | `zona` en `buscar_licitaciones` |
| `tests/zonas_santiago.php` | Test nuevo (en `tests/run.php`) |
| `agente-wa/test/herramientas.test.mjs` | Test del parámetro y de la respuesta |

## Pendiente

- El servidor MCP (`../mcp`) no expone `zona` (tampoco `comuna`, pendiente del incremento 6).
- Compra Ágil sigue solo con región: su dirección de entrega es texto libre.
- Validación visual del selector en el navegador: requiere aplicar la 048 en la base real. Hoy queda cubierta por el
  test, que renderiza la página Buscar real.

## Tests

- `php tests/zonas_santiago.php`: **50 verificaciones OK**. Los datos se cargan con los propios INSERT de la 048.
  - **Mapa:** 7 zonas; 34 comunas, cada una en una sola zona principal; tamaños; subzona; 18 del resto de la RM;
    zona Sur completada.
  - **Lenguaje hablado:** 21 formas de pedir una zona.
  - **Variantes de comuna:** con y sin tildes, mayúsculas, espacios, Til Til / Tiltil, Santiago Centro.
  - **Fuera de Santiago:** comunas de otras regiones sin zona, y homónimas de otras regiones excluidas.
  - **Combinaciones:** zona con texto y conteos de las 4 pestañas; paginación 20 + 5; zona con comuna o región sin
    contradicciones.
  - **Panel real:** selector, sinónimo en la URL, total, comunas acotadas, página 2, conteos diferidos, aviso.
  - **API:** sinónimos, campos mal usados, aviso, 400, y el filtro de comuna del incremento 6 intacto.
- `node --test agente-wa/test/herramientas.test.mjs`: 19 OK, incluido el nuevo.
- Suite completa `php tests/run.php`: todo OK, incluidos `filtro_ubicacion.php` y `zonas_santiago.php`, salvo las 2 fallas preexistentes conocidas: `compra_agil.php` (3 de 111) y `alertas.php` (3 de 37).
- Agente recargado con `launchctl kickstart -k` (servicios intactos).
