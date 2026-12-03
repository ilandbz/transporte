# CLAUDE.md — Contexto del Proyecto
# Sistema de Transportes Shinhua · Para agentes IA

> Leer también: `SKILL.md` antes de generar cualquier código.

---

## Estado del proyecto

### ✅ BACKEND COMPLETADO Y VERIFICADO
- Rutas API `/api/v1/` con `auth:sanctum` y middleware `admin` (`EnsureUserIsAdmin`) para endpoints exclusivos de administrador ✅
- Auth móvil: `POST /api/v1/auth/login` → token Bearer ✅
- Modelos Eloquent completos (incluyendo `Branch`, `Package`, `Client`, `Lugar`, `Jornada`, `GpsTrack`, etc.) ✅
- Services (`SunatGreenterService`, `TicketService`, `AdminDashboardService`, `ClienteService`, `GpsTrackingService`, `SyncService`, `DniRucApiService`) ✅
- SUNAT Beta: Boletas/Facturas aceptadas (CDR code 0) ✅
- Certificado: `certs/cert.pem` ✅
- Jobs de procesamiento en cola (`SyncBatchJob`) para facturación asíncrona ✅
- Soporte Multi-Sucursal (Branches) manejado por Middleware y Sesión global para admins ✅
- Endpoints administrativos para Dashboard móvil (`shinhua_app`): dashboard KPI en SQL (`America/Lima`), jornadas activas con última posición GPS y resumen de cupos diarios de conductores ✅

### ✅ DASHBOARD WEB — FALCON BOOTSTRAP 5 ACTIVO
- Falcon v3.16.0 en `/public/vendor/falcon/` ✅
- `app.blade.php` carga assets Falcon correctamente ✅
- AppLayout.vue con navbar-vertical nativo de Falcon ✅
- Dashboard con cards KPI y iconos FontAwesome ✅
- Configuración → Usuarios CRUD (con asignación obligatoria de sucursal) ✅
- Configuración → Vehículos CRUD + toggle activo ✅
- Configuración → Rutas + Tarifas (tabla expandible) ✅
- Configuración → Sucursales CRUD ✅
- Operaciones → Encomiendas (CRUD y facturación de envíos) ✅
- Operaciones → Panel de Sincronización (para reintentar boletas offline o con errores) ✅
- Reportes → Liquidación de Caja (incluyendo boletos y encomiendas, con filtro de sucursal) ✅
- Top Navbar → Selector global de sucursal para Administradores ✅
- Login Falcon card-style ✅ (pendiente integración final si corresponde)

### ⚠️ ERROR MENOR CONOCIDO
- `window.AnchorJS is not a constructor` en theme.js — no afecta funcionalidad
- Fix: copiar `vendors/anchorjs/anchor.min.js` a `/public/vendor/falcon/vendors/anchorjs/`

---

## Stack Tecnológico DEFINITIVO

| Capa | Tecnología |
|---|---|
| Backend | Laravel 13 + PHP 8.4 |
| Auth API | Sanctum + token Bearer |
| Frontend CSS | **Falcon Bootstrap 5** (NO Tailwind para UI) |
| Frontend JS | Vue 3 + Inertia.js + `<script setup lang="ts">` |
| Iconos | FontAwesome 6 (vía Falcon vendors) |
| Modales | Bootstrap Modal nativo + SweetAlert2 |
| Sidebar | Falcon `navbar-vertical` nativo |
| SUNAT | Greenter (Beta verificado, cert.pem) |
| DB local | MySQL / SQLite (testing `:memory:`) |
| Package manager | **pnpm** o **yarn** — NUNCA npm |

---

## Estructura Falcon en `/public/vendor/falcon/`

```
css/
  theme.min.css          ← CSS principal (Bootstrap 5 + Falcon + FA incluidos)
js/
  config.js              ← cargar PRIMERO en <head>
  theme.js               ← cargar al final de <body>
  flatpickr.js
vendors/
  simplebar/             ← scroll sidebar
  bootstrap/             ← bootstrap.min.js
  popper/
  fontawesome/           ← all.min.js (FA6)
  anchorjs/              ← anchor.min.js (error conocido si falta)
  echarts/               ← gráficos
  flatpickr/
img/                     ← imágenes Falcon
```

