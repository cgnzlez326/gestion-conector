# gestion-conector

Plugin neutro de WordPress que conecta una tienda WooCommerce con la app de gestión. Prototipo.

## Requisitos

- WordPress 6.5+
- WooCommerce activo (compatible con HPOS y almacenamiento clásico)
- PHP 8.2+
- Usuario con capacidad `manage_woocommerce` autenticado con contraseña de aplicación (HTTP Basic)

## Instalación y configuración

1. Instala y activa el plugin en WordPress con WooCommerce activo.
2. Ve a **WooCommerce → Gestión**.
3. Elige el ajuste **Envío de boleta desde la app**:
   - **No se usa** (`no_usa`, valor por defecto): el despacho nunca pide boleta.
   - **Solo transferencias** (`transferencias`): se solicita boleta en los pedidos pagados por transferencia.
   - **Todos los pedidos** (`todos`): se solicita boleta en todos los pedidos web.
4. Habilita las categorías de producto y atributos globales que se expondrán en el manifiesto y guarda los cambios.

## Endpoints REST (`/wp-json/gestion/v1`)

- `GET /manifest`: devuelve datos de la tienda, categorías habilitadas y atributos globales configurados en **WooCommerce → Gestión**.
- `POST /ventas`: registra una venta en el local (`created_via = gestion`) de forma idempotente por `id_venta`.
- `GET /pedidos?etapa={etapa}&pagina={n}`: lista pedidos web paginados (20 por página, excluyendo ventas en local) con conteos por etapa (`por_confirmar`, `por_preparar`, `por_retirar`, `entregados`).
- `GET /pedidos/{id}`: devuelve el detalle normalizado de un pedido web y las acciones permitidas en su estado actual.
- `POST /pedidos/{id}/confirmar-pago`: confirma el pago de un pedido por transferencia en espera (`on-hold`).
- `POST /pedidos/{id}/cancelar`: cancela un pedido por transferencia sin pagar en espera (`on-hold`).
- `POST /pedidos/{id}/seguimiento`: registra o corrige el número de seguimiento (`numero`, y `boleta` en `multipart/form-data` si es obligatoria). Sin adaptador de tienda, guarda `_gestion_seguimiento`, avisa con una nota al cliente y, si el pedido está en `processing`, lo pasa al primer estado de `despachado` o a `completed` si no hay ninguno. En `completed`, solo permite corregir un número ya registrado sin cambiar el estado.
- `POST /pedidos/{id}/listo-retiro`: marca un pedido de retiro como listo si la tienda aporta un estado para esa etapa (acepta `boleta` si es obligatoria).
- `POST /pedidos/{id}/entregado`: marca un pedido pagado como completado (`completed`; acepta `boleta` si es obligatoria).
- `POST /pedidos/{id}/boleta`: reemplaza una boleta ya enviada en un pedido pagado al que le corresponde boleta según el ajuste de la tienda; valida un PDF de hasta 5 MB (`multipart/form-data`, campo `boleta`), lo adjunta mediante la clase `Gestion_Conector_Email_Boleta` (`WC_Email`) y elimina siempre el archivo temporal.

Todas las acciones de pedidos adquieren un bloqueo MySQL por pedido (`GET_LOCK`), releen el pedido desde la base sin caché, son idempotentes (`repetido: true`) y dejan una nota interna en el pedido.

## Filtros de extensión para tiendas

El conector funciona completo en un WooCommerce estándar sin escribir código por tienda. Si una tienda necesita estados o couriers propios, puede extenderlo desde su propio plugin mediante:

- `gestion_conector_flujo( array $flujo )`: aporta estados adicionales para `por_retirar` y `despachado` (que se suman a `entregados`), y el estado de `listo_retiro`.
- `gestion_conector_entrega( array $entrega, WC_Order $order )`: personaliza tipo, etiqueta, destino, courier, seguimiento y la clave interna `admite_seguimiento`.
- `gestion_conector_registrar_seguimiento( $resultado, WC_Order $order, string $numero )`: permite que la tienda guarde el seguimiento y envíe su propio aviso al cliente. Si devuelve `null`, el conector aplica su flujo por defecto.
- `gestion_conector_metodos_transferencia( array $metodos )`: define los métodos de pago considerados transferencia bancaria (por defecto `['bacs']`).

Ver el contrato completo en [docs/contrato.md](docs/contrato.md).
