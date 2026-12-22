# gestion-conector

Plugin neutro de WordPress que conecta una tienda WooCommerce con la app de gestión. Prototipo.

## Requisitos

- WordPress 6.5+
- WooCommerce activo (compatible con HPOS y almacenamiento clásico)
- PHP 8.2+
- Usuario dedicado con rol gestor de la tienda (`shop_manager`, capacidad `manage_woocommerce` sin `manage_options`), autenticado con contraseña de aplicación (HTTP Basic). No se recomienda usar un administrador para la integración.

## Instalación y configuración

1. Instala y activa el plugin en WordPress con WooCommerce activo.
2. Ve a **WooCommerce → Gestión**.
3. Elige el ajuste **Envío de boleta desde la app**:
   - **No se usa** (`no_usa`, valor por defecto): el despacho nunca pide boleta.
   - **Solo transferencias** (`transferencias`): se solicita boleta en los pedidos pagados por transferencia.
   - **Todos los pedidos** (`todos`): se solicita boleta en todos los pedidos web.
4. Habilita las categorías de producto y atributos globales que se expondrán en el manifiesto y guarda los cambios.

## Actualizaciones

Las tiendas con la versión 0.1.4 o posterior se actualizan solas: WordPress busca versiones nuevas unas dos veces al día e instala la última publicada en GitHub. La primera instalación, o el paso desde una versión anterior, se hace una vez subiendo `gestion-conector.zip` de la [última versión](https://github.com/cgnzlez326/gestion-conector/releases/latest).

Para publicar, sube el número en `Version` y en `GESTION_CONECTOR_VERSION` (`gestion-conector.php`) y lleva el cambio a `main`. GitHub Actions crea la versión con su ZIP. Sin cambio de número no se publica nada.

- **Llega a todas las tiendas sin confirmación**: prueba antes de subir el número. Para corregir una versión mala, publica otra con un número mayor.
- Para detener la actualización automática en una tienda, usa el filtro `auto_update_plugin` de WordPress.
- Una copia con `.git` nunca se actualiza sola, para no borrar el repositorio de desarrollo.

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

## Alcance de la contraseña de aplicación

Cuando una petición REST se autentica mediante contraseña de aplicación de WordPress (`rest_get_authenticated_app_password()`) con un usuario que tiene `manage_woocommerce` pero no `manage_options` (por ejemplo, `shop_manager`), el conector aplica una lista cerrada de método y ruta y rechaza el resto con `403` (`gestion_ruta_no_permitida`). Las sesiones normales del navegador por cookie y los usuarios administradores no se ven afectados.

Rutas permitidas por defecto:

- Todas las rutas `GET` y `POST` bajo `/wp-json/gestion/v1/...`.
- `GET /wp-json/wc/v3/products`
- `GET /wp-json/wc/v3/products/categories`
- `GET /wp-json/wc/v3/products/{id}`
- `GET /wp-json/wc/v3/products/{id}/variations`
- `GET /wp-json/wc/v3/products/{id}/variations/{vid}`
- `PUT /wp-json/wc/v3/products/{id}` (solo con las claves `regular_price`, `stock_quantity` y `manage_stock` en el cuerpo; `manage_stock` exige `stock_quantity`)
- `PUT /wp-json/wc/v3/products/{id}/variations/{vid}` (solo con las claves `regular_price` y `stock_quantity` en el cuerpo)

Se bloquean además lotes (`/batch/v1`, `/wc/v3/products/batch`), reescrituras de método (`_method`, `X-HTTP-Method-Override`), `OPTIONS`, `HEAD`, rutas con mayúsculas y cualquier clave adicional en la cadena de consulta o en el cuerpo de una escritura. La contraseña de aplicación tampoco sirve para XML-RPC.

## Filtros de extensión para tiendas

El conector funciona completo en un WooCommerce estándar sin escribir código por tienda. Si una tienda necesita estados, couriers o rutas REST adicionales, puede extenderlo desde su propio plugin mediante:

- `gestion_conector_ruta_permitida( bool $permitida, WP_REST_Request $request, WP_User $usuario )`: permite que una tienda amplíe la lista cerrada de solicitudes REST permitidas para la contraseña de aplicación de un usuario gestor.

- `gestion_conector_flujo( array $flujo )`: aporta estados adicionales para `por_retirar` y `despachado` (que se suman a `entregados`), y el estado de `listo_retiro`.
- `gestion_conector_entrega( array $entrega, WC_Order $order )`: personaliza tipo, etiqueta, destino, courier, seguimiento y la clave interna `admite_seguimiento`.
- `gestion_conector_registrar_seguimiento( $resultado, WC_Order $order, string $numero )`: permite que la tienda guarde el seguimiento y envíe su propio aviso al cliente. Si devuelve `null`, el conector aplica su flujo por defecto.
- `gestion_conector_metodos_transferencia( array $metodos )`: define los métodos de pago considerados transferencia bancaria (por defecto `['bacs']`).

Ver el contrato completo en [docs/contrato.md](docs/contrato.md).
