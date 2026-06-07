# Fermachi API

Laravel 11 + PostgreSQL backend for **Fermachi**, a general **farmer/provider marketplace**.
Any user can both **buy** (book scheduled equipment/services or order goods) and **sell**
(publish listings) from a single account; the platform tracks bookings, orders, payments,
messaging, and reviews. Listings span equipment rental (tractors, harvesters, drones, …),
services & labor (plowing, agronomy, vet, transport, …), and goods sold by quantity
(seed, fertilizer, feed, produce, livestock).

**Target market: Azerbaijan.** Seed data uses Azerbaijani names, regions (Bakı, Gəncə,
Şəki, Lənkəran, …), AZN currency, +994 phone numbers, and crops common in Azerbaijan
(buğda, pambıq, üzüm, nar, …). Category display names are in Azerbaijani but slugs stay
English so the API contract remains stable. Faker locale is `az_AZ`.

## Stack

- **PHP 8.3** / **Laravel 11**
- **PostgreSQL 16** (via Docker Compose)
- **Laravel Sanctum** for token-based auth
- **spatie/laravel-permission** for roles (`member`, `operator`, `admin`)
- **knuckleswtf/scribe** for OpenAPI/Markdown docs
- **PHPUnit** for feature tests

## Domain at a glance

- `User` — every account is a `member` (can buy **and** sell); `operator` and `admin` are
  additional assignable roles. Authorization is ownership-based, not role-based.
- `Category` — unified taxonomy with a `type` (`rental` / `service` / `goods`) and a default
  price unit; drives forms and discovery filters.
- `Listing` — the single listable entity (provider-owned). `type` + `category_id` classify it;
  type-specific fields (make/horsepower, crew_size, variety/grade, …) live in a JSONB
  `attributes` column. Rentals/services carry location + price unit; goods carry quantity.
- `Farm` — a customer's plot (optional on a booking; bookings can also carry a free-form location).
- `Booking` — unified transaction. `kind=booking` is a scheduled rental/service job
  (`pending → accepted → in_progress → completed`, + `declined`/`cancelled`); `kind=order` is a
  goods purchase (quantity-based: `pending → accepted → completed`, no scheduling/operator).
  A self-dealing guard blocks transacting against your own listing.
- `Payment` — booking/order payments via a pluggable gateway (`PaymentGateway` interface; stub provider ships out-of-the-box)
- `Review` — bidirectional 1–5 star ratings tied to a booking; customer→provider reviews also rate the `Listing`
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

All passwords are `password`. Every account is a `member` except where noted; `demo@` both
sells listings and has bought a goods order.

| Account          | Email                       | Notes                                   |
|------------------|-----------------------------|-----------------------------------------|
| Admin            | `admin@fermachi.test`       | `admin` role                            |
| Operator         | `operator@fermachi.test`    | `operator` role (+ member)              |
| Provider-leaning | `owner@fermachi.test`       | lists a tractor rental + wheat-seed goods |
| Customer-leaning | `farmer@fermachi.test`      | has a farm; books the tractor            |
| Dual (buys+sells)| `demo@fermachi.test`        | lists a service + fertilizer, ordered seed |

### Quick smoke test

```bash
TOKEN=$(curl -s -X POST http://localhost:8000/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"demo@fermachi.test","password":"password"}' \
  | jq -r '.token')

curl -s http://localhost:8000/api/auth/me -H "Authorization: Bearer $TOKEN" | jq
curl -s 'http://localhost:8000/api/categories?type=service' | jq '.data | length'
curl -s 'http://localhost:8000/api/listings?type=goods' | jq '.data | length'
curl -s 'http://localhost:8000/api/listings?lat=40.6828&lng=46.3606&radius_km=150' | jq '.data | length'
```

## Tests

```bash
# Requires hello_farmer_test database to exist
php artisan test
```

Coverage:
- `tests/Feature/Auth/RegistrationTest.php` — register (as `member`), login, bad creds
- `tests/Feature/BookingFlowTest.php` — full happy path, cancel, decline, policy enforcement, review gating
- `tests/Feature/OrderFlowTest.php` — goods order lifecycle, stock draw-down, out-of-stock, `start` rejected for orders
- `tests/Feature/UnifiedAccountTest.php` — self-dealing blocked, one account both buys and sells
- `tests/Feature/ListingDiscoveryTest.php` — availability filter, radius filter, type filter, goods excluded from radius

## API documentation

```bash
php artisan scribe:generate
```

After generation:
- HTML: `http://localhost:8000/docs`
- OpenAPI: `http://localhost:8000/docs.openapi`
- Postman: `http://localhost:8000/docs.postman` (Scribe-generated) **or** the hand-curated collection at `docs/Fermachi.postman_collection.json`

Import the hand-curated collection into Postman — it chains requests via collection variables.

## API surface (high level)

| Group        | Method    | Path                                                |
|--------------|-----------|-----------------------------------------------------|
| Auth         | POST      | `/api/auth/register`                                |
|              | POST      | `/api/auth/login`                                   |
|              | GET       | `/api/auth/me`                                      |
|              | POST      | `/api/auth/logout`                                  |
| Catalog      | GET       | `/api/categories` (`?type=`), `/api/categories/{category}` |
| Discovery    | GET       | `/api/listings` (type/category_id/q/lat/lng/radius/min_hp) |
|              | GET       | `/api/listings/{listing}`                           |
| Farms        | apiRes.   | `/api/farms`                                        |
| Bookings/Orders | GET/POST | `/api/bookings`                                   |
|              | PATCH     | `/api/bookings/{id}/{accept,decline,start,complete,cancel}` |
|              | POST      | `/api/bookings/{id}/review`, `/payments`            |
| Provider     | apiRes.   | `/api/provider/listings`                            |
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
- File uploads (listing photos, avatars) — fields exist as URLs; wire in S3 / spatie/media-library.

## License

MIT.
