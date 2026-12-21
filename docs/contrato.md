# Contrato v0 entre la app de gestión y el conector

Prototipo. Cubre las fases 2 (conector y manifiesto) y 3 (stock y venta en local) del plan.

## Autenticación

- La app usa una **contraseña de aplicación** de WordPress (núcleo) de un usuario dedicado con rol `shop_manager`, por HTTP Basic.
- La misma credencial sirve para la API estándar de WooCommerce (`/wp-json/wc/v3/...`) y para los endpoints del conector.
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
| `en_camino` | ninguno por defecto; los aporta la tienda (ver Extensión) |
| `entregados` | `completed` |

### `GET /pedidos?etapa=por_confirmar&pagina=1`

`etapa` es obligatoria (400 si no es válida). 20 por página, los más nuevos primero (en `por_confirmar` y `por_preparar`, los más antiguos primero, porque son trabajo pendiente).

```json
{
  "pagina": 1, "paginas": 3, "total": 52,
  "conteos": { "por_confirmar": 4, "por_preparar": 7, "en_camino": 3 },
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
  "items": [ { "nombre": "Producto", "cantidad": 2, "total": 12990 } ],
  "boleta": { "corresponde": true, "enviada_el": null, "archivo": null },
  "acciones": [ "seguimiento", "entregado", "boleta" ]
}
```

- `etapa` es `null` para estados sin etapa (por ejemplo, `cancelled`).
- `pago.situacion`: `transferencia_por_confirmar`, `transferencia_pagada`, `pasarela_pagado`, `pasarela_sin_pagar`. Los métodos por transferencia son `bacs` (filtro `gestion_conector_metodos_transferencia`). Pagado es `$order->is_paid()`.
- `entrega.tipo`: `envio` o `retiro`. Por defecto `retiro` si el método es `local_pickup` o `pickup_location`; si no, `envio`. `seguimiento` es `null` si no hay número; `url` puede ser `null`.
- `acciones` es la única fuente de qué puede hacer la app. La app muestra solo esos botones y el servidor vuelve a validar.
- Todos los textos van en texto plano, sin HTML ni entidades.

### Acciones: `POST /pedidos/{id}/{accion}`

| Acción | Cuerpo | Cuándo se permite | Efecto |
|---|---|---|---|
| `confirmar-pago` | — | Transferencia en `on-hold` | `payment_complete()` |
| `cancelar` | — | Transferencia sin pagar, en `on-hold` | Estado `cancelled`. WooCommerce devuelve el stock y envía sus correos de cancelación, según los ajustes de la tienda |
| `seguimiento` | JSON `{"numero":"ABC123"}` | Pagado, sin entregar, con entrega que admite seguimiento | Guarda el número y avisa al cliente. Permite corregirlo |
| `listo-retiro` | — | `retiro` en `processing`, si la tienda aporta ese estado | Cambia al estado aportado |
| `entregado` | — | Pagado y sin entregar | Estado `completed` |
| `boleta` | `multipart/form-data`, campo `boleta` | Transferencia pagada (también ya entregada) y con correo del cliente | Envía el PDF adjunto al cliente |

- En `acciones` los nombres son los mismos de la tabla.
- Respuesta **200** con `{ "repetido": false, "pedido": { ... } }`.
- **Repetición segura:** si el pedido ya está en el resultado pedido (mismo número, ya pagado, ya listo, ya entregado, ya cancelado) responde 200 con `"repetido": true`, sin cambiar nada ni reenviar correos.
- **409** si la acción no corresponde al estado actual. **404** pedido inexistente. **400** datos inválidos. **503** si otra acción tiene bloqueado el pedido. **502** si no se pudo enviar el correo de la boleta. **500** si WooCommerce no dejó el pedido en el estado esperado: el conector lo comprueba releyendo el pedido antes de responder éxito.
- Cada acción toma un bloqueo por pedido y vuelve a leer el pedido desde la base después de obtenerlo.
- `numero`: texto de 1 a 60 caracteres con letras, números, espacios, `.`, `-`, `_` o `/`.
- `boleta`: PDF de hasta 5 MB, validado por contenido y no solo por extensión. **El archivo no se conserva**: se adjunta al correo y se borra; el pedido guarda la fecha, el nombre y el hash. Subir el mismo archivo ya enviado es una repetición; uno distinto se envía y reemplaza el registro.
- Cada acción deja una nota interna en el pedido.

### Extensión por tienda

El conector no conoce couriers ni estados propios de ninguna tienda. La tienda los aporta con hooks desde su propio plugin:

- Filtro `gestion_conector_flujo( array $flujo )`. Por defecto `[ 'en_camino' => [], 'listo_retiro' => '' ]`. `en_camino` es la lista de estados (sin `wc-`) de esa etapa y `listo_retiro` el estado que usa esa acción.
- Filtro `gestion_conector_entrega( array $entrega, WC_Order $order )`. Recibe y devuelve el objeto `entrega` más la clave interna `admite_seguimiento` (bool, que no se expone; por defecto `true` solo en `envio`).
- Filtro `gestion_conector_registrar_seguimiento( $resultado, WC_Order $order, string $numero )`. Recibe `null`. Si la tienda lo atiende devuelve `true` (o `WP_Error`) y se encarga de guardar y avisar. Si sigue en `null`, el conector guarda `_gestion_seguimiento` y avisa con una nota al cliente, sin cambiar el estado.

## API estándar de WooCommerce que usa la app

- Listar y buscar productos: `GET /wc/v3/products`.
- Fijar stock con +/-: `PUT /wc/v3/products/{id}` con `stock_quantity`. Riesgo conocido: fija un total y dos cambios simultáneos pueden pisarse; aceptado en el prototipo.

## Dominio

- La app resuelve la tienda por el host de la solicitud (`gestion.{dominio}`) y rechaza hosts no registrados.
