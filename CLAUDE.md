# Neón Gonz POS — Backend (Laravel)

API del punto de venta de Neón Gonz (letreros de neón). El frontend (React + Vite) vive en
`../react-neongonz-pos` y consume esta API en `http://localhost:8000/api` desde otro origen (CORS).

Código, mensajes de validación, comentarios y nombres de pruebas en **español**.

## Stack

PHP 8.4 · Laravel 13 · Sanctum (tokens Bearer) · PostgreSQL en desarrollo, SQLite en memoria en
pruebas · `brick/math` para dinero · `barryvdh/laravel-dompdf` · Pest 4 · Pint · Disco privado
`local` en desarrollo y Cloudflare R2 (`league/flysystem-aws-s3-v3`) en producción.

## Comandos

```bash
php artisan serve                     # http://localhost:8000/api
php artisan db:seed                   # unidades y estados de cotización
php artisan app:sync-stations         # estaciones de transporte desde la API de CDMX

# Pruebas: el PHP de esta máquina no carga pdo_sqlite, así que `php artisan test` falla
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/pest --filter=Invoices

# Formato: solo los archivos tocados, nunca carpetas completas ni --dirty (ver abajo)
vendor/bin/pint app/Http/Controllers/OrdersController.php
```

## Reglas importantes

- **El repo no tiene commits** (todo está sin seguimiento en git). No hay forma de revertir: no
  uses `git stash`, `git checkout`, `git clean` ni nada destructivo. Por lo mismo, `pint --dirty`
  formatea todo el repo; pasa los archivos explícitamente.
- La BD de desarrollo original es `neongonz_pos` y es la fuente de verdad del esquema. No la
  modifiques para pruebas.
- Dinero siempre con `BigDecimal` (nunca `float`), redondeo `RoundingMode::HalfUp` a centavos.
  Columnas `decimal(10,2)`: máximo $99,999,999.99 (`StoreOrderRequest::MAX_MONEY`). Los montos
  salen como string con 2 decimales (`"1500.00"`).
- Subtotales, total y `unit_cost` los calcula el servidor; nunca se aceptan del cliente.

## Modelo de datos

`?` = admite nulos.

| Tabla | Columnas | Notas |
|---|---|---|
| `customers` | first_name, last_name, email?, phone | `phone` obligatorio: se guardan solo dígitos y los últimos 10 (`Customer::normalizePhone`, mutador del modelo y `prepareForValidation`; descarta `+52`); menos de 10 dígitos → 422. **Único** (índice en BD y `Rule::unique` sobre el número ya normalizado: "55 1234-5678" choca con "5512345678"; 422 "Ya hay un cliente con este teléfono."). `email` opcional y único entre los que lo tienen. |
| `orders` | customer_id, order_date, order_status_id, total, delivery_fee | "Cotización"/"orden". `total` = productos + `delivery_fee`. |
| `order_statuses` | name, description? | Catálogo con IDs fijos (`OrderStatus::NAMES`, `OrderStatusSeeder`): 1 Pendiente de pago, 2 Por confirmar diseño, 3 En proceso, 4 Lista para entrega, 5 Finalizada, 6 Cancelada. |
| `order_items` | order_id, product_id, quantity, width, height, unit_price, unit_cost, subtotal, notes?, artwork_file_path? | "Partidas". Medidas en cm; 0 si el producto no se cotiza por medidas. |
| `payments` | order_id, amount, payment_date, method, reference?, notes? | Métodos en `Payment::METHODS`. |
| `products` | product_category_id, unit_id, name, sku?, description?, photo?, price?, cost?, is_active | `photo` es ruta en el disco privado. La API agrega `requires_dimensions` (calculado, no es columna): true si su unidad es m². |
| `product_categories` | name, description?, is_active | |
| `units` | name, symbol | |
| `deliveries` | order_id, station_id, delivery_datetime | Sin timestamps. Una por cotización en la API. |
| `stations` | name, transport_line_id | Generado por `app:sync-stations`. |
| `transport_lines` | line_number, color?, transport_system_id | `color` solo en Metro. |
| `transport_systems` | name, icon? | Metro, Metrobús, RTP, Trolebús, Tren Ligero, Cablebús. |
| `invoices` | order_id, file_path | PDF de la cotización; uno por cotización. |

```
Customer 1─* Order *─1 OrderStatus
Order 1─* OrderItem *─1 Product *─1 ProductCategory
                              └──*─1 Unit
Order 1─* Payment
Order 1─* Delivery *─1 Station *─1 TransportLine *─1 TransportSystem
Order 1─* Invoice
```

