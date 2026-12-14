# Restaurant POS — Build Progress

Living context file. Update at the end of every work session and after each phase.
Requirements live in `req.md` (do not deviate). **Rules:** no git/commits; ask before
creating new top-level dirs; follow req.md exactly; work phase by phase, test before advancing.

---

## Environment (verified 2026-08-22)
- PHP 8.3.31, Composer 2.8.9, Node 20.19.3, npm 10.8.2
- MySQL 8.0.30 (Laragon), Redis 5.0.14 (Laragon), phpredis + pdo_mysql extensions present
- DB: `restaurant_system` (utf8mb4), user `root`, no password
- App URL: http://restaurant-system.test (Laragon auto-vhost) — also works via `php artisan serve`

## Architecture decisions
- **Laravel 11 installed in project ROOT** (per user), Vue 3 SPA lives inside it (`resources/js`),
  served through a Laravel catch-all route + Vite. No separate backend/frontend folders.
- Money stored as **integer paisa** (PKR). `Money` cast + `allocate()` helper.
- Multi-tenant: **single shared DB**, `tenant_id` column on every tenant-owned table,
  enforced by a global `TenantScope` resolved from the logged-in user.
- Two Sanctum guards: `super_admin` (platform, `/api/platform/*`) and `user` (tenant, `/api/v1/*`).
- **Horizon note:** requires ext-pcntl/ext-posix which Windows PHP lacks. Installed (dashboard +
  config exist) but its worker only runs on Linux/production. LOCAL DEV: use `php artisan queue:work`.

## Packages installed
- laravel/sanctum, spatie/laravel-permission ^6, spatie/laravel-activitylog ^4.8,
  laravel/horizon ^5, laravel/reverb ^1, predis/predis
- Front: vue ^3.5, vue-router ^4, pinia ^2, @vitejs/plugin-vue, tailwindcss ^3.4,
  laravel-echo, pusher-js, axios

---

## Phase status

### PHASE 0 — TENANCY FOUNDATION  ✅ DONE (tested 2026-08-22)
Backend:
- [x] Laravel 11 scaffolded in root, req.md preserved
- [x] .env configured (MySQL, Redis cache+queue, Reverb broadcast, PKR, Asia/Karachi)
- [x] Core packages installed + vendor:publish (permission, activitylog, horizon, reverb)
- [x] Sanctum API scaffolding (`install:api`)
- [x] Migrations: tenants, branches, settings, super_admins, approvals; users extended
      (tenant_id, branch_id, phone, hashed manager_pin, is_active; email unique per tenant)
- [x] Money value object (`app/Support/Money.php`) with allocate() (largest-remainder) + MoneyCast
- [x] TenantContext singleton + TenantScope global scope + BelongsToTenant trait (auto-stamps tenant_id)
- [x] BusinessDayService (configurable day_start_time per tenant/branch)
- [x] Two Sanctum guards (`user`, `super_admin`) with provider isolation; auth controllers
      (tenant `/api/v1/{login,me,logout}`, platform `/api/platform/{login,me,logout}`)
- [x] Middleware: EnsureTenantActive (sets context + gates suspended/expired), Idempotency (Idempotency-Key)
- [x] Roles: admin, manager, cashier, kitchen, waiter, storekeeper (shared, 'web' guard) + RoleSeeder
- [x] TenantProvisioningService + `php artisan tenant:provision` command; seedUnits() is a Phase-2 stub
Frontend (Vue SPA in resources/js, served via web.php catch-all + app.blade.php):
- [x] Vite + @vitejs/plugin-vue + `@` alias; Tailwind tokens (primary #5B4FCF, accent #F2542D, white surfaces)
- [x] http.js (axios instances w/ bearer + 401 interceptors), Pinia stores (auth, platformAuth)
- [x] Vue Router + guards (requiresAuth / requiresPlatformAuth / guest)
- [x] Pages: Login, Dashboard, platform/Login, platform/Dashboard, NotFound
- [x] useMoney composable, MoneyDisplay, ManagerApprovalDialog components

Tested: platform+tenant login 200; cross-guard tokens rejected 401; bad creds 422; no-token 401;
TenantScope isolates rows per context + auto-stamps; `npm run build` clean; SPA shell serves built assets.

Seed accounts (password: `password`):
- Platform super admin: super@admin.test
- Demo tenant (slug `demo`) admin: admin@demo.test

### PHASE 1 — PLATFORM ADMIN  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migrations (NOT yet run — user migrates manually): `2026_08_22_170000_create_billing_tables.php`
      → plans, plan_features, subscriptions, subscription_invoices, plan_changes
- [x] Models: Plan, PlanFeature, Subscription, SubscriptionInvoice, PlanChange (+ Tenant relations)
- [x] config/billing.php (grace_days, retention_days, default_trial_days, limit/flag key lists)
- [x] FeatureService (effective gates from active sub's plan, Redis-cached, fail-closed) + flush on change
- [x] EnsureFeature middleware alias `feature:<flag>`; features surfaced in /api/v1/me + login
- [x] SubscriptionService (assignPlan, invoices, markInvoicePaid), TenantLifecycleService
      (activate/suspend+reason/reactivate/cancel[soft-delete]/purge, activitylog)
- [x] Platform APIs: plans CRUD, tenants index/show/store/lifecycle, subscription assign,
      invoices list + pay, metrics (MRR, status counts, outstanding)
- [x] Scheduled `billing:process` (trials→grace, overdue→grace→suspend, overdue invoices, retention purge)
      registered daily 00:15 in routes/console.php
- [x] PlanSeeder (Starter/Pro/Enterprise); DatabaseSeeder puts demo tenant on Pro (trial)
Frontend (super-admin area, nested under /platform via PlatformLayout):
- [x] lib/platform.js API client; pages: Dashboard(metrics), Tenants(list+create),
      TenantDetail(lifecycle + subscription assign + features + invoices), Plans(CRUD)
- [x] Router nested routes + nav; `npm run build` clean

TESTING PENDING: requires user to run migrations + seed. After that: verify plan CRUD,
tenant create/suspend/reactivate/cancel, subscription assign, feature gate on /api/v1/me,
billing:process --dry-run.

⚠️ GOTCHA (fixed 2026-08-22): a stale `public/hot` file (from a killed `npm run dev`) makes
Laravel load assets from the Vite dev server → blank page. Fix: delete `public/hot`, or run
`npm run dev`, or `npm run build`.

⚠️ DEV SERVER OVER HTTPS (fixed 2026-08-22): the site runs on the Laragon vhost
`https://restaurant-system.dev`. `.dev` is HSTS-preloaded so Chrome forces HTTPS; a plain-HTTP
Vite dev server is then blocked as mixed content → blank page. `vite.config.js` now serves the
dev server over HTTPS using Laragon's shared cert (`C:/laragon/etc/ssl/laragon.crt`/`.key`,
which has SANs for restaurant-system.dev + localhost), bound to host `restaurant-system.dev:5173`
with CORS + HMR. Overridable via env: VITE_DEV_HOST / VITE_DEV_CERT / VITE_DEV_KEY. Falls back to
HTTP if the cert files are missing. Verified: `npm run dev` → https vhost renders, HMR connected.

Login change (2026-08-22): tenant/business field REMOVED. Login is email + password only.

UNIFIED LOGIN (2026-08-22): ONE login page for everyone. `POST /api/login`
(App\Http\Controllers\Api\AuthController@login) checks super_admins first, then tenant users,
and returns `type` = 'super_admin' | 'user' plus the token. The SPA's single Login.vue stores the
token in the right Pinia store and routes to /platform or / accordingly. Old /api/v1/login and
/api/platform/login routes REMOVED (their me/logout remain); pages/platform/Login.vue deleted;
router platform.login route removed; http.js + PlatformLayout redirect to /login on 401/logout.
Verified in browser: super@admin.test → platform dashboard; admin@demo.test → tenant dashboard.

DESIGN SYSTEM (2026-08-22): adopted the **inventory-pos (../inventory-pos) shadcn "new-york"
layout/structure** but recoloured to THIS project's brand (user instruction: keep my colors, just
their design; light mode only — no dark).
- resources/css/app.css: shadcn CSS-variable tokens as bare HSL triples. primary=#5B4FCF (246 57% 56%),
  brand accent=#F2542D (12 88% 56%), white surfaces, light sidebar (210 40% 98%), purple-tinted active
  nav (sidebar-accent). Component classes: .btn/.btn-primary/.btn-outline/.btn-ghost/.btn-accent(orange)/
  .btn-destructive(red), .card, .input, .label, .badge, .table-card + .tbl (shadcn table).
- tailwind.config.js maps tokens via hsl(var(--x) / <alpha-value>) incl. sidebar.* and brand.*.
- Font: Instrument Sans (bunny.net) in app.blade.php.
- Layout: SidebarLayout.vue = inset sidebar (grouped nav w/ lucide icons, active=purple tint, user
  footer w/ initials avatar + logout). PlatformLayout/TenantLayout pass grouped nav. Content in a framed
  card. lucide-vue-next installed for icons.
- Dashboards use icon-box stat cards (bg-primary/10 + text-primary). Tables use .table-card/.tbl.
  Plans page is a TABLE (not cards) per user. Create/edit forms are themed modal dialogs.
Verified in browser: tenant + platform dashboards, tenants table, plans table, plan form modal.

CREATE/EDIT AS PAGES (2026-08-22, user request): replaced modal create/edit with dedicated routed
pages matching inventory-pos form layout (back button + title header, sectioned FormSection cards,
right sidebar with visibility + submit card). New files: components/FormSection.vue,
pages/platform/PlanForm.vue (create+edit), TenantCreate.vue, TenantEdit.vue. Routes added:
platform.plans.create, platform.plans.edit, platform.tenants.create, platform.tenant.edit
(defined before tenants/:id so static paths win). Plans.vue & Tenants.vue are now list-only (buttons
route to pages); TenantDetail (view) gained an Edit button. Backend: added TenantController@update +
PUT /platform/tenants/{id}; platform.js gained getPlan/updateTenant. Verified create pages in browser.

TABLE ACTIONS + FIXES (2026-08-22, user feedback):
- Sidebar highlight bug fixed: nav items compute active via path; index items flagged `exact` so
  Overview/Dashboard don't stay lit on child routes (SidebarLayout.isActive()).
- Tables gained an Actions column with a "⋯" dropdown (components/RowActions.vue) like inventory-pos
  (Plans: Edit/Delete; Tenants: View details/Edit/Cancel or Reactivate). Plans status shows Active+Public.
- RowActions is TELEPORTED to <body> with fixed positioning so it escapes the table's overflow-auto
  (which caused a scrollbar when opened). Closes on outside click/scroll/resize.
- Forms capture more inventory-pos-equivalent details (within OUR schema): PlanForm adds
  slug(auto)/description/is_public/sort_order; TenantCreate adds slug/plan/with_trial/trial_days.
  Field set follows req.md (no warehouses/products/modules like inventory-pos).

### PHASE 2 — CATALOGUE (Products, Recipes, Variants, Modifiers)  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_180000_create_catalogue_tables.php`
      → units, unit_conversions, categories (self-fk parent), taxes, inventory_items,
        menu_items, menu_item_variants, modifier_groups, modifiers,
        menu_item_modifier_group (pivot w/ min/max/required), recipes (morph recipeable),
        recipe_lines (quantity + quantity_base + waste_pct)
- [x] Models: Unit, UnitConversion, Category, Tax, InventoryItem, MenuItem, MenuItemVariant,
      ModifierGroup, Modifier, Recipe, RecipeLine — all use BelongsToTenant. Money-cast columns:
      variant.price, modifier.price_delta. Recipes are polymorphic (variant + modifier).
- [x] Services: UnitConverter (toBase: identity → direct conversion → inverse → throw),
      RecipeCostService (cost = Σ quantity_base × cost_per_base_unit × (1+waste%) → paisa; food-cost %),
      MenuService (Cache::rememberForever `menu:{tenantId}`, flushed on catalogue writes).
- [x] TenantProvisioningService::seedUnits() implemented — seeds g/kg/bag/ml/l/pc/dozen/crate
      + conversions (kg→g 1000, bag→g 20000, l→ml 1000, dozen→pc 12, crate→pc 24).
- [x] Controllers (app/Http/Controllers/Api/V1/Catalogue/): Unit (+ conversions), Category, Tax,
      InventoryItem, ModifierGroup (nested modifiers), MenuItem (variants + modifier-group pivot sync,
      per-variant food cost), Recipe (variant + modifier recipe GET/PUT, qty→base on write), Menu
      (cached GET /menu). FlushesMenuCache concern flushes the Redis menu cache on writes.
- [x] Routes registered under v1 `auth:user` + `tenant.active`: GET menu, prefix `catalogue`
      (units, unit-conversions, categories, taxes, inventory-items, modifier-groups, menu-items,
      variants/{variant}/recipe, modifiers/{modifier}/recipe).
Frontend (tenant catalogue, nested under /app via TenantLayout):
- [x] lib/catalogue.js API client; TenantLayout nav groups General + Catalogue (lucide icons).
- [x] Screens: Categories, Taxes, Units (units + conversions), InventoryItems (cost in Rs, stored paisa),
      ModifierGroups + ModifierGroupForm, MenuItems + MenuItemForm (variants repeater + modifier-group
      attach with min/max/required + visibility), RecipeBuilder (ingredients repeater + LIVE food-cost %
      via client-side toBase() mirroring the server UnitConverter).
- [x] `npm run build` clean (all nine catalogue screens compile).

TESTING PENDING: requires user to run the catalogue migration + `tenant:provision`/seed. After that:
verify catalogue CRUD, modifier builder, recipe builder live food-cost %, cached GET /menu, and
tenant isolation (a second tenant must never see or reference tenant-1's units/items/etc.).

TENANT ISOLATION HARDENING (2026-08-24): Laravel's `exists:` validation rule queries the table
directly and BYPASSES the Eloquent TenantScope, so a tenant could reference another tenant's FK rows.
All catalogue FK `exists` rules are now scoped with `Rule::exists(table,id)->where('tenant_id', …)`:
Category.parent_id; InventoryItem.base_unit_id/category_id; Unit-conversion from/to_unit_id;
MenuItem.category_id/tax_id/modifier_group_id; Recipe.inventory_item_id/unit_id. Combined with the
global scope (reads/writes), scoped implicit route-model binding (404 cross-tenant), tenant_id
auto-stamp on create, and EnsureTenantActive setting the context after auth, isolation is end-to-end.

LOGIN IS THE HOME PAGE (2026-08-24, user request): Login.vue now serves the root path `/`
(with alias `/login` kept for existing links/redirects); the authenticated tenant app moved under
`/app` (TenantLayout). Post-login navigation is by route NAME (dashboard / platform.dashboard), so
nothing broke. Platform area stays at `/platform`.

⚠️ WHITE SCREEN = REDIRECT LOOP (fixed 2026-08-24): a stale/invalid token in localStorage made the
login page (guest) redirect to the dashboard, whose `requiresAuth` guard called `fetchMe()`, which
failed and redirected back to login WITHOUT clearing the token → infinite loop → the initial
navigation never resolved → `<router-view>` rendered nothing → white screen. Fix (router/index.js):
when `fetchMe()` fails in the guard, clear the token (`auth.setToken(null)` / `platformAuth.setToken(null)`)
before redirecting to login, so the guest guard no longer bounces back. Verified: /login renders.

⚠️ VITE PRINTS EVERY LARAGON SITE (fixed 2026-08-24): Vite parses the HTTPS cert's subjectAltName and
prints one dev-server URL per SAN. Laragon's shared `laragon.crt` lists every local site (+ `vite.*`
wildcards) as SANs, so `npm run dev` flooded the terminal with unrelated projects. Fix: a dev-only
`only-this-project-urls` plugin in vite.config.js trims the printed list to this host + localhost.
Cosmetic only — the cert, served URLs, and `hot` file are untouched (did NOT swap the cert, since the
self-signed laragon.crt is trusted by-identity and replacing it would break TLS on :5173).

### PHASE 3 — CASHIER, PRINTING, INVOICE  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_190000_create_ordering_tables.php`
      → payment_methods, orders (UUID pk), order_items (snapshots name/unit_price/tax_rate/tax_inclusive/
        unit_cost), order_item_modifiers, order_item_halves (half-and-half at 0.5×), payments
        (tax_attributed per split), invoices (fiscal_number/qr reserved for Phase 11), print_jobs.
      NOTE: the payment_methods `unique(tenant_id,code)` index was removed on disk after I wrote it;
        app-level uniqueness is still enforced in PaymentMethodController.
- [x] config/pos.php — cash rounding_increment (default 100 = nearest rupee, prints a rounding line),
      invoice prefix/pad, 80mm receipt width/currency/footer, default printer + port 9100.
- [x] Money on ordering tables is plain integer paisa (not MoneyCast) — heavy total arithmetic in
      services; JSON output is identical ints so the frontend useMoney formats them the same.
- [x] Services: OrderNumberService (per-tenant order_number ≥1001 + invoice number), OrderService
      (open, syncItems with snapshots + modifiers + halves, voidItem/voidOrder, applyDiscount,
      overrideLinePrice, recalculate — tax NOT computed here), CheckoutService (tax FINALISED at
      payment: per-line exclusive/inclusive, order discount allocated across lines, rounding, split
      payments each carrying their tax share via Money::allocate, invoice creation),
      ManagerApprovalService (verifies a manager PIN → records an approvals row; reused for void
      line/order, discount, price override, reprint), ReceiptRenderer (structured 80mm payload with
      reserved fiscal block + rounding line), PrintingService (queues PrintJob + dispatches worker).
- [x] Job: app/Jobs/ProcessPrintJob.php — queued ESC/POS to a network printer (port 9100) via
      mike42/escpos-php (installed with --ignore-platform-req=ext-pcntl,ext-posix), retries (tries=3,
      backoff), kicks the cash drawer, marks done/failed. A slow/offline printer never blocks the sale.
- [x] Controllers (app/Http/Controllers/Api/V1/Ordering/): PaymentMethodController (CRUD),
      OrderController (index/show/store/update + voidItem/voidOrder/discount/priceOverride/reprint,
      all PIN+reason-gated), CheckoutController (pay → finalise + queue receipt). Reports:
      app/Http/Controllers/Api/V1/Reports/SalesReportController (daily sales, sales by payment method,
      voids by cashier, discounts by cashier).
- [x] Routes under v1: apiResource payment-methods; orders prefix (CRUD + pay/void/discount/reprint/
      items/{item}/void/price-override); reports prefix (4 endpoints). 53 v1 routes register.
- [x] TenantProvisioningService::seedPaymentMethods() — seeds Cash (opens drawer), Card, Wallet.
- [x] Tenant isolation: the payments payment_method_id `exists` rule is tenant-scoped (Rule::exists
      ->where tenant_id); all catalogue references resolve through tenant-scoped model finds.
Frontend (tenant, nested under /app):
- [x] lib/ordering.js API client. Nav: General group gained Register + Reports.
- [x] pages/pos/Register.vue — cashier screen: category tabs + item grid, ItemDialog (variant,
      modifiers, half-and-half, qty), client cart with eager server order + sync-on-change,
      PaymentDialog (split payments, tendered/change), reuses ManagerApprovalDialog for discount +
      void. pages/reports/Sales.vue — date range + the four reports as tables.
- [x] `npm run build` clean (Register + Sales + dialogs compile).

TESTING PENDING: after the user runs the ordering migration + `tenant:provision`/seed and a queue
worker (`php artisan queue:work`): open order → add items/modifiers/half-and-half → discount (PIN) →
pay (split, change) → invoice + queued receipt; void line/order (PIN); reprint (PIN); reports; and
tenant isolation. Printing needs a real network printer at host:9100 (jobs fail gracefully without one).

