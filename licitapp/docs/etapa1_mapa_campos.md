# Etapa 1 — Mapa de campos

Cómo llega cada dato desde las dos fuentes oficiales a la tabla `licitaciones` / `licitacion_items`.
Verificado con `lic_2026-8.csv` y `lic_2026-9.csv` (descargas masivas) y con el diccionario de datos oficial
de la API v1. Los campos de la API se confirmarán con la muestra real cuando exista el ticket (`bin/validar_fuentes.php`).

## Qué aporta cada fuente

| | Descarga masiva (ZIP mensual) | API v1 (`licitaciones.json`) |
|---|---|---|
| Acceso | Público, sin ticket ni cuota | Ticket personal, tope interno de 8.000 llamadas/día (máximo oficial 10.000) |
| Licitaciones abiertas | **No las trae**: solo procesos con ofertas ya abiertas | `estado=activas` (1 llamada) + `codigo=` (1 por licitación) |
| Actualización | ZIP regenerado a diario; los meses anteriores también se actualizan | En línea (el cron consulta de noche, de 22:00 a 07:00) |
| Hora de cierre | Solo el día | Fecha y hora |
| Sector del organismo, criterios de evaluación | Sí | No |
| Ofertas y proveedores | Sí (una fila por línea × oferta) | No (solo la adjudicación) |
| Uso en licitapp | Histórico, cierre o adjudicación de lo ya indexado, competencia (más adelante) | **Oportunidades abiertas** |

## Licitación

| Tabla `licitaciones` | CSV (columna) | API (ruta en `Listado[0]`) | Notas |
|---|---|---|---|
| codigo_externo | CodigoExterno | CodigoExterno | Clave única |
| nombre | Nombre | Nombre | |
| descripcion | Descripcion | Descripcion | Los saltos de línea se reemplazan por espacios |
| criterios_evaluacion | CriteriosEvaluacion | — | Lista separada por ";" (el CSV la trae vacía en el 9–14 % de los casos) |
| codigo_estado / estado | CodigoEstado / Estado | CodigoEstado / Estado | API: 5 publicada, 6 cerrada, 7 desierta, 8 adjudicada, 18 revocada, 19 suspendida. **El ZIP usa más códigos**: adjudicada 8, 9 o 10; cerrada 6 y 11–14; revocada 15; suspendida 16 (constantes `ESTADOS_*` en `licitaciones_repo.php`) |
| tipo | Tipo | Tipo | L1, LE, LP, LR, E2, CO, B2, I2, O1… |
| organismo_codigo / organismo_nombre | CodigoOrganismo / NombreOrganismo | Comprador.CodigoOrganismo / NombreOrganismo | |
| sector | sector | — | La API no lo trae: se conserva el valor del ZIP si existe |
| unidad_nombre | NombreUnidad | Comprador.NombreUnidad | |
| region / comuna | RegionUnidad / ComunaUnidad | Comprador.RegionUnidad / ComunaUnidad | El CSV trae un espacio al final |
| moneda | CodigoMoneda | Moneda | CLP, CLF (UF), UTM, USD, EUR |
| monto_estimado | MontoEstimado | MontoEstimado | Decimales con coma en el CSV; 0 se guarda como vacío |
| visibilidad_monto | VisibilidadMonto | VisibilidadMonto | 1 = monto publicado |
| fecha_publicacion | FechaPublicacion | Fechas.FechaPublicacion | |
| fecha_cierre | FechaCierre | Fechas.FechaCierre | Desde el ZIP queda sin hora y no reemplaza la hora exacta de la API |
| fecha_adjudicacion | FechaAdjudicacion | Fechas.FechaAdjudicacion | "1900-01-01" significa vacío |
| numero_oferentes | NumeroOferentes | Adjudicacion.NumeroOferentes | |
| link | Link | (se arma con el código) | |
| monto_adjudicado | Monto Estimado Adjudicado | — | Total adjudicado de la licitación, en su moneda |
| monto_adjudicado_clp | (suma de MontoLineaAdjudica de las ofertas ganadoras) | — | En pesos aproximados; solo si está adjudicada |
| duracion_meses | TiempoDuracionContrato + UnidadTiempoDuracionContrato | — | Unidad 4 = meses, 2 = días, 3 = semanas; 1 y 0 casi siempre sin dato. Viene en el 40–48 % |
| reclamos_organismo | CantidadReclamos | — | Total de reclamos que acumula el organismo en ChileCompra |

**Ofertas (tabla `ofertas`, solo ZIP).** Cada fila del CSV es una línea ofertada por un proveedor: se agregan por
licitación y proveedor (`RutProveedor` normalizado). `NombreProveedor` es el nombre de la sucursal ("Promoline - Casa
Matriz", "Santiago"); el nombre estable es `RazonSocialProveedor`. Monto ofertado: `Valor Total Ofertado`; ganado:
`MontoLineaAdjudica` cuando `Oferta seleccionada` = "Seleccionada" **y** la licitación está adjudicada (el ZIP marca
algunas como seleccionadas antes de adjudicar). `Moneda de la Oferta`: "Peso Chileno", "Dolar", "Unidad de Fomento".
Algunos proveedores tipean montos imposibles (sobre 10¹³): se descartan.

## Líneas (`licitacion_items`)

| Tabla | CSV | API (`Items.Listado[]`) | Notas |
|---|---|---|---|
| correlativo | Correlativo | Correlativo | Clave con licitacion_id. En el CSV se repite por cada oferta |
| codigo_producto_onu | CodigoProductoONU | CodigoProducto | UNSPSC; lo usa la afinidad (prefijos del perfil) |
| rubro1-3 | Rubro1, Rubro2, Rubro3 | Categoria ("R1 / R2 / R3") | |
| nombre_producto | Nombre producto genérico* | NombreProducto | *El encabezado viene mal codificado ("genrico") y se reconoce por su prefijo |
| descripcion | Descripcion linea Adquisicion | Descripcion | |
| unidad / cantidad | UnidadMedida / Cantidad | UnidadMedida / Cantidad | |

## Formato del CSV

- Codificación Windows-1252. Se detecta con una muestra y, además, se revisa campo por campo.
- Separador `;`; los textos van entre comillas y pueden traer saltos de línea.
- Valores vacíos: `NA`, `""`, `" "`, fecha `1900-01-01`.
- Las filas de una misma licitación vienen juntas: la ingesta guarda la licitación cuando cambia el código.
- Tamaños medidos: agosto 2026, 17 MB comprimido, 145.086 filas, 8.142 licitaciones; septiembre 2026, 8,9 MB, 77.821 filas, 4.501 licitaciones.

## Reglas de fusión entre fuentes

1. Un valor vacío nunca borra uno existente.
2. Si el dato entrante es más antiguo que el guardado (`source_updated_at`), solo completa campos vacíos. Al ZIP se le asigna como fecha su Last-Modified menos 24 h, porque el portal declara un día de desfase.
3. Una fecha sin hora (ZIP) no reemplaza la misma fecha con hora exacta (API).
4. Un cambio en estado, cierre, monto, moneda, tipo, nombre, descripción o criterios sube la versión, queda en `licitacion_versiones` y obliga a recalcular las oportunidades asociadas.
