# Entity-Relationship Diagram (ERD) & Database Schema — CargoTrace

This document describes the normalized relational database schema of **CargoTrace**, derived directly from the migration files in `database/migrations/`.

---

## 1. Entity-Relationship Diagram (Mermaid)

```mermaid
erDiagram
    USERS ||--o{ SHIPMENTS : "owns (customer_id)"
    USERS ||--o{ TRACKING_EVENTS : "logs (created_by)"
    USERS ||--o{ SHIPMENT_EXCEPTIONS : "reports (reported_by)"
    USERS ||--o{ NOTIFICATIONS : "receives (user_id)"
    USERS ||--o{ AUDIT_LOGS : "performs (user_id)"
    USERS ||--o{ PERSONAL_ACCESS_TOKENS : "authenticates (tokenable)"

    CARRIERS ||--o{ SHIPMENTS : "transports (carrier_id)"

    LOCATIONS ||--o{ SHIPMENTS : "origin (origin_location_id)"
    LOCATIONS ||--o{ SHIPMENTS : "destination (destination_location_id)"
    LOCATIONS ||--o{ TRACKING_EVENTS : "checkpoint (location_id)"

    SHIPMENTS ||--o{ SHIPMENT_ITEMS : "contains (shipment_id)"
    SHIPMENTS ||--o{ TRACKING_EVENTS : "tracks (shipment_id)"
    SHIPMENTS ||--o{ SHIPMENT_EXCEPTIONS : "encounters (shipment_id)"
    SHIPMENTS ||--o{ NOTIFICATIONS : "triggers (shipment_id)"

    USERS {
        bigint id PK
        string name
        string email UK
        timestamp email_verified_at
        string password
        string role "admin | operator | customer"
        string remember_token
        timestamps created_at_updated_at
    }

    CARRIERS {
        bigint id PK
        string name
        string code UK "SCAC / IATA code"
        text contact_info
        string status "active | inactive"
        timestamps created_at_updated_at
    }

    LOCATIONS {
        bigint id PK
        string name
        string code "UN/LOCODE"
        string city
        string country
        decimal latitude "10,7"
        decimal longitude "10,7"
        timestamps created_at_updated_at
    }

    SHIPMENTS {
        bigint id PK
        string shipment_number UK
        bigint customer_id FK
        bigint carrier_id FK
        bigint origin_location_id FK
        bigint destination_location_id FK
        string cargo_type
        decimal weight "12,2"
        decimal volume "12,2"
        datetime expected_departure
        datetime expected_arrival
        datetime estimated_arrival
        string current_status
        boolean is_delayed
        integer delay_hours
        string delay_severity "NONE | LOW | MEDIUM | HIGH"
        text delay_reason
        timestamps created_at_updated_at
    }

    SHIPMENT_ITEMS {
        bigint id PK
        bigint shipment_id FK
        string item_name
        integer quantity
        decimal weight "10,2"
        text description
        timestamps created_at_updated_at
    }

    TRACKING_EVENTS {
        bigint id PK
        bigint shipment_id FK
        string status
        string event_type
        datetime event_time
        bigint location_id FK
        decimal latitude "10,7"
        decimal longitude "10,7"
        text description
        bigint created_by FK
        timestamps created_at_updated_at
    }

    SHIPMENT_EXCEPTIONS {
        bigint id PK
        bigint shipment_id FK
        string type "CUSTOMS_HOLD | WEATHER_DELAY | etc"
        string severity "LOW | MEDIUM | HIGH | CRITICAL"
        string status "OPEN | INVESTIGATING | RESOLVED"
        text description
        datetime detected_at
        datetime resolved_at
        bigint reported_by FK
        timestamps created_at_updated_at
    }

    NOTIFICATIONS {
        bigint id PK
        bigint user_id FK
        bigint shipment_id FK
        string title
        text message
        datetime read_at
        timestamps created_at_updated_at
    }

    AUDIT_LOGS {
        bigint id PK
        bigint user_id FK
        string action
        string entity_type
        bigint entity_id
        json old_values
        json new_values
        timestamps created_at_updated_at
    }
```

---

## 2. Domain Tables Specification

