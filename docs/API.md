# REST API Documentation — CargoTrace

**CargoTrace** exposes a Laravel Sanctum-authenticated JSON REST API under the `/api` prefix (`routes/api.php`). All domain business rules, lifecycle state validations, SLA delay calculations, and customer isolation policies are shared with the web application via the Service Layer.

---

## 1. Base URLs & Authentication

- **Local Development**: `http://localhost:8000/api`
- **Production (Railway)**: `https://cargotrace-production-eeb7c991.up.railway.app/api`
- **Collection Resource Folder**: [`docs/CargoTrace Global Shipment Visibility & Tracking REST API/`](CargoTrace%20Global%20Shipment%20Visibility%20%26%20Tracking%20REST%20API/)

### Required Headers
```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <sanctum_access_token>
```

### Standard HTTP Status Codes
| Status Code | Meaning |
|---|---|
| `200 OK` | Request succeeded (read, update, delete, logout). |
| `201 Created` | Resource created successfully (register, shipment, tracking event, exception, carrier, location). |
| `401 Unauthorized` | Missing, invalid, or expired Sanctum Bearer token. |
| `403 Forbidden` | Authenticated user lacks required role or attempted to access another customer's shipment. |
| `404 Not Found` | Resource or endpoint does not exist. |
| `422 Unprocessable Entity` | FormRequest validation error or invalid shipment status transition / chronological rule violation. |

---

## 2. Authentication Endpoints

### `POST /api/register` (Public)
Registers a new **Customer** account and issues a Sanctum Bearer token. Public self-registration strictly enforces `role = customer`.
- **Body**:
  ```json
  {
    "name": "PT Pacific Logistics Indah",
    "email": "consignee@company.com",
    "password": "password123",
    "password_confirmation": "password123",
    "role": "customer"
  }
  ```
- **Response (`201`)**: `{ "message": "...", "access_token": "...", "token_type": "Bearer", "user": { ... } }`

### `POST /api/login` (Public)
Authenticates credentials and returns a Sanctum Bearer token.
- **Body**: `{ "email": "operator@cargotrace.test", "password": "password" }`
- **Response (`200`)**: `{ "message": "Authenticated successfully.", "access_token": "...", "token_type": "Bearer", "user": { ... } }`
- **Invalid Credentials (`422`)**: Validation error on `email`.

### `GET /api/user` (Protected) & `GET /api/me` (Protected)
Returns the authenticated user profile (`UserResource`).

### `POST /api/logout` (Protected)
Revokes the active Sanctum access token.

---

## 3. Shipments Endpoints

### `GET /api/shipments` (Protected — All Roles)
Returns a paginated list (`ShipmentResource` collection) scoped automatically by role (`customer` sees only own shipments; `admin`/`operator` see all).
- **Query Parameters**:
  - `search` — Matches shipment number, cargo type, customer name/email, carrier name/code
  - `status` — `created`, `booked`, `picked_up`, `in_transit`, `delivered`, `exception`, `cancelled`
  - `is_delayed` — `1` / `0` / `true` / `false`
  - `delay_severity` — `NONE`, `LOW`, `MEDIUM`, `HIGH`
  - `carrier_id`, `customer_id`, `origin_location_id`, `destination_location_id`
  - `has_exceptions` — `1` / `0`
  - `departure_from`, `departure_to`, `arrival_from`, `arrival_to` (`YYYY-MM-DD`)
  - `per_page` (default `15`)

### `POST /api/shipments` (Protected — `admin`, `operator`)
Creates a shipment with optional manifest items, evaluates initial ETA delay, and records audit + notification.
- **Body**:
  ```json
  {
    "customer_id": 3,
    "carrier_id": 1,
    "origin_location_id": 1,
    "destination_location_id": 2,
    "cargo_type": "Medical Equipment",
    "weight": 1200,
    "volume": 10,
    "expected_departure": "2026-12-01 08:00:00",
    "expected_arrival": "2026-12-08 18:00:00",
    "current_status": "created",
    "items": [
      { "item_name": "MRI Sensor Unit", "quantity": 2, "weight": 600, "description": "Shock-monitored crate" }
    ]
  }
  ```
