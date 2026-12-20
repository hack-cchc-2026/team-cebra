# Journey del oferente — Incremento 6: filtro por ubicación en la búsqueda

Cambio aditivo en la búsqueda de licitaciones (Panel → Buscar), la API y el agente. Sin commits. La migración
**047 (solo índices) NO se aplicó** a la base real. El filtro funciona sin ella, solo más lento.

## Qué datos de ubicación existen realmente (base real, 19-dic-2026)

| Dato | Dónde | Cobertura | Decisión |
|---|---|---|---|
| Región | `licitaciones.region` | 495.584 de 495.587 (≈100 %); abiertas 1.705 de 1.708 | Ya existía como filtro. Se mantiene |
| Comuna | `licitaciones.comuna` | 462.736 de 495.587 (**93,4 %**); abiertas 1.552 de 1.708 (**90,9 %**). 346 comunas distintas | **Nuevo filtro**, dependiente de la región |
| Provincia | — | No existe en ninguna tabla | No se ofrece |
| Dirección | Solo en `compras_agiles.direccion_entrega` (31.074 de 31.785) | No existe para licitaciones | No se ofrece en esta búsqueda |

**Particularidad del dato.** ChileCompra informa la comuna de la *unidad compradora*, no la del lugar de ejecución.
Por eso un nombre como "Santiago" aparece en registros de las 16 regiones: son unidades centrales que licitan para
regiones. Ejemplo: en Magallanes hay 40 licitaciones con comuna "Santiago". De ahí salen tres decisiones:
- la comuna se filtra **siempre junto a su región**;
- la comparación es **exacta**, para que "Santiago" no traiga "Santiago Centro" (16.732 registros aparte);
- las opciones de comuna son las que **realmente aparecen** en esa región, incluidas esas pocas comunas
  "foráneas", porque así están los datos.

Al filtrar por comuna quedan fuera las licitaciones de la región sin comuna informada (≈7–9 %). Está documentado aquí
y el conteo lo refleja.

## Qué se hizo

- **Repositorio** (`config/licitaciones_repo.php`, `condicionesBusqueda`): nuevo filtro `comuna` con `l.comuna = ?`.
  La colación `utf8mb4_unicode_ci` ignora mayúsculas y tildes, así que "concepcion" = "Concepción". Lo comparten la
  página, el conteo por pestañas (`contarPorEstado`), los conteos diferidos por JavaScript, la paginación y la API, así
  que **los números siempre coinciden con el listado**.
- **Panel** (`config/busqueda_panel.php`, `public/panel/buscar.php`):
  - El selector **Comuna** aparece solo al elegir una **Región**, justo a su lado. Mismo componente `campoFiltro`, con
    autoenvío como los demás filtros. Muestra "Todas las comunas" y las de esa región en orden alfabético.
  - `comunasDisponibles(region, cuenta)` lista las comunas de las licitaciones **visibles para la cuenta**: públicas más
    privadas propias o invitadas. La comuna de una privada ajena no se filtra ni en las opciones.
  - `ubicacionValida()`:
    - sin región, la comuna se ignora;
    - una comuna que no es de la región elegida se descarta, sin dejar la búsqueda en cero (p. ej. quedó de la región
      anterior al cambiarla);
    - se normaliza al valor guardado.
  - La URL lleva `comuna=`. Quitar la región (chip o "Limpiar") también quita la comuna. El chip "Comuna: X" se quita
    por separado.
  - Cada resultado muestra "Comuna, Región" cuando hay comuna.
- **API** `GET /api/v1/licitaciones.php?comuna=` (exacta, sin tildes), combinable con `region`, `q` y `estado`. Mismo
  permiso y misma visibilidad por cuenta que antes. No hay ruta nueva.
- **Agente de WhatsApp:** la herramienta `buscar_licitaciones` acepta `comuna`. La descripción indica usarla junto a la
  región.

