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
  "tienda": { "nombre": "Sad Collector", "moneda": "CLP" },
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
- Productos no publicados responden **404**; productos variables padre (o tipos no soportados) responden **400**; si el bloqueo de concurrencia de ventas está ocupado, responde **503**.
- Respuesta **201** (nuevo) o **200** (duplicado):

```json
{ "pedido_id": 456, "duplicado": false, "stock": [ { "product_id": 123, "stock": 4 } ] }
```

## API estándar de WooCommerce que usa la app

- Listar y buscar productos: `GET /wc/v3/products`.
- Fijar stock con +/-: `PUT /wc/v3/products/{id}` con `stock_quantity`. Riesgo conocido: fija un total y dos cambios simultáneos pueden pisarse; aceptado en el prototipo.

## Dominio

- La app resuelve la tienda por el host de la solicitud (`gestion.{dominio}`) y rechaza hosts no registrados.
- Piloto local: app en `http://gestion.sadcollector.localhost:<puerto>`, tienda en `http://sadcollector.localhost` (Laragon).
