# Contrato v0 entre la app de gestión y el conector

Prototipo. Cubre las fases 2 (conector y manifiesto) y 3 (stock y venta en local) del plan.

## Autenticación

- La app usa una **contraseña de aplicación** de WordPress (núcleo) de un usuario dedicado con rol `shop_manager` (`manage_woocommerce` sin `manage_options`), por HTTP Basic. No se recomienda usar una cuenta administradora.
- Para esa credencial, el conector limita el acceso REST a `/wp-json/gestion/v1/...` y a las rutas exactas de `/wp-json/wc/v3/...` listadas abajo; cualquier otra ruta, método o campo no autorizado responde **403** con código `gestion_ruta_no_permitida`.
- Las sesiones por cookie (navegador / wp-admin) y los usuarios con `manage_options` conservan su acceso habitual.
- Las credenciales nunca se versionan.

## Endpoints del conector (`/wp-json/gestion/v1`)

Todos exigen un usuario con la capacidad `manage_woocommerce`.

### `GET /manifest`

```json
{
  "version": 1,
  "tienda": { "nombre": "Tienda Demo", "moneda": "CLP" },
  "categorias": [
    {
      "id": 15,
      "nombre": "Accesorios",
      "padre": 0,
      "campos": [
        {
          "clave": "pa_idioma",
          "etiqueta": "Idioma",
          "tipo": "seleccion",
          "obligatorio": true,
          "opciones": [ { "id": 31, "nombre": "Español" } ]
        }
      ]
    }
  ]
}
```

- Solo aparecen las categorías habilitadas en la pantalla de ajustes del conector.
- `campos` son los atributos globales elegidos para esa categoría. Los campos base (nombre, precio, stock, fotos, descripción) existen siempre y no se listan.
- `tipo` en v0: `seleccion` (atributo global con sus términos). Otros tipos quedan para después.

### `POST /ventas`

Registra una venta en el local como pedido de WooCommerce.

```json
{
  "id_venta": "9b2f6c1e-3d4a-4c1b-9f7e-2a1b3c4d5e6f",
  "metodo_pago": "efectivo",
  "items": [ { "product_id": 123, "cantidad": 1 } ]
}
```

- `id_venta`: UUID generado por la app. Si ya existe un pedido con ese `id_venta`, no crea otro: responde **200** con ese pedido y `"duplicado": true`.
- `metodo_pago`: `efectivo` o `tarjeta`.
- Crea el pedido con `created_via = gestion`, guarda `id_venta` como meta del pedido y lo deja en estado `completed`, de modo que WooCommerce descuente el stock con su lógica nativa.
- Stock insuficiente o producto inexistente: **409** o **404**, sin crear pedido.
- Respuesta **201** (nuevo) o **200** (duplicado):

```json
{ "pedido_id": 456, "duplicado": false, "stock": [ { "product_id": 123, "stock": 4 } ] }
```

## Pedidos de la web

La app muestra y gestiona los pedidos hechos en la página. No guarda datos de compradores: los pide en cada pantalla. Se excluyen los pedidos con `created_via = gestion` (ventas en local).

### Etapas

| `etapa` | Estados de WooCommerce |
|---|---|
| `por_confirmar` | `on-hold` |
| `por_preparar` | `processing` |
| `por_retirar` | ninguno por defecto; los aporta la tienda (ver Extensión) |
| `entregados` | `completed`, más los estados de despacho que aporte la tienda |

`entregados` significa que el dueño ya no tiene nada pendiente. Un pedido despachado por courier entra aquí aunque su estado en WooCommerce siga siendo el de envío.

### `GET /pedidos?etapa=por_confirmar&pagina=1`

`etapa` es obligatoria (400 si no es válida). 20 por página, los más nuevos primero (en `por_confirmar` y `por_preparar`, los más antiguos primero, porque son trabajo pendiente).

```json
{
  "pagina": 1, "paginas": 3, "total": 52,
  "conteos": { "por_confirmar": 4, "por_preparar": 7, "por_retirar": 3 },
  "pedidos": [ { "...": "Pedido, ver abajo" } ]
}
```