## Orden correcto en app.blade.php

```html
<head>
  <script src="/vendor/falcon/vendors/simplebar/simplebar.min.js"></script>
  <script src="/vendor/falcon/js/config.js"></script>
  <link href="/vendor/falcon/vendors/simplebar/simplebar.min.css" rel="stylesheet">
  <link href="/vendor/falcon/css/theme.min.css" rel="stylesheet" id="style-default">
  @vite(...)
  @inertiaHead
</head>
<body>
  @inertia
  <script src="/vendor/falcon/vendors/popper/popper.min.js"></script>
  <script src="/vendor/falcon/vendors/bootstrap/bootstrap.min.js"></script>
  <script src="/vendor/falcon/vendors/anchorjs/anchor.min.js"></script>
  <script src="/vendor/falcon/vendors/is/is.min.js"></script>
  <script src="/vendor/falcon/vendors/fontawesome/all.min.js"></script>
  <script src="/vendor/falcon/vendors/lodash/lodash.min.js"></script>
  <script src="/vendor/falcon/js/theme.js"></script>
</body>
```

---

## Reglas para código Vue con Falcon

```
✅ USAR:  btn btn-primary, btn btn-success, card, table table-hover
✅ USAR:  badge bg-success, bg-danger, bg-warning
✅ USAR:  <i class="fas fa-bus"></i> para iconos
✅ USAR:  Swal.fire({...}) para confirmaciones
✅ USAR:  new bootstrap.Modal(ref) para modales
✅ USAR:  navbar-vertical, content, navbar-top (clases Falcon)

❌ NO:   clases Tailwind (bg-green-700, px-4, rounded-xl)
❌ NO:   CSS inline para layout (margin-left, position: fixed)
❌ NO:   emojis como iconos
❌ NO:   confirm() nativo del browser
```

---

## Credenciales

```
Admin:     usuario: admin              / Admin2026*  (email: admin@shinhua.pe)
Conductor: usuario: pedro.conductor    / Conductor2026*
Counter:   usuario: maria.counter      / Counter2026*
RUC SUNAT: 20603371292
SOL Beta:  20603371292MODDATOS / moddatos
```

---

## Errores resueltos

| Error | Solución |
|---|---|
| `routes/api.php` no existía | Creado + registrado en bootstrap/app.php |
| Sanctum no instalado | `composer require laravel/sanctum` |
| Greenter necesita .pem | `openssl pkcs12 -in cert.pfx -out cert.pem -nodes` |
| Sidebar duplicado | Reemplazar AppLayout.vue del starter kit |
| Modelos vacíos | Reescritos con fillable/casts/relaciones |
| Falcon sin iconos FA | Copiar vendors/fontawesome a public/vendor/falcon/vendors/ |
| AnchorJS error | Copiar vendors/anchorjs a public/vendor/falcon/vendors/ |

---

## Lógica de Negocio — Rutas y Tarifas

- **Ruta Principal:** Trayecto completo de origen a destino final (ej. Huánuco - Puños).
- **Tramos (Paradas intermedias):** Una ruta principal suele tener paradas (ej. Llata). Por eso, dentro de "Huánuco - Puños", se configuran tarifas para sub-trayectos (Huánuco → Llata, Llata → Puños) para pasajeros que suben o bajan a medio camino.
- **Clase:** Nivel de servicio ofrecido (ej. "normal", "vip"). Permite tener precios distintos para el mismo tramo físico dependiendo de la comodidad o tipo de vehículo.

## Lógica de Negocio — Sucursales (Branches)

- **Sucursal Asignada:** Los usuarios (`counter`, `conductor`) operan dentro de su sucursal fija asignada.
- **Admin Global:** El `admin` tiene un selector global en la barra superior (Top Navbar). La elección se guarda en la sesión (`active_branch_id`) y altera en tiempo real los registros que visualiza y emite (Reportes, Ventas, Encomiendas).
- Todos los pasajes (Tickets) y Encomiendas (Packages) almacenan obligatoriamente el `branch_id` de la sucursal activa al momento de la venta.

