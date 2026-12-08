# System Architecture — CargoTrace

This document details the software architecture, module boundaries, business rule enforcement, and deployment topology of **CargoTrace — Global Shipment Visibility & Tracking Platform**.

---

## 1. Layered Architecture Overview

CargoTrace uses a strict **Layered Architecture** so that all domain rules, authorization policies, state transitions, and delay calculations behave identically across both the Blade web interface and the Sanctum REST API.

```
┌─────────────────────────────────────────────────────────────────────┐
│ 1. PRESENTATION & TRANSPORT LAYER                                   │
│    - Web: Blade Views + Tailwind CSS v4 + Vite + Leaflet.js         │
│    - API: JSON Responses via Eloquent API Resources                 │
└────────────────────────────────┬────────────────────────────────────┘
                                 │
┌────────────────────────────────▼────────────────────────────────────┐
│ 2. ROUTING, MIDDLEWARE & ACCESS CONTROL LAYER                       │
│    - routes/web.php & routes/api.php                                │
│    - Middleware: auth:web, auth:sanctum, SetLocale, role:*          │
│    - FormRequests (payload validation & gate checks)                │
│    - Policies (ShipmentPolicy, CarrierPolicy, LocationPolicy, etc.) │
└────────────────────────────────┬────────────────────────────────────┘
                                 │
┌────────────────────────────────▼────────────────────────────────────┐
│ 3. THIN CONTROLLERS LAYER                                           │
│    - app/Http/Controllers/Web/*                                     │
│    - app/Http/Controllers/Api/*                                     │
│    - Delegates domain processing to Service Layer                   │
└────────────────────────────────┬────────────────────────────────────┘
                                 │
┌────────────────────────────────▼────────────────────────────────────┐
│ 4. DOMAIN SERVICE LAYER (app/Services/*)                            │
│    - ShipmentService   (lifecycle, queries, KPI metrics, CRUD)      │
│    - TrackingService   (append-only events, chronological order)    │
│    - EtaService        (deterministic SLA delay & severity engine)  │
│    - ExceptionService  (incident reporting & OPEN->RESOLVED flow)   │
│    - WeatherService    (Open-Meteo HTTP client, caching, fallback)  │
└────────────────────────────────┬────────────────────────────────────┘
                                 │
┌────────────────────────────────▼────────────────────────────────────┐
│ 5. PERSISTENCE & INFRASTRUCTURE LAYER                               │
│    - Eloquent ORM Models (app/Models/*)                             │
│    - MySQL 8.0 / SQLite (testing), DB::transaction, AuditLog        │
└─────────────────────────────────────────────────────────────────────┘
```

---

## 2. Core Architectural Components

### 2.1 Middleware & Localization (`bootstrap/app.php`, `app/Http/Middleware/`)
- **`SetLocale`**: Registered in the `web` middleware group. Reads validated session locale (`en` or `id`) and invokes `App::setLocale()`. REST API routes (`routes/api.php`) bypass `SetLocale` so API contracts remain locale-independent.
- **`RoleMiddleware` (`role` alias)**: Verifies authenticated user's `role` against allowed role lists (`admin`, `operator`, `customer`), returning `403 Forbidden` (JSON for API requests, HTTP 403 abort for web requests).
- **Centralized API Exception Rendering**: Defined in `bootstrap/app.php` to intercept `ModelNotFoundException`, `NotFoundHttpException`, `AuthorizationException`, `AccessDeniedHttpException`, `AuthenticationException`, and `InvalidStatusTransitionException`, producing clean JSON error envelopes (`404`, `403`, `401`, `422`) without exposing stack traces.

### 2.2 Authorization & Multi-Tenant Isolation (`app/Policies/`)
- **`ShipmentPolicy`**:
  - `view`: Admins and Operators can view all shipments; Customers are strictly restricted to `$shipment->customer_id === $user->id`.
  - `create`, `update`, `addTrackingEvent`, `manageExceptions`: Restricted to `admin` and `operator`.
  - `delete`: Restricted to `admin`.
- **Service-Layer Scoping**: `ShipmentService::listShipments()` and `ShipmentService::getDashboardMetrics()` enforce `$query->where('customer_id', $user->id)` whenever `$user->isCustomer()` is true, ensuring manipulated filter query parameters cannot leak other tenants' shipments.