### `GET /pedidos/{id}`

Objeto **Pedido**. 404 si no existe, si es una venta en local, un reembolso o un borrador de checkout.

```json
{
  "id": 1234,
  "numero": "1234",
  "fecha": "2026-12-21T15:04:05-03:00",
  "estado": "processing",
  "estado_etiqueta": "Procesando",
  "etapa": "por_preparar",
  "total": 25990,
  "moneda": "CLP",
  "pago": { "situacion": "transferencia_pagada", "metodo": "Transferencia bancaria" },
  "entrega": {
    "tipo": "envio",
    "etiqueta": "Starken — por pagar",
    "destino": "Calle 123, Curicó, Maule",
    "courier": "Starken",
    "seguimiento": { "numero": "ABC123", "url": "https://..." }
  },
  "cliente": { "nombre": "Ana Pérez", "email": "ana@example.com", "telefono": "+56911111111", "nota": "" },
  "items": [ { "nombre": "Producto", "cantidad": 2, "total": 12990, "imagen": "https://...", "detalles": [ { "etiqueta": "Acabado", "valor": "Holo" } ] } ],
  "boleta": { "corresponde": true, "obligatoria": true, "enviada_el": null, "archivo": null },
  "acciones": [ "seguimiento" ]
}
```

- `etapa` es `null` para estados sin etapa (por ejemplo, `cancelled`).
- `pago.situacion`: `transferencia_por_confirmar`, `transferencia_pagada`, `pasarela_pagado`, `pasarela_sin_pagar`. Los métodos por transferencia son `bacs` (filtro `gestion_conector_metodos_transferencia`). Pagado es `$order->is_paid()`.
- `entrega.tipo`: `envio` o `retiro`. Por defecto `retiro` si el método es `local_pickup` o `pickup_location`; si no, `envio`. `seguimiento` es `null` si no hay número; `url` puede ser `null`.
- `items[].detalles` (desde 0.1.5): atributos visibles del producto y opciones elegidas que no estén ya en `nombre`. Los atributos se leen del producto actual; si se borró, solo quedan las opciones guardadas en el pedido.
- `items[].imagen` (desde 0.1.5): foto de la opción comprada o, si no tiene, la del producto; `null` si no hay.
- `GET /pedidos` no incluye `detalles` ni `imagen`.
- `acciones` es la única fuente de qué puede hacer la app. La app muestra solo esos botones y el servidor vuelve a validar.
- `boleta.obligatoria`: `true` si el siguiente paso de despacho exige adjuntar la boleta. Ver "Un solo paso".
- Todos los textos van en texto plano, sin HTML ni entidades.

### Acciones: `POST /pedidos/{id}/{accion}`

| Acción | Cuerpo | Cuándo se permite | Efecto |
|---|---|---|---|
| `confirmar-pago` | — | Transferencia en `on-hold` | `payment_complete()` |
| `cancelar` | — | Transferencia sin pagar, en `on-hold` | Estado `cancelled`. WooCommerce devuelve el stock y envía sus correos de cancelación, según los ajustes de la tienda |
| `seguimiento` | `numero` y, si es obligatoria, `boleta` | Pagado y con entrega que admite seguimiento. En `completed`, solo para corregir un número ya registrado | Guarda el número, avisa al cliente y deja el pedido en la etapa `entregados`. Permite corregirlo |
| `listo-retiro` | `boleta` si es obligatoria | `retiro` en `processing`, si la tienda aporta ese estado | Cambia al estado aportado |
| `entregado` | `boleta` si es obligatoria | Pagado y sin entregar. Si la entrega admite seguimiento, solo con número ya registrado | Estado `completed` |
| `boleta` | `multipart/form-data`, campo `boleta` | Pedido pagado al que le corresponde boleta y con correo del cliente, si ya tiene una boleta enviada o si ya está cerrado (`etapa = entregados`) | Envía la boleta pendiente o reemplaza la anterior con el nuevo PDF al cliente |

