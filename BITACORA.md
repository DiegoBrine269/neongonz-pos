# Neón Gonz POS — Backend (Laravel)

Bitácora y documentación del API del punto de venta de Neón Gonz (letreros de neón).
Estado al **1 de diciembre de 2026**. El frontend vive en el repo `react-neongonz-pos`
(ver su `BITACORA.md`).

---

## Índice

1. [Stack](#stack)
2. [Puesta en marcha](#puesta-en-marcha)
3. [Variables de entorno](#variables-de-entorno)
4. [Modelo de datos](#modelo-de-datos)
5. [Reglas de negocio](#reglas-de-negocio)
6. [API](#api)
7. [Archivos privados (local / Cloudflare R2)](#archivos-privados-local--cloudflare-r2)
8. [PDF de cotizaciones](#pdf-de-cotizaciones)
9. [Comandos de Artisan](#comandos-de-artisan)
10. [Pruebas](#pruebas)
11. [Estructura del código](#estructura-del-código)
12. [Bitácora de cambios](#bitácora-de-cambios)
13. [Pendientes y problemas conocidos](#pendientes-y-problemas-conocidos)

---

## Stack

| Pieza | Versión / uso |
|---|---|
| PHP | 8.4 |
| Laravel | 13 |
| Autenticación | Laravel Sanctum (tokens Bearer) |
| Base de datos | PostgreSQL en desarrollo; SQLite en memoria para las pruebas |
| Dinero | `brick/math` (`BigDecimal`, redondeo `RoundingMode::HalfUp`) |
| Archivos | Disco privado: `local` en desarrollo, Cloudflare R2 (S3) en producción (`league/flysystem-aws-s3-v3`) |
| PDF | `barryvdh/laravel-dompdf` |
| Pruebas | Pest 4 |
| Formato | Pint |

## Puesta en marcha

```bash
composer install
cp .env.example .env
php artisan key:generate
# configurar DB_* en .env (PostgreSQL)
php artisan migrate
php artisan db:seed            # unidades y estados de cotización
php artisan app:sync-stations  # estaciones de transporte desde la API de CDMX
php artisan serve              # http://localhost:8000/api
```

> **Pruebas en esta máquina:** la instalación de PHP no carga `pdo_sqlite`, así que
> `php artisan test` falla. Se corren con:
>
> ```bash
> php -d extension=pdo_sqlite vendor/pestphp/pest/bin/pest
> ```

Formato (solo sobre los archivos que se tocaron; correr Pint sobre carpetas completas
reformatea archivos ajenos):

```bash
php vendor/laravel/pint/builds/pint app/Http/Controllers/OrdersController.php
```

## Variables de entorno

Además de las de Laravel (`APP_*`, `DB_*`, etc.):

| Variable | Para qué |
|---|---|
| `PRIVATE_FILES_DISK` | Disco de los archivos privados: `local` (desarrollo) o `r2` (producción). |
| `PRIVATE_FILES_URL_TTL` | Minutos que dura una URL firmada (fotos de productos y archivos de arte). Por defecto 60. |
| `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT` | Credenciales del bucket privado de Cloudflare R2. |
| `BUSINESS_NAME` | Nombre en el encabezado del PDF. Por defecto `Neón Gonz`. |
| `BUSINESS_PHONE`, `BUSINESS_EMAIL` | Contacto bajo el nombre en el PDF (opcionales). |
| `BUSINESS_BRAND_COLOR` | Color de acento del PDF en hex (dompdf no entiende `oklch`). Por defecto `#FF0000`. |
| `BANK_NAME`, `BANK_ACCOUNT_HOLDER`, `BANK_CLABE`, `BANK_ACCOUNT_NUMBER`, `BANK_CARD_NUMBER` | Datos para transferencia en el pie del PDF. Los vacíos no se muestran. |

Configuración relacionada: `config/filesystems.php` (`private_disk`, `private_url_ttl`, disco
`r2`) y `config/business.php`.

## Modelo de datos

`?` = admite nulos.

| Tabla | Columnas | Notas |
|---|---|---|
| `customers` | first_name, last_name, email?, phone | `phone` obligatorio; `email` opcional y único entre los que lo tienen. |
| `orders` | customer_id, order_date, order_status_id, total, delivery_fee | "Cotización". `total` = productos + `delivery_fee`. |
| `order_statuses` | name, description? | IDs fijos: 1 Pendiente de pago, 2 Por confirmar diseño, 3 En proceso, 4 Lista para entrega, 5 Finalizada, 6 Cancelada. |
| `order_items` | order_id, product_id, quantity, width, height, unit_price, unit_cost, subtotal, notes?, artwork_file_path? | "Partidas". Medidas en cm; 0 si el producto no se cotiza por medidas. |
| `payments` | order_id, amount, payment_date, method, reference?, notes? | Métodos en `Payment::METHODS`. |
| `products` | product_category_id, unit_id, requires_dimensions, name, sku?, description?, photo?, price?, cost?, is_active | `photo` es una ruta en el disco privado. `requires_dimensions`: se cotiza por medidas. |
| `product_categories` | name, description?, is_active | |
| `units` | name, symbol | |
| `deliveries` | order_id, station_id, delivery_datetime | Sin timestamps. La API maneja una por cotización. |
| `stations` | name, transport_line_id | Catálogo generado por `app:sync-stations`. |
| `transport_lines` | line_number, color?, transport_system_id | `color` solo en Metro. |
| `transport_systems` | name, icon? | Metro, Metrobús, RTP, Trolebús, Tren Ligero, Cablebús. |
| `invoices` | order_id, file_path | PDF de la cotización; uno por cotización. |

Relaciones principales:

```
Customer 1─* Order *─1 OrderStatus
Order 1─* OrderItem *─1 Product *─1 ProductCategory
                              └──*─1 Unit
Order 1─* Payment
Order 1─* Delivery *─1 Station *─1 TransportLine *─1 TransportSystem
Order 1─* Invoice
```

En el modelo `Order`, `delivery()` e `invoice()` son `HasOne` (la primera entrega y el
último PDF); `deliveries()` e `invoices()` son las `HasMany` de la tabla.

## Reglas de negocio

### Dinero

- Todas las cuentas usan `BigDecimal` (nunca `float`) y se redondean **mitad hacia arriba** a
  centavos.
- Las columnas son `decimal(10,2)`: máximo **$99,999,999.99** (`StoreOrderRequest::MAX_MONEY`).
- Los montos se devuelven como string con 2 decimales (`"1500.00"`) por los casts `decimal:2`.

### Subtotal de una partida (`OrderItem::calculateSubtotal`)

- Si el producto se cotiza por medidas (`requires_dimensions`): ancho y alto obligatorios y mayores
  a 0 (en cm); `(ancho/100) × (alto/100) × cantidad × precio` → se cobra por m².
- Si no: no se piden (se guardan en 0) y se cobra `cantidad × precio`.
- El subtotal, el total y el `unit_cost` los calcula el servidor; nunca se reciben del cliente.
- Al editar, una partida conserva su `unit_cost` si no cambia de producto.
- Se valida que cada subtotal y el total quepan en `decimal(10,2)`. Si una partida se pasa, ese
  error basta y no se repite en el total.

### Cuota de entrega (`Order::deliveryFeeFor`)

- **$25.00** (`Order::DELIVERY_FEE`) si la cotización tiene entrega **y** sus productos suman
  **menos de $500.00** (`Order::DELIVERY_FEE_BELOW`). Con $500 exactos no se cobra.
- Se guarda en `orders.delivery_fee` y se incluye en `orders.total`.
- Se recalcula al crear la cotización y cada vez que cambian sus partidas o su entrega. Cambiar
  solo el estado no la recalcula.
- Las cotizaciones anteriores a la cuota no se recalcularon.

### Pagos

- **Anticipo opcional** al crear la cotización (`payment` en `POST /orders`). Sin fecha, toma la de
  la cotización. No puede ser mayor que el total (con la cuota incluida).
- La suma de pagos no puede pasar del total. Al editar un pago, ese pago no cuenta contra el saldo.
- Al editar la cotización (partidas o entrega), el nuevo total no puede quedar por debajo de lo
  ya pagado.

### Entregas

- `delivery` es opcional al crear y editar: `{ station_id, delivery_datetime: "YYYY-MM-DD HH:MM" }`
  (también acepta la `T` de `datetime-local`).
- Al editar: si no viene `delivery`, no se toca; con datos se asigna o cambia; con `null` (o vacío
  en multipart) se quita.
- No puede ser antes de la fecha de la cotización.
- Se rechazan llaves de más dentro de `delivery` (p. ej. `order_id`).
- La hora se guarda tal como se captura (hora local, sin zona horaria; `APP_TIMEZONE` es UTC).

### Productos y catálogos

- No se puede cotizar un producto desactivado. Al editar, una partida existente sí puede conservar
  un producto que luego se desactivó.
- `DELETE` responde **409** si el registro está en uso: producto con partidas, categoría con
  productos, unidad con productos.
- `GET /product-categories` devuelve solo las activas; `?all=1` devuelve todas.

### Eliminar una cotización

- **409** si tiene pagos (hay que cambiarla a otro estado).
- Si no, se eliminan con ella sus partidas, archivos de arte, entrega y PDF.

## API

Todas las rutas van bajo `/api` y, salvo `register` y `login`, requieren
`Authorization: Bearer <token>`. Los errores de validación son 422 con el formato estándar de
Laravel (`errors` con llaves como `items.0.product_id`), en español.

| Método | Ruta | Descripción |
|---|---|---|
| POST | `/register`, `/login` | Devuelven el token. |
| POST | `/logout` | |
| GET | `/user` | Usuario de la sesión. |
| GET/POST/PUT/PATCH/DELETE | `/customers` | `?search=` por nombre, apellido, correo o teléfono. |
| GET/POST/PUT/PATCH/DELETE | `/products` | `?active=`, `?product_category_id=`, `?search=` (nombre o SKU). Con foto: multipart (ver abajo). |
| GET/POST/PUT/PATCH/DELETE | `/product-categories` | `?all=1`. |
| GET/POST/PUT/PATCH/DELETE | `/units` | |
| GET | `/order-statuses` | |
| GET | `/orders` | Paginado. `?customer_id=`, `?order_status_id=`, `?from=`, `?to=`, `?payment_status=pending\|paid`, `?search=` (folio `#12` o cliente), `?per_page=` (máx. 100). Incluye `paid`, `items_count` y la entrega. |
| POST | `/orders` | Crea con `items[]`, `payment` y `delivery` opcionales. Multipart si hay archivos de arte. |
| GET | `/orders/{id}` | Detalle con cliente, estado, partidas (producto y unidad), pagos, `paid` y entrega (estación → línea → sistema). |
| PUT/PATCH | `/orders/{id}` | PUT: todo (las partidas que no vengan se eliminan; `items.*.id` identifica las existentes). PATCH: solo lo que venga. |
| DELETE | `/orders/{id}` | Ver reglas. |
| GET | `/orders/{id}/invoice` | Descarga el PDF (`cotizacion-{id}.pdf`). Lo genera si no existe. |
| GET/POST | `/orders/{id}/payments` | |
| GET/PUT/PATCH/DELETE | `/payments/{id}` | Rutas *shallow*. |
| GET | `/payment-methods` | `[{ value, label }]` para los selects. |
| GET | `/stations` | Buscador: `?search=` (cada palabra, sin distinguir mayúsculas), `?transport_system_id=`, `?transport_line_id=`, `?limit=` (30 por defecto, máx. 100). |

**Multipart en edición.** PHP no procesa archivos en PUT/PATCH: para subir fotos o archivos de arte
al editar se envía `POST` con `_method=PUT` (o `PATCH`). En multipart, `null` viaja como cadena
vacía (Laravel la convierte en `null`) y los booleanos como `1`/`0`.

## Archivos privados (local / Cloudflare R2)

Todo lo que se sube vive en un disco privado, manejado por `App\Support\PrivateFiles`:

- `PrivateFiles::disk()` / `diskName()` → el disco de `PRIVATE_FILES_DISK`.
- `PrivateFiles::url($path)` → URL firmada temporal (`PRIVATE_FILES_URL_TTL` minutos), o `null`.

| Archivo | Carpeta | En el JSON |
|---|---|---|
| Foto de producto (jpg/png/webp, máx. 5 MB) | `products/` | `photo_url` (firmada); `photo` oculto. `remove_photo=1` la quita. |
| Archivo de arte de una partida (jpg, png, webp, svg, pdf, ai, eps, cdr; máx. 20 MB) | `artworks/` | `artwork_url` (firmada); `artwork_file_path` oculto. |
| PDF de la cotización | `invoices/` | No se expone; se descarga por `/orders/{id}/invoice`. |

- En local, el disco usa `'serve' => true` y las URLs firmadas las sirve Laravel; en R2 son URLs
  prefirmadas (AWS v4). Ya no se necesita `storage:link`.
- Si una petición falla, se borran los archivos que se alcanzaron a subir; los reemplazados se
  borran solo cuando la transacción se confirma.
- Las URLs caducan: una página abierta mucho tiempo necesita recargarse para obtener enlaces nuevos.

## PDF de cotizaciones

- `App\Services\InvoiceGenerator`:
  - `generate($order)`: genera el PDF (carta, fuente DejaVu Sans con subconjunto, ~30 KB), lo
    guarda en `invoices/cotizacion-{id}.pdf` y crea o actualiza su fila en `invoices`.
  - `refresh($order)`: igual, pero si falla solo lo reporta y no interrumpe la petición.
  - `html($order)`: el HTML del PDF (útil para probar su contenido).
- Se regenera al crear o editar la cotización y al crear, editar o borrar un pago (muestra lo
  pagado).
- Vistas:
  - `resources/views/pdf/invoice.blade.php`: encabezado con el nombre del negocio, folio y fecha;
    cliente; entrega; partidas; productos/cuota/total/pagado/saldo; pagos recibidos.
  - `resources/views/pdf/partials/bank-details.blade.php`: **plantilla del pie** con los datos para
    transferencia. Edítala para cambiar el diseño; los valores salen de `BANK_*`.

## Comandos de Artisan

| Comando | Qué hace |
|---|---|
| `php artisan app:sync-stations` | Descarga de la API de movilidad de CDMX (ArcGIS) los sistemas, líneas y estaciones. Pagina de 1000 en 1000, reintenta 3 veces y falla si la API responde con error. Se puede correr varias veces. |
| `php artisan artworks:move-to-private [--from=public] [--dry-run]` | Mueve los archivos de arte que quedaron en el disco público al privado. Se puede correr varias veces. |

Capas de la API de CDMX que usa el sync (`StationSyncService`):

| Sistema | Capa | Notas |
|---|---|---|
| Metro | 0 | Colores de línea fijos en el servicio. |
| Metrobús | 2 | |
| RTP | 4 | Sus paradas no traen `linea`: no se guardan estaciones. |
| Trolebús | 6 | |
| Tren Ligero | 8 | |
| Cablebús | 10 | La capa 1 es "Metro Líneas" (antes se usaba por error). |

Estaciones de transbordo: una fila por línea. Resultado en desarrollo: 1,093 estaciones.

## Pruebas

```bash
php -d extension=pdo_sqlite vendor/pestphp/pest/bin/pest
```

215 pruebas (≈20 s; cada cotización creada en las pruebas genera su PDF).

| Archivo | Cubre |
|---|---|
| `Auth/AuthApiTest` | Registro, inicio y cierre de sesión (revoca solo el token actual). |
| `Customers/CustomersApiTest` | CRUD, búsqueda, correo opcional y único, teléfono obligatorio. |
| `Products/ProductsApiTest`, `CatalogsApiTest`, `ProductCategoriesApiTest`, `UnitsApiTest` | Productos y catálogos, 409 en uso. |
| `Products/ProductPhotosTest` | Fotos en el disco privado, URL firmada, reemplazo y borrado. |
| `Orders/OrdersApiTest` | Cotizaciones: cálculo de subtotales y total, máximos, anticipo, archivos de arte, filtros y búsqueda. |
| `Orders/PaymentsApiTest` | Pagos contra el saldo. |
| `Orders/DeliveriesApiTest`, `DeliveryFeeTest` | Entregas y cuota de entrega. |
| `Orders/StationsApiTest`, `SyncStationsTest`, `DeleteFakeCablebusLinesTest` | Estaciones, sync (con `Http::fake`) y limpieza de datos. |
| `Orders/InvoicesTest` | Contenido del PDF, generación, regeneración y descarga. |
| `Orders/MoveArtworksToPrivateTest` | Comando de migración de archivos de arte. |

Helper compartido en `tests/Pest.php`: `fakePrivateDisk()` simula el disco privado y firma URLs
como `https://signed.test/{ruta}?expires={timestamp}`.

## Estructura del código

```
app/
  Console/Commands/     SyncStations, MoveArtworksToPrivate
  Http/Controllers/     Customers, Products, ProductCategories, Units, Orders,
                        Payments, OrderStatuses, Stations, Auth
  Http/Requests/        Store/UpdateCustomer, ProductRequest, ProductCategoryRequest,
                        UnitRequest, Store/UpdateOrder, PaymentRequest
  Models/               (ver modelo de datos)
  Services/             InvoiceGenerator, Mobility/StationSyncService
  Support/              PrivateFiles
config/business.php     Datos del negocio y bancarios para el PDF
resources/views/pdf/    Plantillas del PDF
```

Convenciones:

- FormRequests: los `Update*` extienden a los `Store*`; PUT exige todo y PATCH valida solo lo que
  llega (`sometimes`).
- Las validaciones que dependen de varios campos van en `after()` (montos, fechas de entrega,
  productos desactivados).
- Mensajes y atributos de validación en español dentro de cada FormRequest.
- `OrdersController::transaction()` envuelve la transacción de BD y mantiene los archivos en orden.

## Bitácora de cambios

Trabajo hecho hasta el 1 de diciembre de 2026 (el repo aún no tiene commits).

1. **Clientes:** `CustomersController` con `apiResource`, FormRequests y pruebas.
2. **Cotizaciones:** `OrdersController` con partidas, cálculo de totales en el servidor y archivos
   de arte; pruebas.
3. **Productos y catálogos:** controllers, requests y pruebas de productos, categorías y unidades;
   409 si están en uso.
4. **Subtotal por m²:** medidas en cm convertidas a m, solo cuando hay ancho y alto; cálculo exacto
   con `BigDecimal`.
5. **Máximo de `decimal(10,2)`** para subtotales y total.
6. **Pagos:** modelo, `PaymentRequest`, `PaymentsController` (rutas shallow) y anticipo opcional al
   crear la cotización.
7. **Historial:** filtros, búsqueda y paginación en `GET /orders`, con lo pagado de cada cotización.
8. **Fotos de producto** (migración `add_photo_to_products`) en disco privado con URLs firmadas,
   pensado para R2 en producción.
9. **Archivos de arte al disco privado** con `PrivateFiles` y el comando `artworks:move-to-private`.
10. **Entregas:** `delivery` en crear/editar cotización, `GET /stations`, modelos de transporte.
11. **Estaciones:** `stations` pasa de `transport_system_id`/`line`/`color` a `transport_line_id`
    (migración `2026_12_02_000000`); sync corregido para guardar estaciones con su línea.
12. **Sync de estaciones:** Cablebús desde la capa 10 (antes la 1, que es "Metro Líneas"),
    paginación y reintentos; migración `2026_12_02_000001` que borra las líneas falsas de Cablebús.
13. **Cuota de entrega** de $25 por debajo de $500 (migración `2026_12_02_000002`).
14. **PDF de cotizaciones** con dompdf en el disco privado y descarga por API.
15. **Clientes:** `email` opcional y `phone` obligatorio (migración `2026_12_02_000003`); la búsqueda
    de cotizaciones también encuentra por teléfono.
16. **Estado al crear según el anticipo:** sin anticipo la orden nace "Pendiente de pago" (1); con
    anticipo solo puede ser 2, 3, 4 o 5. Catálogo de 6 estados con IDs fijos en `OrderStatusSeeder`.
17. **Productos por medidas:** `products.requires_dimensions` (migración `2026_12_04_000000`). Solo
    esos productos piden ancho y alto en la orden y se cobran por m²; los demás, cantidad × precio.
18. **Agregar/quitar productos desde el detalle de la orden** (frontend): usa `PATCH /orders/{id}`
    (multipart con `_method=PATCH`) con la lista completa de partidas; no hubo cambios en la API.
19. **Partidas guardadas conservan su forma de cobro** al editar (por m² si tienen ancho y alto) aunque
    su producto cambie de "por medidas"; `OrderItemFactory` ahora es por pieza (`withDimensions()`).
20. **Estado al liquidar** (frontend): si un pago deja el saldo en 0, un modal pregunta el estado
    (2 a 5) y lo guarda con `PATCH /orders/{id}`.
21. **Una orden pagada no puede quedar en "Pendiente de pago"** al editar (422 en `order_status_id`).
    El selector del detalle deshabilita esa opción cuando no hay saldo.
22. **Búsqueda de clientes por nombre o teléfono** (`Customer::scopeMatching`, usado en `/customers` y
    `/orders`): cada palabra en cualquier campo y el teléfono comparado solo por dígitos. El frontend
    filtra igual con `matchesCustomer` (`lib/format.js`).
23. **nginx `client_max_body_size 15M`** en `docker/nginx.conf`: el default de 1 MB rechazaba con 413
    (sin CORS) las fotos y archivos de arte más grandes.
24. **Subidas de más de 1 MB a R2 se congelaban:** Guzzle manda `Expect: 100-Continue` desde 1 MB y
    la subida se quedaba esperando. El disco `r2` ahora usa `http.expect=false` y timeouts (10 s de
    conexión, 60 s en total) para fallar con error en vez de colgarse.
25. **"Se cotiza por medidas" sale de la unidad:** ya no se captura por producto. Se cotiza por medidas
    si la unidad es m² (por símbolo, `Unit::SQUARE_METER_SYMBOL`; en la BD de desarrollo es el id 2).
    Migración `2026_12_07_000000` quita `products.requires_dimensions`; la API lo sigue mandando
    calculado, así que las órdenes del frontend no cambiaron. `ProductForm` quitó el switch y muestra un
    aviso al elegir m².
26. **Solo usuarios autorizados:** `users.is_active` (default false, migración `2026_12_07_000001`;
    todos los usuarios existentes quedaron sin acceso) y middleware `active` en las rutas protegidas.
    Login responde 403 `inactive_user` y el registro ya no da token. Se activa a mano en la BD.
27. **Teléfono de clientes normalizado:** solo dígitos y los últimos 10 (sin lada `+52`), al crear y
    editar (`Customer::normalizePhone`); menos de 10 dígitos → 422. Migración `2026_12_07_000002`
    normalizó los existentes (irreversible). El frontend manda el teléfono ya normalizado.
28. **Eliminar órdenes desde el frontend** (detalle y menú de cada fila del historial). La API ya
    existía (`DELETE /orders/{id}`, 409 si tiene pagos); solo cambió su mensaje a "orden"/"Cancelada".
29. **Eliminar órdenes con pagos:** `DELETE /orders/{id}` ya no responde 409; borra también los
    pagos de la orden. El frontend avisa en la confirmación cuánto se pagó.
30. **Subtotal redondeado a múltiplo de $5:** `OrderItem::calculateSubtotal` redondea a centavos y
    luego hacia arriba al múltiplo de $5 (`PRICE_STEP`, `roundUpToStep`): 149.99 → 150, 151 → 155.
    El máximo de `decimal(10,2)` y la cuota de entrega se revisan con el subtotal ya redondeado. Las
    partidas guardadas antes no cambian hasta que se editen las partidas de su orden. Igual en el
    frontend (`orderSchema.js`), que muestra el cálculo sin redondear junto al subtotal.
31. **Editar partidas desde el detalle** (producto, medidas, cantidad, precio, notas, arte). Sin
    cambios en la API: `PATCH /orders/{id}` ya sincronizaba la lista completa por `id`. Se agregaron
    pruebas de edición en `OrderItemsEditTest` (conserva arte y costo, cambio de producto, medidas
    obligatorias, reemplazo de arte, total menor que lo pagado). En el frontend, `AddItemDialog` pasó
    a `ItemDialog` (agregar y editar).
32. **Dashboard (inicio):** `GET /dashboard` (`DashboardController`) con cobrado/vendido de hoy, ayer,
    el mes y el mismo tramo del mes pasado, por cobrar, 30 días, métodos de pago, productos más
    vendidos, órdenes en curso, últimas órdenes y próximas entregas. La fecha la manda el navegador.
    Pruebas en `tests/Feature/Dashboard/DashboardApiTest.php`. En el frontend, `pages/Dashboard`.
33. **Imagen de ejemplo en el PDF:** columna con la foto de cada producto, incrustada como miniatura
    JPEG desde el disco privado (`InvoiceGenerator::productPhotos`); "Sin imagen" si no tiene o no se
    puede leer. Pruebas en `InvoicesTest` (describe "imagen de ejemplo de los productos").
34. **Búsqueda sin tildes y en partidas:** `App\Support\Search` normaliza en SQL (`replace` + `lower`,
    igual en SQLite, MySQL y PostgreSQL) y en PHP. `Order::scopeMatching` (historial) busca cada
    palabra en el cliente o en las partidas (nombre del producto o notas); `Customer::scopeMatching`
    también ignora tildes. En PostgreSQL además corrige que `like` distinguía mayúsculas.
35. **Teléfono único:** migración `2026_12_21_000001_make_customer_phone_unique` (si hay repetidos se
    detiene y los lista, para resolverlos a mano) y `Rule::unique` en Store/UpdateCustomerRequest
    sobre el teléfono normalizado. `CustomerFactory` genera teléfonos con `unique()`.

Incidentes:

- **1 de diciembre de 2026 — pérdida y recuperación del backend.** Un mal manejo de git borró
  todo el trabajo (el repo no tenía commits). Se reconstruyó reproduciendo en orden las ediciones
  de las sesiones de trabajo guardadas y se verificó contra la BD original `neongonz_pos`: el
  esquema que generan las migraciones es idéntico y `migrate:status` marca las 23 como corridas.
  Lo que nunca se había reescrito (migraciones de julio, `AuthController`, `SyncStations`, seeders)
  se rehízo a partir de su contenido conocido; se agregó `logout`, que faltaba, y `AuthApiTest`.
- Al principio se corrió Pint sobre carpetas completas y reformateó archivos ajenos
  (`AuthController`, `SyncStations`, `StationSyncService`, `GetUserRequest`, factories,
  `ExampleTest`). Sin historial de git no se pudo revertir; los cambios son solo de formato.
- La migración de estaciones borró las 947 estaciones mal formadas de desarrollo; se regeneraron
  con el sync.

## Pendientes y problemas conocidos

- **Datos bancarios:** llenar `BANK_*` en `.env`; mientras tanto el PDF dice "Datos bancarios
  pendientes de configurar".
- **Color del PDF:** `BUSINESS_BRAND_COLOR` es `#FF0000`, equivalente al `--brand` del frontend,
  que está marcado como placeholder.
- **Producción:**
  - configurar `PRIVATE_FILES_DISK=r2` y las variables `R2_*`;
  - correr `php artisan migrate`, `php artisan app:sync-stations` y, si había archivos de arte en
    el disco público, `php artisan artworks:move-to-private`.
- **RTP y transporte concesionado** sin estaciones: sus capas no traen línea (usan `ruta`).
- **Búsqueda sin acentos:** `GET /stations` no distingue mayúsculas en PostgreSQL (`ilike`), pero sí
  acentos ("zocalo" no encuentra "Zócalo").
- **Mayúsculas en PostgreSQL:** las búsquedas de clientes y cotizaciones usan `like`, que en
  PostgreSQL distingue mayúsculas.
- **`composer audit`:** al instalar dependencias se reportaron 38 avisos de seguridad en 10 paquetes
  (preexistentes); no se han revisado.
- **Velocidad de las pruebas:** la generación del PDF hace que tarden ≈20 s; se podría desactivar
  fuera de `InvoicesTest`.
- **Montos de la cuota de entrega:** son constantes en `Order` y están repetidos en el frontend;
  se podrían mover a configuración y exponer por API.
