# gestion-conector

Plugin neutro de WordPress que conecta una tienda WooCommerce con la app de gestión. Prototipo.

## Requisitos

- WordPress 6.5+
- WooCommerce activo (compatible con HPOS y almacenamiento clásico)
- PHP 8.2+
- Usuario con capacidad `manage_woocommerce` autenticado con contraseña de aplicación (HTTP Basic)

## Endpoints REST (`/wp-json/gestion/v1`)

- `GET /manifest`: devuelve datos de la tienda, categorías habilitadas y atributos globales configurados en **WooCommerce → Gestión**.
- `POST /ventas`: registra una venta en el local (`created_via = gestion`) de forma idempotente por `id_venta`.
- `GET /pedidos?etapa={etapa}&pagina={n}`: lista pedidos web paginados (20 por página, excluyendo ventas en local) con conteos por etapa (`por_confirmar`, `por_preparar`, `en_camino`, `entregados`).
- `GET /pedidos/{id}`: devuelve el detalle normalizado de un pedido web y las acciones permitidas en su estado actual.
- `POST /pedidos/{id}/confirmar-pago`: confirma el pago de un pedido por transferencia en espera (`on-hold`).
- `POST /pedidos/{id}/seguimiento`: registra o corrige el número de seguimiento (`{"numero": "..."}`).
- `POST /pedidos/{id}/listo-retiro`: marca un pedido de retiro como listo si la tienda aporta un estado para esa etapa.
- `POST /pedidos/{id}/entregado`: marca un pedido pagado como completado (`completed`).
- `POST /pedidos/{id}/boleta`: valida un PDF de hasta 5 MB (`multipart/form-data`, campo `boleta`), lo adjunta mediante la clase `Gestion_Conector_Email_Boleta` (`WC_Email`) y elimina siempre el archivo temporal.

Todas las acciones de pedidos adquieren un bloqueo MySQL por pedido (`GET_LOCK`), releen el pedido desde la base sin caché, son idempotentes (`repetido: true`) y dejan una nota interna en el pedido.

## Filtros de extensión para tiendas

El conector no contiene estados, couriers ni reglas de ninguna tienda concreta. Cada tienda puede extenderlo desde su propio plugin mediante:

- `gestion_conector_flujo( array $flujo )`: aporta estados adicionales para `en_camino` y el estado de `listo_retiro`.
- `gestion_conector_entrega( array $entrega, WC_Order $order )`: personaliza tipo, etiqueta, destino, courier, seguimiento y la clave interna `admite_seguimiento`.
- `gestion_conector_registrar_seguimiento( $resultado, WC_Order $order, string $numero )`: permite que la tienda guarde el seguimiento y envíe su propio aviso al cliente.
- `gestion_conector_metodos_transferencia( array $metodos )`: define los métodos de pago considerados transferencia bancaria (por defecto `['bacs']`).

Ver el contrato completo en [docs/contrato.md](docs/contrato.md).