- En `acciones` los nombres son los mismos de la tabla.
- Respuesta **200** con `{ "repetido": false, "pedido": { ... } }`, más un campo opcional `"aviso"` (texto breve en español) si la acción se guardó pero falló el correo al cliente o la boleta quedó pendiente.
- **Repetición segura:** si el pedido ya está en el resultado pedido (mismo número, ya pagado, ya listo, ya entregado, ya cancelado) responde 200 con `"repetido": true`, sin cambiar nada ni reenviar correos.
- **409** si la acción no corresponde al estado actual. **404** pedido inexistente. **400** datos inválidos. **503** si otra acción tiene bloqueado el pedido. **502** si falla `POST /pedidos/{id}/boleta` al enviar el correo. **500** si WooCommerce no dejó el pedido en el estado esperado: el conector lo comprueba releyendo el pedido antes de responder éxito.
- Cada acción toma un bloqueo por pedido y vuelve a leer el pedido desde la base después de obtenerlo.
- `numero`: texto de 1 a 60 caracteres con letras, números, espacios, `.`, `-`, `_` o `/`.
- `boleta`: PDF de hasta 5 MB, validado por contenido y no solo por extensión. **El archivo no se conserva**: se adjunta al correo y se borra; el pedido guarda la fecha, el nombre y el hash. Subir el mismo archivo ya enviado es una repetición; uno distinto se envía y reemplaza el registro.
- Cada acción deja una nota interna en el pedido.

### Ajuste de boleta

Cada tienda elige en **WooCommerce → Gestión** cuándo se adjunta la boleta desde la app:

| Valor | Pedidos a los que les corresponde |
|---|---|
| `no_usa` (por defecto) | Ninguno |
| `transferencias` | Los pagados por transferencia |
| `todos` | Todos los pedidos de la web |

- `boleta.corresponde` refleja este ajuste. Un valor guardado ausente o desconocido equivale a `no_usa`.
- El servidor aplica el ajuste vigente en cada solicitud. Si se cambia a `no_usa`, dejan de exigirse y de ofrecerse la boleta y su reemplazo, pero `enviada_el` y `archivo` siguen mostrando las ya enviadas.
- Con `no_usa`, el despacho nunca pide boleta.

### Un solo paso

El dueño despacha cada pedido en una sola visita: la boleta viaja en la misma solicitud que la acción de despacho y se adjunta al mismo correo de cierre que recibe el cliente.

- `boleta.obligatoria` es `true` cuando se cumple todo: al pedido le corresponde boleta, está pagado, en estado `processing`, con la boleta aún no enviada y con correo del cliente.
- En ese caso `seguimiento`, `listo-retiro` y `entregado` exigen el campo `boleta` en `multipart/form-data` y responden **400** si falta. Si no es obligatoria, el campo se rechaza con **400** para no descartar un archivo en silencio. Sin archivo, `seguimiento` acepta JSON o `multipart/form-data`.
- Orden: validar todos los datos y la transición; preparar el PDF temporal; ejecutar la transición adjuntando el PDF únicamente al correo dirigido al cliente de ese pedido (`woocommerce_email_attachments`, nunca a correos de administrador ni de otros pedidos) y registrar los metadatos de boleta enviada solo si `woocommerce_email_sent` confirma el envío.
- Respaldo: si el correo de cierre no salió con la boleta (por ejemplo, desactivado, fallido o diferido), el conector intenta enviarla con el correo de boleta propio. Si también falla, el pedido queda cerrado, la boleta queda pendiente y la respuesta **200** incluye el campo `"aviso"` con un texto breve en español.
- Los filtros temporales y el archivo temporal se retiran siempre (`finally`), incluso ante excepciones.
- Repetir la solicitud completa (mismo número y mismo PDF, por ejemplo por un doble toque) responde 200 con `repetido: true`, sin correos adicionales, aunque la boleta ya no sea obligatoria.
- La acción `boleta` permite enviar una boleta pendiente en un pedido ya cerrado (`etapa = entregados`, por ejemplo tras un fallo de correo o un cierre desde el panel) y reemplazar una boleta ya enviada.