## Lógica de Negocio — Sincronización SUNAT (Jobs y Contingencias)

- Al emitir un pasaje/encomienda, si hay conexión, se envía a SUNAT. Si falla, o si se marca como "contingencia", se guarda como `sincronizado = false`.
- Existe un `SyncBatchJob` que procesa los documentos pendientes en segundo plano (`queue:work`).
- Si el Job falla, o por decisión administrativa, en el **Panel de Facturación** (SyncPanel) existe la opción "Forzar Sincronización Global" para reintentar masivamente la emisión de todos los documentos pendientes.

---

## Endpoints Administrativos Móvil (`/api/v1/admin/...`)

Todos los endpoints del Panel Administrador requieren `Authorization: Bearer <token>` (Sanctum) y rol estrictamente `admin` (middleware `admin`, devuelve `403 Forbidden` para `conductor`/`counter`). Todos los cálculos de fechas y "hoy" utilizan zona horaria **`America/Lima`** y todos los montos se devuelven como números (`float`/`double`, `JSON_PRESERVE_ZERO_FRACTION`), en español `snake_case`.

### `GET /api/v1/admin/dashboard`
- **Query opcional:** `?fecha=YYYY-MM-DD` (por defecto hoy en `America/Lima`).
- **Controlador / Servicio:** `AdminDashboardController@dashboard` → `AdminDashboardService::obtenerDashboard()`.
- **Respuesta JSON:**
  - `fecha`: fecha evaluada (`YYYY-MM-DD`).
  - `resumen_hoy`: `recaudacion_total`, `recaudacion_pasajes`, `recaudacion_encomiendas_pagadas`, `pasajes_emitidos`, `pasajes_anulados`, `encomiendas_registradas`, `encomiendas_en_transito`, `encomiendas_por_cobrar_cantidad`, `encomiendas_por_cobrar_monto` (excluye anulados de recaudación).
  - `comparativa_ayer`: `recaudacion_total_ayer`, `variacion_porcentual`.
  - `operacion`: `vehiculos_activos`, `jornadas_activas`, `conductores_activos`, `lugares_activos`, `lugares_total`.
  - `por_metodo_pago`: `efectivo`, `yape`, `plin`, `transferencia`.
  - `por_tipo_documento`: `BOLETA`, `FACTURA`, `TICKET_INTERNO` (cada uno con `cantidad` y `monto`).
  - `sunat_pendientes`: `cpe_pendientes_envio`, `cpe_rechazados`.
  - `ultimos_pasajes`: máximo 5 pasajes más recientes del día (`id`, `tipo_documento`, `numero_completo`, `nombre_pasajero`, `origen_tramo`, `destino_tramo`, `precio`, `metodo_pago`, `estado`, `emitido_en` en `-05:00`).

### `GET /api/v1/admin/jornadas/activas`
- **Controlador / Servicio:** `AdminDashboardController@jornadasActivas` → `AdminDashboardService::obtenerJornadasActivas()`.
- Devuelve todas las jornadas con `estado = 'activa'`, incluyendo `id`, `conductor` (`id`, `name`), `vehicle` (`id`, `placa`, `marca`, `modelo`), `iniciada_en` (ISO-8601 `-05:00`) y `ultima_posicion` (`lat`, `lng`, `velocidad_kmh`, `registrado_en`, o `null` si aún no registra GPS).

### `GET /api/v1/admin/conductores/resumen`
- **Query opcional:** `?fecha=YYYY-MM-DD` (por defecto hoy en `America/Lima`).
- **Controlador / Servicio:** `AdminDashboardController@resumenConductores` → `AdminDashboardService::obtenerResumenConductores()`.
- Devuelve la lista del estado del cupo diario de cada conductor (`conductor_id`, `nombre`, `tickets_emitidos`, `tickets_restantes`, `limite_tickets`, `monto_acumulado`, `monto_disponible`, `limite_monto`, `puede_vender`), excluyendo tickets anulados.