### 2.1 `users`
- **Migration**: `0001_01_01_000000_create_users_table.php`
- **Purpose**: Stores user identities, credentials, and RBAC roles.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK, Auto Increment)
  - `name` (`VARCHAR(255)`)
  - `email` (`VARCHAR(255)`, Unique)
  - `email_verified_at` (`TIMESTAMP`, Nullable)
  - `password` (`VARCHAR(255)`, Bcrypt hashed)
  - `role` (`VARCHAR(255)`, Default `'customer'`, Indexed) — Allowed values: `'admin'`, `'operator'`, `'customer'`
  - `remember_token` (`VARCHAR(100)`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)

### 2.2 `carriers`
- **Migration**: `2026_11_23_090001_create_carriers_table.php`
- **Purpose**: Master directory of freight carriers (maritime shipping lines, air cargo forwarders, rail operators).
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `name` (`VARCHAR(255)`)
  - `code` (`VARCHAR(30)`, Unique, Indexed)
  - `contact_info` (`TEXT`, Nullable)
  - `status` (`VARCHAR(30)`, Default `'active'`, Indexed)
  - `created_at`, `updated_at` (`TIMESTAMP`)

### 2.3 `locations`
- **Migration**: `2026_11_23_090002_create_locations_table.php`
- **Purpose**: Master directory of global ports, airports, and logistics hubs with geospatial coordinates.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `name` (`VARCHAR(255)`)
  - `code` (`VARCHAR(30)`, Indexed)
  - `city` (`VARCHAR(255)`, Indexed)
  - `country` (`VARCHAR(255)`, Indexed)
  - `latitude` (`DECIMAL(10,7)`, Nullable)
  - `longitude` (`DECIMAL(10,7)`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)
- **Composite Indexes**: `['country', 'city']`

### 2.4 `shipments`
- **Migrations**: `2026_11_23_090003_create_shipments_table.php`, `2026_11_23_100001_add_delay_reason_to_shipments_table.php`
- **Purpose**: Core aggregate entity representing a freight consignment, routing, schedule, lifecycle status, and deterministic SLA delay calculation.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `shipment_number` (`VARCHAR(50)`, Unique, Indexed)
  - `customer_id` (`BIGINT UNSIGNED`, FK -> `users.id`, `ON DELETE CASCADE`)
  - `carrier_id` (`BIGINT UNSIGNED`, FK -> `carriers.id`, `ON DELETE RESTRICT`)
  - `origin_location_id` (`BIGINT UNSIGNED`, FK -> `locations.id`, `ON DELETE RESTRICT`)
  - `destination_location_id` (`BIGINT UNSIGNED`, FK -> `locations.id`, `ON DELETE RESTRICT`)
  - `cargo_type` (`VARCHAR(255)`)
  - `weight` (`DECIMAL(12,2)`, Default `0`)
  - `volume` (`DECIMAL(12,2)`, Default `0`)
  - `expected_departure` (`DATETIME`)
  - `expected_arrival` (`DATETIME`)
  - `estimated_arrival` (`DATETIME`, Nullable)
  - `current_status` (`VARCHAR(50)`, Default `'booked'`, Indexed)
  - `is_delayed` (`BOOLEAN`, Default `false`, Indexed)
  - `delay_hours` (`INTEGER`, Default `0`)
  - `delay_severity` (`VARCHAR(30)`, Default `'none'`, Indexed)
  - `delay_reason` (`TEXT`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)
- **Composite Indexes**: `['customer_id', 'current_status']`, `['carrier_id', 'current_status']`, `['origin_location_id', 'destination_location_id']`

### 2.5 `shipment_items`
- **Migration**: `2026_11_23_090004_create_shipment_items_table.php`
- **Purpose**: Itemized cargo manifest belonging to a shipment.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `shipment_id` (`BIGINT UNSIGNED`, FK -> `shipments.id`, `ON DELETE CASCADE`, Indexed)
  - `item_name` (`VARCHAR(255)`)
  - `quantity` (`INTEGER`, Default `1`)
  - `weight` (`DECIMAL(10,2)`, Default `0`)
  - `description` (`TEXT`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)