### Extensión por tienda

El conector no conoce couriers ni estados propios de ninguna tienda. La tienda los aporta con hooks desde su propio plugin:

- Filtro `gestion_conector_flujo( array $flujo )`. Por defecto `[ 'por_retirar' => [], 'despachado' => [], 'listo_retiro' => '' ]`. `por_retirar` y `despachado` son listas de estados (sin `wc-`): la primera forma esa etapa y la segunda se suma a `entregados`. `listo_retiro` es el estado que usa esa acción.
- Filtro `gestion_conector_entrega( array $entrega, WC_Order $order )`. Recibe y devuelve el objeto `entrega` más la clave interna `admite_seguimiento` (bool, que no se expone; por defecto `true` solo en `envio`).
- Filtro `gestion_conector_registrar_seguimiento( $resultado, WC_Order $order, string $numero )`. Recibe `null`. Si la tienda lo atiende devuelve `true` (o `WP_Error`) y se encarga de guardar y avisar. Si sigue en `null`, el conector guarda `_gestion_seguimiento` y, si el pedido está en `processing`, lo pasa al primer estado de `despachado` o a `completed` (mostrando el número en el correo de cierre del cliente); si ya estaba despachado, avisa con una nota al cliente.
- Filtro `gestion_conector_ruta_permitida( bool $permitida, WP_REST_Request $request, WP_User $usuario )`. Permite que una tienda amplíe la lista cerrada de rutas REST autorizadas para contraseñas de aplicación de usuarios gestores.

### Tienda sin extensiones

El flujo completo funciona en un WooCommerce estándar, sin ningún hook: un envío pasa a `completed` al registrar el número (en WooCommerce significa pedido despachado y cerrado) y un retiro pasa a `completed` con `entregado`. El cliente recibe un solo correo (el nativo de pedido completado de WooCommerce) con el número de seguimiento incluido y la boleta PDF adjunta cuando corresponda. Corregir el número después envía una nota al cliente.

## API estándar de WooCommerce que usa la app

Para usuarios gestores autenticados con contraseña de aplicación, el conector habilita únicamente estas rutas de `wc/v3`:

- Listar y buscar productos: `GET /wc/v3/products`.
- Listar categorías de productos: `GET /wc/v3/products/categories`.
- Consultar un producto: `GET /wc/v3/products/{id}`.
- Listar variaciones de un producto: `GET /wc/v3/products/{id}/variations`.
- Consultar una variación: `GET /wc/v3/products/{id}/variations/{vid}`.
- Fijar precio normal y stock de producto: `PUT /wc/v3/products/{id}` únicamente con las claves `regular_price`, `stock_quantity` y `manage_stock` en el cuerpo. `manage_stock` exige `stock_quantity`.
- Fijar precio normal y stock de variación: `PUT /wc/v3/products/{id}/variations/{vid}` únicamente con las claves `regular_price` y `stock_quantity` en el cuerpo.

La app envía solo los campos modificados, en una única escritura. Antes de fijar stock comprueba que siga siendo el que se veía en pantalla.

Cualquier otro recurso (`payment_gateways`, `webhooks`, `orders`, `customers`, `settings`, `coupons`, `wp/v2/*`, lotes `batch/v1` o `wc/v3/products/batch`), cualquier método distinto (`POST`, `PATCH`, `DELETE`, `OPTIONS`, `HEAD`, `_method`, `X-HTTP-Method-Override`) o cualquier clave adicional en la consulta o el cuerpo responde **403** (`gestion_ruta_no_permitida`). XML-RPC rechaza estas contraseñas de aplicación. Riesgo conocido de stock: fija un total y dos cambios en el mismo instante (entre la comprobación y la escritura) pueden pisarse; aceptado en el prototipo.

## Dominio

- La app resuelve la tienda por el host de la solicitud (`gestion.{dominio}`) y rechaza hosts no registrados.