En `Order` las relaciones se llaman `customer`, `status` (no `order_status`), `items`, `payments`;
`delivery()` e `invoice()` son `HasOne` (la primera entrega y el último PDF) y `deliveries()` /
`invoices()` las `HasMany`.

## Reglas de negocio

**Subtotal de una partida (`OrderItem::calculateSubtotal`)**
- Depende de si el producto **se cotiza por medidas**: su unidad tiene símbolo `m²`
  (`Unit::SQUARE_METER_SYMBOL`, se identifica por símbolo porque los ids varían entre bases). No se
  captura en el producto; la API lo expone como `requires_dimensions` (accessor de `Product`, carga la
  unidad). Si se cambia el símbolo de esa unidad desde Unidades, sus productos dejan de ir por medidas.
  - **true:** ancho y alto (cm) son obligatorios y > 0 (`StoreOrderRequest::validateDimensions`,
    422 en `items.N.width`/`items.N.height`); subtotal `(ancho/100) × (alto/100) × cantidad × precio`.
  - **false:** no se piden; si llegan se ignoran y se guardan en 0. Subtotal `cantidad × precio`.
- **Redondeo:** el subtotal se redondea a centavos (mitad hacia arriba) y luego **hacia arriba al
  múltiplo de $5** (`OrderItem::PRICE_STEP`, `roundUpToStep`): 149.99 → 150, 151 → 155, 10 → 10. El
  máximo de `decimal(10,2)` y la cuota de entrega usan el subtotal ya redondeado (el mayor que cabe es
  $99,999,995). Igual en el frontend (`orderSchema.js`).
- Al editar, una partida guardada que **conserva su producto** se cobra como se guardó
  (`OrderItem::chargedByArea`: tiene ancho y alto), aunque el producto haya cambiado de "por medidas" o
  no (`UpdateOrderRequest::itemByArea`). Las partidas nuevas o que cambian de producto usan el valor
  actual del producto.
- Historia: `2026_12_04_000000` agregó la columna `products.requires_dimensions` y
  `2026_12_07_000000` la quitó al pasar la regla a la unidad.
- Al editar, una partida conserva su `unit_cost` si no cambia de producto.
- Cada subtotal y el total deben caber en `decimal(10,2)`; si una partida se pasa, ese error basta y
  no se repite en el total.

**Cuota de entrega (`Order::deliveryFeeFor`)**
- $25.00 (`Order::DELIVERY_FEE`) si hay entrega **y** los productos suman menos de $500.00
  (`Order::DELIVERY_FEE_BELOW`); con $500 exactos no se cobra. Se guarda en `delivery_fee` y entra
  en `total`.
- Se recalcula al crear y cuando cambian partidas o entrega; cambiar solo el estado no la recalcula.
  Las cotizaciones anteriores a la cuota no se recalcularon.
- Los montos están repetidos en el frontend (`DELIVERY_FEE_NOTE`): si cambian, cambia ambos.

**Estado al crear (`OrderStatus::allowedOnCreate`, validado en `StoreOrderRequest`)**
- Sin anticipo, la orden solo puede crearse como **1 Pendiente de pago**.
- Con anticipo, solo **2 Por confirmar diseño, 3 En proceso, 4 Lista para entrega o 5 Finalizada**
  (nunca 1 ni 6). Si no se cumple: 422 en `order_status_id`.
- Solo aplica al crear; al editar (`PATCH /orders/{id}`) se puede cambiar a cualquier estado, salvo
  que una orden **pagada** (pagado >= total) no puede quedar en **1 Pendiente de pago**: 422 en
  `order_status_id` (`UpdateOrderRequest::validateStatusWhenPaid`). Solo se revisa si la petición
  manda `order_status_id`, con el total nuevo si también cambian partidas o entrega.
- El frontend replica la regla (`allowedStatusIds` en `orderSchema.js`); si cambia, cambia ambos.

**Pagos**
- Anticipo opcional al crear (`payment` en `POST /orders`); sin fecha toma la de la cotización.
- La suma de pagos no puede pasar del total; al editar un pago, ese pago no cuenta contra el saldo.
- Al editar la cotización, el nuevo total no puede quedar por debajo de lo pagado.

**Entregas**
- `delivery` opcional: `{ station_id, delivery_datetime: "YYYY-MM-DD HH:MM" }` (acepta la `T`).
- Al editar: sin `delivery` no se toca; con datos se asigna/cambia; con `null` (o vacío en multipart)
  se quita. Se rechazan llaves de más (p. ej. `order_id`).