### 2.6 `tracking_events`
- **Migration**: `2026_11_23_090005_create_tracking_events_table.php`
- **Purpose**: Append-only historical timeline of shipment checkpoints and geospatial updates.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `shipment_id` (`BIGINT UNSIGNED`, FK -> `shipments.id`, `ON DELETE CASCADE`)
  - `status` (`VARCHAR(50)`, Indexed)
  - `event_type` (`VARCHAR(50)`, Indexed)
  - `event_time` (`DATETIME`, Indexed)
  - `location_id` (`BIGINT UNSIGNED`, FK -> `locations.id`, `ON DELETE SET NULL`, Nullable)
  - `latitude` (`DECIMAL(10,7)`, Nullable)
  - `longitude` (`DECIMAL(10,7)`, Nullable)
  - `description` (`TEXT`, Nullable)
  - `created_by` (`BIGINT UNSIGNED`, FK -> `users.id`, `ON DELETE SET NULL`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)
- **Composite Indexes**: `['shipment_id', 'event_time']`

### 2.7 `shipment_exceptions`
- **Migration**: `2026_11_23_090006_create_shipment_exceptions_table.php`
- **Purpose**: Operational incident records with type, severity, and workflow state (`OPEN -> INVESTIGATING -> RESOLVED`).
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `shipment_id` (`BIGINT UNSIGNED`, FK -> `shipments.id`, `ON DELETE CASCADE`)
  - `type` (`VARCHAR(60)`, Indexed) — e.g. `CUSTOMS_HOLD`, `WEATHER_DELAY`, `PORT_CONGESTION`, `DAMAGED`, `MISROUTED`, `DOCUMENTATION_ISSUE`
  - `severity` (`VARCHAR(30)`, Default `'medium'`, Indexed)
  - `status` (`VARCHAR(30)`, Default `'open'`, Indexed)
  - `description` (`TEXT`)
  - `detected_at` (`DATETIME`, Indexed)
  - `resolved_at` (`DATETIME`, Nullable)
  - `reported_by` (`BIGINT UNSIGNED`, FK -> `users.id`, `ON DELETE SET NULL`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`)
- **Composite Indexes**: `['shipment_id', 'status']`

### 2.8 `notifications`
- **Migration**: `2026_11_23_090007_create_notifications_table.php`
- **Purpose**: In-app operational and consignee alerts for shipment milestones, delays, and exceptions.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `user_id` (`BIGINT UNSIGNED`, FK -> `users.id`, `ON DELETE CASCADE`)
  - `shipment_id` (`BIGINT UNSIGNED`, FK -> `shipments.id`, `ON DELETE CASCADE`, Nullable)
  - `title` (`VARCHAR(255)`)
  - `message` (`TEXT`)
  - `read_at` (`DATETIME`, Nullable, Indexed)
  - `created_at`, `updated_at` (`TIMESTAMP`)
- **Composite Indexes**: `['user_id', 'read_at']`

### 2.9 `audit_logs`
- **Migration**: `2026_11_23_090008_create_audit_logs_table.php`
- **Purpose**: Immutable audit trail capturing actors, actions, target entities, and JSON before/after snapshots.
- **Columns**:
  - `id` (`BIGINT UNSIGNED`, PK)
  - `user_id` (`BIGINT UNSIGNED`, FK -> `users.id`, `ON DELETE SET NULL`, Nullable)
  - `action` (`VARCHAR(50)`, Indexed)
  - `entity_type` (`VARCHAR(100)`, Indexed)
  - `entity_id` (`BIGINT UNSIGNED`, Nullable, Indexed)
  - `old_values` (`JSON`, Nullable)
  - `new_values` (`JSON`, Nullable)
  - `created_at`, `updated_at` (`TIMESTAMP`, `created_at` Indexed)
- **Composite Indexes**: `['entity_type', 'entity_id']`

---

## 3. Infrastructure & Auth Support Tables

| Table | Migration | Purpose |
|---|---|---|
| `password_reset_tokens` | `0001_01_01_000000_create_users_table.php` | Password reset token storage. |
| `sessions` | `0001_01_01_000000_create_users_table.php` | Database-backed web HTTP session state. |
| `cache` & `cache_locks` | `0001_01_01_000001_create_cache_table.php` | Weather response caching and atomic locks. |
| `jobs`, `job_batches`, `failed_jobs` | `0001_01_01_000002_create_jobs_table.php` | Asynchronous queue execution and failure tracking. |
| `personal_access_tokens` | `2026_11_23_080853_create_personal_access_tokens_table.php` | Laravel Sanctum Bearer access tokens for REST API authentication. |
