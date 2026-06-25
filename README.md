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

---

## Design Decisions

**Allocation strategy**
When an order is placed, the system finds the optimal combination of warehouses to fulfil it. Rules in priority order:
1. Minimise the number of warehouses used — fewer warehouses means lower fulfilment cost
2. Among combinations using the same number of warehouses, prefer those closest to the delivery address
3. Among warehouses at equal distance, prefer the one with least leftover stock after fulfilling — to avoid fragmenting inventory

**Order rejection**
If an order cannot be fully fulfilled, it is rejected entirely. Partial reservations are not supported — in a real system stock availability would be checked before the customer completes checkout.

**Cancellation and recalculation**
When an order is cancelled, reserved stock is released back to warehouses. The system then recalculates existing reservations for all reserved orders to determine whether a more optimal allocation is now possible with the freed stock.

**Geocoding and distance**
Warehouse and order delivery addresses are geocoded on save using the [Nominatim](https://nominatim.openstreetmap.org/) API (OpenStreetMap, free, no API key required). Resolved coordinates are stored in the database. Distance between warehouse and delivery address is calculated using the Haversine formula — no external API calls at query time.

**Stock reservation vs stock quantity**
The `warehouse_stock` table holds the actual available quantity. Reservations are tracked separately in `order_reservations`. When an order ships, reserved quantities are deducted from `warehouse_stock` and the reservation records are removed. This separation ensures reserved stock cannot be double-allocated.

**Reservation history**
Reservation records are never deleted — when an order is shipped, cancelled, or reallocated after a cancellation, the reservation is moved to a `reservation_history` table with an `action` field (`reserved`, `shipped`, `cancelled`, `reallocated`). This provides a full audit trail of all stock movements without losing any data.

**Sample data**
Fixtures include several warehouses across Lithuania, a set of products with SKUs, warehouse stock levels, and sample orders demonstrating all scenarios: full reservation, rejection due to insufficient stock, shipping, and cancellation with recalculation.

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
    "deliveryAddress": "Gedimino pr. 1, Vilnius, Lithuania",
    "items": [
        { "sku": "TSHIRT-RED-L", "quantity": 2 },
        { "sku": "MUG-BLACK", "quantity": 1 }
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
    "deliveryAddress": "Gedimino pr. 1, Vilnius, Lithuania",
    "items": [
        { "sku": "TSHIRT-RED-L", "quantity": 2 },
        { "sku": "MUG-BLACK", "quantity": 1 }
    ],
    "reservations": [
        { "warehouse": "Vilnius Warehouse", "sku": "TSHIRT-RED-L", "quantity": 2 },
        { "warehouse": "Kaunas Warehouse", "sku": "MUG-BLACK", "quantity": 1 }
    ]
}
```

`422 Unprocessable Entity` — insufficient stock to fulfil the order.
```json
{
    "error": "Order cannot be fulfilled",
    "missing": [
        { "sku": "TSHIRT-RED-L", "requested": 2, "available": 0 }
    ]
}
```

`400 Bad Request` — invalid payload.
```json
{
    "error": "Validation failed",
    "violations": ["items: This collection should contain 1 element or more."]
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
    "status": "shipped"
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

Cancels an order, releases reserved stock, and recalculates existing reservations.

#### Responses

`200 OK`
```json
{
    "id": 1,
    "status": "cancelled"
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
        "name": "Vilnius Warehouse",
        "address": "Kalvarijų g. 1, Vilnius, Lithuania",
        "stock": [
            { "sku": "TSHIRT-RED-L", "quantity": 10 },
            { "sku": "MUG-BLACK", "quantity": 5 }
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
    { "id": 1, "name": "T-Shirt Red Large", "sku": "TSHIRT-RED-L" },
    { "id": 2, "name": "Black Mug", "sku": "MUG-BLACK" }
]
```
