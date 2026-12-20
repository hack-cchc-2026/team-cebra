# Autorización de la API y del MCP

La empresa se obtiene exclusivamente de la clave Bearer validada. Los parámetros `account_id`, `cuenta`, `rol` o `permisos` de una petición no cambian esa identidad ni sus permisos. Las licitaciones oficiales forman un catálogo público compartido; perfiles, oportunidades y decisiones se consultan con la empresa autenticada.

## Permisos por conexión

La migración `005_permisos_api` conserva para las claves existentes los cuatro permisos de consulta del MVP. Las nuevas claves creadas desde Integración con Claude permiten seleccionar un subconjunto. El único permiso de escritura es `cuentas:escribir` y no existe permiso de administración.

| Permiso | Operaciones |
| --- | --- |
| `licitaciones:leer` | Buscar y obtener fichas públicas |
| `oportunidades:leer` | Perfil y oportunidades de la empresa, con sus decisiones |
| `analisis:leer` | Analizar afinidad contra el perfil de la empresa; ver el perfil con sus señales de calibración (`perfil.php`) y simular cambios sin guardarlos (`simular_perfil.php`) |
| `estado:leer` | Fechas del índice público y cantidad de oportunidades de la empresa |
| `mercado:leer` | Panorama, competencia y precios del rubro de la empresa (`panorama.php`, `competencia.php`, `precios.php`) |
| `cuentas:leer` | Seguimiento, carpetas de oferta, tareas y cuentas objetivo con su expediente (`seguimiento.php`, `oferta.php`, `tareas.php`, `agenda.php`, `cuentas.php`, `cuenta.php`). Nunca el contenido de los documentos subidos, solo su nombre |
| `cuentas:escribir` | Completar la carpeta de oferta, cambiar sus ítems, mover el estado en Seguimiento, crear y cerrar tareas y registrar notas (`completar_oferta.php`, `item_oferta.php`, `estado_licitacion.php`, `tarea.php`, `registrar_nota.php`, todos POST) |

## Escrituras del agente

- **Solo con key personal.** `cuentas:escribir` exige una key con `usuario_id` (`emitirApiKey` lo rechaza en una key de la empresa y la API responde 403 `key_sin_usuario`). Cada persona crea la suya en Integración con Claude; el administrador revoca cualquiera y cada persona, las suyas. La key deja de funcionar si la persona queda inactiva.
- **Autor y bitácora.** Todo se aplica a nombre de la persona dueña de la key, con `origen = claude` y el id de la key, en `actividad` (antes y después de cada campo). Desde la carpeta de oferta o el expediente se deshace.
- **Confirmación de estados finales.** Postulada, ganada y perdida exigen `confirmado: true` en el cuerpo; sin él, 409 `confirmacion_requerida`. Las instrucciones del MCP piden enviarlo solo tras el sí explícito de la persona.
- **Probidad.** Un contacto (reunión, llamada, correo) ocurrido durante la ventana de silencio del organismo se rechaza con 409 `ventana_silencio`.
- **Idempotencia.** Crear tareas y notas acepta `Idempotency-Key` (separada por key); el MCP la deriva del contenido y del día, para que repetir la llamada no duplique.
- **Registro de llamadas.** Cada petición autenticada queda en `api_registro` (endpoint, método, estado, duración; 90 días) y se muestra en "Actividad de Claude".
- **Fuera de alcance del agente**: perfil de empresa, alertas, usuarios, keys y los documentos (solo los sube el equipo en el panel).

La migración `021_permiso_mercado` concede `mercado:leer` a las claves que ya tenían `analisis:leer`: son datos de la misma empresa y solo de lectura. Las claves nuevas lo traen marcado por defecto.

Una lista vacía, malformada o con permisos desconocidos no concede acceso. Una clave revocada o de empresa suspendida tampoco. Las inserciones que omitan la columna de permisos quedan con `[]`.

## Añadir una operación

1. El endpoint debe cargar `config/api.php` antes de leer datos o realizar acciones. Ese arranque protege automáticamente toda la petición.
2. Declarar la ruta, el método y el permiso exigido en `RUTAS_API` de `config/api_permisos.php`. Las rutas desconocidas y los métodos no declarados se rechazan.
3. Usar la empresa de `$cuenta`, resuelta por el servidor. Para recursos privados identificados por ID, consultar por ID **y** empresa; si se recibe un registro ya cargado, comprobar su empresa mediante `requerirCuentaApi` antes de exponerlo o modificarlo.
4. Un permiso nuevo debe registrarse y concederse de forma explícita. No agregar escrituras a los permisos de lectura existentes. Una escritura nueva va en `PERMISOS_API_ESCRITURA`, usa `autorApi($cuenta)` y deja su rastro en `actividad`.
5. Agregar pruebas con empresas distintas sobre el mismo recurso, permisos insuficientes, claves revocadas y empresa suspendida. La batería comprueba que todas las rutas tengan política y carguen el arranque común.

Los administradores de una empresa no son administradores del servicio. Un rol enviado desde Claude o una anotación MCP no es autorización.

## Estado público y diagnóstico interno

`api/v1/estado.php` publica únicamente `indice`, `oportunidades_cuenta` y, si se solicita un código, `licitacion`. No publica tickets, cuotas, configuración, logs, errores ni estado de trabajos de otras cuentas. Esto cambia el contrato anterior: consumidores que leían `api_oficial`, `descargas_masivas`, `cola_detalles` o `licitacion.en_cola` deben dejar de usarlos.

El operador del servidor conserva el diagnóstico desde terminal:

```sh
php licitapp/bin/estado_sistema.php
```

El script está fuera de `public/` y rechaza ejecución web. No debe exponerse mediante un endpoint autenticado solo con el rol de administrador de una empresa.

`estado_actualizacion` filtra tanto el texto como `structuredContent` para no reenviar diagnósticos de versiones anteriores de la API durante un despliegue.

## Despliegue y validación

1. Respaldar la instalación. Aplicar `php licitapp/bin/migrate.php` con la migración nueva disponible.
2. Desplegar los archivos PHP y actualizar el MCP compilado con `npm run build` dentro de `mcp/`.
3. Si el proceso MCP está en ejecución, reiniciarlo para cargar el código nuevo.
4. Ejecutar las pruebas PHP sobre una base exclusiva terminada en `_test`, y `npm test` / `npm run typecheck` en `mcp/`.

Este refuerzo cubre autorización, escrituras del agente con autor y reducción de exposición de diagnósticos. La caducidad de claves, OAuth y una auditoría completa de infraestructura son trabajos separados.