- **Response (`201`)**: `{ "message": "Shipment created successfully.", "data": { ... } }`

### `GET /api/shipments/{id}` (Protected — `ShipmentPolicy::view`)
Returns full shipment details including `customer`, `carrier`, `origin_location`, `destination_location`, `items`, `tracking_events`, and `exceptions`. Returns `403` if a customer requests another customer's shipment.

### `PUT` / `PATCH /api/shipments/{id}` (Protected — `admin`, `operator`)
Updates shipment fields, validates status transition (including terminal reversal rules for `admin`), and re-evaluates ETA delay.

### `DELETE /api/shipments/{id}` (Protected — `admin` only)
Deletes the shipment and child records inside a database transaction with audit logging.

---

## 4. Historical Tracking Endpoints

### `GET /api/shipments/{id}/tracking` (Protected — `ShipmentPolicy::view`)
Returns the chronological list of historical `TrackingEventResource` checkpoints.

### `POST /api/shipments/{id}/tracking` (Protected — `admin`, `operator`)
Alias also available at `POST /api/shipments/{id}/tracking-events`. Appends a historical tracking checkpoint without overwriting prior events.
- **Body**:
  ```json
  {
    "status": "in_transit",
    "event_type": "checkpoint",
    "event_time": "2026-12-03 10:30:00",
    "location_id": 1,
    "latitude": 1.29027,
    "longitude": 103.85195,
    "description": "Vessel departed Singapore Anchorage.",
    "estimated_arrival": "2026-12-09 20:00:00"
  }
  ```
- **Validations**: Rejects invalid status transitions (`422`) and timestamps earlier than the latest recorded checkpoint (`422`).

---

## 5. Exception Management Endpoints

### `GET /api/shipments/{id}/exceptions` (Protected — `ShipmentPolicy::view`)
Lists operational exceptions ordered by `detected_at` descending.

### `POST /api/shipments/{id}/exceptions` (Protected — `admin`, `operator`)
Logs a new operational exception (`OPEN`), appends a tracking event, updates delay/status, notifies customer + staff, and writes audit log.
- **Allowed `type`**: `CUSTOMS_HOLD`, `WEATHER_DELAY`, `PORT_CONGESTION`, `DAMAGED`, `MISROUTED`, `DOCUMENTATION_ISSUE`
- **Allowed `severity`**: `LOW`, `MEDIUM`, `HIGH`, `CRITICAL`

### `PATCH /api/exceptions/{id}` (Protected — `admin`, `operator`)
Updates exception status (`OPEN -> INVESTIGATING -> RESOLVED`), severity, or notes.

### `POST /api/exceptions/{id}/investigate` (Protected — `admin`, `operator`)
Advances an `OPEN` exception to `INVESTIGATING` with optional `investigation_notes`.

### `POST /api/exceptions/{id}/resolve` (Protected — `admin`, `operator`)
Marks an exception `RESOLVED`, records `resolved_at`, and appends resolution notes.

---

## 6. Master Resources, Notifications & Audit Logs

| Method | Endpoint | Role Access | Description |
|---|---|---|---|
| `GET` | `/api/carriers` | All authenticated | List carriers (optional `?status=active`). |
| `POST` | `/api/carriers` | `admin` (`CarrierPolicy`) | Create carrier (`name`, `code`, `contact_info`, `status`). |
| `GET` | `/api/locations` | All authenticated | List global hubs (optional `?country=...`). |
| `POST` | `/api/locations` | `admin` (`LocationPolicy`) | Create location (`name`, `code`, `city`, `country`, `latitude`, `longitude`). |
| `GET` | `/api/notifications` | All authenticated | Paginated list of authenticated user's notifications. |
| `PUT` | `/api/notifications/{id}/read` | Owner only | Mark notification as read. |
| `GET` | `/api/audit-logs` | `admin` only | Paginated audit trail (`?action=`, `?entity_type=`). |