### PHASE 4 — REGISTER SESSIONS, PETTY CASH, DAY CLOSE  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_200000_create_register_tables.php`
      → register_sessions (opening_float, expected_cash, counted_cash, variance, business_date, status,
        opened/closed_at + closed_by), cash_movements (append-only ledger: type, direction in/out,
        amount>0, reason_code/reason/attachment, created_by). Also ALTERs `orders` to add a nullable
        `register_session_id` FK (timestamp 200000 > ordering's 190000 so orders exists first).
- [x] Models: RegisterSession (BelongsToTenant; STATUS_OPEN/CLOSED; cashier/closer/branch/movements/
      orders relations; isOpen()), CashMovement (BelongsToTenant; TYPE_* constants; DIRECTIONS map;
      types()/directionFor()/signedAmount()). Order gained register_session_id fillable + registerSession().
- [x] Services: RegisterSessionService (activeFor, open [one open session per cashier], close [BLIND:
      takes counted cash first, then computes+stores expected & variance], expectedCash = opening_float +
      cash sales + movement net, cashSales via drawer-opening payment methods, summary() → X/Z report data
      computed LIVE for open / from the immutable snapshot for closed), CashMovementService (record —
      rejects closed session, unknown type, non-positive amount; derives direction from type).
- [x] "No order without an open session" enforced in OrderController@store (abort 422 if no active
      session) — every order is stamped with the cashier's open register_session_id + branch + cashier.
- [x] Printing: ReceiptRenderer@forRegisterReport builds an X/Z report payload (kind=report; tenders,
      orders, cash movements, cash reconciliation sections); PrintingService@queueReport queues it;
      ProcessPrintJob branches on payload `kind` and renders the report (renderReport()). Z prints at close.
- [x] Controllers (app/Http/Controllers/Api/V1/Register/): RegisterSessionController (index, current
      [blind — hides expected], store/open, show, xReport [returns summary + queues print], close
      [blind close → queues Z-report]); CashMovementController (index, store). Reports:
      Api/V1/Reports/RegisterReportController@cashVarianceByCashier (aggregates closed-session
      expected/counted/variance by cashier over a business-date range, with short/over counts).
- [x] Routes under v1: `register` prefix (current; sessions index/store/show; sessions/{session}/x-report,
      /close, /movements GET+POST) + reports/cash-variance-by-cashier.
Frontend (tenant, nested under /app):
- [x] lib/register.js API client + MOVEMENT_TYPES. Nav: General group gained "Register session" (Wallet).
- [x] pages/pos/RegisterSession.vue — open-register form (opening float/terminal/notes) when none open;
      when open: session header, record-cash-movement form + ledger, X-report button (fetch + print +
      modal), and a BLIND close panel (counted cash only) → reveals expected/variance via the Z-report
      modal. Recent closed sessions table with variance.
- [x] pages/pos/Register.vue gated: fetches current session on mount; shows an accent banner + disables
      the item grid/charge (pointer-events-none + opacity) until a session is open ("Open register" link).
- [x] Router route `pos/session` (name pos.session).

TESTING PENDING: after the user runs the register migration: open a session (opening float) → confirm
Register grid unlocks and an order without a session is rejected 422 → record cash movements → X-report
(prints + shows) → blind close (enter counted cash, then see expected + variance) → Z-report prints →
cash-variance-by-cashier report. Verify closed sessions are immutable (no new movements) and tenant
isolation. Printing needs a queue worker + network printer at host:9100 (fails gracefully without one).

### PHASE 5 — KITCHEN DISPLAY  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_210000_create_kitchen_tables.php`
      → stations (name/code/color/printer_target/is_default/is_active/sort_order, unique[tenant,code]),
        station_menu_item (pivot carrying tenant_id, unique[station,menu_item]), kitchen_tickets
        (station_id, nullable order_id via foreignUuid nullOnDelete, SNAPSHOT order_number/order_type/
        table_label, business_date, round, status new|preparing|bumped|cancelled, prep_started_at/
        bumped_at/recalled_at, created_by/bumped_by), kitchen_ticket_items (SNAPSHOT name/quantity/
        modifiers[json]/halves[json]/is_half_and_half/notes + per-line status & stamps, nullable
        order_item_id nullOnDelete). Also ALTERs `orders` to add nullable `confirmed_at` (fire marker).
- [x] Snapshot architecture: OrderService::syncItems() deletes+recreates active order_items on EVERY
      cart edit, so kitchen ticket lines are INDEPENDENT snapshots (order_item_id is a nullable ref only).
- [x] Models: Station, KitchenTicket (STATUS_* consts, isOpen()), KitchenTicketItem — all BelongsToTenant;
      modifiers/halves cast to array. Order gained confirmed_at (fillable+cast), kitchenTickets(), isConfirmed().
      MenuItem gained stations() belongsToMany.
- [x] KitchenTicketService (core): fire() [idempotent — snapshots active items into one ticket per
      destination station via routeItems(), stamps confirmed_at, then broadcasts + queues KOT after commit],
      start/bump/recall [update ticket + child lines, broadcast], cancelForOrder [voids leave bumped work
      alone], present() [ISO-8601 stamps; items with modifiers{name,quantity}/halves{name}], routeItems()
      [groups activeItems by station via station_menu_item pivot; unmapped → default station], defaultStation().
- [x] Broadcasting: KitchenTicketCreated / KitchenTicketUpdated (ShouldBroadcast, QUEUED) on
      PrivateChannel `tenant.{tenantId}.station.{stationId}`, broadcastAs ticket.created / ticket.updated,
      payload passed as a plain array (no tenant-scoped query at broadcast time). channels.php authorizes
      the station channel with the `user` guard (tenant match + station exists). Token-auth SPA authorizes
      the websocket via `POST /api/v1/broadcasting/auth` (inside auth:user) — NOT the cookie route.
- [x] Fire lifecycle: OrderController@confirm (POST orders/{order}/confirm — 422 unless open + has items);
      syncItems() now assertNotConfirmed() so a fired order locks; CheckoutController@pay auto-fires if not
      yet confirmed; voidOrder() cancels open tickets. payload() exposes confirmed_at.
- [x] Optional station KOT: ReceiptRenderer@forKitchenTicket (kind=kitchen, station banner, meta, items —
      NO prices), PrintingService@queueKitchenTicket (only if station.printer_target set), ProcessPrintJob
      match() branch → renderKitchen() (large station banner, qty×name, indented halves/+modifiers/**notes).
- [x] Reports: KitchenReportController prepTimeByStation + prepTimeByItem (TIMESTAMPDIFF seconds from
      COALESCE(prep_started_at,created_at)→bumped_at, bumped work only, business-date range).
- [x] config/pos.php `kds.warn_seconds` (300) / `kds.urgent_seconds` (600) for ageing colours.
- [x] TenantProvisioningService::seedStations() — seeds Kitchen (default, #5B4FCF) + Bar (#F2542D).
- [x] Routes under v1: `kitchen` prefix (board; stations CRUD + stations/{station}/menu-items GET+PUT;
      tickets index + tickets/{ticket}/start|bump|recall); reports prep-time-by-station + -by-item;
      broadcasting/auth. KdsController@board = one-shot bootstrap (stations, thresholds, open tickets).
Frontend (tenant, nested under /app):
- [x] echo.js rewritten with a token-auth authorizer (POSTs socket_id+channel_name to /v1/broadcasting/auth
      via the `api` axios instance). Already imported at boot by bootstrap.js → window.Echo global.
- [x] lib/kitchen.js API client (board, stations CRUD, station menu-items get/sync, tickets, start/bump/
      recall, prepTimeByStation/ByItem). lib/ordering.js gained confirm(id).
- [x] pages/kds/Board.vue — live KDS: bootstraps from board(), subscribes per station to the private
      channel for .ticket.created/.ticket.updated, upserts into an id-keyed map, renders open tickets as
      station columns with AGEING COLOURS (fresh/amber/red from thresholds, 1s ticking clock), prominent
      half-and-half + modifiers, Start/Bump buttons, and a "recently bumped" strip with Recall. Refresh
      re-syncs (recovers missed broadcasts). Cleans up channels + clock on unmount.
- [x] pages/kds/Stations.vue — station CRUD (colour picker, default/active, printer target) + item→station
      routing modal (searchable checklist backed by CatalogueApi.menuItems + stationMenuItems get/sync).
- [x] pages/kds/KitchenReports.vue — prep-time-by-station + prep-time-by-item tables (durations mm:ss).
- [x] pages/pos/Register.vue — "Send to kitchen" button (fires via OrderingApi.confirm after a sync);
      once confirmed the cart LOCKS (add/remove/qty/type/table disabled, sync() short-circuits) and a
      "Sent to kitchen" badge shows. Paying still auto-fires server-side if the cashier skipped the button.
- [x] Router: /app children kds.board (`kds`), kds.stations (`kds/stations`), kds.reports (`kds/reports`).
      TenantLayout: new "Kitchen" nav group (ChefHat / Network / Timer icons).

TESTING PENDING: after the user runs the kitchen migration (`…210000`) + `tenant:provision` (seeds
Kitchen+Bar stations) and starts BOTH `php artisan reverb:start` AND `php artisan queue:work` (broadcast
events are QUEUED on QUEUE_CONNECTION=database): route some menu items to Bar → open an order, add items
(incl. half-and-half + modifiers) → "Send to kitchen" → tickets appear on the KDS board in real time on
the right station columns → Start/Bump/Recall reflect live across displays → cart is locked after firing →
pay (auto-fires if not sent) → void cancels open tickets → prep-time reports after bumping. Verify tenant
isolation (a tenant only ever sees its own stations/tickets/channel) and ageing colours cross warn/urgent.
Station KOT printing needs a station printer_target + queue worker + network printer at host:9100.

### PHASE 6 — INVENTORY & PURCHASING  ✅ CODE DONE (all 3 sub-phases; awaiting user's manual migrations)

#### 6a — Stock ledger + automatic sale-deduction + on-hand/valuation  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_220000_create_stock_movement_tables.php`
      → creates `stock_movements` (append-only ledger: tenant_id/branch_id/inventory_item_id, `type`
        [purchase|sale|wastage|transfer|adjustment|count_correction], SIGNED `quantity_base` decimal(16,4),
        `unit_cost` decimal(14,4) cost snapshot [paisa/base unit], SIGNED `value` bigint whole paisa,
        polymorphic source as STRING `source_type`+`source_id` [manual columns, NOT nullableMorphs, so
        the id can hold both a UUID order and bigint GRN/wastage/count], reason_code/reason, business_date,
        created_by). ALTERs `inventory_items` ADD `on_hand_base` decimal(16,4) (denormalised running total).
        ALTERs `orders` ADD `stock_deducted_at` timestamp (idempotency guard for the deduction listener).
- [x] Model StockMovement (BelongsToTenant; TYPE_* consts + types(); casts qty/unit_cost decimal:4,
      value int, business_date date; inventoryItem()/source() morphTo/creator() relations).
      InventoryItem gained on_hand_base (fillable+cast) + movements() hasMany. Order gained
      stock_deducted_at (fillable+cast datetime).
- [x] StockMovementService::record(item, type, signedQtyBase, opts) — THE single writer: in a
      transaction inserts one ledger row (unit_cost defaults to item.cost_per_base_unit; value =
      round(qty×unit_cost); business_date via BusinessDayService) and moves inventory_items.on_hand_base
      by the same signed amount via a scope-free `DB::table()->update(on_hand_base + <sprintf %.4f>)`.
- [x] Automatic sale deduction: CheckoutService dispatches a plain `OrderCompleted(orderId, tenantId)`
      event AFTER the pay() transaction commits. Queued listener `DeductStockForOrder`
      (ShouldQueue, tries=3, backoff=[5,15]) re-loads the order fresh, guards on stock_deducted_at
      (idempotent), and walks each active line's recipe — variant recipe, each half at its multiplier,
      and every modifier recipe — writing one NEGATIVE `sale` movement per recipe line
      (qty_base × (1+waste%) × portion × line-qty). Registered via `Event::listen` in AppServiceProvider.
      CRUCIAL: the listener runs inside `TenantContext::runAs($tenantId, …)` — a queued job has no
      request, and TenantScope is a NO-OP when context is null, so without runAs the loads would be
      unscoped AND tenant_id auto-stamp would not fire.
- [x] Controller Api/V1/Inventory/StockController: onHand (every item + on_hand/value + grand total_value),
      movements (per-item ledger, newest 200), adjust (POST a signed `adjustment` movement — accepts a
      `delta` or an absolute `to`; reason required; tenant-scoped exists rule). Routes under v1 `inventory`
      prefix: GET stock, POST stock/adjust, GET stock/items/{inventoryItem}/movements.
Frontend (tenant, nested under /app):
- [x] lib/inventory.js (stockOnHand/adjustStock/itemMovements + STOCK_MOVEMENT_TYPES).
- [x] pages/inventory/StockOnHand.vue — valuation header, on-hand table (negative on-hand flagged),
      Adjust-stock modal (± delta OR set-to, with a live projected-on-hand preview + reason), and a
      per-item Movements ledger modal. Router route inventory.stock (`inventory/stock`); TenantLayout
      gained an "Inventory" nav group (Warehouse icon).

TESTING PENDING: after the user runs the stock migration (`…220000`) with a queue worker running
(`php artisan queue:work`): pay an order whose items have recipes → a queued `sale` deduction fires,
on_hand_base drops by qty×(1+waste%) per ingredient (halves at their multiplier, modifier recipes too),
orders.stock_deducted_at is set (paying again never double-deducts) → Stock-on-hand shows the new
quantities + valuation → manual adjust (± / set-to) writes an `adjustment` movement and moves on-hand →
per-item movements ledger lists the history. Verify tenant isolation (deduction stamps the order's
tenant_id even off-request via runAs) and that an order with no recipes deducts nothing.

#### 6b — Suppliers + Purchasing (PO→GRN→Bill) + weighted-avg cost recalc  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_230000_create_purchasing_tables.php`
      → suppliers (payment_terms_days drives bill due dates), purchase_orders + purchase_order_lines
        (quantity in PURCHASE units + quantity_base + received_quantity_base), goods_receipts +
        goods_receipt_lines (unit_price per purchase unit + unit_cost_base per BASE unit),
        supplier_bills (subtotal/tax/total/amount_paid/status), supplier_payments.
- [x] Models: Supplier, PurchaseOrder (STATUS_* + isEditable/isOpen), PurchaseOrderLine
      (outstandingBase()), GoodsReceipt (morphMany movements, hasOne bill), GoodsReceiptLine,
      SupplierBill (outstanding()), SupplierPayment — all BelongsToTenant.
- [x] DocumentNumberService — per-tenant sequential numbers (PO-000001 / GRN- / BILL- / WST- / CNT-),
      guarded by the unique (tenant_id, number) index.
- [x] PurchaseOrderService — create/update (lines converted to base units via UnitConverter, received
      quantities carried across an edit), send, cancel, refreshReceiptStatus (sent →
      partially_received → received with a 0.0001 epsilon). A PO NEVER moves stock.
- [x] GoodsReceiptService — THE stock-moving step: per line converts to base, writes a positive
      `purchase` movement via StockMovementService, then recalculates the item's WEIGHTED-AVERAGE
      cost = (on_hand_before × old_avg + received × landed_cost) / on_hand_after (falls back to the
      landed cost when stock was ≤ 0), credits the PO line and advances the PO status. Immutable once posted.
- [x] SupplierBillService — create (optionally against a GRN, one bill per receipt; due date falls
      back to the supplier's payment terms), pay (rejects overpayment, rolls status unpaid → partial →
      paid), cancel (blocked once a payment exists).
- [x] Controllers (Api/V1/Purchasing/): SupplierController (CRUD; deactivates instead of deleting when
      history exists), PurchaseOrderController (index/show/store/update/destroy + send/cancel),
      GoodsReceiptController (index/show/store), SupplierBillController (index/show/store + pay/cancel).
      Service RuntimeExceptions are surfaced as 422s; every FK `exists` rule is tenant-scoped.
- [x] Routes under v1 `purchasing` prefix (23 routes registered).
Frontend (tenant, nested under /app):
- [x] lib/purchasing.js (+ PO_STATUSES / BILL_STATUSES / PAYMENT_METHODS).
- [x] Screens: Suppliers (table + modal CRUD), PurchaseOrders (list, status filter, row actions:
      send / receive / cancel / delete), PurchaseOrderForm (line repeater in purchase units, live
      order value, "save draft" / "save & mark sent"), GoodsReceipts (list + lines modal),
      GoodsReceiptForm (prefills outstanding lines from a PO, converts the outstanding base qty back
      into the ordered unit), SupplierBills (list with outstanding total, create-from-GRN, record
      payment, payments modal). TenantLayout gained a "Purchasing" nav group.

#### 6c — Wastage + Stock count + variance/food-cost reports  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates manually): `2026_08_22_240000_create_wastage_count_tables.php`
      → wastages + wastage_lines (per-line reason_code: spoilage|breakage|staff_meal|complaint|
        training|expiry), stock_counts (open|posted|cancelled) + stock_count_lines (theoretical_base
        frozen at open, nullable counted_base, variance_base/value, unique[count,item]).
- [x] Models: Wastage (reasonCodes()), WastageLine, StockCount (isOpen()), StockCountLine.
- [x] WastageService::post — one NEGATIVE `wastage` movement per line at the item's current average
      cost, with the LINE's reason_code stamped onto the ledger row (so wastage-by-reason needs no join).
- [x] StockCountService — open() freezes theoretical on-hand + cost for every active item;
      save() records counted quantities and recomputes variances; post() writes a signed
      `count_correction` movement per non-zero variance (uncounted lines are skipped — blank ≠ zero)
      and locks the count; cancel().
- [x] Controllers (Api/V1/Inventory/): WastageController (index/show/store), StockCountController
      (index/show/store=open, update=save counted, post, cancel).
- [x] Reports (Api/V1/Reports/InventoryReportController): stockValuation, theoreticalVsActual (from
      posted counts), wastageByReason, foodCostPercent (COGS from `sale` ledger rows ÷ net sales =
      subtotal − discount on completed orders; wastage reported alongside but NOT folded in),
      supplierPriceDrift (first vs latest landed cost per item/supplier), payablesAgeing
      (current / 1-30 / 31-60 / 61-90 / 90+ buckets, plus by-supplier totals).
- [x] Routes: v1 `inventory` prefix gained wastages + stock-counts; `reports` prefix gained the six
      Phase 6 reports.
Frontend (tenant, nested under /app):
- [x] lib/inventory.js extended (wastages, stock counts, all six reports, WASTAGE_REASONS, AGEING_BUCKETS).
- [x] Screens: inventory/Wastage.vue (list + multi-line record-wastage modal with live estimated value),
      inventory/StockCounts.vue (list + "start a count"), inventory/StockCountSheet.vue (count sheet with
      live variance per line, save progress, post — saves before posting), reports/Inventory.vue (four
      headline stat cards + the five report tables). TenantLayout "Inventory" group gained Wastage,
      Stock counts and Inventory reports.
- [x] `npm run build` clean (all Phase 6b/6c screens compile).

TESTING PENDING (6b + 6c): after the user runs `…230000` and `…240000` with a queue worker running:
supplier CRUD → PO (draft → sent) → receive against it (partial, then full) and check on-hand rises,
cost_per_base_unit becomes the weighted average, and the PO advances to partially_received → received →
bill the receipt and pay it (part, then full) → wastage document deducts stock at average cost →
stock count: open (freezes theoretical), enter counts, post (writes count_correction movements) →
inventory reports (food cost %, wastage by reason, theoretical vs actual, price drift, payables ageing).
Verify tenant isolation on every new endpoint and that a posted receipt/count cannot be edited.

### PHASE 7 — TABLES, FLOOR PLAN, SPLIT AND MERGE  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates): `2026_08_22_260000_create_table_service_tables.php`
      → floors; dining_tables (number, seats, x/y as PERCENTAGES of the plan area so a layout
        survives any screen size, shape square|round, status free|seated|ordered|billed);
        table_sessions (waiter_id, covers, seated_at/closed_at, business_date, merged_into_id);
        order_splits (sequence, method by_item|evenly, amount, amount_paid, status) +
        order_split_items. ALTERs `orders` to add dining_table_id, table_session_id, waiter_id
        (all nullable — takeaway/delivery never touch a table).
- [x] Models: Floor, DiningTable (statuses(), isFree(), openSession() hasOne scoped to open),
      TableSession (isOpen(), turnMinutes()), OrderSplit (outstanding()), OrderSplitItem.
      Order gained diningTable/tableSession/waiter/splits relations + the three fillables.
- [x] TableService — the waiter flow: seat() (refuses an occupied or out-of-service table),
      transferTable() (moves the visit AND its orders, re-derives both tables' status),
      transferWaiter(), merge() (absorbed session's orders move across, covers add up, source
      session closed with merged_into_id and its table freed), close() (refuses while an order is
      still open), and refreshStatus() — the single writer of dining_tables.status, re-derived from
      the live session: no session → free; all orders settled → billed; an order with the kitchen →
      ordered; else seated.
- [x] OrderSplitService — splitEvenly() uses `Money::allocateEvenly()` and splitByItem() shares the
      ORDER-LEVEL DISCOUNT across bills with `Money::allocate()` weighted by line value, so every
      paisa lands and the shares always add back to the bill (req: "using allocate()"). By-item
      validates that each line appears exactly once across all bills — no line double-billed, none
      left unpaid. Re-splitting refuses once any share has been paid. Splits are a BILLING VIEW:
      they never alter the order's lines or totals.
- [x] Controllers (Api/V1/Tables/): FloorController, DiningTableController (index, plan = one-shot
      floor-plan read with each table's live visit, store/update/destroy, and a BULK `positions`
      endpoint so a drag session saves in one request), TableSessionController (index/show/store=seat,
      update covers, transfer-table, transfer-waiter, merge, close), OrderSplitController
      (index, evenly, by-item, pay one share, clear).
      **Both transfers are approval-logged** with `Approval::ACTION_TRANSFER` + PIN + reason, as req.md
      requires; the metadata records which table/waiter it went to.
- [x] Reports (Api/V1/Reports/TableReportController): table turn time (closed visits, merged-away
      sessions EXCLUDED so a merge does not understate the turn), sales by waiter, average cover
      value (sales ÷ covers per day).
- [x] Order ↔ table wiring: `OrderController@store` accepts `table_session_id` and stamps
      dining_table_id / waiter_id / table_label from the visit; confirm(), voidOrder() and
      CheckoutController@pay all call `refreshStatus()` so the plan's colours follow the order
      through kitchen → bill → settle.
- [x] `TenantProvisioningService::seedFloorPlan()` — a new tenant starts with a "Main floor" and six
      laid-out tables (T1–T6) rather than an empty canvas.
- [x] Routes under v1: `tables` (plan, floors CRUD, tables CRUD, positions), `table-sessions`
      (+ transfer/merge/close), `orders/{order}/splits` (+ evenly / by-item / pay / clear), and three
      report endpoints. 141 v1 routes resolve.
Frontend (tenant, nested under /app, new "Tables" nav group):
- [x] lib/tables.js + TABLE_STATUSES (status → label, dot colour, chip classes).
- [x] pages/tables/FloorPlan.vue — the plan itself: tables absolutely positioned by percentage,
      round/square shapes, status colours + legend + free/occupied counts, an "Edit layout" mode with
      real mouse dragging (clamped to the plan, bulk-saved), and a table sheet that seats guests,
      opens/continues the order at the till, moves the table (approval), merges, or closes the visit.
- [x] pages/tables/ManageTables.vue — floors + tables CRUD.
- [x] pages/pos/SplitBillDialog.vue — split evenly (with a live per-guest estimate) or by item
      (assign every line to a bill, with per-bill running totals), then settle each share; wired into
      the till behind a new "Split" button next to Discount/Void.
- [x] Register.vue picks up `?table_session=` from the floor plan, resumes that visit's open order
      or attaches the next one to it, and clears the visit on reset.
- [x] pages/reports/TableReports.vue — three stat cards + tab-switched tables for turn time, sales
      by waiter and average cover value.
- [x] `npm run build` clean.

TESTING PENDING (all of Phase 7): after `php artisan migrate` (and `tenant:provision` for the
starter floor, or add floors/tables by hand): seat a table → take the order from the plan → watch the
table go seated → ordered → billed → close it and see it free again; drag the layout and reload;
split a bill evenly and by item and check the shares sum to the total; merge two tables; transfer a
table and a waiter (both should demand a manager PIN and write an approvals row); then the three
reports. Verify tenant isolation on every new endpoint.

## ✅ PHASE 6 & 7 SIGNED OFF (tested 2026-08-25)

**Phase 6 — all three sub-phases PASS.**
- 6a: manual adjustment −0.2 → 5 kg wrote an `adjustment` movement, valuation Rs 600. The queued
  sale deduction had already written a `sale` movement of −0.2 kg @ Rs 120 from a real order.
- 6b **weighted-average cost verified twice against hand arithmetic**:
  start 5 kg @ Rs 120 → receive 6 kg @ Rs 100 → (5×120 + 6×100)/11 = **Rs 109.0909** ✔ (exact),
  then receive 4 kg @ Rs 120 → (11×109.0909 + 4×120)/15 = **Rs 112.00** ✔ (exact).
  PO advanced draft → sent → partially_received (6/10) → received (10/10); the receipt form pulled
  the outstanding balance each time (10 kg, then 4 kg). Bill from GRN = Rs 480 with the due date
  auto-set to bill date + 15 days from the supplier's payment terms; part-pay → `partial`,
  full pay → `paid`; the duplicate-bill guard fired.
- 6c: wastage wrote off 2 kg at the current average (Rs 224) and rejected an unknown reason code.
  Stock count froze theoretical 13 kg, counted 12.5 → variance −0.5 kg / −Rs 56, posted a
  `count_correction`, and refused further edits once posted.
- Ledger holds all five movement types; all six inventory reports return correct data
  (valuation Rs 1,400 = 12.5 kg × Rs 112; price drift caught the Rs 100 → Rs 120 move;
  payables ageing correctly empty once the bill was paid).

**Phase 7 — PASS after one bug fix.**
- 🐛 **FIXED: orders were never linked to their table.** `OrderService::open()` builds an explicit
  whitelist of columns and silently dropped `dining_table_id` / `table_session_id` / `waiter_id`,
  so a table stayed "seated" no matter what was ordered and the waiter reports saw nothing. This
  hit the real controller path too, not just the test. Fixed by adding the three fields to `open()`.
- Verified after the fix: seat (double-seat guard fires) → order links to the visit →
  fire ⇒ table turns **ordered** → pay ⇒ **billed** → close ⇒ table **free**, session closed with a
  turn time. Close is correctly refused while an order is unpaid.
- Merge: covers added (4+2=6), the absorbed session closed with `merged_into_id`, its orders moved
  to the surviving visit, and its table freed. Transfer: the visit moved T1→T3, the order's table
  followed it, T1 freed and T3 seated.
- Split bills: evenly across 3 on Rs 6,600 → 2200/2200/2200 summing exactly to the payable; by item
  → 4400/2200, also exact. The "every item must be on a bill" guard fired on a leftover line.
- All three table reports return data (3 closed visits, avg 186 min; sales by waiter; average cover
  value Rs 157.14 over 14 covers).

NOT covered by this pass: the manager-PIN gate on transfers was exercised at service level only —
the controller's `ManagerApprovalService::authorize()` call needs a real PIN to prove end to end.
Test data left behind on purpose so the screens are populated: supplier Al-Karam Flour Mills,
PO-000001, GRN-000001/2, BILL-000001 (paid), 2 wastage docs, 2 stock counts. Orders #1020–#1025 were
voided as test artifacts; the user's own open orders (#1002, #1005, #1006, #1009–#1012) were
voided in error during cleanup and RESTORED to `open`.

### PHASE 8 — PRICING, DEALS, COMBOS  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates): `2026_08_22_270000_create_pricing_tables.php`
      → price_rules (scope item|order, optional category/menu_item target, discount_type
        percent|amount|fixed_price, priority, stackable); price_rule_conditions (type +
        json payload: day_of_week / time_window / date_range / order_type / min_spend);
        combos, combo_slots (min/max choices), combo_slot_options (variant + price_delta upgrade).
        ALTERs `order_items` to add price_rule_id, discount_source, combo_id, combo_line_key.
- [x] Models: PriceRule (applyTo() computes the discounted unit price), PriceRuleCondition,
      Combo, ComboSlot, ComboSlotOption. OrderItem gained the four columns + priceRule()/combo().
- [x] **PricingService** — the engine. Date-ish conditions (day_of_week, date_range) are judged
      against the BUSINESS DATE, so a 01:00 sale still counts as Tuesday's trading day; a
      time_window is judged against the WALL CLOCK, because "happy hour 3–6" means the clock on
      the wall. A window that crosses midnight (22:00–02:00) is handled rather than treated as
      empty. Rules run cheapest-priority-first; a non-stackable rule ends the search; a rule that
      would RAISE the price is ignored. Ramadan-style overrides are just a rule with a date_range
      condition + its own window at a higher priority — no special-casing.
- [x] **Price is locked at line-add** (req): OrderService::createLine() asks the pricing service for
      the unit price and SNAPSHOTS the result plus `price_rule_id` / `discount_source='rule'` onto
      the line, so a bill never shifts under the guest when happy hour ends mid-meal. A manual
      line_discount records `discount_source='manual'`. The pricing context is computed once per
      syncItems() so every line in one cart edit sees the same instant.
- [x] **ComboService** — a combo is stored as one order line PER chosen component, so each still
      resolves its own recipe and costs/deducts stock exactly like an à-la-carte item. The fixed
      price is shared across those lines with `Money::allocate()` weighted by each component's own
      menu price (a zero-priced component still gets weight 1), so the lines always add back to the
      combo price with no paisa lost. Upgrades (price_delta) are added before allocation. Slot
      min/max and option membership are validated.
- [x] Controllers: Api/V1/Pricing/PriceRuleController (CRUD, conditions replaced wholesale on save,
      + a `preview` dry-run showing which rules would fire right now), ComboController (CRUD with
      slots/options replaced wholesale). Both DEACTIVATE instead of deleting once a rule/combo has
      been sold, so the audit trail survives. OrderController@addCombo sells one.
- [x] Reports (Api/V1/Reports/PricingReportController): promotion uptake & margin (per rule: lines,
      qty, revenue, cost, margin, margin %; meta carries uptake % of all lines sold) and discount
      split by source (rule / manual / loyalty, with order-level manual discounts reported alongside).
- [x] Routes: v1 `pricing` prefix (price-rules + preview, combos), `orders/{order}/combo`, and two
      report endpoints. All register.
Frontend (tenant, new "Pricing & deals" nav group):
- [x] lib/pricing.js (+ DISCOUNT_TYPES / RULE_SCOPES / CONDITION_TYPES / WEEKDAYS / ORDER_TYPES and
      a describeCondition() helper for the list).
- [x] pages/pricing/PriceRules.vue — rules table showing what/when/priority, a builder with a
      condition editor per type (weekday toggles, time window, date range, order-type toggles,
      min spend), and a "What's live now" preview dialog.
- [x] pages/pricing/Combos.vue — combo builder (slots with min/max, options with upgrade prices)
      plus an à-la-carte comparison column so the saving is visible.
- [x] pages/pos/ComboDialog.vue — till picker: choose a combo, pick each slot (single-choice slots
      behave like radios), see upgrades priced live, then add. Wired to a "Combos" button on the
      till; the cart is rebuilt from the server afterwards because the combo's lines are created
      server-side.
- [x] pages/reports/PricingReports.vue — three stat cards + tab-switched uptake/margin and
      discount-by-source tables.
- [x] `npm run build` clean.

FIXED 2026-08-29 — order-scope price rules were never applied. `PricingService::orderDiscount()`
existed but nothing called it, so only item-scope rules reached a bill; a "10% off the order" rule
did nothing at the till. `OrderService::recalculate()` now evaluates order-scope rules on every
cart change (they depend on the subtotal, so they are re-derived rather than snapshotted the way
item prices are) and writes `discount_type = 'rule'` with the rule's name as the reason. A manual
manager-approved discount, and loyalty redemption, still win — `hasManualDiscount()` treats any
`discount_type` other than `'rule'` as a human decision and leaves it alone. Verified in the
browser: 10%-off-the-order rule, one Rs 200 line → subtotal 200 / discount 20 / total 180; a second
line → 400 / 40 / 360.

STILL OPEN: the till's cart rows print `est_unit * quantity` (the client-side menu price), so an
ITEM-scope rule reduces the subtotal but the individual line still shows the undiscounted price.

TESTING PENDING (all of Phase 8): after `php artisan migrate`. Suggested checks: a happy-hour rule
(Tue–Thu 15:00–18:00, dine-in, 20% off a category) should show in "What's live now" only inside its
window; adding an item inside the window must snapshot the reduced price AND price_rule_id, and the
price must NOT change when the window closes mid-order; an order-scope min-spend rule should only
fire above its threshold; a combo's component lines must sum exactly to the combo price (plus any
upgrade) and each must still deduct its own recipe; then both reports.

### PHASE 9 — CUSTOMERS, LOYALTY, DELIVERY, RIDERS  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates): `2026_08_22_280000_create_customer_delivery_tables.php`
      → customers (PHONE as the key, plus denormalised orders_count/total_spend/first+last_order_at),
        customer_addresses (zone, directions for the rider, is_default), delivery_zones (fee,
        min_order, eta_minutes), loyalty_accounts, loyalty_transactions (append-only signed points
        ledger with expires_at), riders (float_amount = cash they are holding), deliveries
        (status pending→assigned→out→delivered/failed, cod_amount, collected_amount, settled_at,
        cash_movement_id). ALTERs `orders` to add customer_id + customer_address_id.
- [x] `config/loyalty.php` — earn_per_paisa (1 point per Rs 100), point_value_paisa (1 point = Rs 1),
      min_redeem_points, expiry_months. All env-overridable.
- [x] Models: Customer (isRepeat()), CustomerAddress (oneLine()), DeliveryZone, LoyaltyAccount
      (valueInPaisa()), LoyaltyTransaction, Rider, Delivery (minutesOnRoad(), outstandingCod()).
      Order gained customer/customerAddress/delivery relations + the two fillables.
- [x] CustomerService — phone normalisation so lookups match regardless of formatting,
      findOrCreateByPhone (which also opens the loyalty wallet, so points can be earned on the very
      first order with no special case), recordOrder() rolling the denormalised history forward.
- [x] LoyaltyService — integer points throughout. earn() is IDEMPOTENT PER ORDER (a queued retry
      never doubles an award) and is calculated on NET spend so a tax change cannot quietly alter
      the scheme; redeem() refuses below the minimum, above the balance, or above what the bill is
      worth; adjust() for manager corrections; expireDue() ages points out, expiring each earn row
      at most once and never pushing a balance below zero.
- [x] DeliveryService — createFor (idempotent per order; an unpaid order goes out as COD),
      assign / dispatch / deliver / fail, and **settle(): one `cash_in` movement into the cashier's
      OPEN register session** for the whole batch, linking every delivery to it and clearing that
      much from the rider's float — so the drawer's expected cash (and the blind close) accounts
      for money that arrived through the door. riderSummary() reports float, orders out, COD
      expected vs cash collected.
- [x] Controllers: Api/V1/Customers/CustomerController (index, **lookup** = the till's phone-first
      one-hop returning customer + addresses + points + history, CRUD, history, address CRUD with
      single-default enforcement), LoyaltyController (balance + ledger, redeem — which applies the
      value to the order as a discount so Phase 8's discount-by-source separates it automatically,
      adjust), Api/V1/Delivery/DeliveryController (zones CRUD, riders CRUD, runs board with
      assign/dispatch/deliver/fail, and rider settle).
- [x] CheckoutController now earns points, rolls the customer's history forward, and creates the
      delivery run for a delivery order — all idempotent.
- [x] Reports (Api/V1/Reports/DeliveryReportController): repeat-customer rate (+ a top-regulars
      leaderboard), delivery time by zone measured dispatch→delivered against the zone's promised
      ETA with an on-time %, rider settlement, and COD outstanding.
- [x] `loyalty:expire` console command (per tenant, inside each tenant's context because a
      scheduled command has no request to resolve one from) scheduled daily at 00:30.
- [x] Routes: v1 `customers` + `delivery` prefixes and four report endpoints. 185 v1 routes resolve.
Frontend (tenant, new "Customers & delivery" nav group):
- [x] lib/customers.js (CustomersApi + DeliveryApi + DELIVERY_STATUSES / LOYALTY_TYPES).
- [x] pages/customers/Customers.vue — customer list with repeat/new badges, and a record sheet with
      tabs for addresses, order history and the points ledger, plus a manager points adjustment.
- [x] pages/pos/CustomerDialog.vue — **the phone-first till lookup**: type a number, get the person,
      their points (redeemable straight onto the bill), their delivery addresses and recent orders;
      create them on the spot if the number is new.
- [x] pages/delivery/DeliveryBoard.vue — runs board with assign / send / delivered (capturing cash
      collected) / failed, plus a "riders holding cash" panel whose Settle button files the cash
      into the open drawer.
- [x] pages/delivery/ZonesRiders.vue — zones and riders admin.
- [x] pages/reports/DeliveryReports.vue — four stat cards + tab-switched tables for the four reports.
- [x] `npm run build` clean.

TESTING PENDING (all of Phase 9): after `php artisan migrate`. Suggested checks: look a new number
up at the till and create the customer; pay an order and confirm points appear (1 per Rs 100 of net
spend) and orders_count increments; redeem points and see the bill drop with the discount attributed
to `loyalty` in the Phase 8 report; set up a zone + rider, take a delivery order, assign → send →
delivered with cash collected, then settle the rider and confirm a `cash_in` movement lands in the
open drawer and the rider's float clears; then the four reports; and `php artisan loyalty:expire
--dry-run`.

### PHASE 10 — ADMIN, HR, PAYROLL, ACCOUNTS, REPORTS  ✅ CODE DONE (awaiting user's manual migration)
Backend:
- [x] Migration (NOT yet run — user migrates): `2026_08_22_290000_create_hr_accounting_tables.php`
      → employees, salary_structures (EFFECTIVE-DATED), shifts, shift_assignments, attendance,
        advances, deductions, payroll_runs, payroll_lines, expense_categories, expenses,
        accounts, journal_entries. 13 tables.
- [x] Models: Employee (salaryOn(date)), SalaryStructure, Shift (paidHours(), handles a shift
      crossing midnight), ShiftAssignment, Attendance (payableDays()), Advance (outstanding()),
      Deduction, PayrollRun, PayrollLine, ExpenseCategory, Expense, Account, JournalEntry.
- [x] **PayrollService** — a draft run can be recalculated as often as you like (the normal
      workflow is: fix attendance → recalculate). Base pay follows the pay type; a MONTHLY salary
      is pro-rated by days actually worked so a mid-month joiner is paid for what they did.
      Deductions pick up one-offs dated in the period plus every active recurring one; advances are
      recovered oldest-first but never beyond the pay remaining. **Every figure is snapshotted onto
      the line** — including the employee's name and pay type — because salary structures are
      effective-dated and staff leave: re-opening an old run must show what was actually paid.
      Posting locks the run, credits the advances and writes the journal.
- [x] **LedgerService** — double entry. `post()` REFUSES anything that does not balance, so a
      period always sums to zero. System accounts (sales, COGS, payroll, expenses, cash, wages
      payable) are created on demand per tenant. Payroll posts expense/wages-payable with
      deductions credited back so the entry balances; expenses post cost/cash. Plus a trial balance.
- [x] **ReportSuiteService** — all nine reports req.md lists, each returning the SAME envelope
      (columns + rows + totals) so one screen and one exporter serve them all: hourly sales heatmap,
      item mix with margin, food cost trend, voids & discounts by cashier, cash variance by cashier,
      supplier price drift, wastage by reason, payroll vs sales %, and a P&L summary.
      All filter by branch + business-date range. Payroll is APPORTIONED across the days of its
      period, so a monthly run can be compared against any range.
- [x] Controllers: Api/V1/Hr/{EmployeeController (staff, effective-dated salary that closes off the
      previous structure, advances, deductions), AttendanceController (day sheet, upsert-per-day
      attendance with hours + lateness derived on save, shifts, roster), PayrollController
      (create/recalculate/post/mark-paid/delete)}; Api/V1/Accounting/{ExpenseController (categories,
      expenses — a cash expense ALSO writes a petty-cash-out movement into the open drawer so the
      till reconciles), LedgerController (accounts, journal, trial balance, manual balanced posting)};
      Api/V1/Reports/ReportSuiteController (catalogue + run + **CSV export**).
- [x] EXPORT NOTE: CSV, not binary .xlsx — Excel opens it natively, it streams without holding a
      workbook in memory, and it adds no dependency (none was installed). A UTF-8 BOM is written so
      Excel reads it correctly, and money is exported in RUPEES with 2dp so spreadsheet sums are
      right (paisa integers would be off by 100). A true .xlsx can layer onto the same builders.
- [x] `summary:daily` console command — the owner's daily summary (net sales, gross/net profit,
      payroll %, top item), per tenant inside each tenant's context; scheduled daily at 06:00.
- [x] Routes: v1 `hr` + `accounting` prefixes and `report-suite`. 218 v1 routes resolve.
Frontend (two new nav groups, "Staff & payroll" and "Accounting"):
- [x] lib/admin.js (HrApi + AccountingApi + ReportSuiteApi with a blob-based CSV download, since the
      API is token-authenticated and a plain link cannot carry the bearer token).
- [x] pages/hr/Employees.vue — staff list plus a record sheet with salary history, advances,
      deductions and recent attendance.
- [x] pages/hr/Attendance.vue — the day sheet: shift, status, clock in/out and overtime per person,
      saved row by row, with a "mark all present" shortcut.
- [x] pages/hr/Payroll.vue — runs list and a run sheet with every calculated line and the
      recalculate → post → mark-paid flow.
- [x] pages/accounting/Expenses.vue — expenses + categories, with the "take it out of the drawer"
      option. (The ledger screen that once lived here — journal, trial balance, chart of accounts —
      was split into two dedicated pages in 2026-09-03: ChartOfAccounts.vue + JournalEntries.vue,
      with account/entry create & show moved into popups. See the dated note at the end.)
- [x] pages/reports/ReportSuite.vue — one screen driving all nine reports from the server-declared
      columns, with branch/date filters and an Export button.
- [x] `npm run build` clean.

TESTING PENDING (all of Phase 10): after `php artisan migrate`. Suggested checks: add an employee +
salary structure, mark attendance for a few days, create a payroll run and confirm the pro-rating,
advance recovery and deductions; post it and check the journal balances on the trial balance; record
a cash expense from the drawer and confirm the petty-cash movement appears in the open session; then
each of the nine reports and a CSV export; and `php artisan summary:daily --date=YYYY-MM-DD`.

### PHASE 11 — FISCAL, AGGREGATORS, OFFLINE, HARDENING  ✅ CODE DONE (awaiting user's manual migration)
⚠️ **FBR driver deliberately NOT implemented.** req.md says "Ask me for the current API spec before
building" — so everything AROUND it is finished (pending record, queued job with retry/backoff,
receipt block, retry button, daily reconciliation) and `FbrFiscalDriver` throws with a clear message
until the spec arrives. Wiring FBR up means filling in exactly two methods there: buildPayload() and
submit(). Nothing else changes.

Backend:
- [x] Migrations (NOT yet run — user migrates): `2026_08_22_300000_create_fiscal_aggregator_tables.php`
      (fiscal_profiles with ENCRYPTED credentials, fiscal_invoices, aggregators, aggregator_skus;
      ALTERs orders to add aggregator_id + external_reference) and
      `2026_08_22_310000_add_performance_indexes.php` (the index review — 11 composite indexes on
      the queries the reports and busiest screens actually run, each added defensively).
- [x] **Fiscal**: `FiscalDriver` interface + `FiscalResult`, `NullFiscalDriver` (issues a clearly
      marked LOCAL- reference so the whole pipeline can be exercised without pretending to be the
      tax authority), `FbrFiscalDriver` (stub, see above). `FiscalService` writes a `pending` row at
      checkout and queues `SubmitFiscalInvoice` — **nothing in the payment path makes a network
      call**, so the sale completes and prints even when the authority is down (req). The job
      retries 5× with a widening backoff (30s → 15m); a final failure leaves the row `failed` with
      its error for the reconciliation report. On success the INVOICE is stamped, which is what
      fills the fiscal number + QR block Phase 3 reserved on the receipt.
- [x] Fiscal reconciliation: per-day filed / pending / failed / skipped with the UNREPORTED SALES
      TOTAL — the number that says what the tax office cannot see.
- [x] **Aggregators**: `aggregators` (token stored HASHED, shown once) + `aggregator_skus`
      (their SKU → our variant). `POST /api/integrations/orders` is authenticated by the
      AGGREGATOR's own token via new `aggregator.token` middleware — nobody is signed in at 2am —
      which also sets the tenant context, since there is no user to derive it from. Tokens are
      compared as hashes. Ingestion is IDEMPOTENT on (aggregator, external_reference) because
      aggregators retry webhooks, REJECTS an order containing any unmapped SKU rather than sending a
      partial order to the kitchen, and then takes the ordinary OrderService path — so an aggregator
      order costs, fires and deducts stock exactly like a walk-in. `order_type = aggregator`.
- [x] **Hardening**: per-TENANT rate limiting (300/min per tenant, 120/min per aggregator) so one
      busy restaurant can never exhaust another's budget; `backup:run` (mysqldump with
      --single-transaction so a trading restaurant is not locked, plus a rolling retention window);
      `tenant:export` (one CSV per tenant-owned table, chunked so a large tenant never has to fit in
      memory); `health:check` (the three silent failures: dead printer, stalled queue, unfiled
      fiscal invoices — none of which interrupt a sale, which is why nobody notices);
      `audit:tenant-isolation` (models missing BelongsToTenant + `exists:`/`unique:` rules that
      bypass the tenant scope — the Phase 2 bug class). Scheduled: backup 03:30, health every 15 min.
- [x] **AUDIT RESULT: clean.** `php artisan audit:tenant-isolation` reports no problems across the
      whole codebase — every tenant-owned table is scoped and every exists/unique rule against one
      is tenant-scoped. (It initially flagged 4 rules in the PLATFORM controllers; `plans` and
      `tenants` have no tenant_id — they are platform-global — so the audit now only inspects
      genuinely tenant-owned tables rather than training people to ignore it.)
Frontend:
- [x] **Offline cashier** (`lib/offline.js`, Dexie): caches the menu per tenant and falls back to it
      when the server is unreachable, so the grid still renders; a sale whose payment fails with no
      network is QUEUED whole (order + items + payments) in IndexedDB and replayed on reconnect.
      Replay is oldest-first and STOPS AT THE FIRST FAILURE, because applying later orders first
      would scramble order numbers and stock deduction. `canRunOffline()` is the single gate for the
      req rule that **day close and fiscal invoicing are not allowed offline**; the cash drawer
      refuses to close while offline OR while sales are still queued, since a blind close against a
      drawer that has not seen those sales would produce a fictional variance.
- [x] Register shows an offline/queued banner and a synced count.
- [x] pages/integrations/Fiscal.vue — registration (credentials write-only, never read back), the
      submission log with per-invoice retry, and the daily reconciliation; it states plainly that the
      FBR driver awaits its spec.
- [x] pages/integrations/Aggregators.vue — aggregator setup (token shown ONCE) and SKU mapping.
- [x] New "Integrations" nav group. `npm run build` clean. 272 routes resolve.

TESTING PENDING: after `php artisan migrate`. Suggested checks: take a sale with the network off
(DevTools → Offline) and confirm it queues, then reconnect and watch it sync; try to close the
drawer while offline and confirm it refuses; create an aggregator, map a SKU, and POST an order to
/api/integrations/orders with its bearer token — then send the SAME external_reference again and
confirm it is treated as a duplicate; check the fiscal log shows the sale as pending/skipped and
that reconciliation totals the unfiled amount; and run `backup:run`, `tenant:export {id}` and
`health:check`.

### 🎉 ALL 11 PHASES OF req.md ARE NOW CODE-COMPLETE.
Phases 0–5 and 6–7 are tested and signed off; 8, 9, 10 and 11 await runtime testing.

## Migrations awaiting manual run (user prefers to review + migrate themselves)
- `2026_08_22_170000_create_billing_tables.php` (Phase 1)
- `2026_08_22_180000_create_catalogue_tables.php` (Phase 2)
- `2026_08_22_190000_create_ordering_tables.php` (Phase 3)
- `2026_08_22_200000_create_register_tables.php` (Phase 4 — also ALTERs orders to add register_session_id)
- `2026_08_22_210000_create_kitchen_tables.php` (Phase 5 — also ALTERs orders to add confirmed_at)
- `2026_08_22_220000_create_stock_movement_tables.php` (Phase 6a — creates stock_movements; ALTERs
  inventory_items to add on_hand_base and orders to add stock_deducted_at)
- `2026_08_22_230000_create_purchasing_tables.php` (Phase 6b — suppliers, purchase_orders + lines,
  goods_receipts + lines, supplier_bills, supplier_payments)
- `2026_08_22_240000_create_wastage_count_tables.php` (Phase 6c — wastages + lines, stock_counts + lines)
- `2026_08_22_250000_add_firing_rounds_to_order_items.php` (**BLOCKING for the register** — adds
  fired_at + fired_round to order_items; the till cannot sync a cart without it)
- `2026_08_22_260000_create_table_service_tables.php` (Phase 7 — floors, dining_tables,
  table_sessions, order_splits + order_split_items; ALTERs orders to add dining_table_id,
  table_session_id, waiter_id)

- `2026_08_22_270000_create_pricing_tables.php` (Phase 8 — price_rules + conditions, combos +
  slots + options; ALTERs order_items to add price_rule_id, discount_source, combo_id,
  combo_line_key)

- `2026_08_22_280000_create_customer_delivery_tables.php` (Phase 9 — customers, customer_addresses,
  delivery_zones, loyalty_accounts + transactions, riders, deliveries; ALTERs orders to add
  customer_id + customer_address_id)

- `2026_08_22_290000_create_hr_accounting_tables.php` (Phase 10 — employees, salary_structures,
  shifts, shift_assignments, attendance, advances, deductions, payroll_runs + lines,
  expense_categories, expenses, accounts, journal_entries)

- `2026_08_22_300000_create_fiscal_aggregator_tables.php` (Phase 11 — fiscal_profiles,
  fiscal_invoices, aggregators, aggregator_skus; ALTERs orders to add aggregator_id +
  external_reference)
- `2026_08_22_310000_add_performance_indexes.php` (Phase 11 index review — composite indexes on the
  report and hot-screen queries; safe to re-run, each index is added only if missing)

STATUS 2026-08-25: everything up to and including `…290000` has been RUN by the user (Phases 6–10
migrated; 6 and 7 also tested and signed off). The two Phase 11 migrations (`…300000`, `…310000`)
are outstanding.

NOTE: migrations are written but NEVER run by the assistant — the user reviews and migrates.
Run:  `php artisan migrate`  then  `php artisan db:seed`  (or `migrate:fresh --seed` for a clean slate).
For Phase 2/3/5 demo data also run `php artisan tenant:provision` (seeds base units + conversions +
payment methods + kitchen/bar stations). Phase 3 printing/receipts need a queue worker: `php artisan
queue:work`. Phase 5 live KDS needs BOTH `php artisan reverb:start` and `php artisan queue:work`
(broadcast events are queued on QUEUE_CONNECTION=database).

---

## How to run (dev)
- API + Vite: `php artisan serve` (or Laragon vhost) + `npm run dev`
- Queue: `php artisan queue:work` (Horizon can't run on Windows)
- Reverb: `php artisan reverb:start`
- Redis: ensure Laragon Redis is running

## Browser test — Phases 0–5 (2026-08-25, tenant `demo` on https://restaurant-system.dev)
Run end-to-end in Chrome against the live app. **Everything below passed.**
- **Phase 0/2:** unified login session, tenant context, sidebar; Units + conversions seeded
  (kg→g 1000, bag→g 20000), Inventory items (Flour, base kg @ Rs 120/kg), Menu items (Pizza,
  4 variants), Categories/Taxes screens.
- **Phase 4:** register session #1 open (float Rs 25,000) — blind (expected cash hidden);
  cash-movement form + ledger render; the POS grid is correctly gated on an open session.
- **Phase 3:** added Pizza (Spicy Rs 2,600) + Cheese modifier (Rs 100) → cart Rs 2,700 →
  paid cash tendered Rs 3,000 → change Rs 300 computed → order #1013 completed. Sales report
  shows 1 order, Rs 2,700, tax Rs 411.86 finalised at payment, Cash Rs 2,700.
- **Phase 5:** "Send to kitchen" fired order #1013, the cart LOCKED and showed a "Sent to
  kitchen" badge; the KDS board showed the ticket on the right station with its modifier and an
  amber ageing timer; Start → Bump moved it to "recently bumped" with Recall.
  NOTE: the board header reads "Offline" because `php artisan reverb:start` is not running —
  the board still bootstraps over HTTP; live push needs Reverb + `queue:work`.
- Phase 6 screens render (e.g. Suppliers shows an empty table) but cannot be exercised until
  their migrations are run. Phase 1 (platform admin) was NOT tested — it needs a super-admin
  sign-in, which the assistant does not perform (credential entry).

### Fixed during that test (2026-08-25)
1. **`reports/prep-time-by-item` returned 500** — `COUNT(*) as lines` is invalid because `LINES`
   is a RESERVED WORD in MySQL 8. Aliased to `line_count` in the query and renamed back to
   `lines` in the JSON response, so the frontend contract is unchanged.
2. **KitchenReports.vue blanked BOTH tables when either report failed** — the two calls shared a
   `Promise.all`, so one rejection discarded the successful result and looked like "no data".
   Now `Promise.allSettled`, each table filled independently, with a visible error banner.
3. **Native browser dialogs removed (user request: modals everywhere, never JS alerts)** —
   Register.vue's `prompt()` for the discount amount is now a themed "Apply discount" modal
   (amount **or** percent, validated, hands off to ManagerApprovalDialog for PIN + reason), and
   the post-payment `alert()` is now a themed "Payment complete" modal showing change due and
   the invoice number. No `alert`/`confirm`/`prompt` remains anywhere in `resources/js`.

### Also fixed in the same session (2026-08-25, second pass)
4. **Same `Promise.all` blanking bug found in TWO more report pages and fixed** — a scan for the
   pattern showed `reports/Sales.vue` (4 panels) and `reports/Inventory.vue` (6 panels) had it
   too: any single failing report blanked EVERY panel on the page with no error. Both now use
   `Promise.allSettled` with a per-panel fill and an error banner naming the failed reports.
   Proven on the Inventory page: five reports fail (Phase 6 tables not migrated) and are named
   in the banner while stock valuation still renders — previously all six would have gone blank.
   NOTE: the remaining `Promise.all` calls (form/page prerequisite loads such as MenuItemForm,
   RecipeBuilder, PurchaseOrderForm) were deliberately LEFT AS-IS — those pages cannot function
   without every prerequisite, so all-or-nothing is the correct behaviour there.
5. **Cart sync race fixed** (Register.vue) — fast cart edits fired overlapping `sync()` requests
   whose responses could land out of order, letting an older reply overwrite newer totals (seen
   live as a stale Rs 2,200 on an emptied cart). `sync()` now claims a monotonic ticket
   (`syncSeq`) and a reply is applied only if no newer sync has started; the spinner is likewise
   cleared only by the newest sync. Verified: the same rapid add-then-remove now ends at Rs 0.00.
6. **Test artifacts cleaned up** — orders #1014, #1015, #1016 and #1018 were voided (not deleted,
   so the audit trail survives) with the reason "Automated browser test artifact". The user's own
   pre-existing open orders (#1002, #1005, #1006, #1009–#1012) were deliberately left untouched,
   as was completed order #1013 (the test sale) and #1017 (the user's own sale).

### TABLE SERVICE: kitchen rounds, auto-fire, settle-later (2026-08-25, user request)
⚠️ **BLOCKING: the register will NOT work until `2026_08_22_250000_add_firing_rounds_to_order_items.php`
is migrated.** `syncItems()` now filters on `order_items.fired_at`, so without that column every
cart edit fails with an unknown-column error. Run `php artisan migrate` before using the till.

- **Firing now happens in ROUNDS** instead of locking the order. `order_items` gains `fired_at` +
  `fired_round`; a stamped line is being cooked and is immutable. `OrderService::syncItems()` now
  deletes and rebuilds only the PENDING (unfired) lines, so the cart stays editable for the whole
  meal; `assertNotConfirmed()` was deleted (it guarded the old lock and is now dead).
  `KitchenTicketService::fire()` sends only pending lines, stamps them, and numbers the ticket
  `round = max(existing round) + 1`; firing with nothing pending is a no-op returning live tickets.
  `routeItems()` takes the lines to route so a later round never re-sends cooked food.
  `confirmed_at` now means "reached the kitchen at least once" and is set on the first round only.
- **Auto-fire** (`Register.vue`): every cart change restarts a 4s timer (`AUTO_FIRE_MS`); when it
  settles, whatever is pending goes as one round — so a burst of taps is one ticket, not one per
  item. The button remains as "Send to kitchen now" / "Send next round now" to fire early.
  Paying always fires leftovers (`CheckoutController` now calls `fire()` unconditionally).
- **The till shows both parts:** a read-only "With the kitchen" list (dashed rows, round badge
  R1/R2) above the editable pending cart. Order type, table, add/remove/qty are no longer disabled
  after firing.
- **Settle later:** the Sale-history panel's open orders gained a **Resume** button that pulls the
  order back onto the till (`resumeOrder()` rebuilds pending cart rows from the order payload,
  fired lines stay read-only), so the waiter's order can be paid at the end of the meal. Charging
  is allowed when the pending cart is empty but fired rounds exist.
- **Printing without a printer** (user has no hardware): `config/pos.php` gained
  `printer_driver` (`auto` default | `network` | `null`). `ProcessPrintJob` completes a job and
  logs an info line instead of throwing "No printer target configured", so the queue is not filled
  with retries and a sale never depends on the printer. Verified: a queued job now finishes DONE.
- **Sale history is a PAGE, not a modal** (user request): `pages/pos/SaleHistory.vue` at
  `/app/pos/history` (route `pos.history`, in the Point-of-sale nav group). The date range is the
  primary control — presets (Today / Yesterday / Last 7 days / Last 30 days / This month) plus
  explicit From/To inputs that clamp each other (`:max="to"` / `:min="from"`) and drop the preset
  highlight when edited by hand. Also: status tabs with counts, search (order / invoice / table),
  four stat cards for the chosen range (Orders, Completed, Takings, Voided), and per-row actions —
  **Resume** on open orders, **Reprint** (manager PIN) on completed ones.
  The Register keeps a "Sale history" button, now a router-link. Resume hands the order back via
  `/app/pos?resume=<id>`; Register resumes it on mount (after the menu loads, so cart rows can be
  priced) and then strips the query with `router.replace`. The old modal, its state and the
  register's reprint approval branch were removed.
  Verified in the browser: "Yesterday" re-queried 2026-08-24 → 12 orders (7 open / 5 completed),
  takings Rs 11,650, Resume + Reprint buttons on the right rows.
- Chrome autofill was stamping the saved email into the order's **Table** field (it corrupted order
  #1015): the table input is now `autocomplete="off"`, and the manager-PIN input uses
  `autocomplete="one-time-code"` because Chrome ignores `off` on password inputs.

### Nav fixes + friendlier POS naming (2026-08-25, user request)
- **Sidebar highlight bug fixed:** opening Cash Drawer (`/app/pos/session`) or Sale history
  (`/app/pos/history`) also lit up Register, because the old `isActive()` matched any path with
  the item's path as a prefix and `/app/pos/session` starts with `/app/pos`. `isActive()` now lets
  the MOST SPECIFIC target win: an item is inactive if another nav entry with a longer path also
  matches the route. This is general (no per-item `exact` flags needed for the new cases) and was
  verified on all three POS screens — exactly one item highlights.
- **"Register" renamed** — the user called it unfriendly UI jargon. Nav labels are now
  **POS Terminal** (was Register) and **Cash Drawer** (was Register session); the session screen's
  heading, its Open/Close buttons and the till's "no session" banner follow the same wording.
  ROUTE NAMES ARE UNCHANGED (`pos.register`, `pos.session`) — only user-facing labels moved, so no
  links broke. The domain/API terms (register_sessions, RegisterSessionService) also stay as req.md
  names them; this was a labelling change only.

### UI overhaul (2026-08-25, user request) — accordion sidebar + one-table reports
7. **Sidebar is now an ACCORDION** (`layouts/SidebarLayout.vue`), mirroring inventory-pos's
   `NavGroup.vue`: each section collapses to one row carrying a section icon and a chevron that
   rotates 90° when open; clicking expands its items inline, indented under a left rule
   (`mx-3.5 border-l pl-2.5`). The section holding the active route auto-opens (watch on
   `route.path`), sections opened by hand stay open, and a one-item section (Dashboard / Overview)
   renders as a plain link with no chevron. `TenantLayout`/`PlatformLayout` now give every group an
   `icon`; the tenant "General" group was split into **Dashboard** (single link) and
   **Point of sale** (Register / Register session / Sales reports).
8. **Sales reports rebuilt as ONE table** (`pages/reports/Sales.vue`) in the inventory-pos style —
   this also closes the "I can't see sale history" gap:
   - four summary stat cards (Completed sales / Revenue / Average sale / Voided) with tinted
     `size-12 rounded-xl` icon boxes;
   - one table card whose columns switch with **report tabs**: Sales records · Daily summary ·
     Payment methods · Voids by cashier · Discounts by cashier;
   - on Sales records, a second row of **status tabs with counts** (All / Completed / Voided /
     Open) separating records by status, plus a search box (order #, invoice, customer, table) and
     a clear-filters button; voided rows show their void reason under a red badge;
   - a footer line reporting the visible row count.
9. **Backend for it:** `OrderController@index` now eager-loads the cashier, counts active items,
   supports a `q` search across order number / customer / table / invoice number, and returns
   `meta.counts` per status computed over the UNFILTERED range so the tabs keep their counts
   whichever tab is selected. `listPayload` gained cashier, items_count, subtotal, discount_total,
   tax_total and void_reason. New client method `OrderingApi.orderList()` returns the full envelope.
10. **Shared CSS additions** (`resources/css/app.css`): status badge variants
   `.badge-success/.badge-warning/.badge-danger/.badge-outline`, tab pills
   `.tab/.tab-active/.tab-count`, and `.tbl thead tr` now carries `bg-muted/50` so EVERY table in
   the project picks up the inventory-pos header treatment.

### ROLES & PERMISSIONS SECTION ✅ CODE DONE (2026-08-27, user request) — **MIGRATION REQUIRED BEFORE THE APP WILL RUN**

The user opened the system, found there was no roles-and-permissions section, and asked for one:
per-screen permissions for every module ("like Tables → Floor plan has create/edit/delete"),
visible only to the tenant admin — or to anyone the admin grants it to through that same screen.

**⚠️ The app cannot serve a request until `2026_08_27_100000_add_tenant_scope_to_roles.php` is run.**
`config/permission.php` now has `teams => true` keyed on `tenant_id`, so every role query selects
`roles.tenant_id` / `model_has_roles.tenant_id` — columns the migration adds. Before it runs, even
`/api/v1/me` throws `Unknown column 'model_has_roles.tenant_id'`. After migrating, run
`php artisan config:clear` and `php artisan permissions:sync`.

#### Why roles had to become tenant-owned first
Roles were platform-wide: a single `admin` row shared by every tenant. Harmless while roles were
just labels, but the moment a tenant admin can edit what a role reaches, tenant A's edit silently
rewrites tenant B's. Roles are now tenant-owned via spatie's "teams" mode with `tenant_id` as the
team key; permissions stay global (they are a fixed code catalogue). `App\Support\TenantContext` is
the single place that pushes the tenant into spatie, so setting the tenant scopes every role
read/write for the rest of the request — there is no second place to remember.

#### The catalogue — `app/Support/Permissions.php`
The single source of truth: **134 permissions across 44 screens**, shaped exactly like the sidebar
(nav group → screen → abilities). A permission name is always `{module}.{ability}`, e.g.
`pos.register.create`, `tables.plan.delete`. Module keys match the Vue route names one-for-one, so
the router guard, the sidebar filter and the API middleware all key off the same string.

Abilities are `view / create / edit / delete` (+ `export` on the report suite). Screens only carry
the abilities that actually gate something — wastage and goods receipts are create-only because
posting is final, journal entries are append-only, a closed drawer session is immutable. Every
permission in the catalogue is enforced somewhere except `dashboard.view`, which gates the screen
in the router rather than an API route.

`defaultsForRole()` gives each built-in role a sensible starting set (admin 134, manager 122,
cashier 18, waiter 12, kitchen 8, storekeeper 28). Admins can change any of it afterwards.

#### Enforcement
- **API** — new `perm:` middleware (`App\Http\Middleware\EnsurePermission`, alias in
  `bootstrap/app.php`). `routes/api.php` was rewritten so every tenant route is gated: a
  `perm:module.view` group around a block gates reaching the screen, `perm:module.create|edit|delete`
  on the route gates the write. Both apply, so a POST needs `.view` AND `.create`. `a|b` syntax means
  "any of", used where a screen is reachable from two places (the till and the catalogue both read
  `/menu`). The five `apiResource` declarations were expanded into explicit routes so each verb can
  carry its own ability — URIs and parameter names are unchanged.
- **Unknown permission strings abort 500 outside production**, so a typo in a route fails loudly
  instead of quietly granting access.
- **Admin bypass** — `Gate::before` in `AppServiceProvider` passes any user holding the `admin` role.
  `PermissionService` also keeps the admin role holding the full catalogue and refuses to trim it.
  Two independent guards against an owner locking themselves out.
- **Router** — `resources/js/router/index.js` derives `{routeName}.view` for every tenant route
  (with a small override map for create/edit sub-screens) and bounces a denied user to the dashboard,
  or to the new `no-access` screen if they cannot open that either.
- **Sidebar** — `TenantLayout.vue` groups are now computed: an item shows only when the role holds
  `{name}.view`, and a section disappears once it has nothing left. Nothing is offered that the
  request behind it would refuse.
- `?export=csv` on the report suite additionally checks `reports.suite.export` in the controller
  (it is a query param, not a route of its own).

#### Screens
- **Settings → Roles** (`pages/settings/Roles.vue`) — redesigned 2026-08-27 to follow
  `../payments/resources/views/livewire/settings/roles`, with this project's colour tokens: header +
  "Add New Role", a filter strip (search + sort menu), then one plain table showing each role with a
  permission-count progress bar, user count, and duplicate / edit / delete icon actions. No stat
  cards — that is deliberate, this screen follows payments rather than the inventory-pos list
  convention.
- **Settings → Roles → create / edit** (`pages/settings/RoleForm.vue`, routes `settings.roles.create`
  and `settings.roles.edit`) — the permission matrix moved onto its own `max-w-5xl` page: back arrow
  + title, a card with the role name/description and an "Allow all access" master toggle, then a card
  holding each nav section as a tinted header bar with its own toggle, its screens as sub-headings
  with a per-screen toggle, and every ability as a toggle-switch pill in a 1/2/3-column grid.
  Section and screen switches show a third half-way "partial" state. Ticking a write ability turns
  View on with it; turning View off clears the screen. The admin role renders read-only.
  Shared `components/ToggleSwitch.vue` drives all of it.
- **Settings → Users** (`pages/settings/Users.vue`) — staff logins, status tabs with counts, search,
  create/edit with role checkboxes, manager PIN, branch. "What can they reach?" shows a user's
  effective permission list. Logins are **disabled, never deleted** (a user is attached to voided
  orders, cash movements and approvals). The last admin cannot be demoted, disabled or self-disabled.

#### Also changed
- `TenantProvisioningService` seeds each new tenant its own six roles with their default grants.
- `RoleSeeder` now syncs the catalogue and seeds roles per tenant.
- New `php artisan permissions:sync` — idempotent; creates new permissions, removes retired ones,
  and leaves grants an admin has already edited alone. Run it after adding a screen or ability.
- `/api/v1/me` returns `is_admin` and, for admins, the full catalogue, so the SPA's `can()` agrees
  with the API. Auth store gained `can()`, `canAny()` and `isAdmin` with the same admin bypass.
- `settings.payment-methods` exists in the catalogue with no screen yet — payment methods are
  configured at provisioning, and the till reads them under `pos.register.view`.

TESTING PENDING: after `php artisan migrate` + `config:clear` + `permissions:sync`. Suggested checks:
sign in as the admin and confirm the whole sidebar including Settings; create a "Head chef" role as a
copy of Kitchen, add Purchasing → Purchase orders, assign it to a second user, sign in as them and
confirm the sidebar shows only those sections and that hitting `/app/hr/payroll` by URL bounces to the
dashboard; untick Create on POS Terminal and confirm the till can open but not start a sale (403);
confirm the admin role's matrix is read-only; confirm the last admin cannot be disabled.

---

### CASH DRAWER HANDSHAKE + ACTION-NAMED PERMISSIONS (2026-08-27, user request) — **MIGRATION REQUIRED**

The user asked two things: why the cash drawer sat under POS Terminal, and for permissions that
describe real actions instead of `view / create / edit / delete` on every screen.

**⚠️ Needs `2026_08_27_110000_add_manager_flow_to_register_sessions.php` on top of the roles
migration, then `php artisan permissions:sync` (the ability names all changed).**

#### The drawer is now a two-person handshake
It used to be self-service: a cashier opened their own session with whatever float they typed in,
and anyone could close it. The float was set by the person holding the cash and a shortage had
nobody's name on it. Now:

| state | who acts | what happens |
|---|---|---|
| `pending` | manager | opens a drawer FOR a named cashier with a set float |
| `open` | cashier | counts the drawer and confirms; a mismatch is recorded as `float_variance`, service is not blocked |
| `awaiting_close` | cashier | declares a **blind** count — expected cash is never returned to them |
| `closed` | manager | sees declared vs expected vs variance and confirms; immutable |

- Only an `open` session may ring sales: `activeFor()` returns OPEN only, and `current` now returns
  the live session in any state so the till can say *which* step is outstanding.
- `expectedCash()` starts from `counted_float` (what the cashier found) rather than `opening_float`,
  so an opening discrepancy is not charged twice.
- New columns: `opened_by`, `counted_float`, `float_variance`, `verified_at`, `declared_cash`,
  `declared_at`. Existing rows are backfilled as if the cashier had opened and verified them.
- `RegisterSession.vue` rewritten to serve both sides — a cashier sees their own drawer and the one
  action that is theirs; anyone with `pos.session.open` / `.close` also gets the manager panel
  (open-for-a-cashier form, and a "waiting for you to close" table with declared/expected/variance).
- Session list and sale history are scoped to the caller's own rows unless they hold
  `pos.session.view_all` / `pos.history.view_all`.

#### Permissions renamed for what people actually do — and granted a screen at a time
**161 permissions across 46 screens.** Abilities are named for real actions
(`pos.register.void_line`, `tables.plan.merge`, `inventory.counts.post`) rather than CRUD verbs, and
generic create/edit/delete survives only where it genuinely fits (categories, taxes, units).

**The Roles screen grants a WHOLE SCREEN at a time and never shows the actions underneath** — the
user rejected a grid of per-action pills as jargon: *"POS Terminal switch, when turning this switch
on will give all Terminal permissions, and do not show the permissions and their switches."* So the
form is a section switch plus one switch per screen. Counts on that screen are in screens, not
permissions; a built-in role seeded with hand-picked abilities shows its switch half-on until
somebody touches it, and one tap then makes it all or nothing.

Because a switch now grants a whole screen, two screens that are really **two people's jobs** were
split into separate rows so one switch can never quietly hand over both:

- `pos.session` **Cash drawer** — the cashier's side: see own drawer, verify the float, record
  petty cash, declare the end-of-day count
- `pos.supervision` **Cash drawer supervision** — the manager's side: see every cashier's drawer,
  open a drawer for a cashier, verify the cash and close
- `pos.history` **Sale history** — see own sales, reprint
- `pos.history-all` **All cashiers' sales** — see everyone's sales, void a completed sale

Nothing in the catalogue is decorative: every permission is enforced on a route, except four checked
in code — `dashboard.view` (router/sidebar), `reports.suite.export`,
`catalogue.menu-items.change_price` (MenuItemController refuses a price change without it while
still allowing other edits) and `pos.history-all.view` (scopes the sale-history list and its status
tab counts to the caller).

Built-in role defaults were rewritten around the split: cashier 17, waiter 12, kitchen 10,
storekeeper 30, manager 145 (everything but Settings and the whole Cash drawer row — a manager
holding the cashier's side too would be checking their own work), admin 161.

TESTING PENDING: after both migrations + `permissions:sync`. Suggested checks: as a manager open a
drawer for a cashier; sign in as that cashier and confirm the till refuses to sell until they count
the float; enter a float that differs and confirm the shift still starts with the variance recorded;
ring a sale, then "Close my shift" and confirm no expected figure is shown anywhere; back as the
manager, confirm the drawer appears under "Waiting for you to close" with declared/expected/variance
and closes to a Z-report; check a cashier's Sale history shows only their own sales until
`pos.history.view_all` is granted.

---

### LOGIN BUG FIX + MANDATORY FLOAT PROMPT + REAL DASHBOARD (2026-08-27)

**Bug: signing in as a non-admin landed on `/app/no-access` with an empty sidebar.**
`POST /api/login` (`Api\AuthController`) built its user payload with `getRoleNames()` /
`getAllPermissions()` but never set the tenant context. Login sits OUTSIDE the `tenant.active`
middleware — nobody is authenticated yet when it runs — so with roles now tenant-owned, spatie
filtered on a null team and returned nothing. The SPA therefore had zero permissions and every
route failed its guard. Fixed by calling `TenantContext::set()` before serialising, and the payload
now mirrors `V1\AuthController::userPayload` (adds `is_admin`, sends the full catalogue to admins).
Reproduced and verified in the browser with the user's cashier login, and against the endpoint
directly: it now returns `roles: ['cashier']` with 12 permissions where it previously returned none.

**Second fix, same symptom:** the router guard's only fallback was the no-access page, so a role
without `dashboard.view` hit it even when several screens were reachable. `firstAllowedRoute()` now
walks a LANDING_ORDER list (dashboard → POS → floor plan → …) and falls back to scanning the user's
own `.view` permissions, so a cashier lands on the till. No-access is now reached only by a role
that genuinely opens nothing.

**Opening-float prompt is mandatory and unpermissioned.** `components/FloatVerificationGate.vue`
is mounted in `TenantLayout` and re-checks after every navigation. When the signed-in user has a
`pending` drawer it renders a wall — no close button, no backdrop dismiss, only "Confirm and start
my shift" or "Sign out". It shows the float the manager set, takes the counted amount, and displays
the difference live (short / extra / matches) before they commit. `verify` was REMOVED from the
permission catalogue and its route moved outside the perm group, along with `register/current`:
counting your own float is a duty, not a privilege, and making it grantable would only create a way
to switch off a mandatory step. Ownership is the guard — the service refuses a session opened for
somebody else. Catalogue is now **160 permissions / 46 screens**.

**Dashboard was still the Phase 0 scaffold** ("Sample amount 123456 paisa", a "Test manager
approval" button). Replaced with real figures from a new `GET /v1/dashboard`
(`Api\V1\DashboardController`, gated `dashboard.view`): today's takings / orders / average /
voided, own cash-drawer state, tables occupied, live kitchen tickets, an "needs attention" strip
(drawers waiting to close, ingredients out of stock, draft POs) and the last 8 sales. Every section
is omitted from the payload unless the caller may see it, and a user without `pos.history-all.view`
or `reports.sales.view` gets their OWN takings rather than the restaurant's. The trading day is a
datetime window from `BusinessDayService` — `orders` has no `business_date` column.

---

### COMBO BUILDER FIX (2026-08-27)

**Bug: the combo builder's "Add option" dropdown was always empty**, so no menu item could ever be
put in a slot. `Combos.vue` built its picker with
`items.flatMap((i) => (i.variants || []).map(...))` from `CatalogueApi.menuItems()`, but
`MenuItemController::listPayload()` returns `variants_count` / `price_from` / `default_price` and
**no `variants` array** — so the list was always empty and every slot option showed only
"Select an item…".

Fixed by moving the picker data onto the combos payload itself: `ComboController@index` now returns
`meta.variants` (every active variant of an active item, labelled "Pizza (Large)" with its price)
and `meta.categories`. That also closes a permission leak — the builder previously called
`CatalogueApi.categories()` and `.menuItems()`, so a role holding only `pricing.combos.*` got a 403
on opening the form. It now needs no catalogue permissions at all.

`PricingApi.combos()` returns the full envelope; `Register.vue` takes `.data` from it. The option
row and "Add option" button disable themselves with "There are no active menu items to put in a
slot yet" when the catalogue really is empty, rather than silently offering nothing.

Verified against the live API: the picker now returns all 7 variants across Pizza and Fajita Pizza.

---

### COMBO SLOT QUANTITY (2026-08-27) — **MIGRATION REQUIRED**

The user built a "2 Person Deal" (Rs 1,000, two Fajita Small pizzas) and only one pizza reached the
kitchen. Not a bug in the sale path — the combo was modelled as **one slot, max_choices 1, with the
same variant listed twice as two OPTIONS**, i.e. "pick one of these two identical things". The till
showed it plainly once we looked: "1 choice(s)", and a slot reading "choose 1" with two identical
buttons. Confirmed in Chrome and against the DB.

The real gap: there was no way to say "two of the same item" at all. Added
`combo_slots.quantity` (`2026_08_27_120000_add_quantity_to_combo_slots.php`, default 1 so every
existing combo is unchanged) meaning "this slot yields N of whatever is chosen".

- `ComboService::buildLines` multiplies the line quantity by the slot quantity, weights the
  fixed-price allocation by it (two of an item carry twice the weight), scales the option's
  `price_delta`, and divides the allocated share across the units so `unit_price_override` stays a
  per-unit figure.
- `ComboController` validates and persists it, exposes it in the payload, and now **rejects the same
  variant twice within one slot** with a message pointing at Qty — that mistake looks correct in the
  builder and only shows itself on the kitchen screen.
- Builder gained a Qty field per slot, an inline duplicate warning, and wording explaining that a
  slot is one choice while options inside it are alternatives. The till's ComboDialog shows "×2" on
  a multi-quantity slot.

FOLLOW-UP (same day): the user reported the kitchen STILL showing 1x. Two separate causes, neither
in the sale path:

1. **The migration had not been run** (`Schema::hasColumn('combo_slots','quantity')` = false), so the
   new Qty field could not save — and worse, `syncSlots` writing an absent column would have made
   saving ANY combo fail. `syncSlots` now sets `quantity` only when the column exists, so the
   builder works on a database that has not run the migration yet.
2. **The deal had never actually been added to an order.** Zero `order_items` rows had a `combo_id`
   at that point; every "Fajita Pizza (Small)" kitchen ticket came from tapping the item tile
   directly. Verified against the API that the combo path itself is sound: adding it produces a line
   named "2 Person Deal · Fajita Pizza (Small)" with `combo_id` persisted, and the kitchen ticket
   carries that name — the deal name DOES reach the KDS via `name_prefix`.

The user's "2 Person Deal" was rebuilt (via the API) as two slots of one option each, which needs no
migration. Verified end to end: kitchen ticket 21 shows two lines and the order totals Rs 1,000.
Test orders and tickets from this were left in the demo tenant.

---

### COMBO PRICE LOST ON CART SYNC (2026-08-27)

**Bug: a Rs 1,000 deal rang up as Rs 1,200** (2 x the Rs 600 à-la-carte price) once the till
re-synced its cart. Same root cause as the earlier "the kitchen shows a plain item name instead of
the deal" report.

`ComboService` prices each component by its share of the fixed deal price and passes it through as
`unit_price_override`, with the deal's name as `name_prefix`. That is correct at the moment the
combo is added. But the till holds the cart locally and PUTs the whole thing back on any change, and:

1. `OrderController::update()`'s validation had no `items.*.combo_id` / `combo_line_key` rules, so
   Laravel stripped them — `syncItems` saw an ordinary line.
2. The order-item payload never exposed `combo_id` / `combo_line_key` either, so the till had
   nothing to echo back in the first place.

The line was therefore rebuilt from scratch: re-priced à la carte (2 x 600 = 1,200) and renamed to
the bare variant label, which is what reached the kitchen ticket.

Fixed on both sides, and deliberately NOT by trusting the client with a price:

- The item payload now carries `combo_id` and `combo_line_key`, and `update()` accepts them.
- `unit_price_override` is still NOT a validated request field — a client can never send a price.
- `OrderService::syncItems` snapshots each pending combo component's allocated share AND its
  composed name, keyed by `combo_line_key|variant_id`, BEFORE dropping the pending lines, then
  re-applies them to the echoed lines. A line claiming a combo that is not on the order loses the
  claim and is priced normally.
- Lines that arrive already carrying `unit_price_override` were built server-side (ComboService, or
  the controller re-sending a pending line) and are trusted as-is — which is what keeps the FIRST
  add working. Getting this wrong initially stripped the combo on add; caught in testing.

Verified end to end against the live app: add -> Rs 1,000, "2 Person Deal · Fajita Pizza (Small)",
qty 2 @ Rs 500; re-sync -> unchanged; kitchen ticket -> `2x 2 Person Deal · Fajita Pizza (Small)`.

---

### MANAGER PIN REMOVED + APPROVALS UUID FIX (2026-08-27) — **MIGRATION REQUIRED**

**Bug: voiding a sale crashed** with
`Incorrect integer value: 'a293ce79-…' for column 'approvable_id'`. The `approvals` table is
polymorphic across models with different key types — an OrderItem has an integer id, an Order has a
UUID — but `approvable_id` was a `bigint`. Any approval logged against an ORDER (void order,
discount, reprint) was therefore impossible; only the OrderItem ones (void line, price override)
ever worked. Fixed by `2026_08_27_130000_widen_approvable_id_for_uuid_orders.php`, which widens the
column to a string, and `ApprovalService` now casts the key to string on write.

**The manager PIN was removed at the user's instruction**, for every action that used it: void line,
void order, discount, price override, reprint and table transfer. This **overrides req.md Phase 3**
("Manager PIN + reason required for…") — the instruction is newer than the spec. The rationale is
sound now that permissions exist: `pos.register.void_order`, `pos.register.discount`,
`pos.register.price_override`, `pos.history.reprint`, `pos.history-all.void` and
`tables.plan.transfer` already decide who may do each of these, so a second secret on top decided
nothing the role had not.

**What was kept:** every action still requires a REASON and still writes an `approvals` row against
the user who took it, so "voids by cashier" and "discounts by cashier" keep working. With no second
person in the loop, `approved_by` is recorded as the actor themselves rather than left null.

Changed:
- `ManagerApprovalService` → `ApprovalService`; `authorize($action, $pin, $reason, …)` →
  `record($action, $reason, $actor, …)`. PIN verification and `resolveManager()` deleted.
- `'pin' => ['required','string']` dropped from all seven validate() blocks across OrderController
  and TableSessionController.
- `components/ManagerApprovalDialog.vue` → `components/ReasonDialog.vue`, reason-only, emitting
  `confirm` instead of `approve`. Register, SaleHistory and FloorPlan updated.
- The PIN is gone from the Users screen, `UserController` and the `User` model (`checkManagerPin()`,
  the `hashed` cast and the fillable entry). The `users.manager_pin` COLUMN is left in place — it is
  simply unread; dropping it would need another migration and buys nothing.

---

### DRAWER STUCK OPEN — MANAGER CLOSE + CANCEL (2026-08-27)

**Bug: "Touseef already has a drawer open. Close it before opening another."** The user had closed
two drawers and still could not open a new one — because the two they closed were the ADMIN's
(sessions 1 and 3). Touseef's session 2 was `open`, never declared, and:

- the manager panel only listed sessions in `awaiting_close`, so an `open` drawer was invisible; and
- `RegisterSessionService::close()` refused anything not `awaiting_close`.

So a cashier who goes home without handing their drawer in leaves it permanently un-closeable by
anyone, and with it no way to open them a drawer tomorrow. A real hole in the handshake, not a
misunderstanding.

Fixed:
- `close()` now accepts an `open` session too, but then `counted_cash` is REQUIRED — there is no
  declaration to accept — and the session's notes are stamped "Closed by a manager without a cashier
  declaration" so the variance is never mistaken for one the cashier confirmed.
- `index` accepts `status=live` (anything not closed); the manager panel uses it and shows a State
  column — Selling / Handed in / Not started — with "Verify & close" or "Count & close" accordingly.
- The payload now computes `expected_cash` for anyone who may close a drawer, not only for
  `awaiting_close`. Guarded so it is NEVER revealed on the viewer's OWN live drawer: someone holding
  both halves of the handshake must not see the target before declaring, or the blind count stops
  being blind. Verified — the cashier's `/register/current` returns `expected_cash: null`.
- Added `DELETE /v1/register/sessions/{id}` (`pos.supervision.open`) to scrap a PENDING drawer
  opened for the wrong cashier or with the wrong float, refused once verified. The close error
  message told people to delete such a drawer and there was previously no way to.

Verified end to end: manager sees Touseef's open drawer with expected Rs 25,000, closes it with
their own count (variance Rs 0, note recorded), and can then open a fresh drawer — session #4,
`pending`, Rs 5,000, opened by Demo Admin. That pending drawer is still there, so signing in as
Touseef will now show the float-verification prompt for the first time.

---

## Next action (updated 2026-08-28, night) — PO line unit + price from the item

No migrations pending. Frontend-only change (`purchasing/PurchaseOrderForm.vue`).

On a purchase order line, picking an inventory item now fills the rest of the line in:
- **Unit is taken from the product and LOCKED.** The Unit cell is no longer a dropdown at all — it
  is a read-only field showing the item's base unit code, so an order can never be placed in a unit
  the item is not stocked in. Clearing the item empties it again.
- **Price is pre-filled from the item's cost and stays editable.** It reads
  `cost_per_base_unit` (paisa per ONE base unit — which is now exactly the line's unit, so it
  converts straight across) and puts it in the rupee field. It was previously left at 0, which is
  what the user reported. It is deliberately still editable: what a supplier charges moves between
  orders, and the item cost is only the starting point.

Legacy orders: `unitLabel()` falls back to looking the saved `unit_id` up in the units list, so an
older PO written in a non-base unit still displays the unit it was actually saved with rather than
being silently relabelled.

Browser-verified 2026-08-28 on `restaurant-system.dev`: choosing "Flour" filled Unit = `kg`
(read-only) and Price = `112` (from cost 11200 paisa/kg); overtyping the price with 130.50 updated
the line total and order value to Rs 130.50; the underlying line state held
`{inventory_item_id: 1, unit_id: 2, unit_price_rs: 130.5}`, so the save payload is intact. No PO was
actually created and no console errors.

**Consequence worth knowing:** the app still HAS a unit-conversion system (`unit_conversions`, and
the server converts a line to the base unit on save), but the PO screen no longer lets a buyer use
it — you can no longer order flour in "bags" and have it converted to kg. That is what was asked
for; the conversion machinery is untouched and still used elsewhere.

**Not changed, same pattern present:** `purchasing/GoodsReceiptForm.vue` still has an editable unit
dropdown per line (line ~220) and the same `if (item && !line.unit_id)` default. Ask before
applying the same lock there.

---

## Next action (updated 2026-08-28, late) — combo slots are categories

No migrations pending.

Combo builder (`pricing/Combos.vue`, `Api/V1/Pricing/ComboController.php`):
- **The combo's own Category field is gone** from the form, and the Category column is gone from
  the combos table with it (nothing else in the app ever read `combos.category_id`, so it would only
  have shown leftovers from before). The COLUMN is left in place — no migration, nothing lost.
- **A slot is now named after a category**, chosen from a dropdown instead of typed. A category can
  name only ONE slot per deal: pick "Pizza" for the first slot and it disappears from every other
  slot's list. "Add slot" pre-selects the first category not yet used, and once the categories run
  out a further slot has nothing to pick, which keeps Save disabled.
  Rationale (also in the UI hint): two "Pizza" slots read as one choice offered twice, when what is
  meant is a single slot yielding two pizzas — that is the slot's Qty field.
- Enforced on BOTH sides: `duplicateSlotNames` disables Save with an inline warning, and
  `ComboController::assertUniqueSlotNames()` rejects it case-insensitively with a 422.
- **Legacy slot names survive editing.** Combos built before this rule have free-text slot names
  ("pizza", "Pizza 2") that match no category. `availableFor()` keeps such a name in its own slot's
  dropdown so opening an old combo does not silently blank it; the real categories are offered
  alongside so it can be migrated by hand.

Browser-verified 2026-08-28: the Category field is absent from the New-combo form; choosing "Pizza"
for slot 1 left slot 2 offering only "Burgers"; a third slot had nothing left to choose; and editing
"Family Deal" kept its legacy "pizza" / "Pizza 2" names as options. No console errors.

**Open question, deliberately NOT done:** a slot's OPTION dropdown still lists every variant on the
menu, not just the ones in that slot's category. Filtering it that way is the obvious next step but
would stop a deal from putting an off-category item in a slot, so it was left alone pending a
decision.

---

## Next action (updated 2026-08-28, evening) — till tiles + Deals tab

No migrations pending. Both 2026-08-28 migrations (`applies_to_all`, `combos.image`) are applied.

**Why product photos were not showing on the till:** the API was always correct — the menu payload
carried `image_url` and `/storage/...` served the files with a 200. The `<img>` markup in
`pos/Register.vue` was simply NOT ON DISK: the edit that added it had been reverted at some point
after it was made (the file still held the original tile markup, while every other file from that
batch kept its changes). Re-applied and verified in the browser. **If a change seems not to take
effect, check the file on disk before debugging the runtime.**

**Note for future sessions:** the user runs `npm run dev` — `public/hot` exists and points at
`https://restaurant-system.dev:5173`, so the browser loads modules from the Vite dev server and
`npm run build` output is NOT what they are looking at. Editing source is enough; HMR picks it up.

Till tile redesign (`pos/Register.vue`):
- Every tile now reserves the same 4:3 picture area whether or not the product has a photo — items
  without one show a muted utensils icon — so a half-photographed menu still lines up in a grid.
- Name is `line-clamp-2`, price sits below in the primary colour, and the ½&½ badge is OVERLAID on
  the image instead of sitting in the text block, which is what was making tiles different heights.
- Grid is `auto-rows-fr` with equal-height cards, up to 5 columns at 2xl. Subtle image zoom on hover.

New **"Deals & Combos"** chip at the end of the till's category strip:
- `activeCat === 'combos'` is a pseudo-category: the grid renders combo tiles instead of products,
  styled identically (photo or a layers placeholder, a "Deal" badge, price, "N choice(s)").
- Tapping a deal tile opens the combo builder ALREADY on that deal (`ComboDialog` gained an
  `initial` prop) rather than making the cashier pick it from the dialog's own list a second time.
- Deals load once and are shared between the tab and the existing "Combos" toolbar button.

Browser-verified 2026-08-28: photos render on the product tiles, tiles are uniform height, the
Deals tab lists both demo combos (one photographed, one placeholder), and tapping "2 Person Deal"
opens its slots preselected. No console errors.

---

## Next action (updated 2026-08-28, later)

**Product + deal photos are code-complete. ONE MIGRATION IS PENDING —
`2026_08_28_110000_add_image_to_combos.php`. Product photos work now; SAVING A COMBO WILL ERROR
until it is applied**, because the combo form posts an `image` column that does not exist yet.

`php artisan storage:link` has been run — `public/storage` now points at `storage/app/public`, which
is what serves the photos. If the project is ever cloned to another machine that command must be run
there too, or every image 404s.

How it works:
- Images live on the **`public` disk** under `menu/` and `combos/`. Only a RELATIVE path is stored
  (`menu/ab12….jpg`) and only a RELATIVE url is returned (`/storage/menu/ab12….jpg`) — this app is
  reached on several hosts (Laragon vhost, `artisan serve`, a tablet on the LAN) and an absolute URL
  built from APP_URL would be wrong everywhere but one machine.
- `app/Services/ImageStorageService.php` stores (random 32-char filename, never the uploaded name),
  deletes and builds URLs, refusing any path outside `menu/`/`combos/`.
- **One shared endpoint**: `POST /api/v1/uploads/image` (jpg/png/webp, max 4 MB) returns
  `{ path, url }`. The picture uploads FIRST and the form then saves the returned path as an
  ordinary field — that is what lets a brand-new product, which has no id yet, carry a photo.
- `menu_items.image` already existed from Phase 2 but was never wired up; it is now.
- Replacing or clearing a photo deletes the file it supersedes, as does deleting the record.
  Known gap: a photo uploaded on a form that is then abandoned stays on disk as an orphan.
- The `image` field is validated against `^(menu|combos)/[A-Za-z0-9]+\.(jpg|jpeg|png|webp)$` so a
  client cannot store an arbitrary path and have it rendered back as a URL.

Where photos show:
- `components/ImageUpload.vue` — square preview, Upload/Replace/Remove, inline errors. Used by
  `catalogue/MenuItemForm.vue` ("Product photo") and `pricing/Combos.vue` ("Deal photo").
- Till product tiles (`pos/Register.vue`) and the combo picker (`pos/ComboDialog.vue`) show a
  96px-tall cover image above the name. Items with no photo keep the plain tile so a half-
  photographed menu still lines up.
- Thumbnails in the `catalogue/MenuItems.vue` and `pricing/Combos.vue` list tables.
- `MenuService` now emits `image_url` per item (menu cache flushed after the change).

`npm run build` clean. Not browser-tested yet.

---

## Next action (updated 2026-08-28)

**Modifier quantities + modifier-group product targeting are code-complete. ONE MIGRATION IS
PENDING — run `php artisan migrate` before using the till, or the menu will 500.**

New migration: `2026_08_28_100000_add_applies_to_all_to_modifier_groups.php` (adds a boolean
`applies_to_all` to `modifier_groups`). `MenuService` queries that column on every menu build, so
the POS menu endpoint fails until it is applied.

What changed:
1. **Quantity per modifier at the till.** `order_item_modifiers.quantity` already existed and
   `OrderService` already priced `delta x quantity`; only the till never sent it. `ItemDialog.vue`
   now keeps `group_id -> { modifier_id: quantity }` and shows a −/qty/+ stepper on each chosen
   option, so one pizza line can carry `2 x Coke`. The payload is
   `modifiers: [{ modifier_id, quantity }]`; `Register.vue` prices, displays and round-trips it
   (cart rows and fired rounds list their add-ons with quantity). Receipts and the KOT print
   `+ 2 x Coke`; the KDS board already did.
2. **Modifier group -> products.** A group can now be pointed at products from its own form
   ("Applies to": search, tick, "Select shown"/"Clear") or ticked as **Apply to all products**,
   which stores `applies_to_all` and detaches the explicit list. `MenuService` appends every active
   `applies_to_all` group to each item's own groups (no pivot rows, so products created later get it
   for free). The groups list page shows an "Applies to" column. Assigning groups from the product
   side (`MenuItemForm`) is unchanged and still wins for per-item min/max/required rules.

Files: `database/migrations/2026_08_28_100000_*`, `app/Models/ModifierGroup.php`,
`app/Http/Controllers/Api/V1/Catalogue/ModifierGroupController.php`, `app/Services/MenuService.php`,
`app/Http/Controllers/Api/V1/Ordering/OrderController.php` (validation),
`app/Services/ReceiptRenderer.php`, `app/Jobs/ProcessPrintJob.php`,
`resources/js/pages/pos/ItemDialog.vue`, `resources/js/pages/pos/Register.vue`,
`resources/js/pages/catalogue/ModifierGroupForm.vue`, `resources/js/pages/catalogue/ModifierGroups.vue`.
`npm run build` clean.

**Browser-tested 2026-08-28 (migration applied by the user):**
- Modifier-group list shows the new "Applies to" column; ticking a third product on the `bottle`
  group saved and the row went from "2 products" to "3 products".
- New group `Drinks` (modifier "Water bottle" Rs 80) saved with **Apply to all products** — the
  product checklist correctly disappears while the box is ticked, and the row reads "All products".
- At the till, Fajita Pizza offers `Addons`, `bottle` AND `Drinks`, even though `Drinks` has ZERO
  rows in `menu_item_modifier_group`. That is the same code path a product created later hits, so
  future products get the group with no re-editing.
- Picked `coke` (Rs 130), stepped it to 2: dialog total went Rs 1,030 -> Rs 1,160 on a Rs 900 Medium.
  Cart row reads "Fajita Pizza (Medium) / + 2 x coke", and the SERVER subtotal came back Rs 1,160.00.
- Order #1043 in the DB: `unit_price=90000, quantity=1, line_total=116000`, one modifier row
  `coke delta=13000 quantity=2`. Receipt payload renders `coke, quantity 2, price_delta 26000`.
- KDS ticket #1043 shows `1x Fajita Pizza (Medium)` / `+ 2x coke`. No console errors.

Test data left in the demo tenant: modifier group `Drinks` (apply-to-all), the `bottle` group now
also on `Pizza`, and open unpaid order #1043 (already fired to the kitchen).

---

## Next action (updated 2026-08-27)

All 11 phases of req.md are code-complete, plus the Roles & permissions section, the cash-drawer
handshake, the combo fixes and the manager-PIN removal.

**All four 2026-08-27 migrations have now been RUN by the user** (roles tenancy, register handshake,
combo slot quantity, approvable_id widening). Nothing is blocking.

Housekeeping worth remembering: `composer dump-autoload` is required after deleting a class —
removing `ManagerApprovalService` left a stale classmap entry that broke adding a product to the
till until the autoloader was regenerated. `TableService` had also been injecting it unused; that
dependency is gone.

Still untested in the browser: Phases 8, 9, 10 and 11 as a whole, and the drawer handshake's
pending→open→awaiting_close→closed round trip (the demo tenant's sessions were backfilled as already
open, so the float prompt has not been seen in anger).

Known gaps against req.md, all deliberate:
- The manager PIN is REMOVED at the user's instruction, overriding req.md Phase 3. See the
  `no-manager-pin` memory. Reason + approvals audit row are kept.
- Phase 11's FBR fiscal driver is a stub on purpose — req.md says to ask for the current API spec.
- Phase 8's "day_start_time overridable by date range for Ramadan" is half done: price-rule windows
  take a date range, but `BusinessDayService` still reads one day-start time per tenant/branch.
- Report exports are CSV; req.md Phase 10 says Excel.
- No automated test suite (only Laravel's two example tests), so Phase 11's "KDS load test" is undone.
- Test orders and kitchen tickets from debugging sessions remain in the demo tenant.

## Browser printing + kitchen reports (2026-08-29)

**Receipts print from the till's BROWSER, not the server.** The app is deployed on a VPS, so
`ProcessPrintJob` -> `NetworkPrintConnector` -> raw TCP 9100 can never work: restaurant
printers are on a private LAN behind NAT. Restaurants also run a mix of USB, network and
Windows-shared printers. Chrome prints to whatever printer the till PC has installed, which
solves both at once with nothing installed at the site.

- `app/Services/Printing/ReceiptLayout.php` turns a receipt payload into backend-neutral
  layout directives. `EscposRenderer` (server) and `resources/js/lib/print.js` (browser) are
  two RENDERERS of that one layout, so the receipt is defined once.
- `PrintingService::receiptDirectives()` builds them. `POST /v1/orders/{order}/pay` and
  `POST /v1/orders/{order}/reprint` now return them under a `receipt` key instead of queueing
  an ESC/POS job; `queueReceipt()` / `queueReprint()` were deleted.
- `printReceipt()` renders into a hidden same-origin iframe (not a popup window, which ad
  blockers eat) and calls `print()`. The till resets BEFORE the dialog opens, so cancelling
  the print cannot affect a committed sale.
- Reprints still record the manager approval server-side before the dialog opens, and the
  layout stamps `*** REPRINT ***` so a duplicate bill is never mistaken for a second sale.
- For silent printing, launch Chrome with `--kiosk-printing`; without it the cashier gets the
  normal print dialog.

STILL ON THE ESC/POS QUEUE and therefore still broken on a VPS: **kitchen tickets** (KOT, per
station) and **X/Z register reports**. Both need the same browser treatment.

The earlier Settings -> Printing screen (preview + test print) was built and then removed at the
user's request, along with its `settings.printing.*` permissions — it existed to diagnose the
server-side printer path, which is no longer the deployment model.

**Kitchen reports** were rebuilt to read like Sale history: date presets + From/To, a strip of
figures, then ONE table with three groupings (Tickets / By station / By item) instead of two
side-by-side aggregate tables. `GET /v1/reports/kitchen-tickets` is new — one row per ticket,
including tickets that were never bumped, with status tabs and a station filter.

OPEN — station routing is effectively unused: the demo tenant has two stations, NO
`station_menu_item` mappings and NO station flagged `is_default`, so `KitchenTicketService::
defaultStation()` falls through to the lowest-id active station and EVERY ticket lands on
station 1. Station 2 has never received a ticket. Nothing in the Stations screen says so.
Also `KdsController::board()` lists stations without filtering by branch while
`defaultStation()` does filter by branch — those two disagree on a multi-branch tenant.

## Branding, branches and custom theme (2026-08-29)

Three tenant-facing settings screens. **No migrations** — the existing `settings` table is a
tenant+branch key/value store with a JSON value (already used by `BusinessDayService`), and
`branches` was already migrated but had no controller or UI.

**Settings -> Branches** (`settings.branches`). Branches could previously only be created by
the platform provisioner, so an owner opening a second outlet was stuck. `BranchController`
does the usual CRUD plus a close/re-open pair. A branch that has traded is DEACTIVATED rather
than deleted (orders, sessions and stock movements point at it); only a never-used branch is
removed. The last active branch cannot be closed at all. Note staff logins are disabled via
`users.is_active` — that table has NO `deleted_at`.

**Settings -> Appearance** (`settings.appearance`), two tabs sharing a live receipt preview:
- *Logo & colours* — logo upload (a new `branding` folder on `ImageStorageService`) plus a
  primary and accent colour picker with five presets. The picker repaints the REAL app as it
  moves; nothing persists until Save, and leaving the screen unsaved restores the committed
  palette on unmount.
- *Receipt* — up to five free header lines (NTN, slogan, hotline), the footer, and toggles for
  logo / address / phone. The branch still supplies its own name, address and phone.

**Custom theme.** Every colour in `resources/css/app.css` is a CSS variable holding a bare HSL
triple, so `resources/js/lib/theme.js` converts the stored `#RRGGBB` and sets those variables
on the root element — one value repaints every button, badge, tab, focus ring and sidebar row,
and `bg-primary/10`-style opacity modifiers keep working. `--primary-foreground` flips to
near-black above 62% lightness so a pale brand colour cannot produce white-on-white buttons.
Colours are validated as hex on the way in AND on the way out of `BrandingService`, because the
value lands inside a CSS variable. `/auth/me` carries `tenant.branding` so the app paints
correctly on first render instead of flashing the stock purple; logout clears the overrides.

FIXED — the receipt never named the restaurant. `ReceiptRenderer` headed every receipt with
`$order->branch->name`, so a single-site restaurant handed out bills titled "Main Branch" while
its actual name ("Demo Restaurant") appeared nowhere. The header now leads with the RESTAURANT
name and puts the branch underneath as a subtitle — and only when the branch name differs from
the business name, so an outlet named after the business does not print twice. The trading name
is a new editable `business_name` branding setting (Appearance -> Restaurant name) defaulting to
the tenant's own name, because the name on the account and the name over the door often differ.

Receipts now carry the branding: `ReceiptLayout` gained a `logo` directive (the browser prints
the image; a text renderer ignores it) and renders the configured header lines, and the footer
comes from settings rather than `config('pos.receipt.footer')`.

USER ACTION: run `php artisan permissions:sync` so `settings.branches.*` and
`settings.appearance.*` become grantable to non-admin roles. Tenant admins already bypass.

## Add-on quantities are absolute (2026-08-29)

**Model change, at the user's direction: "each item has its own quantity and then at last we
calculate the price accordingly".** An add-on's quantity used to be PER DISH and was multiplied
by the dish quantity, so 2 fries with 1 coke charged two cokes — Rs 660 instead of Rs 530, and
there was no way to express "2 of the dish, 1 of the add-on" at all.

Now every item on a line, dish or add-on, is counted in its own right:

    line_total = unit_price x quantity + SUM(modifier price_delta x modifier quantity) - line_discount

Changed together, because they all encoded the old per-dish rule:
- `OrderService::createLine()` and `overrideLinePrice()` — the maths above.
- `DeductStockForOrder` — a modifier recipe is deducted at its OWN count, no longer `$qty x`.
- `ReceiptRenderer` — an add-on's money is `price_delta x quantity`, nothing more.
- `ItemDialog.vue` / `Register.vue` — the till's own estimate follows the same rule
  (`rowTotal = est_unit x quantity + est_addons`), or the cart would disagree with the server.

**`order_items.unit_cost` now holds the DISH's own cost only.** It used to include the add-on
cost folded into the per-unit figure, which an absolute add-on count cannot divide evenly.
Add-on cost lives on `order_item_modifiers.unit_cost x quantity`. `OrderItem::costOfSale()` is
the one place that adds them up — margin reports (`PricingReportController`, `ReportSuiteService`)
call it, and anything new that quotes margin MUST use it rather than `unit_cost x quantity`,
which would silently ignore every add-on.

Demo orders written before this change have the old per-unit `unit_cost`, so their margin is
slightly overstated; `line_total` is snapshotted so no bill's total ever moves.

Verified: 2 x Plain Fries (Small) @200 + 1 x coke @130 = **Rs 530** line total.

RELATED — drinks are modelled as MODIFIERS ("bottle" -> 7up, coke; "Drinks" -> Water bottle),
not as menu items, so a drink cannot be sold on its own and is taxed at the parent dish's rate.
Modifiers have no tax of their own — the whole line is taxed at the dish's rate. Worth moving
drinks into a real category when the catalogue is next revisited.

TAX SETUP GOTCHA: tax is attached PER MENU ITEM (`OrderService::taxFor()` reads
`$variant->menuItem->tax`). Creating a tax in the Taxes screen charges nothing until it is
assigned to menu items — which is why the demo tenant's GST 18% inclusive tax produces
`Tax Rs 0.00` on every bill.

## Exclusive tax broke payment; one calculator now (2026-08-29)

**Bug:** with an EXCLUSIVE tax configured, paying failed with
"Payments (172800) must total the amount due (174500)". The till and the payment endpoint were
computing the total SEPARATELY — `OrderService::recalculate()` set `total = subtotal - discount`
and left tax for later ("provisional; tax added at payment"), while `CheckoutService::pay()`
added exclusive tax on top and demanded the larger figure. The cashier was shown a total that
could never be paid.

**Fix:** `app/Services/BillCalculator.php` is now the ONE place tax, rounding and the grand
total are worked out; `recalculate()` and `pay()` both call it, so the screen and the demand
cannot disagree. `CheckoutService::roundTotal()` was deleted (rounding moved into the
calculator). Tax is still snapshotted per line at line-add — this only decides what those
snapshots add up to.

Tax is now shown on the till and on the receipt the way the discount is, and the two kinds are
labelled differently because they mean different things to a guest:
- EXCLUSIVE -> "Tax  +Rs 24.57" — money being added to what they pay.
- INCLUSIVE -> "Tax (included)" — already inside the prices; must not read as an extra charge.
The order payload carries `tax_inclusive` / `tax_exclusive`, recomputed by BillCalculator rather
than stored, so no migration was needed. A rounding line also shows when it is non-zero.

Verified in Chrome end to end: 2 x Fajita Pizza (Large) @1300 + 1 coke @130 ->
subtotal 2730, 10% rule discount -273, POS Charges 1% exclusive +24.57, rounding +0.43,
**total 2482** — charged successfully as INV-000037, which is the exact case that used to fail.
The add-on fix showed in the same test: the dialog read Rs 2,730 (1300x2 + 130), not 2,860.

NOTE for browser testing: the Chrome coordinate space intermittently rescales (~0.82x) between
screenshots on this machine, so clicks land short. Re-screenshot before each click and compare
the drawn cursor position against the intended target. Also do NOT click Charge in an automated
run — completing a sale opens Chrome's print dialog, a browser modal that freezes the
automation session; pay through CheckoutService directly instead.

## Table alignment fixed app-wide (2026-08-29)

**Root cause was one CSS rule, not 46 pages.** `resources/css/app.css` had
`.tbl th { @apply ... text-left ... }`. That selector is specificity (0,1,1) and therefore beat
the `text-right` / `text-center` utilities (0,1,0) that pages put on their headers. **238 `<th>`
tags across 46 files** were silently rendering left-aligned above right-aligned figures — the
"th and td don't line up" the user reported.

Fix: `.tbl :where(th)` and `.tbl :where(td)`. `:where()` contributes zero specificity, so the
rules now sit at `.tbl` alone (0,1,0) and tie with the utilities, which win on source order
because Tailwind emits `@layer utilities` after `@layer components`. Every header that already
asked to be aligned now is. DO NOT reintroduce a bare `.tbl th` selector.

Also fixed 8 real header/cell mismatches, all actions columns whose `<td>` was right-aligned
under a blank left-aligned `<th>`: Customers, Wastage, TenantDetail, SplitBillDialog, Combos,
GoodsReceiptForm, PurchaseOrderForm, Roles.

Audited every `.tbl` in the app by comparing each `<thead>` header's alignment against the
matching `<td>` in the `v-for` row. The remaining flagged columns are FALSE POSITIVES: the cell
holds a full-width `<input>` that already carries `text-right`, so the number does line up under
its header even though the `<td>` itself has no alignment class. Do not "fix" those.

Verified in Chrome on Sale history (Items / Total / Action) and Kitchen reports (Items / Prep
time).

## PURCHASE RETURNS — supplier-first, draft → confirm (2026-09-03)

Built to match the inventory-pos reference app (`../inventory-pos`): a return belongs to the
**SUPPLIER**, and what can go back is capped by **available stock** — no more than the item
currently has on the shelf, and never more than this supplier delivered (minus what already went
back). The delivery-first model that predated this (pick a GRN → return its lines) is REPLACED.

Backend:
- [x] Migration `…230000` (still the same editable file — user runs manually): `purchase_returns`
      drops `goods_receipt_id` + `reference`, gains `status` (draft|confirmed, default draft),
      `confirmed_at`, `confirmed_by`. `purchase_return_lines` unchanged (one row per per-delivery
      SLICE; `goods_receipt_line_id` still pins each slice to the delivery whose price/tax/cost it
      carries).
- [x] `PurchaseReturnService` rewritten:
      - `returnableItems(supplier, branch, q)` — the picker: per item, `available` = min(current
        on-hand, Σ delivered-not-returned across that supplier's receipts in this branch). Row unit
        is the delivery unit holding the largest returnable balance; est. price = weighted gross
        (net + tax) per base unit across the returnable slices.
      - `createDraft` / `updateDraft` — allocate each requested line across the supplier's
        deliveries **oldest-first (FIFO)**, capped per slice by that delivery's remaining
        returnable and by the item's on-hand (a per-item budget shared across the whole doc).
        A draft moves NOTHING (no stock movement, no statement row, no journal entry, GRN-line
        `returned_quantity_base` untouched).
      - `confirm` — re-checks every slice against the LIVE shelf: shrunken quantities are clamped
        (and reported via a `capped` list in the response), stock that is gone entirely refuses
        the confirm. Then writes negative `purchase_return` stock movements at each slice's own
        cost, unwinds the weighted average per slice, advances the GRN lines' returned totals,
        debits the supplier subledger (EVENT_RETURN) and posts the journal
        (Dr AP / Dr Advance-to-Supplier · Cr Inventory net / Cr Input Tax) — returning against a
        square supplier creates an advance, never a negative payable.
      - `deleteDraft` — drafts only; confirmed returns are immutable (a mistake is a fresh
        receipt, as with GRNs).
- [x] Controller/routes/permissions: `GET purchase-returns/returnable` (declared BEFORE the
      `{purchaseReturn}` route), `PUT` (edit draft), `DELETE` (draft), `POST …/confirm`; index
      gained a `status` filter + KPIs (draft count/value, confirmed value, tax reversed).
      Permissions: `purchasing.returns.{view,create,confirm}` — **USER ACTION: run
      `php artisan permissions:sync`** and grant the new `confirm` ability to the roles that may
      post returns.
- [x] Index list is supplier-filterable; each confirmed row still states its reason, and a return
      can reach across several deliveries (each line shows which delivery it came from).
Frontend:
- [x] `PurchaseReturnForm.vue` rewritten supplier-first (mirrors inventory-pos): supplier select →
      returnable-item picker (search; "Available" in delivery units; out-of-stock badge; Add) →
      return cart (qty capped at available, est. credit) → **Save draft**. Supports edit via
      `purchasing/returns/create?id=` (draft lines preloaded) and supplier preselect via
      `?supplier_id=` (used by the Deliveries modal's "Return goods" button).
- [x] `PurchaseReturns.vue`: status column/badge + status filter, KPIs (awaiting-confirm value,
      credited-back value, tax reversed), row actions per status (view lines / edit draft /
      confirm / delete draft) and a lines detail modal that can confirm a draft; server-side
      quantity caps from a confirm are surfaced as a notice.
- [x] lib/purchasing.js: `returnableItems`, `updatePurchaseReturn`, `deletePurchaseReturn`,
      `confirmPurchaseReturn`, `RETURN_STATUSES` / `RETURN_STATUS_TONE`; inventory.js labels the
      `purchase_return` stock-movement type.
Tests:
- [x] `tests/Feature/PurchaseReturnTest.php` (11 tests): draft moves nothing; confirm moves stock
      at the cost it ARRIVED at (FIFO draws the oldest delivery first); FIFO across two deliveries;
      only what is still on the shelf can be returned; nothing can be returned that the supplier
      never delivered; the same goods cannot go back twice; confirm re-checks the live shelf and
      clamps what shrank; a draft whose stock is gone refuses confirm; square-supplier return
      becomes an advance (statement + journal tie); tax reversal on a taxed receipt; only drafts
      can be edited/deleted. All 11 green together with SupplierLedgerTest (21 feature assertions
      files pass; the pre-existing root-route ExampleTest still fails in isolation as before).

USER ACTION: run the updated `…230000` migration (or migrate:fresh), `php artisan permissions:sync`,
then grant `purchasing.returns.confirm` to the roles that may post returns.

## ACCOUNTING — separate chart of accounts + journal screens (2026-09-03)

Replaced the single tabbed "Accounts & journal" screen with two routed pages, matching the
inventory-pos reference: **Chart of accounts** (`accounting/accounts`) and **Journal entries**
(`accounting/journal`), each with create + show in **popups** and a KPI row built from shared
components (KpiCard/KpiGrid/DataTable/FilterBar).

Backend (light touches on the existing Phase-10 ledger endpoints):
- [x] `LedgerController::accounts` now loads `parent` so the list can show a Parent column; the
      journal `entries` (list + account detail) now send `source_type` as a class basename and
      `null` for manual postings (frontend renders "Manual"). KPIs already returned by the
      controller are reused unchanged (accounts: total/active/headers/in_use; journal:
      total_entries/draft/posted). The trial-balance endpoint is kept — a future Accounting
      reports screen (inventory-pos has Trial Balance/P&L/Balance Sheet there) can consume it.
Frontend:
- [x] `ChartOfAccounts.vue` — KPI cards, code/name/type/parent/status columns with header indent
      + "Header" badges and coloured type pills, search + type filter, **Add account popup**
      (code/type/name/description), **account popup**: headers list their children (click through
      to drill down), leaf accounts show their journal lines with sticky totals and a running
      balance. Clicking a row or its View action opens the popup.
- [x] `JournalEntries.vue` — KPI cards (Total Entries / Draft / Posted — the inventory-pos labels;
      Draft is 0 because postings here are immediate), date-range + search filters, and the ledger
      rows grouped by `reference` so each balanced posting is ONE row (Entry # / Date /
      Description+source·lines / Debit / Credit) with a sticky totals footer and a
      Balanced/Out-of-balance badge. **New entry popup** (multi-line debit/credit grid that refuses
      to submit until it balances — posted instantly), **entry popup** showing the posting's lines
      with totals. (The old trial-balance tab did not survive the split — it returned as a
      dedicated Trial Balance statement page in the next round, below.)
- [x] Router/nav: `accounting.ledger` route and sidebar entry split into `accounting.accounts` +
      `accounting.journal` (labels "Chart of accounts" / "Journal entries"). Both screens still
      gate on the single `accounting.ledger.view` permission — router PERMISSION_MODULE and the
      sidebar's NAV_PERMISSION map both route names back to that one module, so NO permissions
      sync is needed.
- [x] Old `pages/accounting/Ledger.vue` deleted. `npm run build` clean; PHP lint clean; full test
      suite green (PurchaseReturnTest 11/11 + SupplierLedgerTest; the pre-existing root-route
      ExampleTest still fails as before).

## PURCHASING UI — supplier cards/columns + Items columns (2026-09-03)

Mirrors the inventory-pos reference app's purchasing screens:
- **Suppliers index**: dropped the Payment terms and Credit limit columns and the Overdue /
  Over-credit-limit KPI cards. Balance now splits into **Payable** (we owe them, red) and
  **Receivable** (money we hold, green) columns, and the four KPI cards are Suppliers on file /
  Active / Total payable / Total receivable (server kpis now return `total/active/payable/`
  `receivable`; the old overdue/over-limit computations were removed from `indexKpis`).
- **Supplier show**: removed the Overdue stat card (and the Over credit limit badge); the second
  card is now **Receivable** (advance held by the supplier); the header no longer cites payment
  terms; the "Trading terms" details card lost payment-terms + credit-limit rows (retitled
  Reference). Balance card tone is now danger-when-owed like inventory-pos.
- **Supplier form**: payment terms and credit limit inputs removed (existing stored values keep
  driving receipt due dates for legacy suppliers).
- **Items column**: PO, Deliveries and Returns lists gained a line-count `Items` column
  (server: `withCount('lines')` on those indexes). Supplier payments are a single amount with no
  line items, so none there — same as inventory-pos. List tables already give the sticky
  header + sticky totals footer with body-only scroll (`.table-scroll` + `.tbl-sticky`), which is
  unchanged and now universal across the purchasing lists.

## Earlier next-action notes
Phases 2–5 are code-complete; **Phase 6a (stock ledger + automatic sale-deduction + on-hand/valuation)
is now code-complete** too. Waiting on the user to review + run the outstanding migrations
(catalogue `…180000`, ordering `…190000`, register `…200000`, kitchen `…210000`, **stock `…220000`**)
plus `tenant:provision`, then runtime-test in order: Phase 2 catalogue → Phase 3 cashier flow → Phase 4
register → Phase 5 kitchen display → **Phase 6a: pay a recipe-backed order with `queue:work` running →
verify the `sale` deduction drops on_hand_base (halves/modifiers included), stock_deducted_at guards
against double-deduction, Stock-on-hand valuation, manual adjust, and the per-item movements ledger.**
Phase 5 live updates require `php artisan reverb:start` AND `php artisan queue:work` running together;
Phase 6a deduction only needs `queue:work`. After 6a sign-off, build **Phase 6b** (suppliers +
purchasing PO→GRN→Bill + weighted-average cost recalc on GRN), then **Phase 6c** (wastage + stock count
+ variance/food-cost reports).

## ACCOUNTING — show screens like inventory-pos + financial statements (2026-09-03)

Follow-up to the screen split: the account and journal **show** popups now mirror the
inventory-pos detail screens, the journal post screen picks accounts with a **searchable**
dropdown instead of a plain select, and the four **financial statements** from the reference
app's Accounting/Reports folder are now real routed pages.

Show screens (dialogs):
- [x] `ChartOfAccounts.vue` detail popup now mirrors inventory-pos Accounts/Show: header (code,
      name, Active/Header/System badges), a 3-column body with **Account details** (code, name,
      type pill, normal balance, clickable parent, level, description) + **Child accounts** list
      (drill in by clicking) on the left, and **Balance** + **Properties** (header / cash / bank /
      system toggles) cards on the right. Leaf accounts no longer list their journal lines here —
      the reference screen doesn't either.
- [x] `JournalEntries.vue` detail popup mirrors inventory-pos Journal/Show: **Entry details**
      (entry #, date, source, line count, description), **Journal lines** with a sticky totals
      row and a Balanced badge, plus a **Summary** card. There is deliberately **no Reverse or
      Delete button** — this app posts instantly, so a correction is a fresh offsetting posting.
- [x] New-entry popup uses the shared **SearchableSelect** per line (code · name options keyed on
      the account code the posting sends) — accounts are searchable once the list passes 8.

Financial statements (all gate on the existing `accounting.ledger.view` — no permissions sync):
- [x] Backend on `LedgerService`/`LedgerController` (`GET accounting/reports/…`):
      - **Trial balance as-of a date** (`trialBalanceAsOf`, DB-grouped by account) — the proof
        postings balance. The old period `trialBalance()` was refactored onto a shared
        `summarize()` helper so both return the same row shape.
      - **P&L for a period** (`profitLoss`): revenue accounts, cost of sales (subtype
        `cost_of_goods_sold` + purchase returns/discounts) → gross profit, expenses, net income
        + net-income percentage.
      - **Balance sheet as-of a date** (`balanceSheet`): asset/liability/equity sections with
        period profit folded in as retained earnings, totals, is_balanced.
      - **Cash flow over a period** (`cashFlow`): every posting that touched a cash/bank account,
        classified operating/investing/financing by the account on the other side (equity &
        loans → financing; fixed/other assets → investing; everything else → operating, so it
        always foots). Opening = cash balance before the period, closing = opening + net.
- [x] Pages `pages/accounting/reports/{TrialBalanceReport,ProfitLossReport,BalanceSheetReport,
      CashFlowReport}.vue` — inventory-pos layout: KPI cards, date filters, balanced chip, and
      statement tables with section rows and bold totals. All four added to the Accounting
      sidebar (labels Trial balance / Balance sheet / Profit & loss / Cash flow) behind the same
      ledger permission via PERMISSION_MODULE + NAV_PERMISSION.
- [x] Verified against the dev tenant via tinker: the statements compute and the sheet balances
      (assets == liabilities + equity) even on that tenant's net-negative seeded books. Full
      ledger/purchasing suite still green (20 tests, 134 assertions); `npm run build` clean.
- [x] FIX (same day, user-spotted): the trial balance initially listed each account's GROSS
      debit + credit movement, so an account that had been both debited and credited (netting
      to zero) showed amounts on BOTH sides and the totals double-counted (the dev tenant read
      4.5M / 4.5M with Accounts Payable 2M on each side). It now follows the inventory-pos
      rule: every account is NETTED to one side — its normal side when the balance is with its
      grain, the opposite side for a contra balance — and accounts that net to zero are
      omitted. `summarize()` rows now carry `normal_balance` so the statement endpoint can
      place them; re-verified on the dev tenant: 1110 Cash −2.5M → credit, 3500 Opening
      Balance Equity debit 2M → debit, 2110 net zero → gone, totals 2.5M / 2.5M balanced.

## EXPENSES + CAPITAL (2026-09-03)

Expenses screen rebuilt to the inventory-pos ExpenseManagement layout, and a new **Capital**
screen added mirroring the reference app's Investment / Withdraw tabs.

Expenses (`pages/accounting/Expenses.vue`, same route):
- [x] KPI cards the reference page shows: **Total spent / Entries / Average / Largest** (server
      `ExpenseController::index` meta now returns count/average/largest alongside total, and the
      query gained a free-text `q` plus category and payment-method filters).
- [x] List now renders with the shared DataTable (sticky head/foot, pagination, totals footer):
      Entry # (with reference under it), Date, Category with a bucket-coloured dot, Paid to with
      the description beneath, Method badge (+ "from drawer"), Amount. Filters: search, category,
      method, date range. Record-expense dialog gained a Reference field; category dialog kept.
      (This app has no credit/pay-later expenses — recording posts immediately — so there is no
      "Pay now" action or Locked/editable split like the reference; everything else matches.)

Capital (`pages/accounting/Capital.vue`, new route `accounting/capital`, nav item right after
Journal entries):
- [x] Tabs **Investment** and **Withdraw**, each with a record panel (date, amount in Rs,
      searchable cash/bank account with its live balance, note) and a history table (Entry #,
      Date, Note, Amount) — mirroring the reference app's Capital screen minus its Opening
      Balance tab (this app has no separate opening-balance workflow).
- [x] KPI row: **Total Invested / Total Withdrawn / Net Contributed** (net turns red when the
      owner has drawn more than they put in).
- [x] Backend `Api/V1/Accounting/CapitalController`: GET `accounting/capital` (cash/bank accounts
      with balances, the Owner's Capital 3100 / Owner's Drawings 3400 targets, movement history,
      totals) and POST `capital/invest` / `capital/withdraw`. Both writes are ordinary
      `LedgerService::post` postings (Dr cash/bank · Cr Owner's Capital; Dr Owner's Drawings ·
      Cr cash/bank), posted immediately, and gated by the existing
      `accounting.ledger.post_journal` ability — so they appear in the journal, P&L-adjacent
      equity and every statement with no extra permissions setup.
- [x] Verified: `npm run build` clean, PHP lint clean, capital data shapes checked on the dev
      tenant, full suite still 21 passed with only the pre-existing root-route ExampleTest
      failing.

## EXPENSES CREDIT + CAPITAL OPENING BALANCE (2026-09-03, user request)

Two follow-ups the dated notes above deliberately skipped — both now mirror the inventory-pos
reference app, per the user: unpaid (credit) expenses with a Pay-later flow, and the Capital
screen's **Opening balance** tab.

### Credit (unpaid) expenses → Pay now  (Expenses.vue, same route)
- [x] Backend `ExpenseController`: `payment_method` now accepts **credit**. A credit expense is a
      DRAFT: nothing is posted and no money moves (from_drawer is refused with 422 until it is
      paid). Non-credit recording is unchanged (posts immediately).
- [x] New endpoints (all under the existing `accounting.expenses.record` ability, no permissions
      sync): `PUT expenses/{expense}` + `DELETE expenses/{expense}` — only while UNPAID (a draft
      that never touched the journal, so deletion needs no reversal); `POST expenses/{expense}/pay`
      — settles with cash/bank/cheque (optionally out of the open drawer, which files the
      petty-cash-out movement) and posts Dr expense · Cr cash/bank at the expense's own
      business_date, then swaps the method off `credit` and locks the row.
- [x] `index` rows now carry `status` (unpaid/paid) + `meta.unpaid_total`; the UI derives locked
      from the same rule the reference app uses (credit = unpaid).
- [x] `Expenses.vue`: method dropdown gains **Credit (unpaid)**; unpaid rows show a red badge +
      **Pay now** link and pencil/trash actions; paid rows show **Locked**. New Pay dialog
      (method + from-drawer), an Edit dialog (unpaid only, method locked), and a delete-confirm
      popup. Header copy updated (no longer claims every expense posts on save).

### Capital screen — Opening balance tab (Capital.vue)
- [x] Migration (NEW — **user action: run `php artisan migrate`**):
      `2026_09_03_000000_create_opening_balance_tables.php` → `opening_balance_entries`
      (status draft|posted, totals, reference, posted_by/at) + `opening_balance_lines`
      (account_id, debit/credit on the account's NORMAL side, unique per entry+account).
- [x] Models `OpeningBalanceEntry` / `OpeningBalanceLine` (BelongsToTenant).
- [x] `OpeningBalanceService` — the ONE worksheet per tenant: `entry()` (creates the empty draft
      on first view, dated the business day), `accountsWithAmounts()` (every leaf, active
      asset/liability/equity account EXCEPT the auto plug), `saveLines()` (wipe-and-recreate
      the draft; zero clears; drafts only), `finalize()` (requires ≥1 line, auto-balances the
      difference to **Opening Balance Equity 3500** — the same plug the supplier opening
      balances use — posts ONE journal entry via `LedgerService::post` sourced to the entry,
      keeps the plug line on the worksheet, sets totals incl. plug, locks to posted).
- [x] `CapitalController` endpoints under the ledger group: GET `capital/opening` (entry status +
      accounts with current amounts + plug + totals/plug_amount), POST `capital/opening/save` +
      `capital/opening/finalize` (both gated `accounting.ledger.post_journal`). No new perms.
- [x] `Capital.vue` is now three tabs, default **Opening balance** (as in the reference): status
      card (Draft/Finalized + journal reference), live Debits/Credits chips with an amber
      **auto-line** preview of the plug, a grouped Assets/Liabilities/Equity grid of
      per-account amount fields, Save changes, and a confirm-guarded **Finalize** that locks the
      worksheet — afterwards the grid is read-only with the posted totals (incl. the plug line)
      and a note that corrections go through a fresh journal entry. Investment/Withdraw tabs are
      unchanged. `npm run build` clean.

Tests (all green): `tests/Feature/ExpenseCreditTest.php` (8 tests — draft posts nothing;
credit can't take the drawer; pay posts a balanced entry; paid can't be paid again; edit/delete
only while unpaid; cash still posts immediately; index flags status) +
`tests/Feature/OpeningBalanceTest.php` (8 tests — draft + account list excludes 3500; save
replaces; plug can't be entered manually; finalize plugs to Opening Balance Equity; balanced
entry has no plug line; posted worksheet refuses save/finalize; empty refuses finalize; GET
reads back posted). Full suite: **37 passed**, only the pre-existing root-route ExampleTest
fails (as before).

REMINDER: Redis is not auto-started by Laragon — run
`C:\laragon\bin\redis\redis-x64-5.0.14.1\redis-server.exe`. A refused-connection login error means
Redis is down (cache/queue use it).

## JOURNAL — entry types + reverse, and an accounting review (2026-09-04, user request)

The journal list did not say WHAT a posting was (Sale / Purchase / Expense — it only whispered
the source class under the description), the create screen could not declare a type, and there
was no way to undo an entry. All three now mirror the inventory-pos reference app.

Entry types:
- [x] Migration (**user action: `php artisan migrate`**)
      `2026_09_04_000000_add_entry_type_to_journal_entries.php` → `journal_entries.entry_type`
      (indexed, default `general`), `reversal_of` (the reference a mirror posting undoes) and
      `reversed_at` (stamped on the rows that were undone). Existing rows are BACKFILLED from
      their `source_type`, so the history reads correctly straight away.
- [x] `JournalEntry` gained the type constants + `TYPE_LABELS` (General, Sale, Purchase,
      Purchase return, Payment, Receipt, Expense, Payroll, Inventory, Adjustment, Opening
      balance, Closing, Investment, Withdrawal, Reversal), `MANUAL_TYPES` (only General and
      Adjustment can be hand-posted), and `SOURCE_TYPES` (source class → type) which both the
      service and the migration read, so they can never disagree.
- [x] `LedgerService::post()` takes the type (and, for a reversal, the reference it undoes) and
      falls back to the source document's type when a caller does not name one. Every poster now
      stamps its own: goods receipt → Purchase, purchase return → Purchase return, supplier
      payment → Payment, supplier/worksheet opening balances → Opening balance, payroll →
      Payroll, expense → Expense, capital invest/withdraw → Investment/Withdrawal.
- [x] `JournalEntries.vue`: a **Type** column with coloured pills, a **Status** column
      (Posted/Reversed), Type and Status filters in the FilterBar, and the create popup now has
      an **Entry type** select (General / Adjustment only — the rest belong to documents) plus an
      entry-level **Description** that each line inherits when it has none of its own.

Reverse (append-only, exactly like the reference app):
- [x] `POST accounting/journal/{reference}/reverse` (gated by the existing
      `accounting.ledger.post_journal` — undoing a posting IS a posting). `LedgerService::
      reverseReference()` writes a NEW entry with the sides swapped, typed Reversal and pointing
      back with `reversal_of`, then stamps `reversed_at` on the original rows — nothing is ever
      edited or deleted. Reversing twice is refused; the reversal itself can be reversed, which
      is how a mistaken undo is put right. The document-level `reverseFor()` shares the same core.
- [x] UI: a **Reverse** row action and a Reverse button in the entry popup (both hidden once the
      entry is reversed), a confirm dialog taking a reversal date + reason, and a **Reversal**
      card in the popup showing which entry this one undoes / that it has been undone.

Review fixes found while checking the earlier accounting work:
- [x] The journal KPI cards counted the WHOLE journal while the card said "in the selected
      range". They now count what the filters actually select, and the third card counts
      **Reversed** rather than a Draft state this app does not have.
- [x] The list took a flat 500-LINE slice and let the browser group it, so the oldest posting in
      the window could arrive cut in half and render as out of balance. It now picks whole
      postings (references first, then all their lines).
- [x] `LedgerService::summarize()` (trial balance, P&L, balance sheet) pulled every journal row
      into PHP to add them up — despite an earlier note claiming otherwise. It now sums in the
      database, via `toBase()` so the tenant scope is applied before dropping to the base builder.
- [x] Capital's Total Invested / Total Withdrawn were gross sums of one side, so a reversed
      investment kept counting. They are netted now.
- Tests: `tests/Feature/JournalEntryTest.php` (11 — default type + description inheritance; a
  line keeps its own narration; Adjustment; a document type cannot be claimed by hand; a document
  stamps its own; the mirror is exact and the original untouched; no double reversal; unknown
  reference refused; list KPIs/type/status; type + status filters; the list never returns half a
  posting). Full suite **49 passed**; `npm run build` clean.

## INVENTORY — stock levels, a movement ledger, and write-offs that reach the books (2026-09-04, user request)

The inventory tab was three thin screens that could not answer "what is running out?", had no
place to see an item's history, and let a month's spoilage vanish off the shelf without the P&L
showing a rupee of it. Rebuilt against the inventory-pos reference, with the accounting wired in.

Migration (**user action: `php artisan migrate`**)
`2026_09_04_100000_add_reorder_level_and_movement_journal.php`:
- [x] `inventory_items.reorder_level_base` — what "low" means for an item. Without it the Low
      stock card could never light up and a list could only report what had already run out.
- [x] `stock_movements.journal_reference` + `stock_counts.journal_reference` — the thread from a
      stock row back to the posting it produced.

### Stock movements — the ledger as its own screen (`inventory/movements`, NEW)
- [x] `StockMovement` gained the types this software actually has: the document-written ones
      (purchase / purchase return / sale / count correction) plus the hand-recorded **wastage,
      damage, expired, staff meal, complimentary, transfer, adjustment, opening stock**, each with
      a DIRECTION (out / in / either) so the screen fixes the sign — nobody types a negative
      number — and an ACCOUNT the cost faces.
- [x] `LedgerService::postStockMovement()`: stock out is `Dr <the reason's account> · Cr Inventory`,
      stock in the mirror. Wastage/damage/expiry → 5600, staff meals → 5700, comps → 5800,
      adjustments → 5500 loss / 4700 gain, opening stock → 3500. Purchases, returns and sales post
      nothing here (their documents already did) and a transfer posts nothing at all — moving stock
      between branches does not make the business poorer. `StockMovementService::record()` posts
      automatically by TYPE, so the rule lives in one place; `post_to_ledger => false` opts out a
      document that posts one entry for all its lines.
- [x] `StockMovementController` — index (filters: search, type, direction, item, date range; KPIs
      movements / stock in / stock out / net change, counted over the FILTERED ledger), show, and
      store. Recording takes a POSITIVE quantity in the item's BASE unit only: the type decides the
      sign, and a changeable unit would just invite a kilo of flour to be written off as a gram.
- [x] `StockMovements.vue` — stat cards, filter bar, coloured type pills, signed quantities, the
      journal reference per row, a detail popup, and a **Record movement** dialog that searches for
      the item the way the PO screen does, locks the unit, and previews what on-hand becomes.

### Wastage — removed as a screen, folded in as a type
- [x] `pages/inventory/Wastage.vue` deleted; nav item and route gone. Wastage is recorded on Stock
      Movements now, and unlike the old screen it POSTS. The wastage API endpoints stay so the
      documents already recorded remain readable, and their movements still post per line (each
      line's reason routes to its own account).
- [x] `wastage-by-reason` rebuilt: it groups the five write-off TYPES, falling back to a legacy
      row's `reason_code` so a staff meal booked through the old screen still reads as a staff meal
      rather than plain "wastage".

### Stock levels (`inventory/stock`, was "Stock on hand")
- [x] `StockLevels.vue` — KPI row **Items / Stock value / Low stock / Out of stock**, search and a
      status filter, reorder-level column, status badges, and row actions for adjust, reorder level
      and "view movements" (which opens the ledger already narrowed to that item). The KPI counts
      are taken over EVERY item, not the filtered page — "3 out of stock" has to mean three in the
      whole restaurant or a search would quietly reassure you that nothing is low.
- [x] The adjust dialog now says what an adjustment costs, because it posts.

### Stock counts
- [x] `StockCountService::post()` now writes ONE journal entry for the whole count via
      `LedgerService::postStockCount()` — shortfall to 5500, surplus to 4700, Inventory netted —
      rather than a journal entry per corrected line. A count that finds nothing wrong posts
      nothing.
- [x] `StockCounts.vue` — KPIs **Counts / Open / Posted / Variance**, status + date filters, the
      posting reference on the row, and a confirm before cancelling.
- [x] `StockCountSheet.vue` (the show page) — KPIs **Lines / Counted / Short / Over**, a search and
      a "variances only" toggle over the sheet, short and over kept apart in the summary (netting
      them is what hides a theft behind a delivery booked twice), and a post confirmation that
      states what will be booked.

### Inventory reports
- [x] Headline figures FIRST, then the filter bar that shapes them (with the Refresh button in it).
      Five cards now: Food cost / Written off / Count variance / Stock valuation / Payables.

### FIX — opening balance could not save its branch
- [x] Reproduced: an owner or head-office admin is normally not tied to a branch, and the Capital
      screen's worksheet — **and every journal row it posted** — then saved `branch_id = null`
      silently. `OpeningBalanceService` now resolves the branch (the user's own, else the tenant's
      first active branch), backfills a draft that never got one on open and on save, and writes it
      onto the entry at finalize so the posting belongs to that branch too.

Tests (all green): `tests/Feature/StockMovementTest.php` (14 — wastage moves stock and charges the
P&L; the type fixes the sign; a staff meal reaches Staff Meals not Spoilage; opening stock faces
Opening Balance Equity; adjustments land on loss or gain either way; a transfer posts nothing; a
document type cannot be typed by hand; reason and quantity are required; ledger KPIs and filters;
low/out-of-stock counts survive filtering; a posted count books its shortfall as ONE entry; a clean
count posts none; count KPIs; write-offs reported by reason) + a new case in `OpeningBalanceTest`
for the branch fix. Full suite: **64 passed**; `npm run build` clean.

## STOCK AS BATCHES — its own table, an item page, expiry through purchasing (2026-09-04, user request)

On-hand was a single number on the inventory item, which cannot answer what a delivery cost or
what is about to go off. Stock is now its own table, one row per BATCH, mirroring inventory-pos.

Migration (**user action: `php artisan migrate`**) `2026_09_05_000000_create_stocks_table.php`:
- [x] `stocks` — tenant, branch, inventory item, `batch_number`, `expiry_date`, `quantity_base`,
      `unit_cost` (paisa per base unit, for THIS batch), `selling_price`, `total_cost`,
      `received_at`, and the document that created it.
- [x] `stock_movements.stock_id` — the layer a movement drew on (null when it spanned several).
- [x] `purchase_order_lines.expiry_date`; `goods_receipt_lines.expiry_date` + `selling_price`.
- [x] BACKFILL: everything already on the shelf becomes one opening layer per item, so the table
      agrees with `on_hand_base` from the first request. Verified on the dev tenant: 0 items where
      the layers and the cached total disagree.

DECISION — `inventory_items.on_hand_base` is KEPT, as an explicitly cached total. Recipes,
availability checks, stock counts, the dashboard and the reports all read it (34 call sites), and
`StockMovementService` keeps it equal to the sum of the layers in the same transaction. The batches
are what stock IS; the column is a fast read of their total, and the item page shows both so any
drift between them is visible rather than silently picked over.

### The writer (`StockMovementService`)
- [x] Stock IN joins its own batch — same delivery number and expiry lands on one layer at a
      blended cost, anything else opens a new one — so a dearer delivery does not silently
      re-value what is already on the shelf.
- [x] Stock OUT is drawn **FEFO**: earliest expiry first, then oldest arrival, with undated stock
      last (eating that first would leave the short-dated goods to be binned). The movement is
      valued at what the layers it took actually cost, unless the caller knows better (a stock
      count works from the cost frozen on its sheet, and that still wins).
- [x] Overselling pushes the shortfall onto the loose layer, which may go negative exactly as
      on-hand may — the two can never disagree, even on a shelf that has been oversold.

### Purchasing carries the batch
- [x] Purchase order lines take an **expiry date** (`PurchaseOrderForm.vue` gained the column).
- [x] Receiving creates the batch: the delivery number is the batch number, and the receipt's own
      expiry and selling price win over what was ordered (`GoodsReceiptForm.vue` gained Expiry and
      Sells-at columns, defaulting to the order's).

### Stock levels + the new item page
- [x] The **Adjust stock** row action is gone: correcting a quantity is a stock MOVEMENT, recorded
      on the Stock Movements screen where it is typed, reasoned and posted. The list only reads.
- [x] The list gained batch counts, a **Next expiry** column, and an Expiring KPI (within seven
      days, flagged red once anything is past its date). A row opens the item.
- [x] NEW `StockItemShow.vue` (`inventory/stock/:id`) — KPIs (on hand / value / batches / next
      expiry) and three tabs: **Batches** (each layer in the order it will be used, with cost,
      selling price, value, expiry countdown and an expired flag), **Movements** (its whole ledger
      with the journal reference per row) and **Details**. It warns in amber if the layers and the
      cached on-hand ever drift apart.

Tests: `tests/Feature/StockBatchTest.php` (11 — a delivery is its own batch; the same batch blends;
FEFO; undated stock goes last; a movement is valued at the layers it took; one layer is named and
several are not; overselling stays consistent; an explicit cost wins; receiving carries expiry and
selling price through PO → delivery → batch; the item page and the list report batches and next
expiry). Full suite: **75 passed**; `npm run build` clean.

## DATE PICKER + dropdown consistency (2026-09-04, user request)

Two fixes the user spotted: a bare `<select>` had crept into the Stock Movements dialog, and date
filters were still native `<input type="date">` boxes.

- [x] `StockMovements.vue` — the **Type** and **Direction** fields in the record dialog now use the
      app's own `SearchableSelect`, like every other picker. Type options carry a hint saying which
      way each one moves stock. The same slip in `JournalEntries.vue` (entry type) was fixed too.
- [x] NEW `components/DatePicker.vue` — a calendar field in the house style (button trigger,
      absolute panel, click-outside, Escape), mirroring the inventory-pos date picker but with the
      thing the reference lacks: **month and year dropdowns**. Paging a month at a time is fine for
      "last Tuesday" and hopeless for "March two years ago", which is what a date filter is asked
      constantly. Also: Monday-first grid, a fixed six-week height so buttons never move under the
      cursor, today ringed, min/max honoured (including by the Today button), and Today/Clear.
      Dates are handled as their three numbers throughout and emitted as `YYYY-MM-DD` — never as a
      `Date` built from a string, which drags the value across a timezone and lands the day before.
- [x] Wired into `FilterBar.vue` (both the inline row and the folded-away phone panel), so every
      screen whose filters go through it — accounting journal, expenses, stock movements, stock
      counts, inventory reports — picked it up at once. Then the date filters that live outside
      FilterBar: Sales, Table, Delivery and Pricing reports, Report Suite, Sale history, Kitchen
      reports, Fiscal, and HR Attendance. Range filters pass `min`/`max` to each other so From can
      never be dragged past To.
- [x] Left as native inputs on purpose: date fields inside FORMS (expense date, journal business
      date, PO/GRN expiry, payroll period, supplier opening balance). The ask was date filters; say
      the word and the form fields follow.

`npm run build` clean; the accounting/inventory suites still green (36 tests re-run).

## DATE PICKER everywhere + item-page pagination (2026-09-04, user request)

- [x] `DatePicker` year range now starts **50 years back** (was 10) — a birth date or an opening
      balance is reachable without paging for it.
- [x] The panel is now **teleported to the body** and positioned from the trigger's own rectangle,
      flipping above when there is no room below and repositioning on scroll/resize. It had to be:
      `.table-card` and a table cell both clip what overflows them, so a calendar opened on a
      purchase-order line would have been sliced in half. Click-outside asks the panel separately,
      since it no longer sits inside the component's own tree.
- [x] Every remaining native `<input type="date">` is now a DatePicker — **zero left in the app**:
      journal entry create + reverse, capital investment/withdraw, expense create, supplier create
      (opening balance), PO create/edit (expected delivery + per-line expiry), delivery/receiving
      (received on + per-line expiry), purchase return, supplier payment (both the list dialog and
      the one on the supplier page), plus HR (joined, salary effective, advance, deduction, payroll
      period), stock count open, stock movement record, and price-rule date ranges.
- [x] `StockItemShow.vue` — the Batches and Movements tables now run through **DataTable**, so they
      page, sort and get a proper empty state instead of rendering every row in one scroll. The
      batch totals footer sums EVERY batch, not just the page in view.

`npm run build` clean; inventory suites re-run, 25 passed.

## UNITS, CATEGORIES, INVENTORY ITEMS (2026-09-04, user request)

### Units of measure — the flow rebuilt to match inventory-pos
Conversions used to live in a `unit_conversions` table of free-standing from → to pairs. That
allowed things a unit system should not permit: a kilogram defined against a litre, two conflicting
factors for the same pair, a chain nobody could follow. A unit now carries its own conversion.

- [x] Migration (**user action: `php artisan migrate`**)
      `2026_09_06_000000_units_carry_their_own_conversion.php` — `units` gains `base_unit_id`
      (self FK, null on a base), `conversion_factor` (1 of me = N of my base) and `is_active`.
      Every existing conversion is carried onto the unit it describes, anything left over adopts
      its dimension's base, and then `unit_conversions` is DROPPED — leaving it would be a second
      answer to the same question. `UnitConversion` model deleted; both API routes removed.
      Verified on the dev tenant: g/ml/pc are bases, kg=1000g, bag=20000g, l=1000ml, dozen=12pc,
      crate=24pc.
- [x] `UnitConverter` rewritten: down to the shared base, then back up. It now converts in BOTH
      directions and between two derived units (1 bag → 20 kg), which the pair table could not do,
      and REFUSES units that do not share a base — a kilogram is not a number of litres, and
      pretending otherwise is how a recipe silently costs ten times what it should.
- [x] `UnitController` enforces the flow: a base owes nothing to anything and is worth 1 of itself;
      a derived unit must name a base — a real one, never another derived unit — and a factor > 0,
      and takes its dimension from that base. A base with units built on it cannot stop being one,
      and a unit in use (items, recipes, PO/GRN lines) cannot be deleted, only deactivated.
- [x] Tenant provisioning seeds 3 bases + 5 units built on them, instead of 8 units and 5 pairs.
- [x] `Units.vue` rebuilt: KPIs (Units / Base / Built from a base / In use), search + dimension +
      kind filters, DataTable, and a dialog that asks "base or built from one?" and then only the
      questions that kind needs, with a live "1 kg = 1000 g" preview.
- [x] `RecipeBuilder.vue`'s live cost preview mirrors the new maths (it had its own copy of the
      old pair lookup, which would have silently stopped costing anything).

### Categories
- [x] `CategoryController::index` gained search / level / status filters and a meta block: the full
      parent list (so the picker never shrinks to the filtered page) and KPIs.
- [x] Counts now cover BOTH sides of the kitchen — menu items and ingredients — plus sub-categories.
- [x] `Categories.vue` rebuilt: KPIs (Categories / Active / Top level / **Empty** — nothing filed
      under them), filters, DataTable, and a parent picker that excludes the category itself and
      everything beneath it, since that loop can never be drawn as a tree.

### Inventory items
- [x] `InventoryItemController::index` gained search / category / unit / status filters and KPIs
      (Items / Active / Uncategorised / **No cost set** — an ingredient with no cost makes every
      recipe using it look free).
- [x] `InventoryItems.vue` rebuilt with KPIs, filters, DataTable, searchable unit and category
      pickers (units show their conversion as a hint), a reorder-level field, on-hand column, and a
      warning that changing what an item is measured in does not re-scale the stock already on it.

Tests: `tests/Feature/UnitOfMeasureTest.php` (11 — seeding shape; conversion both ways and between
derived units; cross-dimension refused; base creation; a derived unit needs a base AND a factor; no
chains; dimension inherited; a base with dependants cannot be demoted; a unit in use cannot be
deleted; KPIs and filters). Full suite: **86 passed**; `npm run build` clean.

## CATEGORY + TAX GUARDS, two-level categories, Taxes screen (2026-09-04, user request)

### A category is only deleted once it is empty
Every column pointing at a category is `nullOnDelete`, so deleting a full one SUCCEEDED SILENTLY
and orphaned what was filed under it — menu items and ingredients losing their category,
sub-categories promoted to the top level, combos losing the group they sell in. Nothing errored.
- [x] `CategoryController::destroy` now refuses while anything is filed there, naming it in one
      sentence: "Move or delete its 2 sub-categories and 1 inventory item first."
- [x] `contents_count` (+ `combos_count`) on every row, so the screen says a category is not empty
      BEFORE the delete is attempted: the dialog explains what it holds and hides the Delete button.

### Categories go two levels deep, like the reference
- [x] The reference app enforces "Only 2 levels allowed"; ours now does the same. A sub-category
      cannot be a parent, a category with children cannot be given one, and nothing can be filed
      under itself. The parent picker only offers TOP-LEVEL categories and is disabled (with the
      reason) for a category that already has children.

### Taxes screen, brought up to the same shape
- [x] `TaxController::index` gained search / type / status filters and KPIs (Taxes / Active /
      In use / Inclusive), plus usage counts per row.
- [x] `destroy` refuses a tax that anything charges — `tax_id` is nullOnDelete on menu items and
      combos, so deleting one in use used to leave them silently untaxed while the till kept
      selling.
- [x] `Taxes.vue` rebuilt: KPIs, FilterBar, DataTable, a rate pill that says in words whether the
      tax is added on top or already inside the price, a dialog with a worked Rs 100 preview of
      exactly that, a note that a rate change only affects sales from now on, and a delete dialog
      that explains when a rate is in use.

Tests: `tests/Feature/CategoryTest.php` (9) + `tests/Feature/TaxTest.php` (4).
Full suite: **99 passed**; `npm run build` clean.

## INVENTORY ITEM — identity vs. stock, live SKU, opening stock (2026-09-04, user request)

The item form was asking for things that describe a BATCH, not an item. Split along the same line
the `stocks` table already draws.

- [x] Migration (**user action: `php artisan migrate`**)
      `2026_09_07_000000_add_expiry_tracking_to_inventory_items.php` — `track_expiry` (default
      false) and `allow_negative` (default true). `allow_negative` is a column, never a control:
      a kitchen cooks before the paperwork catches up, so stock may run negative and be put right
      by a count, but the ledger can still be asked why it allowed the overdraw.
- [x] The item form is now IDENTITY only: name, SKU, unit, category, track-expiry, active. Cost is
      no longer typed — it is the weighted average of what is on the shelf, seeded by opening stock
      and rolled forward by every delivery, so typing it would let the books disagree with the
      batches they summarise. Reorder level moved to the Stock Levels screen, which is where it is
      read.
- [x] **SKU generates live** as the name is typed (FLOUR, CHICKEN-BREAST), and stops the moment
      somebody types a code of their own. The server runs the same rule and only adds `-2` when
      that exact code is already taken.
- [x] **Opening stock** on creation: quantity, cost, selling price and expiry, all in the item's
      OWN unit — one unit per item, used everywhere, nothing to convert and nothing to get out by a
      factor of a thousand. It is recorded as an `opening` movement, so it creates the batch on
      `stocks`, moves on-hand, seeds the item's cost, AND posts **Dr Inventory · Cr Opening Balance
      Equity** — stock the business already owns belongs on the balance sheet. An item that tracks
      expiry cannot open its stock without a date, or the batch could never be used FEFO.
- [x] FIX found by the tests: picking a unit that could not convert threw a 500 out of
      UnitConverter instead of a field error. (Now moot — the second unit picker is gone entirely —
      but the guard is still there for anything that reaches it.)
- [x] The list shows a **Dated** badge on items tracked by expiry, and the SKU in monospace.

Tests: `tests/Feature/InventoryItemTest.php` (9 — SKU from the name, no collisions, a typed code is
kept; a new item starts with no stock, no cost and nothing in the books; opening stock becomes a
batch and seeds the cost; it posts to the books; a dated item needs a date; negative stock is
allowed without anyone setting it; opening stock is counted in the item's own unit).
`npm run build` clean; unit/stock/category/tax suites re-run, 35 passed.

## INVENTORY ITEM — index columns, an item page, expiry fix (2026-09-04, user request)

- [x] Index columns are now **Item / SKU / Category / Unit / Selling price / Status / actions**.
      Selling price lives on the BATCH, so the list quotes the price of the batch FEFO will sell
      next, falling back to the most recently priced one rather than reading as free. Read once for
      the whole list, not once per row.
- [x] NEW `StockPositionService` — one item's details, batches and ledger, assembled in ONE place.
      `StockController::show` and the new `InventoryItemController::show` both call it, so the stock
      page and the catalogue page can never quote different numbers for the same item. Nothing was
      removed from the stock page; it gained `category_id`, `base_unit_id`, `track_expiry`,
      `allow_negative` and `selling_price`.
- [x] NEW route `catalogue/inventory/:id` (gated by `catalogue.inventory`) rendering the SAME
      `StockItemShow.vue` the stock section uses — it picks its endpoint and its back link from the
      route name. Duplicating the page would have let the two drift apart. Its Details tab now also
      shows the selling price and whether expiry is tracked. A **View** action opens it from the
      list.

### FIX — the expiry date could not be selected
The field was rendered inside `v-if="form.track_expiry"`, so unless that checkbox was ticked first
there was no date field on the form at all. It is now **always shown** in the opening-stock section
— optional by default, and only REQUIRED when the item tracks expiry (which is what the backend
already enforced). The picker's panel also moved from `z-[70]` to `z-[100]`, above every dialog in
the app (they sit at z-50/z-60), so a click meant for a date can never land on a backdrop.

NOTE: the browser extension was not connected, so this was diagnosed from the markup rather than
reproduced live — worth a quick confirm.

`npm run build` clean; inventory suites re-run, 34 passed.

## FIX — the date picker could not select a date, anywhere (2026-09-04)

Reported as "not able to select date through datepicker in any file", i.e. not the item form's
hidden-field problem fixed earlier — the component itself.

CAUSE: the panel was TELEPORTED to the body (added so a calendar opened on a purchase-order line
would not be clipped by `.table-card`'s overflow). Once it lived outside the component's own DOM
tree, the outside-click handler treated every click on the calendar as a click OUTSIDE it and
closed the panel on `mousedown` — before the `click` on a day could ever land. The picker looked
fine and simply refused to take a date.

FIX: the panel is an ordinary absolutely-positioned child again, structurally identical to
`SearchableSelect` — the dropdown pattern this app already uses on every screen and knows works.
`root.contains(e.target)` covers the panel again, so a click on a day stays inside. Teleport, fixed
positioning, the trigger/panel refs, the scroll and resize listeners and the flip-above maths are
all gone with it: less code, and none of it was carrying its weight.

TRADE-OFF, stated plainly: inside `.table-card` (the PO and delivery line expiry fields) the
calendar can now be clipped by the card's own scroll, exactly as SearchableSelect's dropdown is
there today. Being able to pick a date beats not being clipped.

NOTE: diagnosed from the code — the browser extension was not connected, so this was not
reproduced live. `npm run build` clean; backend suites unaffected (20 re-run).

## FIX (for real this time) — every day in every date picker was `disabled` (2026-09-04)

Reproduced in Chrome, which is the only reason it was found. `document.elementFromPoint` over a day
cell returned `disabled: true` — all 42 of them, in every picker on every screen.

CAUSE, one line in `DatePicker.vue`:

    disabled: (props.min && value < props.min) || (props.max && value > props.max)

With no min/max the props default to the empty STRING, so `'' && …` short-circuits to `''` and the
whole expression evaluates to `''` — falsy in the class binding (so the cells looked perfectly
normal) but **Vue sets a native boolean attribute when the bound value is `''`**. Every day button
rendered as `disabled`, silently. `Boolean(...)` around it is the fix.

Two earlier attempts were wrong and are worth recording as such:
- hiding the item form's expiry field behind the Track-expiry toggle was a genuine usability bug
  and is still fixed, but it was not why dates could not be picked;
- the teleport→absolute revert was based on a guess about the outside-click handler. It was NOT the
  cause. It is kept because it is simpler and matches SearchableSelect, but it fixed nothing.

Also added, because reproducing it showed the real remaining problem: the panel now opens UPWARD
when there is no room below (`dropUp`), so a date field near the bottom of a dialog no longer drops
its calendar past the dialog's scroll edge where it looks like nothing happened. Verified in
Chrome: journal filter picks 20 Aug 2026; the item dialog's expiry picks 25 Sept 2026.

LESSON: two fixes shipped on reasoning alone were both wrong. The bug took one `elementFromPoint`
call in a real browser.

## MODIFIER GROUPS — index rebuilt, form dropdown and options editor (2026-09-04, user request)

Index (`ModifierGroups.vue`):
- [x] KPIs **Groups / Active / Options / Attached to nothing**. That last one is the point: a group
      that is neither applied-to-all nor attached to any product shows up NOWHERE at the till, and
      until now the only way to discover that was during service.
- [x] Filters: search, selection type, what it applies to (all / chosen products / nothing yet),
      status. Search matches an OPTION's name as well as the group's — people look for "cheese",
      not for "Add-ons".
- [x] DataTable with a selection pill, option chips carrying their price (switched-off ones struck
      through), an Applies-to badge that goes amber when it is attached to nothing, and a delete
      dialog that states what disappears from the till.
- [x] `ModifierGroupController::index` gained those filters and a meta block; the payload gained
      `modifiers_count`, `active_modifiers_count` and `menu_items_count`. KPIs count every group,
      not the filtered page.

Form (`ModifierGroupForm.vue`):
- [x] The Selection dropdown is the app's own **SearchableSelect**, not a bare `<select>`, and says
      in words what the choice means to a customer.
- [x] The options editor gained a per-option **Active** toggle (the field was in the payload but
      could never be set), a Default toggle that ENFORCES the rule — "choose one" means one default,
      so ticking another unticks the rest, and switching to "choose one" keeps only the first — an
      empty state saying a group with no options is never shown, and a line telling you how many
      options the customer will actually see.

Tests: `tests/Feature/ModifierGroupTest.php` (5 — KPI counts including attached-to-nothing; per-row
option/product counts with inactive options excluded; searching by option name; all four filters;
filters do not move the headline counts). Full suite: **113 passed**; `npm run build` clean.

## MENU ITEMS — index rebuilt, live SKU, header actions (2026-09-04, user request)

Index (`MenuItems.vue`):
- [x] KPIs **Items / Active / Sold out / Unpriced**. "Sold out" counts items that are ACTIVE but
      not available — on the menu, off the till; "Unpriced" counts items with no variants or a
      variant at zero, which is given away at every sale.
- [x] Filters: search (name, SKU or category), category, status and availability — the two flags
      filter separately because they answer different questions.
- [x] DataTable with a photo (or a placeholder), SKU column, price-from, variant count and a status
      cell that shows "Sold out" only when the item is otherwise on sale. Delete dialog explains
      that inactive is the non-destructive option.
- [x] `MenuItemController::index` gained those filters plus a meta block; the list payload gained
      `sku`. KPIs count every item, not the filtered page.

Form (`MenuItemForm.vue`):
- [x] **SKU generates live** from the name (MARGHERITA-PIZZA) and stops as soon as a code is typed
      by hand; the server runs the same rule and only appends `-2` when that exact code is taken.
- [x] Category and Tax are **SearchableSelect** now, not bare `<select>`s. Tax options carry their
      rate as a hint.
- [x] **Save and Cancel moved to the top right** — they were at the bottom of a right-hand column,
      below variants, modifiers and a product list. Same treatment on the modifier form.
- [x] The two visibility flags now say what they MEAN rather than being two bare checkboxes:
      Active = on the menu at all, Available = sellable right now, plus a line naming the
      active-but-unavailable state as the "86'd" one and pointing out that availability is
      meaningless while an item is inactive.

Tests: `tests/Feature/MenuItemCatalogueTest.php` (7 — SKU from the name, no collisions, a typed code
is kept; KPI counts for active/sold-out/unpriced; all four filters including SKU search; filters do
not move the headline counts; a row carries its SKU and both flags).
Full suite: **120 passed**; `npm run build` clean.

NOTE: something on disk reformats these files as they are saved and has twice stripped small bits of
markup (a label hint, a comment). Worth checking whether an IDE format-on-save is fighting the edits.

## MENU ITEMS — variant SKUs, a show page, and duplicate (2026-09-04, user request)

### SKUs on BOTH the item and its variants
- [x] The item keeps its own code (the product's identity); each VARIANT now gets one too, because
      what is actually scanned and rung up is a Large Margherita, not "Margherita Pizza".
- [x] A variant's code derives from the item's with the variant's name on the end —
      `MARGHERITA-PIZZA-LARGE` — generated on the server when left blank, uniquified against every
      other variant, and typed live in the form until somebody overrides it. Renaming the product
      or its code re-derives every variant code that is still following.
      (`menu_item_variants.sku` already existed and was simply never populated.)

### Show page (`catalogue/menu-items/:id`)
- [x] KPIs **Price from / Variants / Worst food cost / Modifier groups**. Worst food cost is the
      number the page exists for — it takes the WORST margin across the variants, since that is the
      one that decides the risk, and colours at 28% and 35%.
- [x] Variants table: code, price, food cost, food cost %, **margin in rupees**, status, and a
      Recipe button per row. Modifier groups table showing each one's pick-rules and whether it is
      required. A details card with the photo, description, category, tax (rate and whether it is
      included), half-and-half and availability.
- [x] Reached by clicking a row or the new View action; the row click no longer jumps straight to
      the edit form.

### Duplicate
- [x] `POST menu-items/{item}/duplicate` copies the item, its variants, **their recipes** and its
      modifier-group attachments, with fresh codes and a "(copy)" name that counts up.
- [x] The copy arrives **INACTIVE** — a half-edited duplicate must never reach the till — and the
      photo is deliberately not copied, since two items pointing at one file means deleting either
      takes the other's picture. Both dialogs say all of this before you confirm.
- [x] Available from the index row actions and the show page; either way it lands you in the copy's
      edit form, which is where the edits were going anyway.

Tests: `tests/Feature/MenuItemCatalogueTest.php` now 12 — added variant codes derived from the
item's, a typed variant code kept, variant codes never colliding, duplicate copying variants and
arriving inactive with fresh codes, and duplicating twice naming them apart.
Full suite: **125 passed**; `npm run build` clean.

NOTE: a `perl -0pi` edit corrupted the top of MenuItemForm.vue mid-session (stray block above
`<script setup>`); caught and repaired before building. Prefer the Edit tool on these files.

## Recipes get their own tab (2026-09-04)

### Index — `resources/js/pages/catalogue/Recipes.vue`, `GET catalogue/recipes`
- [x] The list is every sellable VARIANT and whether it carries a recipe, because that is what a
      recipe belongs to — a Large and a Regular are not made of the same amount of anything.
- [x] KPIs over ALL variants, not the filtered page: sellable variants, with a recipe, no recipe,
      and over 35% (its sub-line carries the average food cost across the costed ones).
- [x] Filters: search across item/variant/SKU/category, category, and state — has a recipe / no
      recipe yet / food cost over 35%.
- [x] Columns: item, **variant (its own column, with the variant SKU under it)**, category, price,
      food cost, food cost %, margin, and an ingredient count badge. Food cost % is coloured at 28%
      and 35%.
- [x] A variant with NO recipe reports `food_cost`, `food_cost_percent` and `margin` as **null**, not
      zero — `RecipeCostService::costForVariant` answers 0 for an absent recipe, which on screen
      would read as a perfect margin.

### The recipe editor is a DIALOG — `resources/js/components/RecipeEditor.vue`
- [x] `RecipeBuilder.vue` and its two routes (`catalogue.recipes.create`,
      `catalogue.variant.recipe`) are **deleted**. A recipe is a handful of rows against one
      variant; it never needed a screen worth leaving the list for.
- [x] One component, two ways in. Opened with a variant, the recipe loads straight away; opened
      without one ("New recipe"), it asks for the menu item first and then offers that item's
      variants — auto-selecting when the item has only one.
- [x] Used from the recipe list (New recipe, and Create/Edit per row) and from the item's show page,
      so a recipe can still be written from where the variant is already on show.
- [x] Save/Cancel sit in the dialog header, not below a long list of ingredients. Column headings
      and labels on every input. A recipe with nothing in it opens with one empty ingredient row.
      The food-cost strip (cost, price, food cost %) stays pinned below the scrolling rows.
- [x] **The unit dropdown offers only the ingredient's own base unit and the units built on it** —
      flour kept in grams is g or kg, never ml or pc. Changing the ingredient drops a now-invalid
      unit and defaults to the ingredient's own.
- [x] The server enforces the same rule: `RecipeController::save` refuses a line whose unit does not
      share the ingredient's base with a 422 on `lines.N.unit_id`, instead of letting
      `UnitConverter` throw a 500 out of the middle of the transaction.

### On the item's page — `MenuItemShow.vue`
- [x] Each variant row now offers **Recipe** (a read-only dialog: ingredients, quantity, waste, line
      cost, the food-cost total, and Sells-at / Margin / Food-cost tiles plus prep notes) and
      **Add recipe / Edit**, which opens the editor dialog in place. Saving reloads the item, since
      its food cost and margin are read off it.
- [x] The per-variant Recipe button is **gone from the edit form** — editing one there meant leaving
      a half-saved form to do it.

Tests: `tests/Feature/RecipeTest.php` (10) — the list covering every variant, saving costing only
that variant, waste carried into the cost, a kg quantity converted into the ingredient's grams, the
cross-dimension unit refused with nothing half-written left behind, the state and search filters,
the over-35% count, a recipe reading back with its lines and notes, and an empty save clearing them.
Full suite: **135 passed**; `npm run build` clean.

### Recipe fixes (2026-09-04, same day)
- [x] **The unit box showed a raw id ("290") instead of `kg`.** Ingredients kept in a DERIVED unit
      (Chicken and Flour are both kept in kg, itself built on the gram) matched nothing:
      `unitOptionsFor` compared each unit's FAMILY against the item's own `base_unit_id`, and a
      derived unit is never its own family — so the option list came back empty and
      `SearchableSelect` fell back to printing the value. Now compared family to family. The server
      always got this right (`Unit::baseId()`), which is why the cost was correct and only the box
      was wrong.
- [x] Menu item show page: the variants table **never rendered its actions column** — `DataTable`
      only draws it when told `actions` — so the per-row recipe buttons were invisible. Fixed, and
      the Variants section gained an **Add recipe** button for the next variant still costing
      nothing.
- [x] The recipe list opens on variants that HAVE a recipe (`state: 'costed'` by default). The KPIs
      still count every variant, and the Recipe filter — "Every variant" / "No recipe yet" — is how
      you go find the uncosted ones.
- [x] The New recipe dialog only offers what does not already have one: it reads
      `recipes?state=missing`, lists those items, then that item's uncosted variants, and says so
      when there is nothing left to write.

Tests: `tests/Feature/RecipeTest.php` now 11 — added an ingredient kept in kg costed from a line
written in grams.

## Kitchen: board, stations, reports (2026-09-04)

### One plate is one job — `KitchenTicketService::routeItems`
- [x] **Fixed:** an item routed to TWO stations fired a ticket at each, so two screens showed the
      same burger and two cooks could both start it. A line now goes to exactly ONE station: mapped
      to one it goes there; mapped to none — or to several — it goes to the **default** station
      (and with no default at all, to the lowest-numbered of them).
- [x] The station screens say so: the routing dialog explains it, and a station's page counts the
      items on its map that are also routed elsewhere and names the other station per row.
- Tests: `tests/Feature/KitchenRoutingTest.php` (5).

### Kitchen display — `Board.vue`
No stat cards: the tickets are the point, and cards would only push them down the screen.
- [x] The state of the pass in ONE line beside the title — open, preparing, and the age of the
      oldest ticket anywhere, coloured by the board's own warn/urgent thresholds.
- [x] Station picker is the house `SearchableSelect` (was a bare `<select>`), each option carrying
      its open count. Narrowed to one station the column takes the full width and the tickets tile
      two- and three-up, which is how a station screen actually runs.
- [x] **Full screen** button (and it follows Escape, reading the browser rather than what we last
      asked for) — a board on the kitchen wall wants the whole screen.
- [x] Column headers carry the station's colour as a band, its waiting/preparing split, and the age
      of its oldest ticket. Ticket cards gained a left stripe by lateness, a bigger order number and
      clock, quantity badges, and full-height Start/Bump targets.
- [x] The no-stations state is a real empty state with a link to set them up.

### Stations — `Stations.vue` + `StationShow.vue`
- [x] KPIs, `FilterBar` (search + status) and `DataTable`, like every other index. The KPIs are the
      ones a manager needs before service: stations, **which one is the default** (danger-toned when
      there is none), items routed, and items routed nowhere — with a banner when there is no
      default AND unrouted items, because those reach no screen at all.
- [x] **The code is generated live from the name** (HOT-KITCHEN), with a wand to take it back after
      a manual edit; the server derives one too when the field is left blank, appending -2 on a
      collision.
- [x] The colour is eight distinguishable swatches (plus a picker), not an invitation to six shades
      of blue. The routing dialog gained category grouping, "chosen only", select/clear-shown, and
      per-row SKUs.
- [x] **Deleting a station that has worked tickets is refused** (422): `kitchen_tickets.station_id`
      cascades, so it would have erased the prep times the reports are built from. The dialog offers
      to deactivate instead.
- [x] New **station page** (`kds/stations/:id`): its identity, KPIs (items routed, open now, tickets
      worked, recent average prep), the items routed here — flagging the ones also routed elsewhere
      — and its last 20 tickets with prep times.
- Tests: `tests/Feature/KitchenStationTest.php` (11).

### Kitchen reports — `KitchenReports.vue`
- [x] Rebuilt on `DataTable` (sortable, paginated, proper empty states) instead of three hand-rolled
      tables; the station filter is a `SearchableSelect`; the date card is presets over a row of
      DatePicker/station/search; the KPI strip is unchanged in meaning — tickets, still open,
      average prep, slowest.

## Pricing: rules, combos, promotion reports (2026-09-07)

### The giveaway was invisible — `list_unit_price`, `orders.price_rule_id`
A price rule does not write a discount: it **lowers `unit_price`** and records itself. So there was
nothing on the line to measure the deal against, and every screen that asked `line_discount` how
much the automatic rules had given away answered zero.
- [x] `order_items.list_unit_price` (nullable, migration `2026_09_08_000000`) snapshots the menu
      price at the sale, next to the price actually charged. `OrderService` writes it on every line.
- [x] `OrderItem::giveaway()` is the one place that arithmetic lives: `(list - charged) × qty` plus
      whatever `line_discount` was written down. Lines sold before the column existed report only
      the discount recorded at the time — the screens say so rather than inventing a number.
- [x] `orders.price_rule_id` (migration `2026_09_08_000100`) — an **order-scope** rule discounts the
      whole bill and never touches a line, so `order_items.price_rule_id` could never point at it
      and its usage read as unused forever. The order now carries the id, not just the rule's name
      in `discount_reason`; older orders are backfilled by matching that name within the tenant.
- [x] **Fixed:** `discountsBySource` summed `line_discount`, so the "Automatic rule" row of the
      by-source report always said 0. It sums `giveaway()` now, and `promotionUptake` reports orders
      and giveaway per rule as well as in its totals.

### Price rules — `PriceRules.vue` + `PriceRuleShow.vue`
- [x] KPIs, `FilterBar` (search / scope / status) and `DataTable`, like every other index. The KPIs
      are what a manager actually asks: how many rules, **how many are firing this minute**, how many
      have ever priced a sale, and what they have given away over their life. Counted over every
      rule, not the filtered page.
- [x] Every picker in create/edit is the house `SearchableSelect` — scope, discount type, limit-to,
      the target category or item, and the add-condition list.
- [x] **"What's live now" answers the real question,** which is "why is my happy hour not showing?"
      It lists EVERY active rule, not only the ones that fire, and marks each condition green or red
      so the one that blocked it is on the screen. Date, time, order type and spend are adjustable,
      so you can ask about 7pm on a Sunday from a Tuesday morning.
- [x] New **rule page** (`pricing/rules/:id`): orders it priced, given away, charged (with the
      giveaway's share of it), last used; the orders themselves; and what it does / when it applies.
      Item rules read their sales off the lines they repriced, order rules off the bills they
      discounted — a rule only ever appears on one side, so the two never double-count.
- [x] Deleting a rule that has priced a sale **retires it** instead: the sold lines point at it and
      the audit trail has to survive. The dialog says which of the two will happen.

### Combos — `Combos.vue` + `ComboShow.vue`
- [x] Same treatment: KPIs, filters, `DataTable`, dropdown components, and a combo page showing what
      the components would cost bought separately, what the fixed price is, and where it has sold.

### Promotion reports — `PricingReports.vue`
- [x] Preset ranges over DatePickers, four KPIs (uptake, given away, promo margin, total discount),
      and two `DataTable`s: by rule — a row opens that rule's page — and by source, which carries the
      **order-level manual discount as its own row** rather than quietly dropping it from the total.

Tests: `tests/Feature/PriceRuleTest.php` (11) — the KPI counts and what is firing, the filters, the
giveaway arithmetic for both an item rule and an order rule, the rule page's order list, the
preview naming the condition that failed, retire-vs-delete both ways, and both reports.

### `phpunit.xml` — the test run was migrating the dev database
- [x] **Fixed:** `<env name="DB_DATABASE">` was being ignored because the variable is already set on
      the machine. PHPUnit leaves a set variable alone without `force="true"`, and even then only
      writes `$_ENV`/`putenv` — while a machine-level variable also sits in `$_SERVER`, which
      Laravel's `env()` reads first. It takes both `force="true"` and a mirrored `<server>` entry;
      with neither, `RefreshDatabase` wiped whatever was being worked on.

---

## Customers become ACCOUNTS: credit limits, a statement, receipts (2026-09-07, user request)

The ask: *"see in inventory pos see his customer flow like create a customer credit limit opening
balance and its ui like that … see reference as a supplier ui, it payment flow and accounting entry
… ui like supplier, kpis, filters, tables, and also create a show page of customer like supplier"*.

So: the **concepts** come from `inventory-pos` (credit limit, opening balance, a running balance),
and the **shape** comes from this app's own supplier module. A customer subledger is the supplier
subledger with the arrows reversed, and one pattern is easier to trust than two.

### The direction, because it is the thing that goes wrong
`customer_transactions` follows the accounts-RECEIVABLE convention, the mirror of
`supplier_transactions`:

- **DEBIT** → the debt goes **up** (a meal put on the tab, an opening balance they owed)
- **CREDIT** → the debt goes **down** (a receipt, a refund, a write-off)

`balance_after` is stored per row, so a statement printed next month still shows the balance as it
stood at each event. A **negative balance is not a negative debt** — it is the customer's own money
sitting with the restaurant, held as a **Customer Advances (2180)** liability and eaten by their next
meal.

### Schema — `2026_09_09_000000_create_customer_ledger_tables.php`
- [x] `customers` gains `code` (CUS-00001), `customer_group`, `tax_number`, `payment_terms_days`,
      `credit_limit`, `opening_balance` + `_date` + `_posted_at`, and `current_balance`.
- [x] **`credit_limit` has three states, not two.** `NULL` = unlimited (the owner's own account),
      `0` = cash only — which is where every walk-in phone number starts, so putting a bill on an
      unremarkable number is refused rather than silently allowed — and a positive figure is a real
      ceiling. The form says all three out loud instead of leaving it to a bare number box.
- [x] `customer_payments` (the receipt document) and `customer_transactions` (the subledger).
      `source_id` is a **string**: the sources are not keyed alike, a receipt has an auto-increment
      id and an order has a UUID.
- [x] Backfills the **`account` / "On account" tender** for every existing tenant. Provisioning
      seeds it going forward; without the backfill an established restaurant would have the whole
      ledger and no way at the till to put anything into it.
- [x] **The migration round-trips.** MySQL refuses to drop the composite `(tenant_id, phone)` index
      while the `tenant_id` foreign key is leaning on it, so `down()` puts a plain `tenant_id` index
      back *first*, and `up()` drops that stand-in when it finds one. Without this the rollback died
      half-unwound and had to be repaired by hand.

### The flow
- [x] **At the till:** `PaymentDialog` needed no change — it renders the tenders the API gives it, so
      "On account" simply appears. `CheckoutService` checks the credit limit **before** the sale is
      written (a paid bill cannot be un-paid because the tab was full) and moves the tab **after** it
      commits (a rolled-back checkout cannot leave a customer owing for a meal nobody served).
- [x] **Split bills tab only the credit half.** The tax rides along proportionally, same as every
      other tender.
- [x] **Opening balance posts once**, guarded by `opening_balance_posted_at`, and is then not
      editable — the journal entry behind it is already written. A correction is a receipt or an
      adjustment. The form explains that rather than greying a box.
- [x] **A receipt clears the debt first**; anything past it is held as a deposit and the statement
      row says so in words, because otherwise the only clue is a balance below zero, which reads like
      a bug.
- [x] **Reversing a receipt** keeps the receipt as history and puts the debt back with a fresh line —
      for a bounced cheque, or one keyed against the wrong customer.

### Accounting entries
| Event | Debit | Credit |
|---|---|---|
| Bill on account | Accounts Receivable 1130 | Sales 4100 (+ Output Tax 2130) |
| Receipt, against a debt | Cash 1110 / Bank 1120 | Accounts Receivable 1130 |
| Receipt, past the debt | Cash / Bank | Customer Advances 2180 (the excess) |
| Opening balance owed | Accounts Receivable 1130 | Opening Balance Equity |
| Opening balance paid ahead | Opening Balance Equity | Customer Advances 2180 |

A write-off moves the subledger but posts **nothing** — which account the other side belongs on (bad
debt, discount given, goodwill) is a decision the books have not been asked to make yet.

### ⚠️ Pre-existing gap this work exposed
**Cash sales are still not posted to the journal at all.** The credit-sale posting added here is the
first-ever sales posting in the app, so the P&L reads zero revenue for every bill settled in cash.
The reconciliation test asserts only that the *credit* half of a split bill lands in AR — it passes,
and it is not evidence the cash half went anywhere. This wants fixing on its own.

### UI — the supplier shape, three files
- [x] `Customers.vue` rebuilt from a hand-rolled `<table>` + search box into `KpiGrid` + `FilterBar`
      + `DataTable`, with the detail modal replaced by a real page. **The KPI row describes the whole
      book while the table is filtered**, so narrowing to "over limit" never shrinks the receivable
      figure with it. Filters: search / status / balance (owing, settled, in credit, over limit) /
      group / sort.
- [x] `CustomerForm.vue` — tabs Contact / Terms & credit / Notes. The credit question is asked as
      *"can they run a tab?"* with the amount box appearing only for "up to a limit", because that is
      the question, and `0` vs `NULL` is only the answer's storage.
- [x] `CustomerShow.vue` — the statement is the centre of the page: a from/to/event `FilterBar`,
      charged in amber, paid in emerald, running balance bold, and a footer that closes the window.
      Tabs: Details (contact / credit terms / **ageing** / reference / notes) · Orders · Receipts
      (with reverse) · Transactions · Addresses · Points. The addresses and points ledger moved here
      out of the old index modal rather than being dropped.
- [x] Permissions split so a **cashier can see a tab but not receive against it**:
      `customers.index.view_ledger`, `.record_payment`, `.adjust_balance`. The cashier preset gets
      `view_ledger` only — a bill can go on a tab at the till, so they have to be able to see what
      the tab already carries.

Tests: `tests/Feature/CustomerLedgerTest.php` (33) — the seeded accounts and tender, sequential
codes, every way a tab can be refused (walk-in, no customer named, over limit, closed account) with
nothing written when it is, unlimited limits, the charge, the split bill, opening balance both
directions and its post-once guard, receipts including cheque and overpayment, a deposit being eaten
by the next meal, reversal, the statement window and its opening figure, `rebuild()` repairing a
stale cache, ageing from the day the charge fell due, and the API surface end to end. The suite's
invariant is **`assertLedgerReconciles()`**: the journal balances, and AR + Customer Advances match
the subledger to the paisa — a customer statement and a balance sheet telling different stories is
the failure that matters here.

---

## CASH SALES REACH THE BOOKS + THE TILL CUSTOMER PICKER SIMPLIFIED (2026-09-07, continuation)

Picked up where the customer-ledger session stopped. That session's own note flagged a gap the
work had exposed: **cash sales were not posted to the journal at all** — the credit-sale posting
was the first-ever sales posting, so the P&L read zero revenue for every bill settled in money.

### The gap is closed — every completed bill now reaches the books exactly once
- [x] `LedgerService::postSale()` — the paid half of a sale: **Dr Cash / Bank** (grouped by the
      tender's account: cash → drawer, card/wallet/online → bank, summed per account when two
      tenders land in the same one) **Cr Sales (net of tax) + Cr Output Tax**. Called from
      `CheckoutService::pay()` after the sale commits.
- [x] `CheckoutService::splitTenders()` sorts each tender into the promise (the `account` tender)
      and the money, each carrying its proportional tax share, so a split bill books the till and
      the tab as the two separate things they are: the credit half → Dr AR via
      `postCustomerCreditSale`, the paid half → Dr Cash/Bank via `postSale`. Whole bill booked
      once, never twice, and never missed.
- [x] **Ingredients eaten by a sale now leave Inventory as Cost of Sales.** `StockMovement`'s
      account map gained `TYPE_SALE => 5100`, so when the queued `DeductStockForOrder` listener
      writes the `sale` movement it posts **Dr COGS 5100 / Cr Inventory 1140**. Previously the
      food left the shelf but stayed on the balance sheet, so every plate sold looked like pure
      profit.

### ⚠️ phpunit env vars were being silently ignored (the deduction NEVER ran in tests)
The machine sets `QUEUE_CONNECTION=database` (and `BROADCAST_CONNECTION=reverb`) as real env
vars. PHPUnit's `<env>` entries are a no-op against a var that is already set, so
`QUEUE_CONNECTION=sync` in phpunit.xml was ignored and every queued listener — including the
stock deduction — was pushed to the jobs table inside the test's transaction and rolled back
with it. Only `DB_DATABASE` had been fixed for this before. Now `QUEUE_CONNECTION` (sync) and
`BROADCAST_CONNECTION` (null) carry `force="true"` + a `<server>` mirror, exactly like
`DB_DATABASE`. DeductStockForOrder runs in tests; queued kitchen broadcasts run inline against
the null broadcaster rather than the machine's reverb.

Tests: the suite's stale comments are gone — the split-bill test now asserts the cash half
lands in the drawer (ACC_CASH 100_00) and the whole bill on Sales (200_00) with only the credit
half on AR; the fully-cash test asserts Dr Cash = Cr Sales = the bill with nothing on AR; and a
new test locks the COGS half: a cash sale of a Rs 100 plate whose recipe eats 200 g of Rs 500/kg
chicken posts Dr COGS 10_000 / Cr Inventory 10_000 (stock 1 kg → 0.8 kg). CustomerLedgerTest is
now 37 tests / 232 assertions, all green; StockMovement/StockBatch/InventoryItem/JournalEntry/
OpeningBalance/ExpenseCredit suites (62) and the kitchen suites still pass after the env change.

### ⚠️ Dev queue had 14 stuck DeductStockForOrder jobs — no worker is running
The dev DB's jobs table held 22 unprocessed jobs, 14 of them `DeductStockForOrder`: past sales
had been completed and invoiced but their stock was never deducted because no `queue:work`
worker is running. Processed all 14 inline (idempotency made the duplicate per-order jobs
no-ops); the 8 remaining jobs are stale `KitchenTicketCreated` broadcasts. **A queue worker
(`php artisan queue:work`) must be running for future sales to deduct stock** — same requirement
as KOT broadcasts and receipt printing. If the machine cannot run a worker, the sale deduction
should move inline rather than stay queued.

### Till customer picker — the cashier's shape
User feedback on `CustomerDialog.vue`: when a customer was picked it showed recent orders,
points and repeat/order-count stats, and the popup only closed after a separate "Attach to
order" click — which is why a bill could not go on account: picking a customer never actually
attached them, so the till refused the credit tender. Now:
- [x] **Pick = attach.** Choosing a customer (or a phone number with one hit) attaches them to
      the bill and closes the popup in the same moment. Recent orders, the points/loyalty block
      and the order-count/repeat badges are gone.
- [x] The dialog shows only **name · phone · code** and the two numbers that matter for a tab:
      **balance** (owes / in credit / nothing) and **credit limit** (limit / unlimited / no
      limit set) — on the result rows and in a summary card.
- [x] Delivery orders keep an address step (a run needs somewhere to go): pick the saved address
      or type a first one right in the popup, then Attach.
- [x] The till header now keeps the attached customer's balance and credit limit visible after
      the popup closes, so the cashier can see at a glance the account they are charging.

### Till payment rebuilt on the inventory-pos model (same day, continuation)
User: *"remove the on account dropdown value, add a switcher — the remaining amount goes to
customer credit; see my inventory-pos as reference."* So `PaymentDialog.vue` was rebuilt like
inventory-pos's POS payment dialog:
- [x] **No "On account" row in the method dropdown.** A payment is money taken now: a **Cash**
      row (tendered → change) plus optional **card/wallet/cheque/bank** rows with references.
- [x] **A Credit switch** appears when a customer is attached: flip it and whatever is still
      remaining after the money rows goes on that customer's account (the account tender is
      sent internally — the cashier never picks it from a list). One customer + switch = the
      whole bill on account.
- [x] The dialog can call up the customer picker itself ("Add a customer…" button emits
      `pick-customer` → Register opens the CustomerDialog), so a cashier mid-payment does not
      have to back out to attach someone.
- [x] Status pill mirrors the reference: Remaining / On account / Change / Fully paid. E-method
      overage is clamped with a note (no change on e-payments); cash overage returns change.
      `npm run build` clean.
- [x] Sale stock-movements are now identifiable on the movements ledger: the deduction writes
      the reason as **"Order #X"** (it used to be blank, so a sale row read as an anonymous
      line and the screen's search box could not find it by order number).

Accounting audit (same pass): ran the flows the user asked to be sure of — purchases (GRN →
Dr Inventory / Dr Input Tax / Cr AP via `postGoodsReceipt`), purchase returns (mirror),
wastage/damage/staff-meal/adjustment/opening movements (Dr expense account / Cr Inventory),
stock counts, and sale deductions (now Dr COGS 5100 / Cr Inventory). Dev DB ledger confirms
Inventory debited 2,480,000 by receipts and credited 108,486 by sale COGS with every sale
movement carrying a journal reference. Suites green: SupplierLedger/PurchaseReturn/Recipe (31),
StockMovement/StockBatch/InventoryItem/JournalEntry/OpeningBalance/ExpenseCredit (62),
CustomerLedger (37), Kitchen (16).

### ONE ORDER = ONE JOURNAL ENTRY + DEAL STOCK CHECK (same day, continuation)
User: "when I give credit or not … inventory sale and credit sale are posted separate against
one order — I want one order entry in one entry. Fix it."
- [x] **`LedgerService::postOrder()`** replaces `postSale()` + `postCustomerCreditSale()`: a
      completed order is now ONE balanced journal entry carrying the whole bill — **Dr Cash /
      Bank** (money tenders summed per account), **Dr Accounts Receivable** (the part on a tab,
      net of any held deposit the tab ate into — `splitAgainstAdvanceHeld` unchanged), **Dr Cost
      of Sales** (what the meal took off the shelf) against **Cr Sales** (net of tax), **Cr
      Output Tax** and **Cr Inventory**. Verified live: an order paid Rs 300 cash + Rs 300 on
      account with Rs 154.98 of food cost produced a single reference with the five rows.
- [x] Sale stock-movements no longer post per-ingredient entries: `DeductStockForOrder` records
      them with `post_to_ledger => false` (the `TYPE_SALE` entry was removed from
      `StockMovement::ACCOUNT_CODES` so nothing can quietly re-enable it), and checkout stamps
      the order's one reference onto every movement and onto the customer's statement row after
      `postOrder()`. `CustomerAccountService::chargeOrder()` now takes that reference instead of
      writing its own journal entry.
- [x] **Deal stock checked end-to-end**: a 2-person combo (slot quantity 2) sold twice becomes
      order lines of qty 4 each, and the deduction follows the line quantity exactly — 4
      burgers × 0.2 kg = −0.8 kg (on-hand 5 → 4.2). Receipt/KOT line reads the same qty 4.
      The till sends deal `quantity`, server multiplies by the slot's quantity per component.
- Tests: CustomerLedgerTest 37 (incl. the COGS-within-the-one-entry assertions), plus
  JournalEntry/StockMovement/InventoryItem/StockBatch 45 — all green after the merge.

### User decisions (same day) — till credit is gate-free; sale deduction runs inline
- [x] **Attach = credit allowed.** `CheckoutService::assertCanChargeToAccount()` now refuses a
      tab only when the bill has no customer or the account is closed. The `credit_limit` field
      stays on the customer's record (shown at the till, flagged over-limit on the Customers
      page, and still respected by the opening-balance entry rules) but is NOT a gate on the
      till — a walk-in phone number created with `0` can be charged on account the moment it is
      picked. `PaymentDialog`'s blocker and the till/dialog wording were updated to match; the
      ledger tests now assert a no-limit customer and an over-limit bill both charge cleanly
      while a closed account and a customer-less bill are still refused.
- [x] **Deduction runs inline at payment.** `DeductStockForOrder` no longer implements
      ShouldQueue: the sale deducts its ingredient stock inside `CheckoutService::pay()` (after
      the sale transaction commits), so a missing `queue:work` worker can never again leave a
      paid sale's stock on the shelf. Failures are caught and logged — a paid sale is never
      reported as failed — and because `orders.stock_deducted_at` is only stamped on success,
      a failed deduction can be re-run for the order. The phpunit env fix above stays: the
      kitchen's queued broadcasts and printer jobs still need a worker + Reverb running.
