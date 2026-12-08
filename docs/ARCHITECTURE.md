# Beauty Flow: architecture

Beauty Flow is an online cosmetics shop with a business-process back office: batch and expiry-aware inventory, goods received notes (GRNs), cash-on-delivery orders, automated stock alerts, supplier performance and sales reporting.

| Layer | Technology |
|---|---|
| Storefront and admin SPA | React 19, React Router 7, Tailwind 4, Chart.js, Vite 8 (`beauty_flow_frontend`) |
| REST API | Laravel 13, PHP 8.3, Sanctum bearer tokens (`beauty_flow_backend_api`) |
| Database | Microsoft SQL Server (`BEAUTYFLOW`; tests use `BEAUTYFLOW_TEST`, e2e uses `BEAUTYFLOW_E2E`) |
| Background work | Laravel queue (database driver), scheduler (`inventory:check` daily 06:00, `inventory:reconcile --fix` weekly) |
| Tests | Pest 4 (unit, feature, integration), Vitest + Testing Library, Playwright |

## 1. System architecture

```mermaid
flowchart LR
  subgraph Browser
    SF[Storefront<br/>shop, cart, checkout, account]
    AD[Admin back office<br/>orders, inventory, GRN, reports]
  end
  SF -- "JSON over HTTPS<br/>customer token" --> API
  AD -- "JSON over HTTPS<br/>admin token" --> API
  subgraph Laravel API
    API[Routes + middleware<br/>auth:sanctum, role:A/C,<br/>throttle, security headers]
    API --> C[Controllers + FormRequests<br/>validation]
    C --> S[Services<br/>Inventory, Order, Grn,<br/>Alert, Report]
    S --> M[Eloquent models]
    S --> N[Notifications<br/>mail + database]
  end
  M --> DB[(SQL Server)]
  N --> Q[(jobs queue)] --> W[Queue worker] --> MAIL[SMTP / log]
  SCH[Scheduler] -- "inventory:check<br/>inventory:reconcile" --> S
```

Business rules live in services, not controllers. Every rule violation throws `BusinessRuleException`, which the exception handler renders as `{ success: false, message, context? }` with 409/422/403/404.

## 2. Checkout to confirmation (FEFO allocation)

```mermaid
sequenceDiagram
  actor C as Customer
  participant SPA as React SPA
  participant API as Laravel API
  participant OS as OrderService
  participant IS as InventoryService
  participant DB as SQL Server
  actor A as Admin

  C->>SPA: Add to cart (stored in localStorage)
  SPA->>API: POST /shop/cart/validate
  API->>IS: available-to-promise per item<br/>(sellable batches - pending reservations)
  API-->>SPA: server prices, shipping, problems[]
  C->>SPA: Place order (COD)
  SPA->>API: POST /customer/orders
  API->>OS: place()
  OS->>DB: BEGIN, lock items, re-quote, insert order + lines + history + payment
  OS-->>API: order (pending)
  API-->>SPA: 201 order_number
  Note over OS: New-order mail to admins, confirmation mail to customer (afterCommit)
  A->>API: POST /admin/order/{id}/status confirmed
  API->>OS: transition(pending→confirmed)
  OS->>IS: allocateForOrder()
  IS->>DB: lock batches ORDER BY expiry_date (FEFO, skip expired)
  IS->>DB: decrement batches, SALE_OUT movements, items.stock_qty, line unit_cost
  OS->>DB: status history, COMMIT
  OS-->>A: confirmed (or 422 with shortages)
```

## 3. Goods received note

```mermaid
flowchart LR
  G[Admin posts GRN] --> V{Valid?<br/>active supplier,<br/>expiry for tracked items,<br/>rejected ≤ received}
  V -- no --> E[422 with field errors]
  V -- yes --> T[[DB transaction]]
  T --> L[grn + grn_items]
  T --> B[stock_batches<br/>accepted qty, expiry, unit cost]
  T --> MV[stock_movements GRN_IN]
  T --> I[items.stock_qty += accepted<br/>weighted-average cost]
  T --> SB[supplier.currentBalance += value]
  T --> AL[AlertService resolves LOW_STOCK / OUT_OF_STOCK]
```