### Gestión de Usuarios (`/api/v1/admin/users` — exclusivo `admin`)
- **Controlador / Servicio:** `AdminUserController` → `UserManagementService` (`StoreUserRequest`, `UpdateUserRequest`, `UserResource`).
- `GET /api/v1/admin/users` — Lista usuarios con su sucursal (`?role=conductor|counter|admin`, `?search=texto`).
- `POST /api/v1/admin/users` — Crea usuario (`name`, `username` único `[a-z0-9._-]`, `email` opcional, `password` mín. 8, `role`, `branch_id` opcional).
- `GET /api/v1/admin/users/{user}` — Detalle del usuario.
- `PUT|PATCH /api/v1/admin/users/{user}` — Actualiza datos/rol/sucursal/contraseña (impide auto-degradarse; revoca tokens si se cambia rol o contraseña).
- `DELETE /api/v1/admin/users/{user}` — Elimina usuario y revoca sus tokens (impide eliminarse a sí mismo).

### Inicio de Sesión con `username` (`POST /api/v1/auth/login`)
- Acepta `{ "username": "admin", "password": "..." }` (y mantiene retrocompatibilidad con `email`).
- Devuelve `{ "token": "...", "user": { "id", "name", "username", "email", "role", "branch_id" } }`.
- `GET /api/v1/auth/me` también devuelve `username` y `branch_id`.

### Reglas de Negocio — Conductores
- Topes diarios configurables en `config/transporte.php` (`CONDUCTOR_MAX_TICKETS_DIA=10`, `CONDUCTOR_MAX_MONTO_DIA=600.00`), aplicados en `TicketService::validarLimitesConductor()` exclusivamente para `role === 'conductor'`.
- Los conductores solo acceden a sus operaciones normales de ventas/encomiendas/jornadas y reciben `403 Forbidden` en cualquier ruta `/api/v1/admin/*`.

### Filtros retrocompatibles en `GET /api/v1/tickets` y `GET /api/v1/packages`
Sin filtros devuelven el array plano habitual (hasta 200 registros). Soportan opcionalmente:
- `?mine=1` (filtra por `user_id` autenticado)
- `?fecha=YYYY-MM-DD` (día completo en `America/Lima`)
- `?desde=YYYY-MM-DD&hasta=YYYY-MM-DD` (rango inclusivo en `America/Lima`)
- `?estado=...` (ej. `confirmado`, `anulado`, `en_transito`, `entregado`)
- `?limit=50` (1 a 500; por defecto 200)

---

## Rutas API Actuales (`routes/api.php`)