- No puede ser antes de la fecha de la cotización.
- La hora se guarda tal como se captura (local, sin zona; `APP_TIMEZONE` es UTC).

**Productos y catálogos**
- No se cotiza un producto desactivado; una partida existente sí puede conservarlo al editar.
- `DELETE` responde **409** si está en uso (producto con partidas, categoría o unidad con productos).
- `GET /product-categories` devuelve solo activas; `?all=1` todas.

**Eliminar una cotización:** se borran con ella partidas, archivos de arte, pagos, entrega y PDF
(no hay 409 por pagos).

## API

Todo bajo `/api`; salvo `register` y `login`, requiere `Authorization: Bearer <token>`. Errores de
validación: 422 estándar de Laravel en español (llaves como `items.0.product_id`).

**Usuarios autorizados (`users.is_active`, default false):** solo los activos usan la app. Se activa
**a mano en la BD** (no hay formulario; no es asignable en masa): `UPDATE users SET is_active = 1
WHERE email = '…';`. El middleware `active` (`AppHttpMiddlewareEnsureUserIsActive`, alias en
`bootstrap/app.php`) va junto a `auth:sanctum` en todas las rutas salvo `logout`, y responde 403
`{ message, code: "inactive_user" }`. `login` responde lo mismo sin crear token (la contraseña se
revisa antes, así que un 401 no revela si la cuenta existe). `register` crea la cuenta inactiva y no
devuelve token. En pruebas, `User::factory()` es activo; `->inactive()` para lo contrario.

| Método | Ruta | Notas |
|---|---|---|
| GET | `/dashboard?date=YYYY-MM-DD` | Inicio (`DashboardController`, invocable). `date` = "hoy" del navegador (default: hoy del servidor). Devuelve `today`, `yesterday`, `month` (del 1 a hoy), `previous_month` (mismo tramo), cada uno con `collected` (pagos por `payment_date`, incluidas canceladas), `payments_count`, `orders_count`, `sold`, `average_ticket` (órdenes por `order_date`, sin canceladas); `receivable` (saldo de no canceladas); `daily` (30 días con ceros); `payment_methods` y `top_products` (5) del mes; `pipeline` (estados 1–4); `recent_orders` (8); `upcoming_deliveries` (hoy + 6 días, sin canceladas). |
| POST | `/register` | Crea la cuenta inactiva: `{ user, message }`, sin token. |
| POST | `/login`, `/logout` | Devuelve/revoca el token. `login` da 403 `inactive_user` si la cuenta no está autorizada. |
| GET | `/user` | |
| CRUD | `/customers` | `?search=` nombre, apellido, correo o teléfono (`Customer::scopeMatching`: cada palabra en cualquier campo, sin distinguir mayúsculas ni tildes con `App\Support\Search`; si parece teléfono, solo dígitos: "55 1234-56" encuentra "5512345678"). |
| CRUD | `/products` | `?active=`, `?product_category_id=`, `?search=` (nombre o SKU). Foto por multipart. |
| CRUD | `/product-categories`, `/units` | |
| GET | `/order-statuses`, `/payment-methods` | `payment-methods`: `[{ value, label }]`. |
| GET | `/orders` | Paginado. `?customer_id=`, `?order_status_id=`, `?from=`, `?to=`, `?payment_status=pending\|paid`, `?search=` (`Order::scopeMatching`: folio `#12`; teléfono del cliente por dígitos; o cada palabra en el cliente o en alguna partida —producto o notas—, sin distinguir mayúsculas ni tildes), `?per_page=` (máx. 100). |
| POST | `/orders` | `items[]`, `payment` y `delivery` opcionales. Multipart si hay archivos de arte. |
| GET | `/orders/{id}` | Detalle con cliente, estado, partidas, pagos, `paid` y entrega. |
| PUT/PATCH | `/orders/{id}` | PUT: todo (partidas que no vengan se eliminan; `items.*.id` identifica las existentes). PATCH: solo lo que venga. |
| DELETE | `/orders/{id}` | Ver reglas. |
| GET | `/orders/{id}/invoice` | Descarga el PDF (ver abajo). |
| GET/POST | `/orders/{id}/payments` | |
| GET/PUT/PATCH/DELETE | `/payments/{id}` | Rutas *shallow*. |
| GET | `/stations` | `?search=` (cada palabra), `?transport_system_id=`, `?transport_line_id=`, `?limit=` (30, máx. 100). |