**Pendiente** (no era barato o no correspondía):
- el servidor MCP (`../mcp`, TypeScript) no expone `comuna` todavía;
- la búsqueda de Compra Ágil sigue solo con región. Su dirección de entrega es texto libre y requeriría normalizarla;
- un filtro de **varias** comunas a la vez.

## Migración 047 (no aplicada)

`sql/047_indice_ubicacion.sql` es **solo índices**:
- `idx_origen_region_comuna (origen, region, comuna)`;
- `idx_comuna_region (comuna, region)`.

La medí sobre una copia desechable con solo esas columnas, tomada de la base real y borrada después:

| Consulta | Sin 047 | Con 047 |
|---|---|---|
| Lista de regiones del buscador (ya existía, corre en cada carga de Buscar) | 5,5–19 s | 0,4 s |
| Comunas de la Metropolitana (públicas ∪ privadas visibles) | ≈3 s | 0,23 s |
| Conteo región + comuna (Providencia) | 0,6 s | 0,1 s |

Para aprovechar el índice, las comunas se consultan como *públicas UNION privadas visibles*, porque el `OR` de la
visibilidad lo impedía.

Hoy la página Buscar ya tarda varios segundos sin filtros, por los conteos del histórico y la lista de regiones. El
filtro de comuna agrega alrededor de un segundo o menos, y la 047 recorta la parte de las regiones.

Aplicar a mano. Las 040–044 no están en `schema_migrations`, así que no hay que usar `bin/migrate.php` contra la base real:

```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root licitapp_mcp < sql/047_indice_ubicacion.sql
```

Rollback:

```sql
ALTER TABLE licitaciones DROP INDEX idx_origen_region_comuna, DROP INDEX idx_comuna_region;
DELETE FROM schema_migrations WHERE version = '047_indice_ubicacion';
```

Crear los índices en ~495 mil filas toma del orden de un minuto. InnoDB lo hace en línea, sin bloquear lecturas.

## Cómo probarlo

**Navegador:** http://localhost/licitapp-app/panel/buscar.php
1. Elegir **Región: Biobío**. Aparece **Comuna** al lado.
2. Elegir **Concepción**. Cambian el total, las pestañas (Abiertas / Todas / Adjudicadas / Cerradas) y la paginación,
   y aparece el chip "Comuna: Concepción". Cada resultado dice "Concepción, Biobío".
3. Escribir un texto (p. ej. "aseo"): se combina con la ubicación, y los conteos del histórico llegan después con el
   mismo filtro.
4. Cambiar la región a Metropolitana: la comuna anterior se descarta sola y se listan las comunas de la RM.
5. Quitar el chip de región: desaparecen la región y la comuna.

Contra la base real, Biobío + Concepción da 7 abiertas y 57 comunas en el selector (sin avisos de PHP).

**WhatsApp:** *"busca licitaciones de aseo en Concepción, región del Biobío"*. El agente llama a
`buscar_licitaciones` con `region` y `comuna`.

**API:**

```bash
curl -H "Authorization: Bearer <api key>" \
  "http://localhost/licitapp-app/api/v1/licitaciones.php?region=biobio&comuna=concepcion&q=aseo&estado=todas"
```

**Tests:** `php tests/filtro_ubicacion.php`, 33 verificaciones con datos sembrados en la base de tests:
- comuna exacta y sin tildes;
- desambiguación por región;
- exclusión de las filas sin comuna;
- texto + región + comuna con los conteos de las 4 pestañas;
- listado que coincide con el conteo;
- paginación 20 + 5 sin repetir ni perder filas;
- dependencia de la región y descarte al cambiarla;
- opciones aisladas por empresa (privadas);
- página real del panel: selector, total, "Página 1 de 2", página 2, conteos diferidos;
- API.

La suite completa (`php tests/run.php`) queda OK salvo las 2 fallas preexistentes conocidas: `compra_agil.php` (3 de 111)
y `alertas.php` (3 de 37).
