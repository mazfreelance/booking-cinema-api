# Cinema Booking API

A stateless backend for a cinema ticket-booking platform, built with **PHP 8.2+ and Laravel 11**. It covers the full booking journey — browsing and searching movies, reading reviews, drilling into cinemas/halls/showtimes, retrieving a seating plan, locking seats on a first-come-first-serve basis, adding food & beverage items, assembling a priced order, paying (simulated), and confirming a booking — while broadcasting live seat-status changes to every client viewing the same showtime.

All monetary amounts are in Nigerian Naira (NGN).

## Features

- **Catalog & discovery** — movies, movie details, reviews, full-text search, and navigation through locations → cinemas → halls → showtimes.
- **Seating plan** — per-showtime seat map with live availability.
- **First-come-first-serve seat locking** — atomic, single-winner locks backed by Redis (`SET NX PX`) with a 120s TTL and automatic expiry.
- **Real-time updates** — seat-status changes broadcast over WebSockets via Laravel Reverb, with a Redis pub/sub backplane so any API node's write reaches every subscriber.
- **Food & beverage** — add-on catalog included in order pricing.
- **Orders & payment** — order assembly with pricing, simulated payment (configurable outcome for deterministic testing), and booking confirmation.
- **Stateless** — every request is self-describing; customer identity is carried by a bearer token in the `Authorization` header. No server-side session is retained, so the API scales horizontally.
- **API documentation** — OpenAPI spec plus interactive Swagger UI via `l5-swagger`.

## Architecture

The system is split into three planes that scale independently:

1. **Stateless HTTP API plane** — Laravel app instances behind a load balancer. Any instance can serve any request; no sticky sessions.
2. **Shared state plane** — Redis (locks, ephemeral seat status, pub/sub backplane) and a relational database (durable catalog, orders, bookings).
3. **Real-time plane** — Reverb WebSocket nodes that fan messages out to subscribed clients, fed by the Redis pub/sub backplane.

Inside each Laravel instance the code is layered by domain:

- **Catalog** — movies, reviews, search, cinemas, halls, showtimes, seating-plan reads.
- **Lock service** — acquire / extend / release / expire seat locks.
- **Realtime service** — subscription auth, initial snapshot, and broadcast.
- **Order layer** — F&B catalog, order assembly/pricing, payment, and confirmation.

## Requirements

- PHP 8.2 or higher
- Composer
- MySQL (production) — SQLite `:memory:` is used for tests
- Redis (cache, queue, locks, and the pub/sub backplane)

## Getting Started

### Local setup

```bash
# Install dependencies
composer install

# Set up environment
cp .env.example .env
php artisan key:generate

# Configure DB and Redis credentials in .env, then run migrations
php artisan migrate --seed

# Start the API
php artisan serve
```

### Run with Docker

The repo ships with a `Dockerfile` and `docker-compose.yml` that run the API,
queue worker, scheduler, Reverb WebSocket server, and Redis. The stack does
**not** bundle a database — it connects to an existing MySQL/MariaDB container
attached to the `cinema-booking-api` network as `mysql` (step 4).

```bash
# 1. Create the .env. It is bind-mounted into every container, so it stays in
#    the project folder; the app container generates APP_KEY into it on first
#    boot if the value is empty.
cp .env.example .env

# 2. Point the connection settings at the compose service names:
#      DB_HOST=mysql      REDIS_HOST=redis      REVERB_HOST=reverb
#    (DB_HOST=mysql is the network alias for your external database.)

# 3. Build and start the stack (this also creates the network).
docker compose up -d --build

# 4. Attach your existing MySQL/MariaDB container to the network as `mysql`,
#    and make sure a `cinema_booking` database exists on it.
docker network connect cinema-booking-api <your-db-container> --alias mysql
```

On first boot the `app` container waits for the database, runs migrations and
seeders, and generates the Swagger docs. Host ports are remapped to avoid
collisions, so the services are reachable at:

| Service | URL |
|---------|-----|
| API | `http://localhost:9000/api/v1` |
| Swagger UI | `http://localhost:9000/docs` |
| OpenAPI spec | `http://localhost:9000/openapi.json` |
| Reverb (WebSocket) | `ws://localhost:9080` |

> Port mapping (host → container): API `9000→8000`, Reverb `9080→8080`,
> Redis `6380→6379`. The `.env` sets `DB_COLLATION=utf8mb4_unicode_ci` so the
> schema works on both MySQL 8 and MariaDB.

### Real-time server

Seat-status broadcasting requires the Reverb WebSocket server and a queue worker:

```bash
# WebSocket server
php artisan reverb:start

# Queue worker (TTL sweep, email recording, broadcasts)
php artisan queue:work
```

### Scheduler

Expired seat locks are swept by a scheduled command. Ensure the scheduler runs every minute in production:

```cron
* * * * * cd /path-to-app && php artisan schedule:run >> /dev/null 2>&1
```

## Configuration

Key environment variables (see `.env.example` for the full list):

| Variable | Purpose |
|----------|---------|
| `DB_*` | MySQL connection |
| `REDIS_*` | Redis connection for cache, queue, locks, and pub/sub |
| `BROADCAST_CONNECTION` | Set to `reverb` for WebSocket broadcasting |
| `REVERB_*` | Reverb app credentials and host/port |
| `REVERB_SCALING_ENABLED` | Enables the Redis backplane so broadcasts span all nodes |
| `PAYMENT_OUTCOME` | Simulated payment result: `succeed`, `fail`, or `random` |

## API

All endpoints are versioned under the `/api/v1` prefix.

### Public endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET | `/movies` | List movies |
| GET | `/movies/{movieId}` | Movie details |
| GET | `/movies/{movieId}/reviews` | Movie reviews |
| GET | `/search` | Search across the catalog |
| GET | `/locations/{locationId}/cinemas` | Cinemas in a location |
| GET | `/cinemas/{cinemaId}/halls` | Halls in a cinema |
| GET | `/showtimes` | List showtimes |
| GET | `/showtimes/{showtimeId}/seating-plan` | Seating plan for a showtime |
| POST | `/showtimes/{showtimeId}/subscribe` | Subscribe to realtime updates + initial snapshot |
| GET | `/fnb` | Food & beverage catalog |
| GET | `/bookings/{bookingReference}` | Retrieve a booking by reference |

### Customer-context endpoints

These require a valid bearer token in the `Authorization` header (resolved by the `customer.context` middleware):

| Method | Path | Description |
|--------|------|-------------|
| POST | `/showtimes/{showtimeId}/seats/{seatId}/lock` | Acquire a seat lock |
| POST | `/locks/{lockToken}/extend` | Extend a seat lock |
| DELETE | `/locks/{lockToken}` | Release a seat lock |
| POST | `/orders` | Assemble and price an order |
| POST | `/orders/{orderId}/payment` | Pay for an order (simulated) |
| POST | `/orders/{orderId}/confirm` | Confirm a booking |

### Interactive documentation

The OpenAPI spec is generated by `l5-swagger`. Under Docker it's generated
automatically on container start; to (re)generate it manually run:

```bash
php artisan l5-swagger:generate
```

Then browse it at (host port `9000` under Docker, `8000` with `artisan serve`):

- **Swagger UI** — `/docs` (e.g. `http://localhost:9000/docs`)
- **OpenAPI spec (JSON)** — `/openapi.json`

## Testing

The project uses [Pest](https://pestphp.com/). Tests run against an in-memory SQLite database.

```bash
php artisan test
# or
./vendor/bin/pest
```

## License

Open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