**Multipart al editar:** PHP no procesa archivos en PUT/PATCH; se envía `POST` con `_method=PUT`
(o `PATCH`).

**Agregar, editar y quitar productos de una orden** (detalle en el frontend): `POST /orders/{id}` con
`_method=PATCH` y la lista completa en `items`. Las partidas con `id` se actualizan con lo que llega
(el frontend las reenvía tal cual; sin `notes` quedan en null; el archivo de arte se conserva si no
llega otro), las nuevas se crean y las que faltan se eliminan con su archivo. Las partidas guardadas
conservan su forma de cobro (ver Reglas de negocio); se recalculan total y cuota y se regenera el PDF. Mínimo una
partida; el total no puede quedar por debajo de lo pagado. Pruebas: `OrderItemsEditTest`.
En multipart `null` viaja como cadena vacía y los booleanos como `1`/`0`.

**CORS:** `config/cors.php` expone `Content-Disposition` para que el frontend lea el nombre del PDF.

## Archivos privados

Todo lo subido vive en el disco de `PRIVATE_FILES_DISK`, vía `App\Support\PrivateFiles`
(`disk()`, `diskName()`, `url($path)` → URL firmada de `PRIVATE_FILES_URL_TTL` minutos o `null`).

| Archivo | Carpeta | En el JSON |
|---|---|---|
| Foto de producto (jpg/png/webp, 5 MB) | `products/` | `photo_url`; `photo` oculto. `remove_photo=1` la quita. |
| Arte de partida (jpg, png, webp, svg, pdf, ai, eps, cdr; 20 MB) | `artworks/` | `artwork_url`; `artwork_file_path` oculto. |
| PDF de la cotización | `invoices/` | No se expone; se descarga por `/orders/{id}/invoice`. |

- En local el disco usa `'serve' => true` (no hace falta `storage:link`); en R2 son URLs prefirmadas.
- Si una petición falla se borran los archivos subidos; los reemplazados se borran solo al confirmar
  la transacción (`OrdersController::transaction()`).

## PDF de cotizaciones

- `App\Services\InvoiceGenerator`:
  - `generate($order)`: genera el PDF (carta, DejaVu Sans con subconjunto) y lo guarda como
    `invoices/COT_{id}_{NOMBRE}_{APELLIDO}.pdf` (`fileName()`: mayúsculas, sin acentos, espacios ni
    símbolos). Si el nombre cambió, borra el archivo anterior.
  - `refresh($order)`: igual pero envuelto en `rescue()`. **Un error en la plantilla no se ve**: el
    PDF simplemente deja de regenerarse. Si el PDF "no se actualiza", revisa el log o llama a
    `generate()` / `html()` en una prueba.
  - `html($order)`: HTML del PDF, para probar su contenido.
- Se regenera al crear/editar la cotización y al crear/editar/borrar un pago.
- La descarga usa `Invoice::downloadName()` (= nombre del archivo guardado) y regenera el PDF si no
  existe o si su nombre no coincide con `fileName()` (archivos viejos `cotizacion-{id}.pdf`).
- Vistas: `resources/views/pdf/invoice.blade.php` (encabezado con logo `public/img/logo.png`
  incrustado en base64, nombre, contacto, folio, estatus y fecha; cliente; entrega; partidas;
  totales; pagos) y `resources/views/pdf/partials/bank-details.blade.php` (pie con datos bancarios).
- Columna "Imagen de ejemplo": la foto de cada producto se lee del disco privado y se incrusta como
  miniatura JPEG (lado mayor `InvoiceGenerator::PHOTO_SIZE` = 240 px, fondo blanco; requiere GD) porque
  dompdf no puede leer las URLs firmadas. Sin foto, o si no se puede leer, dice "Sin imagen".
  Cambiar la foto de un producto no regenera los PDF ya guardados.
- dompdf no entiende `oklch`: colores en hex (`BUSINESS_BRAND_COLOR`).

## Variables de entorno propias

| Variable | Para qué |
|---|---|
| `PRIVATE_FILES_DISK` | `local` (desarrollo) o `r2` (producción). |
| `PRIVATE_FILES_URL_TTL` | Minutos de las URLs firmadas (60). |
| `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_ENDPOINT` | Bucket privado de R2. |
| `BUSINESS_NAME`, `BUSINESS_PHONE`, `BUSINESS_EMAIL` | Encabezado del PDF. |
| `BUSINESS_BRAND_COLOR` | Color de acento del PDF en hex (`#FF0000`, placeholder). |
| `BANK_NAME`, `BANK_ACCOUNT_HOLDER`, `BANK_CLABE`, `BANK_ACCOUNT_NUMBER`, `BANK_CARD_NUMBER` | Pie del PDF; los vacíos no se muestran. |