```php
Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login']);
});

Route::prefix('v1')->middleware('auth:sanctum')->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/change-password', [AuthController::class, 'changePassword']);

    // Catálogo
    Route::get('routes', [CatalogController::class, 'routes']);
    Route::get('vehicles', [CatalogController::class, 'vehicles']);
    Route::get('branches', [CatalogController::class, 'branches']);
    Route::get('conductores', [CatalogController::class, 'conductores']);

    Route::get('ubigeo/departamentos', [UbigeoController::class, 'departamentos']);
    Route::get('ubigeo/departamentos/{departamento}/provincias', [UbigeoController::class, 'provincias']);
    Route::get('ubigeo/provincias/{provincia}/distritos', [UbigeoController::class, 'distritos']);

    // Lugares
    Route::get('lugares', [LugarController::class, 'index']);

    // Jornadas (GPS simplificado)
    Route::get('jornadas', [JornadaController::class, 'index']);
    Route::post('jornadas', [JornadaController::class, 'store']);
    Route::patch('jornadas/{jornada}/cerrar', [JornadaController::class, 'cerrar']);
    Route::post('jornadas/{jornada}/gps', [JornadaController::class, 'storeGps']);
    Route::get('jornadas/{jornada}/gps', [JornadaController::class, 'gps']);

    // Panel Administrador (solo rol admin)
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('dashboard', [AdminDashboardController::class, 'dashboard']);
        Route::get('jornadas/activas', [AdminDashboardController::class, 'jornadasActivas']);
        Route::get('conductores/resumen', [AdminDashboardController::class, 'resumenConductores']);

        // Gestión de usuarios (control total exclusivo admin)
        Route::get('users', [AdminUserController::class, 'index']);
        Route::post('users', [AdminUserController::class, 'store']);
        Route::get('users/{user}', [AdminUserController::class, 'show']);
        Route::put('users/{user}', [AdminUserController::class, 'update']);
        Route::patch('users/{user}', [AdminUserController::class, 'update']);
        Route::delete('users/{user}', [AdminUserController::class, 'destroy']);
    });

    Route::get('admin/routes', [RouteManagementController::class, 'index']);
    Route::post('admin/routes', [RouteManagementController::class, 'store']);
    Route::patch('admin/routes/{route}/toggle', [RouteManagementController::class, 'toggleActivo']);
    Route::post('admin/routes/{route}/tariffs', [RouteManagementController::class, 'storeTariff']);
    Route::put('admin/routes/tariffs/{tariff}', [RouteManagementController::class, 'updateTariff']);
    Route::delete('admin/routes/tariffs/{tariff}', [RouteManagementController::class, 'destroyTariff']);

    Route::get('admin/lugares', [LugarController::class, 'adminIndex']);
    Route::post('admin/lugares', [LugarController::class, 'store']);
    Route::patch('admin/lugares/{lugar}/toggle', [LugarController::class, 'toggle']);

    // Viajes (manifiestos)
    Route::get('trips', [TripController::class, 'index']);
    Route::post('trips', [TripController::class, 'store']);
    Route::get('trips/{trip}', [TripController::class, 'show']);
    Route::patch('trips/{trip}/close', [TripController::class, 'close']);
    Route::patch('trips/{trip}/start', [TripController::class, 'start']);
    Route::get('trips/{trip}/seats', [TripController::class, 'seats']);
    Route::get('trips/{trip}/tickets', [TripController::class, 'tickets']);
    Route::get('trips/{trip}/packages', [TripController::class, 'packages']);
    Route::get('trips/{trip}/gps', [TripController::class, 'gps']);
    Route::post('trips/{trip}/gps', [GpsController::class, 'store']);

    // Pasajes (soporta ?mine=1, ?fecha=, ?desde=, ?hasta=, ?estado=, ?limit=)
    Route::get('tickets', [TicketController::class, 'index']);
    Route::get('tickets/resumen-conductor', [TicketController::class, 'resumenConductor']);
    Route::post('tickets', [TicketController::class, 'store']);
    Route::get('tickets/{ticket}', [TicketController::class, 'show']);
    Route::get('tickets/{ticket}/pdf', [TicketController::class, 'pdf']);
    Route::patch('tickets/{ticket}/anular', [TicketController::class, 'anular']);

    // Encomiendas (soporta ?mine=1, ?fecha=, ?desde=, ?hasta=, ?estado=, ?limit=)
    Route::get('packages', [PackageController::class, 'index']);
    Route::post('packages', [PackageController::class, 'store']);
    Route::get('packages/{package}/qr', [PackageController::class, 'qr']);
    Route::patch('packages/{package}/deliver', [PackageController::class, 'deliver']);
    Route::patch('packages/{package}', [PackageController::class, 'update']);
    Route::patch('packages/{package}/anular', [PackageController::class, 'anular']);

    // Sincronización offline
    Route::post('sync/batch', [SyncController::class, 'batch']);
    Route::get('sync/status', [SyncStatusController::class, 'status']);
    Route::get('sync/errors', [SyncStatusController::class, 'errors']);

    // Consulta identidad
    Route::get('consulta/dni/{dni}', [ConsultaController::class, 'dni']);
    Route::get('consulta/ruc/{ruc}', [ConsultaController::class, 'ruc']);

    // Rutas de prueba SUNAT — eliminar en producción
    Route::prefix('test')->group(function () {
        Route::get('sunat/conexion', [TestSunatController::class, 'conexion']);
        Route::post('sunat/boleta/{ticket}', [TestSunatController::class, 'boleta']);
    });
});
```