## 4. Order state machine

```mermaid
stateDiagram-v2
  [*] --> pending: customer places order
  pending --> confirmed: admin confirms (stock allocated FEFO)
  confirmed --> processing
  processing --> shipped
  shipped --> delivered: COD payment marked paid
  delivered --> returned: optional restock
  pending --> cancelled: customer or admin
  confirmed --> cancelled: customer or admin (stock released)
  processing --> cancelled: admin (stock released)
  cancelled --> [*]
  returned --> [*]
```

## 5. Data model

```mermaid
erDiagram
  users ||--o| _tblm__customer : "has profile"
  users ||--o{ orders : places
  _tblm__customer ||--o{ orders : "ships to"
  categories ||--o{ sub_categories : contains
  categories ||--o{ brands : groups
  sub_categories ||--o{ brands : groups
  categories ||--o{ items : classifies
  sub_categories ||--o{ items : classifies
  brands ||--o{ items : makes
  supplier ||--o{ items : "default supplier"
  supplier ||--o{ grns : delivers
  grns ||--|{ grn_items : lists
  items ||--o{ grn_items : received
  grn_items ||--o| stock_batches : creates
  items ||--o{ stock_batches : "held in"
  items ||--o{ stock_movements : ledger
  stock_batches ||--o{ stock_movements : ledger
  items ||--o{ stock_alerts : raises
  stock_batches ||--o{ stock_alerts : raises
  orders ||--|{ order_items : contains
  items ||--o{ order_items : sold
  orders ||--o{ order_status_histories : audit
  orders ||--o| payments : "paid by"
  users ||--o{ wishlists : saves
  items ||--o{ wishlists : "saved in"
  users ||--o{ reviews : writes
  items ||--o{ reviews : "reviewed in"
  orders ||--o{ reviews : "verified by"
```

`items.stock_qty` is a cached sum of `stock_batches.qty_available`; `stock_movements` is the immutable ledger and `inventory:reconcile` repairs any drift.

## 6. Frontend structure

```mermaid
flowchart TB
  main[main.jsx] --> P[AuthProvider + CustomerAuthProvider<br/>admin session / customer session, cart, wishlist]
  P --> R[routes/index.jsx]
  R --> ML[MainLayout<br/>Navbar, Footer]
  R --> AL[AdminLayout<br/>Sidebar, Header, NotificationBell]
  ML --> pub[Home, Shop, ProductDetail, Cart]
  ML --> CPR{CustomerProtectedRoute}
  CPR --> CO[Checkout]
  CPR --> ACC[AccountLayout: Orders, OrderDetail, Wishlist, Profile]
  AL --> PR{ProtectedRoute role A}
  PR --> adm[Dashboard, Items, Categories, Brands, Suppliers,<br/>Orders, Inventory, GRN, Customers, Reviews,<br/>Reports, Administrators<br/>lazy-loaded]
  pub & CO & ACC & adm --> K[components/ui/Kit<br/>Spinner, Modal, Pagination, badges, Field]
  pub & CO & ACC & adm --> API[api/*: axios clients<br/>admin token / customer token]
```

## Security summary

- Sanctum bearer tokens with expiry (`SANCTUM_EXPIRATION`, default 24 h); separate admin and customer tokens and `role:A` / `role:C` middleware.
- Admin self-registration closed: admins create admins; the first admin comes from `ADMIN_*` env (`php artisan beautyflow:create-admin`).
- Rate limits: login/register 5/min per e-mail+IP and 10/min per IP; checkout 10/min; API 120/min.
- Production password policy: 8+ chars, mixed case, numbers, not in known breaches.
- CORS restricted to `CORS_ALLOWED_ORIGINS`; security headers on every API response; stack traces only when `APP_DEBUG=true`.
- Customers never see cost prices; CSV exports neutralise spreadsheet formula injection.