### 2.3 Shipment Lifecycle State Machine (`Shipment.php`, `ShipmentService.php`)
- Canonical forward progression:
  `CREATED -> BOOKED -> PICKED_UP -> IN_TRANSIT -> DELIVERED`
- Controlled exception/cancellation transitions:
  - Active shipments before delivery can transition to `CANCELLED`.
  - `IN_TRANSIT` can transition to `EXCEPTION`, and `EXCEPTION` can recover to `IN_TRANSIT` or complete as `DELIVERED`.
- **Invalid Transition Protection**: Any transition outside `Shipment::getAllowedTransitions($from)` throws `InvalidStatusTransitionException` (HTTP `422`).
- **Terminal Status Lock**: Once `DELIVERED`, transitions are blocked unless performed by an `admin` with `allow_terminal_reversal = true` and a `reversal_reason` of at least 10 characters, which writes a `terminal_status_reversal` audit log entry.

### 2.4 Append-Only Historical Tracking (`TrackingService.php`)
- New events are always inserted via `TrackingEvent::create(...)`; existing events are never mutated or overwritten.
- Enforces chronological order: `event_time` cannot be earlier than the latest existing tracking event and cannot exceed `now()->addMinutes(15)`.
- Automatically resolves missing coordinates from the linked `Location` node if `location_id` is provided.
- Computes current location dynamically via `Shipment::latestLocationEvent()`.

### 2.5 Deterministic ETA & SLA Delay Engine (`EtaService.php`)
- Compares `estimated_arrival` (or `now()` if overdue and undelivered) against `expected_arrival` using `config('cargotrace.delay_threshold_hours')` (configurable via `DELAY_THRESHOLD_HOURS`, default `12`).
- Severity classification based on excess hours beyond threshold:
  - `NONE`: delay hours $\le$ threshold
  - `LOW`: $0 < \text{excess} \le 6$ hours
  - `MEDIUM`: $6 < \text{excess} \le 24$ hours
  - `HIGH`: $\text{excess} > 24$ hours
- Persists `is_delayed`, `delay_hours`, `delay_severity`, and deterministic `delay_reason`.

### 2.6 Exception Lifecycle Workflow (`ExceptionService.php`)
- Supported canonical types: `CUSTOMS_HOLD`, `WEATHER_DELAY`, `PORT_CONGESTION`, `DAMAGED`, `MISROUTED`, `DOCUMENTATION_ISSUE`.
- Workflow: `OPEN -> INVESTIGATING -> RESOLVED`.
- Reporting an exception records `detected_at`, appends a corresponding `TrackingEvent`, escalates shipment delay/status if applicable, notifies both the customer and staff, and logs an `AuditLog` record.

### 2.7 External Weather & Geocoding Integration (`WeatherService.php`)
- Connects to Open-Meteo Forecast API (`WEATHER_API_BASE_URL`) and Open-Meteo Geocoding API (`GEOCODING_API_BASE_URL`) using Laravel `Http::timeout(...)`.
- Caches responses per rounded coordinate (`Cache::remember`) for `WEATHER_CACHE_TTL` seconds (default `900`).
- Wraps requests in `try/catch` handling `ConnectionException` and non-2xx responses by returning a safe `available: false` fallback structure so shipment detail pages never break when external APIs fail.

---

## 3. Frontend & Production Deployment Topology

- **UI Theme**: Tailwind CSS v4 (`@tailwindcss/vite`) configured with a Deep Violet (`#120b24` background, `#1c1236` surface, `#33215c` borders) and Modern Vibrant Pink (`#ec4899` / fuchsia gradients) theme, preserving distinct semantic colors (`emerald`, `amber`, `rose`).
- **Interactive Mapping**: Leaflet.js `1.9.4` with OpenStreetMap tiles (`https://tile.openstreetmap.org/{z}/{x}/{y}.png`) plotting origin, waypoints, incident markers, destination, and traveled/remaining polylines.
- **Authentication**: Manual email & password entry at `/login` (no quick-fill demo buttons), backed by Laravel session authentication on web and Sanctum Bearer tokens on `/api/*`.
- **Production Deployment (Railway)**: Defined in `nixpacks.toml` (PHP 8.2, Composer, Node 20, `npm run build`, `php artisan migrate --force && php artisan serve --host=0.0.0.0 --port=$PORT`) with HTTPS scheme enforcement in `AppServiceProvider::boot()`.
