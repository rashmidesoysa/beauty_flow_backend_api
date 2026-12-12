# Beauty Flow — Backend API

Laravel 13 REST API for **Beauty Flow: Business Process Automation for a Cosmetic Shop with Inventory Management**.
It serves the React customer portal and admin dashboard, and automates the back-office processes:
batch/expiry-tracked inventory, GRNs, COD order processing, notifications, reports and supplier performance.

## Stack
| Concern | Choice |
|---|---|
| Framework | Laravel 13 (PHP 8.3) |
| Database | Microsoft SQL Server (pdo_sqlsrv) |
| Auth | Laravel Sanctum bearer tokens, role middleware (`role:A` admin / `role:C` customer) |
| Mail | SMTP via Laravel Notifications (queued) |
| Jobs / schedule | Database queue + Laravel scheduler |
| Tests | Pest 4 (PHPUnit), run against a dedicated `*_TEST` SQL Server database |

## Setup
```bash
composer install
cp .env.example .env          # fill DB_*, MAIL_*, ADMIN_*
php artisan key:generate
php artisan migrate
php artisan storage:link
php artisan beautyflow:create-admin           # first administrator (or set ADMIN_* and run db:seed)
php artisan db:seed --class=DemoDataSeeder    # optional demo catalogue, stock and an order
php artisan serve
```
Background processes (production: Supervisor/systemd + cron; Windows: Task Scheduler):
```bash
php artisan queue:work --tries=3      # sends e-mails / in-app notifications
php artisan schedule:work             # or cron: * * * * * php artisan schedule:run
```

## Automated business processes
| Trigger | Automation |
|---|---|
| GRN posted | Accepted qty becomes an expiry-dated **batch**, stock and weighted-average cost update, supplier balance increases, stock alerts re-evaluated |
| Order placed (COD) | Server re-prices cart, checks *available-to-promise* (sellable − pending reservations), creates order + payment + history, e-mails customer, notifies admins |
| Order confirmed | Stock deducted **First-Expiry-First-Out**, never from expired batches; cost of goods captured; low-stock alert in real time |
| Order cancelled / returned | Stock returned to the exact batches it came from (returns optionally without restock); payment status updated |
| Delivered | COD payment marked paid |
| Every status change | Timestamped history row + e-mail to the customer |
| Daily 06:00 `inventory:check` | Expired batches written off, low/out-of-stock + 30-day near-expiry alerts (de-duplicated, auto-resolved) e-mailed to admins |
| Weekly `inventory:reconcile --fix` | Cached stock vs. batches vs. movement ledger reconciled and corrected |

## Configuration (env)
`BF_EXPIRY_ALERT_DAYS`, `BF_DEFAULT_REORDER_LEVEL`, `BF_SHIPPING_FEE`, `BF_FREE_SHIPPING_THRESHOLD`, `BF_MAX_QTY_PER_LINE`,
`BF_ALERT_EMAILS`, `BF_CURRENCY`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, `SANCTUM_TOKEN_EXPIRATION` — see `.env.example`.

## Security
- Role-based access on every route group; admin self-registration removed (admins create admins).
- Login/registration rate limited (5/min per e-mail+IP, 10/min per IP); checkout 10/min; API 120/min.
- Uniform JSON errors (`{success:false, message, errors?}`), no stack traces or SQL in responses when `APP_DEBUG=false`.
- Password policy (8+ chars, letters+numbers; mixed case + breached-password check in production), bcrypt hashing.
- Token expiry, deactivated customers' tokens revoked, signed e-mail verification links.
- Security headers (nosniff, frame deny, referrer policy, HSTS on HTTPS); CSV exports neutralise formula injection.
- Public catalogue never exposes cost price or supplier data.

## Tests
```bash
# one-time: CREATE DATABASE BEAUTYFLOW_TEST  (tests refuse to run on a non *_TEST database)
php artisan test
```
102 tests / 467 assertions: unit (order state machine, inventory, alerts, reports), feature (auth & RBAC, catalogue,
shop, GRN & inventory, order processing, wishlist/reviews/reports) and a full end-to-end business-flow integration test.

## API overview
- `POST /api/admin/login` · `/api/admin/*` (dashboard, notifications, suppliers, categories, sub-categories, brands, items,
  inventory, grns, orders, customers, reviews, wishlists, reports + CSV exports)
- `GET /api/shop/items|categories|brands|item/{id}|item/{id}/reviews`, `POST /api/shop/cart/validate`
- `POST /api/customer/register|login`, `/api/customer/*` (profile, change-password, orders, cancel, wishlist, reviews)

Run `php artisan route:list --path=api` for the full list (88 routes).

Architecture, sequence, state, data-model and component diagrams: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).