Config: `config/filesystems.php` (`private_disk`, `private_url_ttl`, disco `r2`), `config/business.php`.

## Comandos de Artisan propios

- `app:sync-stations`: descarga sistemas, líneas y estaciones de la API de movilidad de CDMX
  (ArcGIS, `StationSyncService`); pagina de 1000 en 1000, 3 reintentos, idempotente. Capas: Metro 0
  (colores fijos en el servicio), Metrobús 2, RTP 4 (sin `linea`: no guarda estaciones), Trolebús 6,
  Tren Ligero 8, Cablebús 10 (la capa 1 es "Metro Líneas"). Transbordos: una fila por línea.
- `artworks:move-to-private [--from=public] [--dry-run]`: mueve archivos de arte del disco público al
  privado; idempotente.

## Estructura y convenciones

```
app/Console/Commands/   SyncStations, MoveArtworksToPrivate
app/Http/Controllers/   Customers, Products, ProductCategories, Units, Orders, Payments,
                        OrderStatuses, Stations, Auth
app/Http/Requests/      Store/UpdateCustomer, ProductRequest, ProductCategoryRequest, UnitRequest,
                        Store/UpdateOrder, PaymentRequest
app/Services/           InvoiceGenerator, Mobility/StationSyncService
app/Support/            PrivateFiles
config/business.php     Datos del negocio y bancarios para el PDF
resources/views/pdf/    Plantillas del PDF
```

- FormRequests: los `Update*` extienden a los `Store*`; PUT exige todo y PATCH valida solo lo que
  llega (`sometimes`). Validaciones entre campos en `after()`. Mensajes y atributos en español.
- Pruebas en `tests/Feature/**` (Pest). Helper `fakePrivateDisk()` en `tests/Pest.php`: simula el
  disco privado y firma URLs como `https://signed.test/{ruta}?expires={timestamp}`. Cada cotización
  creada en pruebas genera su PDF (la suite tarda ≈20 s).

## Historia relevante

- **1 dic 2026:** se perdió todo el backend por un mal manejo de git (sin commits) y se reconstruyó
  desde las sesiones guardadas; se verificó contra `neongonz_pos` (esquema idéntico, 23 migraciones
  corridas). Pint había reformateado archivos ajenos (`AuthController`, `SyncStations`,
  `StationSyncService`, `GetUserRequest`, factories, `ExampleTest`); solo cambios de formato.
- Migraciones de diciembre: `2026_12_02_000000` (estaciones → `transport_line_id`), `_000001`
  (borra líneas falsas de Cablebús), `_000002` (cuota de entrega), `_000003` (email opcional, phone
  obligatorio).

## Pendientes y problemas conocidos

- `DeleteFakeCablebusLinesTest` › "no hace nada si no existe Cablebús" falla (espera una fila en
  `transport_lines` y la tabla está vacía).
- Llenar `BANK_*` en `.env` (mientras, el PDF dice "Datos bancarios pendientes de configurar").
- `BUSINESS_BRAND_COLOR` y el `--brand` del frontend son placeholder.
- Producción: `PRIVATE_FILES_DISK=r2` + `R2_*`; correr `migrate`, `app:sync-stations` y, si aplica,
  `artworks:move-to-private`. El entrypoint corre `config:cache` al arrancar: tras cambiar variables
  hay que reiniciar o volver a desplegar. Se comprueba con `config('filesystems.private_disk')` en tinker
  (`Storage::disk('r2')` funciona aunque la app siga usando `local`). `docker/nginx.conf` limita el
  cuerpo a 15M (`client_max_body_size`, igual que `post_max_size`). El disco `r2` desactiva
  `Expect: 100-Continue` (`http.expect=false`): con él, las subidas de 1 MB o más se colgaban.
- RTP y transporte concesionado sin estaciones (sus capas usan `ruta`, no `linea`).
- `GET /stations` distingue acentos ("zocalo" no encuentra "Zócalo"); las búsquedas de clientes y
  cotizaciones usan `like`, que en PostgreSQL distingue mayúsculas.
- `composer audit`: 38 avisos en 10 paquetes, sin revisar.
- Las pruebas tardan por la generación del PDF; se podría desactivar fuera de `InvoicesTest`.
- La cuota de entrega son constantes en `Order` repetidas en el frontend; se podrían mover a config
  y exponer por API.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
