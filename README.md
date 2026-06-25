# Warehouse Stock Reservation API

A Symfony REST API that simulates reserving stock across multiple warehouses. The system determines optimal warehouse allocation when a customer places an order, minimising the number of warehouses used and shipping distance.

---

## Requirements

- [Docker](https://docs.docker.com/get-docker/) ≥ 24
- [Docker Compose](https://docs.docker.com/compose/install/) ≥ 2.20

---

## Setup & Running

### 1. Clone the repository

```bash
git clone <repository-url>
cd <repository-directory>
```

### 2. Start the containers

```bash
docker compose up -d --build
```

This starts four services: `php` (PHP 8.3-FPM), `nginx` (web server on port 8080), `db` (PostgreSQL 16 on port 5432), and `rabbitmq` (RabbitMQ on ports 5672 and 15672).

### 3. Set up the database

```bash
docker compose exec php php bin/console doctrine:database:create --if-not-exists
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

### 4. Load sample data

```bash
docker compose exec php php bin/console doctrine:fixtures:load --no-interaction
```

The API is now available at **http://localhost:8080**.

### 5. Start the message worker

Order cancellation triggers asynchronous recalculation via RabbitMQ. Start the worker to process these messages:

```bash
docker compose exec php php bin/console messenger:consume async --limit=100 -vv
```

Run this in a separate terminal. The RabbitMQ management UI is available at **http://localhost:15672** (login: `app` / `secret`).

---

## Resetting the Database

```bash
docker compose exec php php bin/console doctrine:database:drop --force --if-exists
docker compose exec php php bin/console doctrine:database:create
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec php php bin/console doctrine:fixtures:load --no-interaction
```

---

## Running Tests

```bash
# Set up the test database (first time only)
docker compose exec php php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec php php bin/console doctrine:migrations:migrate --env=test --no-interaction

# Run all tests
docker compose exec php php bin/phpunit

# Unit tests only
docker compose exec php php bin/phpunit tests/Service

# Functional tests only
docker compose exec php php bin/phpunit tests/Controller
```

Tests use a `sync` transport in the test environment — the RabbitMQ worker is not required for tests to run.

---

## Design Decisions

**Allocation strategy**
When an order is placed, the system finds the optimal combination of warehouses to fulfil it. Rules in priority order:
1. Minimise the number of warehouses used — fewer warehouses means lower fulfilment cost
2. Among combinations using the same number of warehouses, prefer those closest to the delivery address
3. Among warehouses at equal distance, prefer the one with least leftover stock after fulfilling — to avoid fragmenting inventory. Leftover quality is measured by counting fully emptied warehouse slots first, then total remaining units.

**Partial reservation**
If some products in an order are unavailable but others are, the order is marked as `partially_reserved` and the available products are reserved. The response includes a `missing` array listing unavailable items. If no products can be fulfilled at all, the order is rejected with `422`.

**Asynchronous recalculation via RabbitMQ**
When an order is cancelled, reserved stock is released and a `RecalculateReservationsMessage` is dispatched to RabbitMQ. A background worker consumes the message and re-runs the allocation algorithm for all currently reserved orders. If a more optimal allocation is found (fewer warehouses), the reservation is updated and a history record with action `reallocated` is written. Using a message queue means the cancellation response is instant — recalculation happens asynchronously without blocking the API. In production, the worker would run as a supervised background service. For testing, the `sync` transport is used so the handler runs immediately during tests.

**Geocoding and distance**
Warehouse and order delivery addresses are geocoded on save using the [Nominatim](https://nominatim.openstreetmap.org/) API (OpenStreetMap, free, no API key required). Resolved coordinates are stored in the database. Distance between warehouse and delivery address is calculated at query time using the Haversine formula — accurate great-circle distance with no external API calls.

**Stock reservation vs stock quantity**
The `warehouse_stock` table holds the actual available quantity. Reservations are tracked separately in `order_reservations`. When an order ships, reserved quantities are deducted from `warehouse_stock` and the reservation records are removed. This separation ensures reserved stock cannot be double-allocated.

**Reservation history**
Reservation records are never deleted — when an order is shipped, cancelled, or reallocated, the reservation is moved to `reservation_history` with an `action` field (`reserved`, `shipped`, `cancelled`, `reallocated`). This provides a full audit trail of all stock movements without losing data.

**Sample data**
Fixtures include four warehouses across Lithuania (Vilnius, Kaunas, Klaipėda, Šiauliai) with real coordinates, five products with SKUs, and stock levels designed to demonstrate all scenarios: full reservation from a single warehouse, reservation split across warehouses, partial reservation due to insufficient stock, and recalculation after cancellation.

---

## Patterns Used

**Repository pattern** — all database access goes through repository classes (`OrderRepository`, `WarehouseStockRepository`, etc.), keeping query logic out of controllers and services.

**Service layer pattern** — business logic lives exclusively in services (`OrderService`, `AllocationService`, `RecalculationService`). Controllers are thin — they handle HTTP input/output only and delegate everything else.

**Message/Handler pattern** — post-cancellation recalculation is modelled as a command message (`RecalculateReservationsMessage`) dispatched to a handler (`RecalculateReservationsHandler`). This decouples the cancellation action from the recalculation side effect.

**Strategy pattern** — `AllocationService` encapsulates the warehouse allocation algorithm behind a single `allocate()` method. The algorithm can be swapped or extended without touching `OrderService` or any controller.

---

## API Documentation

Base URL: `http://localhost:8080`

All endpoints accept and return `application/json`. No authentication required.

---

### POST `/api/orders`

Creates a new order and reserves stock across warehouses.

#### Request

```json
{
  "deliveryAddress": "Gedimino pr. 9, Vilnius, Lithuania",
  "items": [
    { "sku": "LAPTOP-STAND-01", "quantity": 2 },
    { "sku": "MOUSE-WL-01", "quantity": 1 }
  ]
}
```

| Field | Required | Description |
|---|---|---|
| `deliveryAddress` | Yes | Full delivery address, geocoded on creation |
| `items` | Yes | Non-empty array of products to order |
| `items[].sku` | Yes | Product SKU |
| `items[].quantity` | Yes | Quantity requested |

#### Responses

`201 Created` — order fully reserved.
```json
{
  "id": 1,
  "status": "reserved",
  "deliveryAddress": "Gedimino pr. 9, Vilnius, Lithuania",
  "items": [
    { "sku": "LAPTOP-STAND-01", "quantity": 2 },
    { "sku": "MOUSE-WL-01", "quantity": 1 }
  ],
  "reservations": [
    { "warehouse": "Vilnius Central Warehouse", "sku": "LAPTOP-STAND-01", "quantity": 2 },
    { "warehouse": "Vilnius Central Warehouse", "sku": "MOUSE-WL-01", "quantity": 1 }
  ],
  "createdAt": "2026-06-25T13:36:54+00:00"
}
```

`201 Created` — order partially reserved (some items unavailable).
```json
{
  "id": 2,
  "status": "partially_reserved",
  "deliveryAddress": "Gedimino pr. 9, Vilnius, Lithuania",
  "items": [
    { "sku": "LAPTOP-STAND-01", "quantity": 2 },
    { "sku": "KB-MECH-01", "quantity": 5 }
  ],
  "reservations": [
    { "warehouse": "Vilnius Central Warehouse", "sku": "LAPTOP-STAND-01", "quantity": 2 }
  ],
  "missing": [
    { "sku": "KB-MECH-01", "requested": 5, "available": 0 }
  ],
  "createdAt": "2026-06-25T13:37:00+00:00"
}
```

`422 Unprocessable Entity` — no products can be fulfilled.
```json
{
  "error": "Order cannot be fulfilled with current stock levels."
}
```

`400 Bad Request` — invalid payload.
```json
{
  "error": "Validation failed",
  "violations": ["deliveryAddress and items are required"]
}
```

---

### POST `/api/orders/{id}/ship`

Ships an order — deducts reserved quantities from warehouse stock and marks the order as shipped.

#### Responses

`200 OK`
```json
{
  "id": 1,
  "status": "shipped",
  "deliveryAddress": "Gedimino pr. 9, Vilnius, Lithuania",
  "items": [{ "sku": "LAPTOP-STAND-01", "quantity": 2 }],
  "reservations": [],
  "createdAt": "2026-06-25T13:36:54+00:00"
}
```

`404 Not Found` — order not found.

`422 Unprocessable Entity` — order is not in reserved status.
```json
{
  "error": "Only reserved orders can be shipped."
}
```

---

### POST `/api/orders/{id}/cancel`

Cancels an order, releases reserved stock, and dispatches an asynchronous recalculation job via RabbitMQ.

#### Responses

`200 OK`
```json
{
  "id": 1,
  "status": "cancelled",
  "deliveryAddress": "Gedimino pr. 9, Vilnius, Lithuania",
  "items": [{ "sku": "LAPTOP-STAND-01", "quantity": 2 }],
  "reservations": [],
  "createdAt": "2026-06-25T13:36:54+00:00"
}
```

`404 Not Found` — order not found.

`422 Unprocessable Entity` — order cannot be cancelled.
```json
{
  "error": "Only reserved orders can be cancelled."
}
```

---

### GET `/api/warehouses`

Returns all warehouses with current stock levels.

#### Response

`200 OK`
```json
[
  {
    "id": 1,
    "name": "Vilnius Central Warehouse",
    "address": "Kalvarijų g. 125, Vilnius, Lithuania",
    "stock": [
      { "sku": "LAPTOP-STAND-01", "name": "Laptop Stand", "quantity": 10 },
      { "sku": "MOUSE-WL-01", "name": "Wireless Mouse", "quantity": 5 }
    ]
  }
]
```

---

### GET `/api/products`

Returns all products.

#### Response

`200 OK`
```json
[
  { "id": 1, "name": "Laptop Stand", "sku": "LAPTOP-STAND-01" },
  { "id": 2, "name": "Wireless Mouse", "sku": "MOUSE-WL-01" }
]
```
