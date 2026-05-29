# Fermachi API

Laravel 11 + PostgreSQL backend for **Fermachi**, an "Uber for tractors" marketplace
in the spirit of [HelloTractor](https://hellotractor.com/). Smallholder farmers book tractor
services from owners/operators; owners manage their fleet; the platform tracks bookings,
payments, messaging, and reviews.

**Target market: Azerbaijan.** Seed data uses Azerbaijani names, regions (Bakı, Gəncə,
Şəki, Lənkəran, …), AZN currency, +994 phone numbers, and crops common in Azerbaijan
(buğda, pambıq, üzüm, nar, …). Service & implement display names are in Azerbaijani
but slugs stay English so the API contract remains stable. Faker locale is `az_AZ`.

## Stack

- **PHP 8.3** / **Laravel 11**
- **PostgreSQL 16** (via Docker Compose)
- **Laravel Sanctum** for token-based auth
- **spatie/laravel-permission** for roles (`farmer`, `owner`, `operator`, `admin`)
- **knuckleswtf/scribe** for OpenAPI/Markdown docs
- **PHPUnit** for feature tests

## Domain at a glance

- `User` — single users table with a role (`farmer` / `owner` / `operator` / `admin`)
- `Farm` — farmer-owned plots with location and crop info
- `Tractor` — owner-owned equipment with rates, location, and a current operator
- `Implement` — attachments (plow, planter, sprayer, …) joined to tractors
- `Service` — service catalog (plowing, harvesting, transport, …)
- `Booking` — the core lifecycle: `pending → accepted → in_progress → completed` (with `declined` / `cancelled` branches)
- `Payment` — booking payments via a pluggable gateway (`PaymentGateway` interface; stub provider ships out-of-the-box)
- `Review` — bidirectional 1–5 star ratings tied to a booking
- `Conversation` + `Message` — in-app chat threaded against bookings
- `Notification` / `DeviceToken` — database notifications + push-token storage scaffold

## Quick start

```bash
# 1. install deps (already done if you cloned a fresh scaffold)
composer install

# 2. boot Postgres
docker compose up -d postgres

# 3. create the test database alongside the dev one
docker compose exec -T postgres psql -U hello_farmer -d hello_farmer \
  -c "CREATE DATABASE hello_farmer_test;"

# 4. migrate & seed demo data
php artisan migrate --seed

# 5. run the dev server
php artisan serve
```

The API listens on `http://localhost:8000/api`.

### Seeded demo accounts

All passwords are `password`.

| Role     | Email                          |
|----------|--------------------------------|
| Admin    | `admin@fermachi.test`       |
| Farmer   | `farmer@fermachi.test`      |
| Owner    | `owner@fermachi.test`       |
| Operator | `operator@fermachi.test`    |

### Quick smoke test

```bash
TOKEN=$(curl -s -X POST http://localhost:8000/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"farmer@fermachi.test","password":"password"}' \
  | jq -r '.token')

curl -s http://localhost:8000/api/auth/me -H "Authorization: Bearer $TOKEN" | jq
curl -s 'http://localhost:8000/api/tractors?lat=40.6828&lng=46.3606&radius_km=150' | jq '.data | length'
```

## Tests

```bash
# Requires hello_farmer_test database to exist
php artisan test
```

Coverage:
- `tests/Feature/Auth/RegistrationTest.php` — register, login, bad creds
- `tests/Feature/BookingFlowTest.php` — full happy path, cancel, decline, policy enforcement, review gating
- `tests/Feature/TractorDiscoveryTest.php` — availability filter, radius filter, service filter

## API documentation

```bash
php artisan scribe:generate
```

After generation:
- HTML: `http://localhost:8000/docs`
- OpenAPI: `http://localhost:8000/docs.openapi`
- Postman: `http://localhost:8000/docs.postman` (Scribe-generated) **or** the hand-curated collection at `docs/Fermachi.postman_collection.json`

Import the hand-curated collection into Postman — it auto-saves `farmer_token`, `owner_token`,
`booking_id`, etc. into collection variables so the requests chain together.

## API surface (high level)

| Group        | Method    | Path                                                |
|--------------|-----------|-----------------------------------------------------|
| Auth         | POST      | `/api/auth/register`                                |
|              | POST      | `/api/auth/login`                                   |
|              | GET       | `/api/auth/me`                                      |
|              | POST      | `/api/auth/logout`                                  |
| Catalog      | GET       | `/api/services`, `/api/implements`                  |
| Discovery    | GET       | `/api/tractors` (lat/lng/radius/service)            |
|              | GET       | `/api/tractors/{tractor}`                           |
| Farms        | apiRes.   | `/api/farms`                                        |
| Bookings     | GET/POST  | `/api/bookings`                                     |
|              | PATCH     | `/api/bookings/{id}/{accept,decline,start,complete,cancel}` |
|              | POST      | `/api/bookings/{id}/review`, `/payments`            |
| Owner        | apiRes.   | `/api/owner/tractors`                               |
| Messaging    | GET/POST  | `/api/conversations[/messages]`                     |
| Notifications| GET       | `/api/notifications`                                |
|              | POST/DEL  | `/api/device-tokens[/{id}]`                         |
| Admin        | GET       | `/api/admin/{users,bookings,payments,stats}`        |

## Payment gateway

Payments funnel through the `App\Services\Payment\PaymentGateway` interface (bound in
`AppServiceProvider`). The shipped `StubPaymentGateway` instantly marks payments
completed — swap in a real provider (Flutterwave, Stripe, M-Pesa Daraja, …) by
binding a new implementation:

```php
// AppServiceProvider::register
$this->app->bind(PaymentGateway::class, function () {
    return match (env('PAYMENT_PROVIDER', 'stub')) {
        'flutterwave' => new FlutterwaveGateway(/* ... */),
        default       => new StubPaymentGateway(),
    };
});
```

## Roadmap markers (not implemented)

- Real-time messaging transport (Reverb / Pusher) — DB tables are in place; controllers
  currently return REST responses only.
- Background dispatch of `Notification` records to push (Expo/FCM/APNS).
- Geospatial indexing — the current radius filter uses a haversine SQL expression. For
  scale, switch to PostGIS + a `GEOGRAPHY(POINT)` column.
- File uploads (tractor photos, avatars) — fields exist as URLs; wire in S3 / spatie/media-library.

## License

MIT.
