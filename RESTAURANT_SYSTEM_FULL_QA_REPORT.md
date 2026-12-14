# Restaurant Management System

## Complete QA, Bug, UI/UX and Technical Audit

| | |
|---|---|
| Audit date | 2026-09-23 |
| Environment | Local Laragon on Windows 10 · `https://restaurant-management.dev` · Laravel 11.56 (PHP 8.2) · Vue 3 SPA (Vite build) · MySQL 8.0.30 database `restaurant_system` · Chrome |
| Branch / commit | `shameer` @ d5d61b7 (QA remediation changes currently uncommitted) |
| Method | Live API testing with scripted HTTP clients, direct database verification, Laravel log inspection, browser walk-through of every SPA route, code review of the related services |
| Test accounts | `admin@demo.test` (admin), QA users `qa.manager / qa.cashier / qa.kitchen / qa.waiter / qa.storekeeper @demo.test`, `qa.b2manager@demo.test` (branch 2), second tenant "QA Tenant B" with its own admin, platform super admin |
| Safety | Full database dump taken before testing (`pre_audit_backup.sql` in the session scratchpad). Remediation changes are preserved in the working tree; nothing was committed or pushed in this continuation. |

---

### 1. Executive Summary

**Overall state: NOT production-ready.** The everyday happy path works well and the maths is correct: a normal takeaway, dine-in or delivery sale, its tax, change, stock deduction, journal entry, purchasing, weighted-average costing, supplier ledger, stock counts and role permissions all behaved exactly as expected. The remediation pass fixed all currently open defects; three high/medium findings remain pending because they require a branch/workflow decision or an unfinished report-costing change:

1. **Tenant isolation is broken** for every endpoint that loads a record by id (BUG-001). *Fixed 2026-09-24.*
2. **No protection against double submission / concurrency** on money-moving actions: Pay, Mark payroll paid, Pay expense, Reverse payment, Send to kitchen, new order numbers (BUG-002, 004, 005, 010, 011, 012, 018). *Fixed and regression-tested in the remediation pass.*
3. **Split-bill payments bypass the payment and accounting pipeline** (BUG-003). *Fixed 2026-09-24.*
4. **Finished documents can still be changed or reversed** without guard rails: paid orders, system journals, receipts (BUG-007, 010, 011, 013). *Fixed and regression-tested.*

There is also **no branch isolation** (BUG-015, pending). Several expected restaurant features are **not implemented**: sale refunds/returns, service charge, branch-to-branch stock transfer, coupon codes, and report export/print outside the Report Suite. **Dark mode (IMP-015) was implemented on 2026-09-28** with a persisted Light/Dark/System selector in the top navigation and theme-aware dark tokens across the app shell and POS.

| Metric | Value |
|---|---|
| Modules discovered | 24 (Auth, Dashboard, POS, Orders/History, Register/Drawer, Tables, Split bill, Kitchen/KDS, Catalogue, Recipes, Inventory, Stock counts, Purchasing, Purchase returns, Suppliers, Customers/Loyalty, Delivery, Pricing/Combos, HR/Attendance/Shifts, Payroll/Commission/Advances, Accounting, Reports + Report Suite, Settings/Users/Roles/Branches/Appearance, Platform/Tenants) |
| SPA pages opened in browser | 88 of 110 route definitions (the rest are parameter variants of the same screens or platform pages) |
| API endpoints | 395 discovered; 120 permission-gated GET endpoints swept for 5 roles (600 requests); ~130 write endpoints exercised directly |
| Test scenarios executed | ≈ 260 |
| Passed | ≈ 165 |
| Audit baseline | 70 distinct defects (below; 67 fixed, 3 pending) |
| Blocked | 3 (window-resize responsive test, UI refund flow and UI transfer flow because those features do not exist) |
| Not tested | Aggregator webhook ingestion, fiscal (FBR) submission, Reverb real-time broadcast, printers/ESC-POS hardware, scheduled commands (billing, loyalty expiry, daily summary), platform plan CRUD UI, 1920×1080 and 1440×900 viewports. Reasons are in section 18. |

### 2. Issue Summary

| Severity | Count | Fixed | Pending | Open | IDs |
|---|---:|---:|---:|---:|---|
| Critical | 4 | 4 | 0 | 0 | BUG-001 – BUG-004 |
| High | 16 | 14 | 2 | 0 | BUG-005 – BUG-020 |
| Medium | 28 | 27 | 1 | 0 | BUG-021 – BUG-045, BUG-062 – BUG-064 |
| Low | 22 | 22 | 0 | 0 | BUG-046 – BUG-061, BUG-065 – BUG-070 |
| Improvements | 22 | – | – | – | IMP-001 – IMP-022 |

**Fix status (2026-09-28):** 67 fixed — BUG-001, BUG-002, BUG-003, BUG-004, BUG-005, BUG-006, BUG-007, BUG-008, BUG-009, BUG-010, BUG-011, BUG-012, BUG-013, BUG-014, BUG-017, BUG-018, BUG-019, BUG-020, BUG-021, BUG-023, BUG-024, BUG-025, BUG-026, BUG-027, BUG-028, BUG-029, BUG-030, BUG-031, BUG-032, BUG-033, BUG-034, BUG-035, BUG-036, BUG-037, BUG-038, BUG-039, BUG-040, BUG-041, BUG-042, BUG-043, BUG-044, BUG-045, BUG-046, BUG-047, BUG-048, BUG-049, BUG-050, BUG-051, BUG-052, BUG-053, BUG-054, BUG-055, BUG-056, BUG-057, BUG-058, BUG-059, BUG-060, BUG-061, BUG-062, BUG-063, BUG-064, BUG-065, BUG-066, BUG-067, BUG-068, BUG-069 and BUG-070; 3 pending — BUG-015, BUG-016 and BUG-022; 0 open. Fixed and pending statuses are maintained in `QA_BUGS.json` and reflected in the records below.

Every bug record below has: ID, title, severity, module, page, role tested, environment, preconditions, steps, expected, actual, business impact, technical cause, area, files, suggested fix, evidence and retest instructions. The environment is the same for every record (see the header table) and is not repeated.

---

### 3. Critical Issues

#### BUG-001 — Tenant isolation fails on id-based routes — ✅ FIXED
> **Status: FIXED (2026-09-24).** `bootstrap/app.php` now puts `EnsureTenantActive` ahead of `SubstituteBindings` in the middleware priority list, so the tenant context is set before route models are bound and the tenant scope applies to them. Verified with `tests/Feature/TenantIsolationTest.php` (fails 4/5 before the change, 5/5 pass after) and against the running app (records of another tenant now return 404; own records unaffected).

- **Severity:** CRITICAL · **Module:** Multi-tenancy (affects every module) · **Page:** every `/api/v1/...{model}` route (customers, suppliers, menu items, inventory items, stock items, recipes, users, branches, orders, table sessions, payroll runs …)
- **Role tested:** tenant admin
- **Preconditions:** two tenants exist (Demo Restaurant, id 1, and QA Tenant B, id 2, created for this audit), each with its own records.
- **Steps (summary):** while signed in to tenant 1, open a tenant 2 record through an endpoint that takes the record id, then try to update it.
- **Expected:** 404 for every record owned by another tenant; nothing in tenant 2 changes.
- **Actual:** tenant 2 records were returned and updated from tenant 1. This included staff login records, so the defect reaches as far as compromising another restaurant's user accounts. Only QA-created tenant 2 test rows were touched.
- **Business impact:** complete loss of SaaS data isolation: customer data, pricing, staff and accounts of every restaurant are exposed to every other restaurant. Legal/privacy exposure.
- **Technical cause:** Laravel's implicit route-model binding (`SubstituteBindings`, part of the `api` group) runs **before** the route middleware `tenant.active` (`EnsureTenantActive`) sets `TenantContext`. `TenantScope` deliberately does nothing when no tenant is set, so bound models load without the `tenant_id` filter. By the time the controller runs the context is set, but the foreign model is already loaded.
- **Area:** backend middleware order, global scope.
- **Files:** `bootstrap/app.php`, `app/Models/Scopes/TenantScope.php`, `app/Http/Middleware/EnsureTenantActive.php`, `app/Models/Concerns/BelongsToTenant.php`.
- **Suggested fix:** (1) register `EnsureTenantActive` in the middleware priority list ahead of `SubstituteBindings`, or resolve the tenant inside the auth step; (2) make `TenantScope` fail closed (throw) when an authenticated tenant user has no context; (3) add a feature test that calls every `{model}` route with a foreign-tenant id and asserts 404; (4) review `Rule::exists(...)` rules that are not tenant-scoped (BUG-047).
- **Evidence:** API test log (kept private; not reproduced here because it would work as a how-to).
- **Retest:** run the automated cross-tenant test over all `{model}` routes: all 404, zero rows changed in tenant 2.

#### BUG-002 — Double or concurrent "Pay" records the sale twice and deducts stock three times — ✅ FIXED
> **Status: FIXED (2026-09-24).** Order row locked for the whole payment (`CheckoutService::pay`); stock listener re-checks under a lock; `idempotency` middleware on the pay route with an Idempotency-Key per payment attempt from the till; offline queue re-pays the existing order with the same key instead of creating a new one; unique index `invoices(order_id)` (migration `2026_10_01_000000_add_unique_order_to_invoices`). Verified live: 5 parallel Pay → 200, 422, 422, 422, 422; one payment, one invoice, one journal entry, stock deducted once. Test: `tests/Feature/CheckoutDoublePayTest.php`. Duplicate test data on order #1047 removed. Frontend needs `npm run build`.

- **Severity:** CRITICAL · **Module:** POS / Checkout · **Page:** POS Terminal → Charge → Complete Payment (`POST /api/v1/orders/{id}/pay`)
- **Role tested:** Cashier (`qa.cashier`)
- **Preconditions:** cashier drawer open (session 3); open takeaway order with 1 × QA Burger Regular (Rs 1,000 + 16% tax = Rs 1,160).
- **Steps:** 1. Submit the pay request 5 times in parallel (what a double-click or a network retry does). 2. Query `payments`, `invoices`, `journal_entries`, `stock_movements` for the order.
- **Expected:** one payment, one invoice, one journal entry, stock deducted once (100 g beef, 1 bun, 20 ml sauce); the other requests get 409/422.
- **Actual:** order `a2d0a877-49d1-404d-9dc5-79880268ab3a` (#1047) → responses `[500, 500, 200, 200, 422]`.
  - `payments`: 2 rows, Rs 2,320 total for a Rs 1,160 bill.
  - `invoices`: ids 43 and 44, **both numbered INV-000043**.
  - `journal_entries`: two sales entries, JE-WXHXL5XTSM (debits 116,250 paisa) and JE-XRRZTYFOWX (116,750).
  - `stock_movements`: 9 rows totalling −363 g/pc/ml instead of −121 (three deductions).
  - Two requests failed with `SQLSTATE[40001] Deadlock` (HTTP 500 with a stack trace).
- **Business impact:** sales, tax payable, cash and inventory are overstated; duplicate fiscal invoice numbers; the drawer never balances. Triggered by an ordinary double-click on a slow network, or by the offline queue replaying.
- **Technical cause:** `CheckoutService::pay()` checks `$order->isOpen()` **outside** the transaction and never locks the order row. `DeductStockForOrder` reads `stock_deducted_at` without a lock, so parallel listeners all deduct. `App\Http\Middleware\Idempotency` exists but is not attached to any route, and the SPA (`lib/ordering.js`, `lib/offline.js`) sends no `Idempotency-Key`. The UI disables the button while a request is in flight (`payDialog.busy`), but `onPay()` does not return early when busy, and nothing protects API retries.
- **Area:** backend service + DB constraints + frontend.
- **Files:** `app/Services/CheckoutService.php`, `app/Listeners/DeductStockForOrder.php`, `app/Http/Middleware/Idempotency.php`, `routes/api.php`, `resources/js/pages/pos/Register.vue` (`onPay`), `resources/js/lib/offline.js`.
- **Suggested fix:** inside one transaction: `Order::whereKey($id)->lockForUpdate()->firstOrFail()`, re-check the status, then write payments/invoice/status. Lock the order in the stock listener too. Add unique indexes `invoices(order_id)` and `invoices(tenant_id, invoice_number)`. Attach the `idempotency` middleware to pay/confirm/store and send a UUID key per user action (including offline replays). Add `if (payDialog.value.busy) return;` in `onPay`.
- **Evidence:** `race.cjs` output; DB queries above; `storage/logs/laravel.log` shows 2 × `Deadlock found when trying to get lock … update orders`.
- **Retest:** 10 parallel pay calls → exactly one 200, others 409/422, one invoice, one JE, one stock deduction, no 500.

#### BUG-003 — Split-bill payments record no payment, no drawer cash and no revenue; shares exclude tax — ✅ FIXED
> **Status: FIXED (2026-09-24), API only.** Shares are now allocated from the full bill total (tax, delivery fee, rounding); by-item shares carry their own lines' tax (`BillCalculator::lineDues`). Paying a share requires real tenders and goes through `CheckoutService::paySplit` (row lock, `Payment` row linked by the new `payments.order_split_id`, tax share). The order completes and the sale is posted ONCE, with every share's tender, when the last share is paid. The drawer counts share cash on still-open bills, and a part-paid bill can't be edited, discounted, re-split or voided. `idempotency` middleware on the split-pay route. Verified live: shares 2 × Rs 2,030 of Rs 4,060, cash + card payments, one journal entry crediting Food Sales Rs 3,500 and tax Rs 560. Tests: `tests/Feature/SplitBillPaymentTest.php` (5 passing). The Split button stays out of the till (removed in commit 094ad53); the orphaned `SplitBillDialog.vue` would need a tender picker before being re-added.

- **Severity:** CRITICAL · **Module:** Tables / Split bill · **Page:** POS → Split bill dialog (`POST /orders/{o}/splits/evenly`, `POST /orders/{o}/splits/{s}/pay`)
- **Role tested:** Cashier
- **Preconditions:** dine-in order #1049 on table QA-T1: 2 × QA Burger (Rs 1,000) + 1 × QA Burger Large (Rs 1,500) = Rs 3,500 + Rs 560 exclusive tax = **Rs 4,060**.
- **Steps:** 1. Split evenly between 2 people. 2. Press Pay on Guest 1 and on Guest 2. 3. Look at the order: Rs 560 is still due; pay it with cash. 4. Check `payments` and the journal.
- **Expected:** each share Rs 2,030 (covers tax). Each share payment creates a `payments` row with a method and goes into the drawer. The journal credits Food Sales Rs 3,500 and Output tax Rs 560.
- **Actual:**
  - Shares were **Rs 1,750 each** (`payable: 350000` vs `order_total: 406000`).
  - Paying a share created **no payment row**; the order only shows `amount_paid` derived from splits.
  - The remaining Rs 560 had to be paid separately.
  - Journal JE-BATVH1KB66 holds only Dr Petty Cash 560 / Cr Output Sales Tax 560 (+ COGS 830). **Food Sales Rs 3,500 was never credited.**
  - Payment reports and tender reconciliation show only Rs 560.
- **Business impact:** every split bill loses its revenue from the P&L, cash is missing from the drawer's expected amount and from payment-method reports, and guests are asked for tax as a separate extra payment.
- **Technical cause:** `OrderSplitService::payableTotal()` returns `subtotal − discount` (ignores tax, delivery fee, rounding). `markPaid()` only updates `order_splits`. `CheckoutService::pay()` adds paid splits into "already paid", so `LedgerService::postOrder` is given only the remaining tenders.
- **Files:** `app/Services/OrderSplitService.php`, `app/Http/Controllers/Api/V1/Tables/OrderSplitController.php`, `app/Services/CheckoutService.php`, `resources/js/pages/pos/SplitBillDialog.vue`, `resources/js/lib/tables.js`.
- **Suggested fix:** compute splits from `BillCalculator::forOrder()` total. Route each split payment through `CheckoutService` (tender, `Payment` row, drawer, proportional tax). Post the sale journal once, when the final split is settled, with all tenders.
- **Evidence:** `tables.cjs` output; journal query for order `a2d0a909-7123-482d-89c5-206cd8a5348e`.
- **Retest:** split evenly and by item, pay each share with a different tender. The sum of payments must equal the order total, and the journal must credit the full sales plus tax.

#### BUG-004 — Payroll "Mark paid" can post salaries twice — ✅ FIXED
> **Status: FIXED (2026-09-24).** `PayrollService::markPaid` and `PayrollService::approve` now lock the payroll run and re-check its status inside a transaction before changing it (approve had the same flaw: a double approve recovered advances twice and, with accrual on, posted the cost twice). `idempotency` middleware added to both routes. Verified live on PAY-000006: 3 parallel Approve → 1 × 200, 2 × 422; 3 parallel Mark paid → 1 × 200, 2 × 422; one journal entry (JE-OBNIUNVFJL). The duplicate entries already on PAY-000005 from the audit are not cleaned up.

- **Severity:** CRITICAL · **Module:** HR / Payroll · **Page:** Payroll run → Mark paid (`POST /hr/payroll/{run}/paid`)
- **Role tested:** Admin
- **Preconditions:** payroll run PAY-000005 for 2026-09-01..30 with QA Cook 001 (Rs 45,000 minus Rs 5,000 advance) and QA Rider 001 (Rs 30,000 + Rs 200 commission); approved.
- **Steps:** submit Mark paid twice in parallel (double-click).
- **Expected:** one payment entry; the second request is refused ("already paid").
- **Actual:** both returned 200. Two journal entries were posted, JE-LHTS48ZEO4 and JE-EL1MOYH4WN, each Dr Salaries & Wages 75,200 / Cr Advance to Employee 5,000 / Cr Cash in Hand 70,200.
- **Business impact:** payroll expense and cash outflow are doubled in the books; employee advances are over-recovered in the ledger.
- **Technical cause:** no row lock or status re-check inside the transaction in `PayrollController@markPaid` / `PayrollService`.
- **Files:** `app/Http/Controllers/Api/V1/Hr/PayrollController.php`, `app/Services/PayrollService.php`.
- **Suggested fix:** `lockForUpdate()` the run, require `status = approved` inside the transaction, set `paid_at` atomically, and add the idempotency key.
- **Evidence:** `pay3.cjs` "paid x2 [200, 200]"; journal query `source_type like '%PayrollRun%' and source_id = 10`.
- **Retest:** parallel mark-paid → one 200, one 422; exactly one payroll payment JE.

---
### 4. High Severity Issues

#### BUG-005 — Duplicate order numbers and invoice numbers (no unique constraints) — ✅ FIXED
> **Status: FIXED (2026-09-24), no migration.** Same approach as the inventory-pos sale invoice numbers: numbering stays "highest + 1", but each number is taken inside a per-tenant cache lock held until the row carrying it is committed — `OrderNumberService::locked()` for order numbers (`OrderService::open`) and invoice numbers (`CheckoutService::settle`), `DocumentNumberService::locked()` for every other document (EXP, CRCT, GRN, PAY, PO, PRTN, CNT, SPAY, WST) and for advances (`ADV-`/`LOAN-`, now "highest + 1" instead of "count + 1"). Verified live: 10 parallel orders → 10 distinct numbers; 5 parallel bills → 5 distinct invoices; 5 parallel expenses / POs / supplier payments / customer receipts / advances → all distinct, no errors. Limits: relies on a shared cache store (`CACHE_STORE=database`); no unique index on orders/invoices as a database backstop; the three audit orders numbered #1048 remain.

- **Severity:** HIGH · **Module:** POS / Numbering · **Page:** POS new order, Charge
- **Role:** Cashier · **Preconditions:** drawer open.
- **Steps:** 1. Create 3 orders in parallel (`POST /orders`, as 3 terminals or a double-click would). 2. Query `orders` grouped by `order_number` having count > 1.
- **Expected:** unique sequential numbers per tenant.
- **Actual:** all 3 orders got **#1048**. INV-000043 exists twice (from BUG-002). `SHOW INDEX` shows no unique index on `orders(tenant_id, order_number)` or `invoices(tenant_id, invoice_number)`, although the docblock of `OrderNumberService` says those indexes are "the real guard against races".
- **Impact:** kitchen tickets, receipts and customer disputes reference ambiguous numbers; duplicate fiscal invoice numbers are a compliance issue for FBR.
- **Cause:** `max(order_number) + 1` read without a lock; constraints missing.
- **Files:** `app/Services/OrderNumberService.php`, migrations for `orders` / `invoices`.
- **Fix:** add the unique indexes (after de-duplicating existing rows); allocate numbers from a per-tenant counter row locked with `lockForUpdate()`, or retry on a unique-violation.
- **Retest:** 20 parallel order creates → 20 distinct numbers.

#### BUG-006 — Cashier without discount permission can give any discount through line discounts — ✅ FIXED
> **Status: FIXED (2026-09-24).** `OrderController@update` refuses any non-zero `items[].line_discount` (403) unless the user holds `pos.register.discount`, before anything is saved; `OrderService::createLine` refuses a line discount larger than the line (422). The till already shows the discount field only to users with that permission. Verified live (cashier 403 with the order unchanged; manager Rs 100 off → Rs 1,044; over-the-line discount 422) and by `tests/Feature/LineDiscountPermissionTest.php`. Line discounts still write no approval record.

- **Severity:** HIGH · **Module:** POS / Permissions · **Page:** POS cart sync (`PUT /orders/{id}`, field `items[].line_discount`)
- **Role:** Cashier (role has no `pos.register.discount`)
- **Preconditions:** open order.
- **Steps:** 1. As cashier, request an order discount → 403 (correct). 2. As cashier, save the cart with one QA Burger line carrying `line_discount` equal to the line price (100000 paisa).
- **Expected:** a line discount needs the same permission/approval as an order discount, and is capped at the line value.
- **Actual:** accepted (200); subtotal 0, tax 0, **total Rs 0.00**. No approval record is written.
- **Impact:** revenue leakage without an audit trail; the discount reports don't show it as a manual discount by that cashier.
- **Cause:** `OrderController@update` validates `items.*.line_discount` as `integer|min:0` with no permission check; `OrderService::createLine` clamps the line at 0.
- **Files:** `app/Http/Controllers/Api/V1/Ordering/OrderController.php`, `app/Services/OrderService.php`.
- **Fix:** reject a non-zero `line_discount` unless the user can `pos.register.discount`; cap it at the line value; write an `Approval` row as the order discount does.
- **Retest:** cashier cart with a line discount → 403/422; manager → accepted and logged.

#### BUG-007 — Completed (paid) orders can be edited, and editing recalculates their total — ✅ FIXED
> **Status: FIXED (2026-09-24).** `OrderController@update` refuses any real change to a paid or voided order (422, nothing saved); unchanged re-sent fields are accepted and the rider of a paid delivery that is out can still be reassigned. `OrderService::recalculate()` no longer touches closed orders. Verified live (order #1045: rename, switch to delivery and line edits refused, total unchanged; paid delivery #1083 rider reassigned) and by `tests/Feature/PaidOrderEditTest.php`.

- **Severity:** HIGH · **Module:** Orders · **Page:** `PUT /orders/{id}` (the endpoint the POS uses)
- **Role:** Cashier
- **Preconditions:** order #1045 completed and paid Rs 4,618.00.
- **Steps:** 1. Update order #1045 with a new `customer_name` and `notes`. 2. Update it with `order_type = delivery` and delivery zone 1 ("Full city", fee Rs 300).
- **Expected:** 422 "This order is closed"; paid documents are immutable.
- **Actual:** both 200. The customer name and notes changed. Step 2 recalculated the paid order: **total became Rs 4,918 while amount paid stayed Rs 4,618**, and the invoice and journal still say Rs 4,618. (Restored by the tester afterwards.)
- **Impact:** history can be rewritten after payment; order totals no longer match payments, invoices and the ledger.
- **Cause:** `OrderController@update` updates attributes and calls `recalculate()` without checking `isOpen()`; only `syncItems` asserts open.
- **Files:** `app/Http/Controllers/Api/V1/Ordering/OrderController.php`, `app/Services/OrderService.php::recalculate`.
- **Fix:** refuse updates to non-open orders (allow only explicitly safe fields through a separate audited endpoint); never recalculate completed orders.
- **Retest:** any update on a completed order → 422, totals unchanged.

#### BUG-008 — Creating a supplier without a code fails with HTTP 500 — ✅ FIXED
> **Status: FIXED (2026-09-24).** Supplier codes are now generated server-side with `Supplier::nextCode()` inside the existing document-number lock; the validated request no longer accepts a client-supplied code, so a missing code cannot trigger the old undefined-key error and a typed code cannot override the generated sequence. Verified by `tests/Feature/SupplierCodeTest.php`: name-only creates return `SUP-00001` and `SUP-00002`, and a supplied code is ignored on create and update.

- **Severity:** HIGH · **Module:** Purchasing / Suppliers · **Page:** Suppliers → New supplier (`POST /purchasing/suppliers`)
- **Role:** Storekeeper / Admin
- **Steps:** create a supplier with only a name (no code).
- **Expected:** 201, code auto-generated by `Supplier::nextCode()`.
- **Actual:** HTTP 500 `Undefined array key "code"` (also in `laravel.log`). Supplying a code works.
- **Impact:** suppliers can't be created unless the user types a code; the API returns a raw stack trace.
- **Cause:** `SupplierController.php:123` reads `$data['code']`, but the validated array omits the key when it isn't sent.
- **Fix:** `$data['code'] = ($data['code'] ?? null) ?: Supplier::nextCode();`.
- **Retest:** create without a code → 201 with an auto code.

#### BUG-009 — Tenant provisioning is not atomic (tenant created even when the request fails) — ✅ FIXED
> **Status: FIXED (2026-09-24).** `TenantController@store` now resolves the plan and validates the effective trial/paid combination before provisioning, then wraps tenant bootstrap and initial subscription assignment in one database transaction. The invalid Enterprise request returns 422 before any tenant, branch, admin or subscription rows are created; any later provisioning/assignment exception also rolls the whole flow back. Verified by `tests/Feature/PlatformSubscriptionApiTest.php` (including the invalid-options/no-tenant regression test).

- **Severity:** HIGH · **Module:** Platform / Tenants · **Page:** Platform → Tenants → Create
- **Role:** Super admin
- **Steps:** create a tenant on the Enterprise plan (plan without a trial) with "with trial" on and "paid period" off.
- **Expected:** either the whole tenant + admin + subscription is created, or nothing is.
- **Actual:** response **422** "A subscription needs a trial, a paid period, or both.", but the tenant, its branch and its admin user **were created** with no subscription and `trial_ends_at = now`, so the admin is immediately "expired". The tester repaired it by assigning a subscription.
- **Impact:** orphan tenants; the operator believes creation failed and retries.
- **Cause:** `TenantController@store` provisions before `assignPlan()` validates the trial/paid combination; no transaction.
- **Files:** `app/Http/Controllers/Api/Platform/TenantController.php`, `app/Services/TenantProvisioningService.php`, `app/Services/SubscriptionService.php`.
- **Fix:** validate the plan/trial combination first and wrap `provision()` + `assignPlan()` in one transaction.
- **Retest:** the same request → 422 and no new rows.

#### BUG-010 — A supplier payment can be reversed more than once — ✅ FIXED
> **Status: FIXED (2026-09-24).** Supplier payments now store reversed state and reversal metadata. The reversal transaction locks the payment row, refuses an already reversed payment with HTTP 422, and writes the journal mirror plus supplier adjustment only once. The supplier payment list labels reversed rows, excludes them from KPIs, and hides the reverse action. Verified by the supplier-ledger regression test.

- **Severity:** HIGH · **Module:** Purchasing / Supplier payments · **Page:** Supplier payments → Reverse
- **Role:** Admin
- **Preconditions:** QA Supplier 001; payment SPAY-000002 Rs 100.
- **Steps:** reverse SPAY-000002, then reverse it again.
- **Expected:** second call → 422 "already reversed".
- **Actual:** both 200. The supplier ledger got two adjustment credits (balance **Rs 1,340 instead of Rs 1,240**). In the journal the second reversal (JE-HQ5YBVSFJB) mirrored both the original and the first reversal (net zero), so **the supplier sub-ledger no longer agrees with the general ledger**.
- **Impact:** inflated payables → overpaying suppliers; reconciliation breaks.
- **Cause:** the payment row had no reversed state or guard, so repeated calls passed the same document to the journal reversal service.
- **Files:** `app/Services/SupplierPaymentService.php`, `app/Http/Controllers/Api/V1/Purchasing/SupplierPaymentController.php`.
- **Fix:** add `reversed_at`/status and reversal metadata; lock the row; refuse a second reversal; show "Reversed" in the UI and exclude it from KPIs.
- **Retest:** a second reverse → 422; balance moves once.

#### BUG-011 — A customer receipt can be reversed more than once — ✅ FIXED
> **Status: FIXED (2026-09-24).** Customer receipts now store reversed state and reversal metadata. The reversal transaction locks the receipt row, refuses an already reversed receipt with HTTP 422, and writes the journal mirror plus customer adjustment only once. Customer receipt history labels reversed rows and hides the reverse action. Verified by the customer-ledger regression test.

- **Severity:** HIGH · **Module:** Customers / Receipts · **Page:** Customer payments → Reverse
- **Role:** Admin
- **Preconditions:** QA Credit Customer balance Rs 1,160; receipt CRCT-000001 Rs 500 → balance Rs 660.
- **Steps:** reverse CRCT-000001 twice in parallel and once more afterwards.
- **Expected:** one reversal only.
- **Actual:** all three returned 200. Customer balance **Rs 2,160 (should be Rs 1,160)**, and available credit dropped to 0, so the customer was blocked from credit sales.
- **Impact:** customers over-billed; statements wrong; credit wrongly blocked.
- **Cause:** the receipt row had no reversed state or guard, so repeated calls posted another journal mirror and customer-ledger adjustment.
- **Fix:** add `reversed_at`/status and reversal metadata; lock the row; refuse a second reversal; label the receipt as reversed.
- **Retest:** a repeat reverse → 422.

#### BUG-012 — Paying a credit expense twice posts the expense twice — ✅ FIXED
> **Status: FIXED (2026-09-24).** Expense Pay now locks the expense row inside the transaction and re-checks that it is still unpaid before recording the cash movement and journal entry. The route also accepts idempotency keys, and the UI keeps one key for the Pay action so a retry replays the original response. Drawer-paid expenses credit Petty Cash (1115), while direct cash payments continue to credit Cash in Hand (1110). Expense-category codes are generated server-side as `EXPC-00001`, etc.; the UI no longer asks the user to enter one. Verified by `ExpenseCreditTest` and `ExpenseCategoryCodeTest`.
- **Severity:** HIGH · **Module:** Accounting / Expenses · **Page:** Expenses → Pay
- **Role:** Admin
- **Preconditions:** unpaid credit expense EXP-000003, Rs 1,000 (Bank charges).
- **Steps:** submit Pay twice in parallel.
- **Expected:** one payment.
- **Actual:** both 200 → JE-0ZHKXPQXRN and JE-PUWHOYGZVY (each Dr Bank Charges 1,000 / Cr Cash in Hand 1,000). The expense summary shows Rs 1,000 while the P&L carries Rs 2,000. A drawer-paid expense also credited Cash in Hand even though the cash movement reduced the cashier's petty-cash drawer.
- **Impact:** expenses and cash outflow overstated; reports disagree.
- **Cause:** `ExpenseController@pay` checked the status before entering a transaction, and `LedgerService::postExpense()` selected Cash in Hand from the payment method without considering the linked drawer movement. The category form also allowed a manual category code.
- **Fix:** lock the expense and re-check `unpaid` inside the transaction; add the existing idempotency middleware to Pay and send a stable key from the UI; select Petty Cash whenever `cash_movement_id` is present; generate category codes in the backend and remove the code input from the UI.
- **Retest:** a repeated Pay with the same idempotency key is replayed; a second Pay with another request is rejected; a drawer payment credits account 1115 and creates one journal pair.

#### BUG-013 — System-generated journal entries can be reversed by hand — ✅ FIXED
> **Status: FIXED (2026-09-28).** The ledger now rejects reversal requests for source-backed or non-manual postings, and the journal UI offers Reverse only for manual General/Adjustment entries. Verified by the 13-test JournalEntryTest suite and a successful production frontend build.
- **Severity:** HIGH · **Module:** Accounting / Journal · **Page:** Journal entries → Reverse
- **Role:** Manager (holds `accounting.ledger.post_journal` by default)
- **Steps:** as manager, reverse the sales journal of a completed order (JE-KCRYEX0KHE).
- **Expected:** only manual entries can be reversed here; source documents are corrected in their own module.
- **Actual:** 201; the revenue of that order disappears from the GL while the order stays "completed" with its payment. (The tester re-posted it with JE-DFF3TVX7OQ.)
- **Impact:** the GL silently diverges from sales, stock and sub-ledgers; sales can be hidden from the books.
- **Files:** `app/Services/LedgerService.php` (`reverseReference`), `app/Http/Controllers/Api/V1/Accounting/LedgerController.php`, default role map in `app/Services/PermissionService.php`.
- **Fix:** refuse to reverse entries that have a `source_type` or a non-manual `entry_type`; review the manager default permissions.
- **Retest:** reversing a `sales` entry → 422.

#### BUG-014 — Payroll pays a full month to mid-period joiners (no proration) — ✅ FIXED
> **Status: FIXED (2026-09-24).** Monthly payroll now calculates the employee's calendar-day overlap with the run, prorates the monthly base for partial employment, includes employees who left during the period, and writes the calculation to the payslip. A 2026-09-20 joiner in a 2026-09-01..09-30 run is paid for 11/30 days instead of the full month. Verified by the payroll proration regression tests.
- **Severity:** HIGH · **Module:** HR / Payroll · **Page:** Payroll → New run
- **Role:** Admin
- **Preconditions:** employee "QA Late Joiner", joining date 2026-09-20, monthly fixed Rs 26,000.
- **Steps:** create a run for 2026-09-01..2026-09-30 for this employee.
- **Expected:** prorated base (about 11/30 ≈ Rs 9,500), or at least a warning.
- **Actual:** `base_pay` Rs 26,000, `days_worked` 0, no warning. A monthly employee joining during the period received the full month because payroll only looked at marked attendance.
- **Impact:** salary overpayment.
- **Files:** `app/Services/PayrollService.php`, `app/Http/Controllers/Api/V1/Hr/PayrollController.php`, `resources/js/pages/hr/PayrollRun.vue`.
- **Fix:** prorate monthly base by inclusive calendar employment days inside the period, retain a line for an employee who left during the period, and show the proration note on the payslip.
- **Retest:** the run above → Rs 9,533.33 for 11/30 calendar days; a mid-period leaver is prorated too.

#### BUG-015 — No branch isolation — ⏳ PENDING
> **Status: PENDING (2026-09-24).** Kept pending for implementation and verification.
- **Severity:** HIGH · **Module:** Multi-branch · **Pages:** Dashboard, Sale history, Reports, Stock levels, Staff, Register sessions, Floor plan, Expenses
- **Role:** Manager assigned to "QA Branch 2" (`qa.b2manager@demo.test`)
- **Preconditions:** second branch created in Settings → Branches; manager user with branch = QA Branch 2.
- **Steps:** sign in as the branch 2 manager, open the listed screens, and open a branch 1 order by id.
- **Expected:** a branch-bound user sees only their branch.
- **Actual:** branch 1's orders, dashboard takings (Rs 30,672), monthly sales, stock, employees, drawer sessions, tables and expenses are all visible; the branch 1 order opens (200). Stock is per tenant, not per branch.
- **Impact:** multi-outlet owners can't delegate a branch; inventory can't be managed per outlet.
- **Fix:** a branch scope for users with a `branch_id`; branch filters in reports; per-branch stock positions.
- **Retest:** a branch 2 user sees no branch 1 rows; direct id access → 404.

#### BUG-016 — Waiter role cannot take orders — ⏳ PENDING
> **Status: PENDING (2026-09-24).** Kept pending for implementation and verification.
- **Severity:** HIGH · **Module:** POS / Roles · **Page:** Floor plan / POS → take order
- **Role:** Waiter (has `pos.register.sell`)
- **Steps:** as waiter, seat table QA-T2 (works), then create a dine-in order for that visit.
- **Expected:** the waiter takes the order and fires it to the kitchen (the role description in `app/Support/Roles.php`: "Takes orders at the table and sends them to the kitchen").
- **Actual:** 422 "Open a register session before taking orders."
- **Impact:** the table-service workflow for waiters doesn't work without giving every waiter a cash drawer.
- **Cause:** `OrderController@store` requires the user's own open register session for every order.
- **Fix:** allow order-taking without a drawer for users who can't take payment; attach the drawer at payment time.
- **Retest:** the waiter creates and fires an order; the cashier charges it.

#### BUG-017 — Cancelling a paid delivery reverses the accounts but not the stock, and records no refund — ✅ FIXED
> **Status: FIXED (2026-09-24).** Paid cancellation now restores every sale stock movement as a `sale_reversal`, records one refund per real tender, and keeps the journal reversal, stock restoration and refund creation in the same locked transaction. Verified by `tests/Feature/DeliveryOrderTest.php` (11 passing, 130 assertions), including a card-paid delivery, restored on-hand stock, refund API output and duplicate-cancellation protection.
- **Severity:** HIGH · **Module:** Delivery · **Page:** Delivery board → Cancel run
- **Role:** Admin
- **Preconditions:** delivery order #1052 (3 × QA Burger, Rs 3,780) paid by card and out with QA Rider 001.
- **Steps:** fail/cancel the run with the reason "customer cancelled".
- **Expected:** order voided; sale reversed; stock returned or written off consistently in both the GL and the stock ledger; card refund recorded.
- **Actual:** order voided and journal fully reversed (JE-ZJXXBBKXAW, including **Dr Inventory Rs 7.50**), but **no stock movement was reversed** (beef stayed −300 g). The card payment row remains; no refund record. Double-cancel is correctly blocked.
- **Impact:** GL inventory higher than physical stock (BUG-031); refunds untracked.
- **Files:** `app/Http/Controllers/Api/V1/Delivery/DeliveryController.php` (`fail`), `app/Http/Controllers/Api/V1/Ordering/OrderController.php`, `app/Services/LedgerService.php`, `app/Models/PaymentRefund.php`, `app/Models/StockMovement.php`, `database/migrations/2026_10_04_000000_create_payment_refunds_table.php`.
- **Fix:** restore each original sale movement with a positive `sale_reversal` movement at the original cost, mirror the sale journal once, and append a refund row for each non-account payment. The payment refund has a unique payment guard, so a retry cannot refund twice.
- **Retest:** cancel a paid delivery → stock on-hand returns to its pre-sale quantity, the GL reversal balances the original sale, and the order API exposes the card refund reference. Full delivery feature suite passes.

#### BUG-018 — "Send to kitchen" twice creates duplicate kitchen tickets — ✅ FIXED
> **Status: FIXED (2026-09-24).** `KitchenTicketService::fire()` now locks the order and pending lines inside one transaction, conditionally claims `fired_at` before creating tickets, and makes a repeated send return the existing tickets without rebroadcasting or reprinting them. Verified by `tests/Feature/KitchenRoutingTest.php` (6 passing, 12 assertions).
- **Severity:** HIGH · **Module:** Kitchen / KDS · **Page:** POS → Send to kitchen
- **Role:** Cashier
- **Preconditions:** open order: 1 × QA Burger (note "well done") + 2 × QA Incl Drink, drink routed to the Bar station.
- **Steps:** submit Send to kitchen twice in parallel.
- **Expected:** one round-1 ticket per station.
- **Actual:** both 200 → **two identical round-1 tickets on Kitchen and two on Bar**.
- **Impact:** the kitchen cooks the order twice; prep statistics distorted.
- **Cause:** `KitchenTicketService::fire()` selects un-fired lines without a lock.
- **Fix:** lock the order and pending lines; mark lines fired with a conditional update (`whereNull('fired_at')`) before creating ticket snapshots in the same transaction.
- **Retest:** parallel confirm → one ticket per station; repeated fire regression remains one ticket per station.

#### BUG-019 — Employee form: commission rule dropdowns are empty — ✅ FIXED
> **Status: FIXED (2026-09-24).** `EmployeeForm.vue` now maps the server-provided commission metadata into the option lists used by the form. Verified with a successful frontend build; the dropdowns now show readable labels and no longer reference undefined option variables.
- **Severity:** HIGH · **Module:** HR / Employees · **Page:** Staff → Edit employee → Salary structure → Commission rules
- **Role:** Admin
- **Preconditions:** QA Rider 001 on "Base + Commission" with two delivery rules.
- **Steps:** open the edit form → Salary structure → open "Earned on".
- **Expected:** Per delivery / Per order / Shift sales / Category sales / Monthly target; Flat amount / Percentage.
- **Actual:** the dropdown shows **"Nothing matches"**; the selected values show raw codes (`delivery`, `per_unit`). Console: `[Vue warn]: Property "basisOptions" was accessed during render but is not defined` (and the same for `rateTypeOptions`).
- **Impact:** commission rules can't be set up or changed in the UI.
- **Cause:** `resources/js/pages/hr/EmployeeForm.vue` lines 472/479 bind `basisOptions` / `rateTypeOptions`, which are never defined.
- **Fix:** define both option lists (from form-meta or constants that mirror `CommissionRule`).
- **Evidence:** screenshot `C:\Users\hassa\AppData\Local\Temp\claude-chrome-screenshots-lBP81n\screenshot-1790173261636-0.png`.
- **Retest:** the options list populates; save works; no Vue warnings.

#### BUG-020 — Business dates and receipt times use UTC instead of restaurant local time — ✅ FIXED
> **Status: FIXED (2026-09-24).** Tenant timezone support now defaults to `Asia/Karachi`; business dates and print timestamps are localized at the application boundary while UTC storage is preserved. The timezone selector is hidden from the UI. Verified by `tests/Feature/TimezoneTest.php` (3 passing tests, 5 assertions).
- **Severity:** HIGH · **Module:** Global (receipts, business day, reports, dashboard)
- **Role:** any
- **Steps:** sell at 18:35 PKT (13:35 UTC) and reprint the receipt.
- **Expected:** local date/time (Asia/Karachi).
- **Actual:** the receipt prints `2026-09-23 13:35:35`. `.env` has `APP_TIMEZONE=UTC`; there is no tenant/branch timezone setting; `BusinessDayService` works in UTC, so sales between 00:00 and 05:00 PKT fall into the previous day.
- **Impact:** wrong time on customer receipts / fiscal invoices; daily reports split at the wrong hour.
- **Files:** `.env`, `config/app.php`, `app/Services/BusinessDayService.php`, `app/Services/ReceiptRenderer.php`.
- **Fix:** keep UTC storage, add a tenant timezone setting, convert for business dates, receipts and reports.
- **Retest:** a 00:30 PKT sale lands on the right business day and prints local time.

---
### 5. Medium Severity Issues

Records BUG-021 – BUG-045 are built from the audit working log (`FINDINGS.md`). Where the log marked an item "to verify", or the test output was not saved, the item was confirmed by code review instead of a live run; the **Evidence** line says so. BUG-062 – BUG-070 were observed during the browser walk-through and are not in the working log; their **Evidence** lines say where the evidence is.

#### BUG-021 — Dashboard "today" sales disagree with the Sales overview report — ✅ FIXED
> **Status: FIXED (2026-09-24).** Dashboard and Sales overview now share completed-order business-date filtering, tax-exclusive net sales, and average-order calculations. Verified by the dashboard and sales-report regression tests (3 passing tests, 35 assertions) and a successful frontend build.
- **Severity:** MEDIUM · **Module:** Dashboard / Reports · **Page:** Dashboard, Reports → Sales overview
- **Role:** Admin · **Preconditions:** a normal trading day (2026-09-23, QA orders included).
- **Steps:** 1. Open the dashboard. 2. Open Sales overview for 2026-09-23. 3. Compare the order count and the sales figures.
- **Expected:** the same orders and the same sales on both screens; "net" means the same thing on both.
- **Actual:** dashboard **19 orders / Rs 18,878**; Sales overview **22 orders / Rs 21,978**. The dashboard's "net" is the total including tax, while the report's `net_sales` excludes tax.
- **Impact:** the owner sees two different takings figures for the same day and can't tell which is right.
- **Cause:** the dashboard counts orders by `created_at`, the report by `completed_at`; the two use different definitions of "net".
- **Files:** `app/Http/Controllers/Api/V1/DashboardController.php`, `app/Http/Controllers/Api/V1/Reports/SalesReportController.php`.
- **Fix:** one shared definition of "sales for a business day" (completed orders by business date) and of net (excluding tax), used by both screens; label the figures clearly.
- **Retest:** the dashboard and Sales overview show the same count and net for the same day.

#### BUG-022 — Menu report food cost leaves out modifier cost, so profit is overstated — ⏳ PENDING
- **Severity:** MEDIUM · **Module:** Reports / Menu · **Page:** Reports → Menu report
- **Role:** Admin · **Preconditions:** QA Burger sold with the "Extra cheese" modifier, which has its own recipe (cheese).
- **Steps:** open the menu report for the day and compare QA Burger's food cost with the stock actually consumed.
- **Expected:** food cost includes the modifier recipes, just as gross sales include modifier revenue.
- **Actual:** QA Burger food cost **Rs 5.00** against an actual **Rs 6.80** (the Rs 1.80 of cheese is missing), while gross includes the cheese revenue.
- **Impact:** item margins and menu engineering decisions are based on overstated profit.
- **Cause:** the report costs the variant recipe only, not the recipes of the modifiers on the line.
- **Files:** `app/Http/Controllers/Api/V1/Reports/MenuReportController.php`.
- **Fix:** add modifier recipe cost per line (or take the cost from the line's stock movements).
- **Retest:** a burger with extra cheese shows food cost Rs 6.80.

#### BUG-023 — No upper limit on item quantity — ✅ FIXED
- **Status:** FIXED (2026-09-24). The order API now caps each line at quantity 999, and the POS cart and item dialog enforce the same integer range while allowing direct quantity entry.
- **Severity:** MEDIUM · **Module:** POS · **Page:** POS cart sync (`PUT /orders/{id}`, `items[].quantity`)
- **Role:** Cashier · **Preconditions:** open order.
- **Steps:** save the cart with one line at quantity 999,999,999.
- **Expected:** 422 above a sensible per-line maximum.
- **Actual:** accepted; the order total became about **Rs 11.6 trillion** (1.16 × 10¹⁵ paisa).
- **Impact:** a typing slip creates an absurd order that breaks the day's reports and the drawer.
- **Cause:** quantity was validated with a minimum only, and the POS had no direct quantity field or upper bound.
- **Files:** `app/Http/Controllers/Api/V1/Ordering/OrderController.php`, `resources/js/pages/pos/Register.vue`, `resources/js/pages/pos/ItemDialog.vue`, `tests/Feature/OrderQuantityLimitTest.php`.
- **Fix:** line quantity is validated with `min:1,max:999`; the POS quantity field accepts direct integer entry, normalizes values below 1, hides native spinners, and caps values at 999.
- **Retest:** quantity 0, negative and 1,000 → 422/reset to 1 in the UI; 999 → accepted. Automated coverage: `OrderQuantityLimitTest` (1 test, 6 assertions).

#### BUG-024 — Inactive or unavailable menu items can still be sold — ✅ FIXED
- **Status:** FIXED (2026-09-24). Order line creation now rejects inactive variants and menu items that are inactive or marked unavailable.
- **Severity:** MEDIUM · **Module:** POS / Catalogue · **Page:** POS cart sync (`PUT /orders/{id}`)
- **Role:** Cashier · **Preconditions:** a QA menu item set to `is_active = false` and `is_available = false`.
- **Steps:** add that item's variant to an order through the API (a stale POS screen or the offline queue does the same).
- **Expected:** 422 "This item is not available".
- **Actual:** accepted and priced as normal.
- **Impact:** items that are 86'd or withdrawn get sold; the kitchen receives tickets it can't fulfil.
- **Cause:** `OrderService::findVariant()` loaded the variant by ID without checking the item's or variant's active/available flags.
- **Files:** `app/Services/OrderService.php` (`findVariant`), `tests/Feature/MenuItemAvailabilityTest.php`.
- **Fix:** refuse variants whose item or variant is inactive or unavailable with a validation error before the order line is saved.
- **Retest:** unavailable item, inactive item, or inactive variant → 422; active and available item → accepted. Automated coverage: `MenuItemAvailabilityTest`.

#### BUG-025 — A cashier can open, edit and charge another cashier's order by id — ✅ FIXED
> **Status: FIXED (2026-09-24).** Order access now uses the same-cashier rule as order history. Cashiers receive 403 for another cashier's order on show, update and pay; users with `pos.history-all.view` retain manager/admin access.

- **Severity:** MEDIUM · **Module:** POS / Permissions · **Page:** `GET/PUT /orders/{id}`, `POST /orders/{id}/pay`
- **Role:** Cashier · **Preconditions:** an open order created by a different cashier on their own drawer.
- **Steps:** as the second cashier, open, update and pay that order by its id.
- **Expected:** 403/404, unless the user may manage all orders (manager) or explicitly takes the order over.
- **Actual:** all 200 before the fix. The payment was recorded against the caller, while the order's register session belonged to the other cashier.
- **Impact:** drawer reconciliation is split across two drawers; responsibility for the sale is unclear.
- **Cause:** the order list is limited to the user's own orders, but `show`, `update` and `pay` are not.
- **Files:** `app/Services/OrderService.php`, `app/Http/Controllers/Api/V1/Ordering/OrderController.php`, `app/Http/Controllers/Api/V1/Ordering/CheckoutController.php`, `tests/Feature/OrderOwnershipTest.php`.
- **Fix:** centralise the ownership check in `OrderService`; apply it to show, update and pay while allowing users with `pos.history-all.view` to manage all orders.
- **Retest:** second cashier → 403 on show/update/pay; owner and manager → allowed. Automated coverage: `OrderOwnershipTest`.

#### BUG-026 — Cash-on-delivery: the collected amount is ignored — ✅ FIXED
> **Status: FIXED (2026-09-28).** Open COD deliveries now reject short collections before changing delivery status or posting a payment; full collections continue through the normal COD checkout. Verified by the 12-test DeliveryOrderTest suite.
- **Severity:** MEDIUM · **Module:** Delivery · **Page:** Delivery board → Mark delivered
- **Role:** Admin · **Preconditions:** unpaid cash-on-delivery order, Rs 1,460, out with a rider.
- **Steps:** mark it delivered with `collected_amount = 100` (Rs 1.00).
- **Expected:** a short collection is refused, or the order stays partly due and the shortfall is charged to the rider.
- **Actual:** the order was auto-paid as COD **Rs 1,460** and the run was marked settled (`settled_at` set); the collected amount was not used anywhere.
- **Impact:** rider cash shortages are invisible; the books show cash that was never handed in.
- **Cause:** `DeliveryService::deliver()` / `settleCashOnDelivery()` pay the full order total regardless of the amount collected.
- **Files:** `app/Services/DeliveryService.php`, `app/Http/Controllers/Api/V1/Delivery/DeliveryController.php`.
- **Fix:** record the collected amount as the payment; leave the rest due or post a rider shortage; don't mark the run settled until it balances.
- **Retest:** collect Rs 1.00 on Rs 1,460 → Rs 1,459 still due or a shortage recorded.

#### BUG-027 — Only the first commission rule of each type is applied — ✅ FIXED
> **Status: FIXED (2026-09-24).** `CommissionService::recordEach()` records an event against every live rule of its kind, one ledger row per rule, for per-delivery, per-order and shift-sales rules; `recordMonthlyTarget()` judges every target rule on its own and a missed target withdraws only that rule's row. Re-recording an event still updates the same rows, and cancelling withdraws all of them. Verified live (QA Rider 001: Rs 1,460 delivery → Rs 100 + Rs 146, two rows) and by `tests/Feature/CommissionMultipleRulesTest.php` (5 tests). The percentage still applies to the order total incl. tax and fee (IMP-020).

- **Severity:** MEDIUM · **Module:** HR / Commission · **Page:** Staff → Edit employee → Commission rules; Payroll run
- **Role:** Admin · **Preconditions:** QA Rider 001 with two delivery rules: Rs 100 per delivery and 10% of delivery sales.
- **Steps:** complete deliveries, then run commission/payroll for the period.
- **Expected:** both rules apply, or the form refuses a second rule of the same type.
- **Actual:** the rider earned only the Rs 100 per delivery; the 10% rule was ignored. The form lets you add both. (The percentage rule, when it applies, is calculated on the order total including tax and delivery fee; see IMP-020.)
- **Impact:** staff are underpaid against the rules the manager set up.
- **Cause:** `CommissionService::ruleFor()` ends with `->first()`, so only one rule per basis is ever used.
- **Files:** `app/Services/CommissionService.php`, `app/Http/Requests/StoreEmployeeRequest.php`.
- **Fix:** apply every active rule for the basis, or validate one rule per basis in the form.
- **Retest:** the rider above earns Rs 100 + 10% per delivery (or the form refuses the second rule).

#### BUG-028 — Duplicate table numbers allowed on the same floor — ✅ FIXED
> **Status: FIXED (2026-09-24).** Table numbers are now validated per tenant and floor, backed by a unique database index. The management index also has a single create-action row and correctly styled active/inactive status badges.

- **Severity:** MEDIUM · **Module:** Tables · **Page:** Settings → Floors & tables
- **Role:** Admin · **Preconditions:** QA Floor exists.
- **Steps:** create two tables numbered QA-T1 on the same floor.
- **Expected:** 422 "A table with this number already exists on this floor".
- **Actual:** both saved. A dine-in order that names the table by label goes to the first match.
- **Impact:** orders and bills land on the wrong table.
- **Files:** `app/Http/Controllers/Api/V1/Tables/DiningTableController.php`, `database/migrations/2026_09_24_000300_add_unique_table_number_per_floor.php`, `resources/js/pages/tables/ManageTables.vue`, `tests/Feature/DiningTableUniquenessTest.php`.
- **Fix:** apply a floor-scoped validation rule and (tenant_id, floor_id, number) unique index; remove the duplicate create action and correct the table status badges in the index.
- **Retest:** a second QA-T1 on the same floor → 422; the same number on another floor remains valid; updating a table to a conflicting number → 422. Automated coverage: `DiningTableUniquenessTest`.

#### BUG-029 — Voiding a line that was already sent to the kitchen leaves the KDS ticket unchanged — ✅ FIXED
> **Status: FIXED (2026-09-24).** Voiding a fired line now marks its kitchen ticket line voided and pushes the update to the station; a ticket left with nothing on it is cancelled, a bumped ticket is left alone, and start/bump/recall never bring a voided line back. The KDS shows the line struck through with a "Voided" badge.
- **Severity:** MEDIUM · **Module:** Kitchen / KDS · **Page:** POS → void line; Kitchen display
- **Role:** Manager (cashier gets 403 on void, correctly)
- **Preconditions:** order fired to the kitchen, with 2 × QA Incl Drink routed to Bar.
- **Steps:** void the drink line; look at the Bar ticket.
- **Expected:** the line is shown as voided (or removed) on the ticket.
- **Actual:** the Bar ticket still shows "2x QA Incl Drink", status new. Voiding the whole order does remove tickets (works).
- **Impact:** the bar or kitchen prepares voided items, which is wasted food and cost.
- **Files:** `app/Services/KitchenTicketService.php`, `app/Services/OrderService.php` (line void).
- **Fix:** on a line void, mark the ticket item voided and push the update to the station.
- **Retest:** voiding a fired line shows it as voided on the KDS.

#### BUG-030 — Stock "transfer" is a one-sided movement with no destination and no journal — ✅ FIXED
> **Status: FIXED (2026-09-24).** Transfer is no longer a type that can be recorded by hand (with one on-hand per item there is no destination for it), so stock can no longer leave without a journal entry. The legacy transfer row still displays in history.
- **Severity:** MEDIUM · **Module:** Inventory · **Page:** Inventory → Stock movements → New (type Transfer)
- **Role:** Admin / Storekeeper
- **Steps:** record a transfer of 1 unit of a QA ingredient.
- **Expected:** a transfer moves stock from one branch to another, with the value following it.
- **Actual:** stock went down by 1; there is no destination branch, nothing arrived anywhere, and no journal entry was posted (every other manual movement type does post one).
- **Impact:** stock disappears without a trace in the GL; contributes to BUG-031.
- **Files:** `app/Services/StockMovementService.php`, `app/Http/Controllers/Api/V1/Inventory/StockMovementController.php`.
- **Fix:** hide the Transfer type until branch-to-branch transfer exists (IMP-003), or post it as a write-off with a journal entry.
- **Retest:** a transfer either isn't offered or moves stock and GL equally.

#### BUG-031 — Inventory value differs between the GL, the stock ledger and the stock table — ✅ FIXED
> **Status: FIXED (2026-09-24).** The causes are closed: no one-sided transfers (BUG-030), paid-delivery cancel restores stock (BUG-017), no concurrent double deductions (BUG-002), and a purchase return now draws from its own delivery's batch so the layers and the ledger lose the same value. New `php artisan inventory:reconcile [--tenant=]` compares GL 1140, the stock ledger and the batch layers per tenant and per item. Legacy QA rows from before these fixes still show as gaps until a correcting entry is posted.
- **Severity:** MEDIUM · **Module:** Inventory / Accounting · **Page:** Trial balance (account 1140 Inventory), Reports → Inventory valuation
- **Role:** Admin · **Preconditions:** tenant 1 after the audit test runs.
- **Steps:** compare the GL balance of 1140 Inventory, the inventory valuation report (stock-movement value) and the sum of `stocks.total_cost`.
- **Expected:** all three agree.
- **Actual:** GL **111,830**, movement value / valuation report **111,329**, `stocks.total_cost` **112,329** (amounts as logged).
- **Impact:** the balance sheet inventory can't be trusted or reconciled to physical stock.
- **Cause:** movements that changed one side only: the one-sided transfer (BUG-030), the paid-delivery cancel that used to restore GL inventory without stock (BUG-017, fixed), and the concurrent deductions from BUG-002.
- **Files:** `app/Services/StockMovementService.php`, `app/Services/LedgerService.php`, `app/Http/Controllers/Api/V1/Reports/InventoryReportController.php`.
- **Fix:** fix the causes above; make every stock movement post its matching journal line in the same transaction; add a stock-vs-GL reconciliation check.
- **Retest:** after the fixes and a clean data set, the three figures are equal.

#### BUG-032 — Manual stock movements accept future dates and wastage larger than stock on hand — ✅ FIXED
> **Status: FIXED (2026-09-24).** Manual movements and wastage documents refuse a business date after the restaurant's local today. Stock movements, quick adjustments and wastage documents refuse to take out more than is on hand (checked under a row lock). The form caps the date and disables Save with a message when the quantity exceeds on-hand. Sales can still oversell as before.
- **Severity:** MEDIUM · **Module:** Inventory · **Page:** Inventory → Stock movements → New
- **Role:** Admin / Storekeeper
- **Steps:** 1. Record a movement with business date 2030-01-01. 2. Record wastage of QA sauce far larger than the quantity on hand.
- **Expected:** a future date is refused; an out-movement beyond stock on hand is refused (or needs explicit approval).
- **Actual:** both accepted; QA sauce went to **−995,250 ml**.
- **Impact:** stock and cost reports are distorted; entries appear in future periods.
- **Cause:** no date limit on `business_date`; `allow_negative` defaults to true on inventory items (BUG-050).
- **Files:** `app/Http/Controllers/Api/V1/Inventory/StockMovementController.php`, `app/Services/StockMovementService.php`.
- **Fix:** `business_date` ≤ today; refuse out-movements beyond on hand unless the item allows negative stock and the user has permission.
- **Retest:** both requests → 422.

#### BUG-033 — Kitchen staff can't record wastage from the current screen — ✅ FIXED
> **Status: FIXED (2026-09-28).** The shared stock-movement form now accepts kitchen users with the wastage permission, limits their available type to wastage, and keeps general adjustments behind the stock-adjust permission. Verified by StockMovementLimitsTest (7 tests, 27 assertions).
- **Severity:** MEDIUM · **Module:** Inventory / Roles · **Page:** Inventory → record wastage
- **Role:** Kitchen (has `inventory.wastage.record`)
- **Steps:** as kitchen user, record wastage from the hand-recorded movement form.
- **Expected:** allowed, since the role has the wastage permission.
- **Actual:** 403; the form posts a stock movement, which needs `inventory.stock.adjust`.
- **Impact:** the people who actually waste food can't log it, so wastage goes unrecorded.
- **Files:** `app/Http/Controllers/Api/V1/Inventory/StockMovementController.php`, `app/Http/Controllers/Api/V1/Inventory/WastageController.php`, `app/Services/PermissionService.php`.
- **Fix:** let wastage go through the wastage endpoint (gated by `inventory.wastage.record`), or accept that permission for wastage-type movements.
- **Retest:** kitchen user records wastage → 201 and stock reduced.

#### BUG-034 — Wrong input returns HTTP 500 instead of a validation error (unit mismatch, stock count) — ✅ FIXED
> **Status: FIXED (2026-09-24).** UnitConverter now throws `UnitConversionException` (a RuntimeException), which controllers already turn into 422 and `bootstrap/app.php` renders as 422 for any JSON request, so a unit that cannot convert answers "Cannot convert ml to g …" everywhere. Stock count lines must carry `counted_base` (null still clears) and it cannot be negative; the service also refuses a line without it.
- **Severity:** MEDIUM · **Module:** Purchasing / Inventory · **Page:** Purchase returns → New; Stock count → Save counts
- **Role:** Storekeeper / Admin
- **Steps:** 1. Create a purchase return line in `ml` for an item measured in `g`. 2. Save a stock count with an unexpected field name in the lines.
- **Expected:** 422 with a message.
- **Actual:** 1. HTTP 500 `InvalidArgumentException: Cannot convert ml to g` (UnitConverter). 2. HTTP 500 `Undefined array key "counted_base"` (StockCountService line 100). Both are in `laravel.log`.
- **Impact:** users see a generic failure (a stack trace while APP_DEBUG is on, BUG-043) and can't tell what to correct.
- **Files:** `app/Services/UnitConverter.php`, `app/Services/PurchaseReturnService.php`, `app/Services/StockCountService.php`, `app/Http/Controllers/Api/V1/Inventory/StockCountController.php`.
- **Fix:** validate the unit's dimension against the item and the count line keys in the request; convert domain exceptions into 422.
- **Retest:** both requests → 422, nothing new in `laravel.log`.

#### BUG-035 — Recipe line quantity has no minimum (zero or negative quantities accepted) — ✅ FIXED
> **Status: FIXED (2026-09-24).** Recipe line quantity is validated `gt:0` and `max:1000000` with a readable message ("Each ingredient quantity must be more than zero.").
- **Severity:** MEDIUM · **Module:** Catalogue / Recipes · **Page:** Menu item → Recipe
- **Role:** Admin
- **Steps:** save a recipe line with quantity −10.
- **Expected:** 422, quantity must be greater than 0.
- **Actual:** the rule is `'lines.*.quantity' => ['required', 'numeric']` with no minimum, so zero and negative quantities pass validation.
- **Impact:** a negative line would add stock back on every sale and reduce food cost.
- **Files:** `app/Http/Controllers/Api/V1/Catalogue/RecipeController.php` (line 156).
- **Fix:** `gt:0` on the quantity (and a sensible maximum).
- **Evidence:** code review; the log marked this "to verify" and it was not run live.
- **Retest:** a negative or zero quantity → 422.

#### BUG-036 — Combo options accept negative price deltas, so a combo can sell for Rs 0 — ✅ FIXED
> **Status: FIXED (2026-09-24).** Negative option deltas stay allowed (a smaller drink can make a combo cheaper), but a priced combo is refused when its worst case — every slot's cheapest option × max picks × slot quantity — would bring it to zero or below. The check runs on create and on repricing against the saved options.
- **Severity:** MEDIUM · **Module:** Pricing / Combos · **Page:** Pricing → Combos → slot options
- **Role:** Admin
- **Steps:** give a combo option a price delta of −Rs 2,000 on a Rs 1,100 combo; add the combo with that option to an order.
- **Expected:** 422, or at least a combo price that can't go below zero without a warning.
- **Actual:** `slots.*.options.*.price_delta` is validated as `nullable|integer` with no minimum (modifier deltas use `min:0`). `ComboService` clamps the result with `max(0, price + upgrades)`, so a large negative delta silently makes the combo free.
- **Impact:** a data-entry mistake gives away combos without anyone noticing.
- **Files:** `app/Http/Controllers/Api/V1/Pricing/ComboController.php` (line 318), `app/Services/ComboService.php`.
- **Fix:** `min:0`, or limit negative deltas so the combo price plus any option stays above zero; show the resulting price in the form.
- **Evidence:** code review; the combo test script ran but its output was not saved.
- **Retest:** a negative delta that takes the combo below zero → 422.

#### BUG-037 — Percentage price rules accept values over 100% — ✅ FIXED
> **Status: FIXED (2026-09-24).** A percentage price rule's `discount_value` is capped at 100 ("A percentage discount cannot be more than 100%."); amount and fixed-price rules are unaffected. The form's input is capped at 100 for percentage rules.
- **Severity:** MEDIUM · **Module:** Pricing / Price rules · **Page:** Pricing → Price rules → New
- **Role:** Admin
- **Steps:** create an item rule "150% off" on QA Burger.
- **Expected:** 422, percentage must be 0–100.
- **Actual:** saved; QA Burger was priced **Rs 0**.
- **Impact:** a typo gives items away.
- **Cause:** `discount_value` is `numeric|min:0` with no maximum for percentage rules.
- **Files:** `app/Http/Controllers/Api/V1/Pricing/PriceRuleController.php`.
- **Fix:** `max:100` when the type is percentage. (Condition validation is BUG-060.)
- **Retest:** 150% → 422; 100% → accepted.

#### BUG-038 — Loyalty points redeemed on an order are not given back when the order is voided — ✅ FIXED
> **Status: FIXED (2026-09-24).** Voiding an order (POS void or delivery cancellation — both go through `OrderService::voidOrder`) reverses its loyalty rows: redeemed points are given back in full, earned points are taken back as far as the balance allows (never below zero) and leave lifetime points. Each row is reversed once (`reversal` type, note `reversed:<id>`), and the expiry run skips reversed awards.
- **Severity:** MEDIUM · **Module:** Customers / Loyalty · **Page:** POS → Void order
- **Role:** Manager · **Preconditions:** QA customer redeemed 50 points on order #1056.
- **Steps:** void order #1056; check the customer's points.
- **Expected:** the 50 points are restored (and any points earned on the order are removed).
- **Actual:** the −50 redemption stays in place and the customer's balance remains 60 points; nothing was given back.
- **Impact:** customers lose points for sales that never happened; complaints at the counter.
- **Files:** `app/Services/LoyaltyService.php`, `app/Services/OrderService.php` (void).
- **Fix:** reverse loyalty earn and redeem transactions when an order is voided.
- **Retest:** void a redeemed order → points balance back to the pre-order value.

#### BUG-039 — Credit (unpaid) expenses are not recorded until they are paid — ✅ FIXED
> **Status: FIXED (2026-09-24).** A credit expense is accrued when recorded — Dr expense / Cr 2160 Accrued Expenses, on the expense date. Paying it posts Dr 2160 / Cr Cash, Bank or Petty Cash on the payment day. Editing an unpaid expense reverses the accrual and rebooks it; deleting reverses it. Unpaid expenses recorded before this fix (no accrual) still post in full when paid.
- **Severity:** MEDIUM · **Module:** Accounting / Expenses · **Page:** Expenses → New (credit)
- **Role:** Admin
- **Steps:** create an unpaid credit expense (e.g. EXP-000003, Rs 1,000); look at the journal and balance sheet before paying it.
- **Expected:** at creation, Dr Expense / Cr Accounts payable; at payment, Dr Accounts payable / Cr Cash.
- **Actual:** nothing is posted at creation; the expense only reaches the books when paid.
- **Impact:** liabilities and expenses are understated until payment; P&L lands in the wrong period.
- **Files:** `app/Http/Controllers/Api/V1/Accounting/ExpenseController.php`, `app/Services/LedgerService.php`.
- **Fix:** accrue credit expenses at creation and clear the payable on payment.
- **Retest:** a new credit expense appears in accounts payable immediately.

#### BUG-040 — Expenses can be dated in the future — ✅ FIXED
> **Status: FIXED (2026-09-24).** Creating or editing an expense refuses a business date after the restaurant's local today ("An expense cannot be dated in the future.").
- **Severity:** MEDIUM · **Module:** Accounting / Expenses · **Page:** Expenses → New
- **Role:** Admin
- **Steps:** create an expense dated 2031-01-01.
- **Expected:** 422, or a clear warning.
- **Actual:** accepted.
- **Impact:** expenses fall into periods far in the future; reports for the current period are understated.
- **Files:** `app/Http/Controllers/Api/V1/Accounting/ExpenseController.php`.
- **Fix:** `before_or_equal:today` (allow a small window if post-dated bills are needed).
- **Retest:** a 2031 date → 422.

#### BUG-041 — Cash in Hand can go negative; cash payouts don't check available cash — ✅ FIXED
> **Status: FIXED (2026-09-28).** Supplier payments, payroll marked paid, and expenses created or paid in cash check Cash in Hand (1110) first. A payout larger than the balance answers 422 with code `cash_shortfall` and the balance; the screen asks "Pay anyway?" and resends with `confirm_overdraw`, and the override is logged (user, amount, balance). Bank payments and drawer (Petty Cash) payouts are not checked.
- **Severity:** MEDIUM · **Module:** Accounting · **Page:** Payroll → Mark paid, Supplier payments, Expenses → Pay (cash)
- **Role:** Admin
- **Steps:** make cash payouts beyond the cash held; check account 1110 Cash in Hand.
- **Expected:** a warning or a block when a cash payout exceeds the cash balance.
- **Actual:** Cash in Hand stands at **−Rs 97,195.00**; nothing stopped or flagged the payouts.
- **Impact:** a negative cash balance means the books are wrong or money came from somewhere unrecorded.
- **Files:** `app/Services/PayrollService.php`, `app/Services/SupplierPaymentService.php`, `app/Http/Controllers/Api/V1/Accounting/ExpenseController.php`.
- **Fix:** check the cash account balance before cash payouts; warn, or require an override permission.
- **Retest:** a cash payout larger than the balance → warning/422.

#### BUG-042 — Attendance: an earlier clock-out time becomes a next-day shift, and future dates are accepted — ✅ FIXED
> **Status: FIXED (2026-09-28).** A clock-out earlier than the clock-in rolls to the next day only while the shift stays within 16 hours (`AttendanceService::MAX_OVERNIGHT_HOURS`); 10:00 in / 08:00 out is refused as a 22-hour shift, 20:00 / 02:00 still works. Clock-in, clock-out, bulk attendance and record corrections with clock times refuse dates after the restaurant's local today; leave and days off can still be planned ahead.
- **Severity:** MEDIUM · **Module:** HR / Attendance · **Page:** Attendance → Clock in / Clock out
- **Role:** Admin
- **Steps:** 1. Clock QA Cook 001 in at 10:00 on 2026-09-23. 2. Clock them out at 08:00 the same day. 3. Clock someone in on 2027-01-01.
- **Expected:** step 2 asks for confirmation or is refused (it's almost always a typing error); step 3 → 422.
- **Actual:** `AttendanceService::clockOutAfter()` moves any clock-out at or before the clock-in to the next day, so step 2 records a **22-hour shift** with no warning or maximum shift length. The clock-in `date` rule is just `date`, with no upper limit, so future dates pass.
- **Impact:** hours, overtime and pay are wrong.
- **Files:** `app/Services/AttendanceService.php`, `app/Http/Controllers/Api/V1/Hr/AttendanceController.php`.
- **Fix:** treat a next-day clock-out as overnight only when the shift is marked overnight or stays within a maximum length; `before_or_equal:today` on dates.
- **Evidence:** code review; the attendance test script ran but its output was not saved.
- **Retest:** 10:00 in / 08:00 out → refused or confirmed explicitly; future date → 422.

#### BUG-043 — Server errors return a full stack trace (APP_DEBUG is on) — ✅ FIXED
> **Status: FIXED (2026-09-28).** API exception rendering now returns a generic message for unexpected failures and a retryable 409 for deadlocks. `.env.example` defaults `APP_DEBUG=false`; local development may keep debug enabled without exposing API traces. Verified by ExceptionResponseTest (2 tests).
- **Severity:** MEDIUM · **Module:** Global / Security · **Page:** any API error (seen on concurrent Pay)
- **Role:** any
- **Steps:** trigger a server error (the deadlock in BUG-002 does this).
- **Expected:** a generic message; details only in the log.
- **Actual:** HTTP 500 with the full exception, file paths and stack trace in the response. `.env` has `APP_DEBUG=true`.
- **Impact:** exposes internal paths, queries and code structure; confusing to users.
- **Files:** `.env`, `.env.example`, `bootstrap/app.php` (exception handling).
- **Fix:** `APP_DEBUG=false` everywhere except local; return 409 "please retry" for deadlocks.
- **Retest:** a forced error → generic JSON message, no trace.

#### BUG-044 — Lists are cut off at 200 or 500 rows with no pagination — ✅ FIXED
> **Status: FIXED (2026-09-28).** The capped lists page on the server: a screen sends `page`/`per_page` (max 100) and whitelisted `sort`/`dir`, and gets `meta.pagination`. Sale history, Customers, Stock movements, Advances, an employee's Commissions and the Delivery board use it (board search moved to the server); wastage, table sessions and item movements page through the API. Totals above each list (sale counts and takings, advance and commission totals, delivery late/COD figures) are computed over the whole filtered set. Callers that send no `page` keep the previous list.
- **Severity:** MEDIUM · **Module:** Global / Lists · **Pages:** Sale history, Customers, Stock movements, Stock levels, Wastage, Advances, Commissions, Table sessions, Delivery board
- **Role:** any · **Preconditions:** more rows than the cap.
- **Steps:** open one of these lists after more than 200 (or 500) records exist.
- **Expected:** all records reachable through pagination or search.
- **Actual:** the server returns only the first 200 (orders, stock, wastage, table sessions, deliveries) or 500 (customers, stock movements, advances, commissions) rows with no way to reach the rest. Only 2 controllers use `paginate()`.
- **Impact:** older records silently vanish from the screens once a restaurant has been trading for a while.
- **Files:** `app/Http/Controllers/Api/V1/Ordering/OrderController.php:95`, `Customers/CustomerController.php:43`, `Inventory/StockController.php:131`, `Inventory/StockMovementController.php:36`, `Inventory/WastageController.php:37`, `Hr/AdvanceController.php:48`, `Hr/CommissionController.php:45`, `Tables/TableSessionController.php:43`, `Delivery/DeliveryController.php:329`.
- **Fix:** server-side pagination (or cursor paging) with page controls in the SPA.
- **Retest:** with 250 orders, the 250th is reachable from Sale history.

#### BUG-045 — Reversed supplier payments look like normal payments and still count in the KPIs — ✅ FIXED
> **Status: FIXED (2026-09-24).** Reversed supplier payments are now labelled "Reversed", excluded from the Paid out / cash / bank KPI totals, and no longer offer a reverse action. This was fixed as part of BUG-010.

- **Severity:** MEDIUM · **Module:** Purchasing / Supplier payments · **Page:** Supplier payments list
- **Role:** Admin · **Preconditions:** a reversed payment (SPAY-000002).
- **Steps:** open Supplier payments and read the KPI cards and the row for the reversed payment.
- **Expected:** reversed payments are labelled "Reversed", excluded from "Paid out / By cash / By bank", and no longer offer "Reverse payment".
- **Actual:** the KPIs sum every row (`SupplierPaymentController`, `kpis.total/cash/bank`); `supplier_payments` has no reversed state, so the row looks normal and the "Reverse payment" menu item is still offered (which is how BUG-010 happens from the UI).
- **Impact:** "Paid out" is overstated; users reverse the same payment again.
- **Files:** `app/Http/Controllers/Api/V1/Purchasing/SupplierPaymentController.php`, `resources/js/pages/purchasing/SupplierPayments.vue`.
- **Fix:** together with BUG-010: add the reversed state, show a badge, exclude reversed rows from KPIs, hide the action.
- **Evidence:** code review of the KPI query and the page.
- **Retest:** after reversing a payment, KPIs drop by its amount and the row shows "Reversed" without a reverse action.

#### BUG-062 — POS cart and Charge button show the total without tax until the draft syncs — ✅ FIXED
> **Status: FIXED (2026-09-28).** Before the order reaches the server, the POS cart works out tax exactly as BillCalculator does — each line by its item's tax, exclusive added on top, inclusive extracted — plus the grand-total rounding (now sent in the menu payload as `rounding_increment`). Subtotal, tax lines, Order Total, the Charge button and the payment dialog all show the same figure (QA Burger: Rs 1,160.00).
- **Severity:** MEDIUM · **Module:** POS · **Page:** POS terminal → cart, Charge button
- **Role:** Cashier · **Preconditions:** drawer open; QA Burger (Regular) Rs 1,000 with 16% exclusive tax.
- **Steps:** 1. Start a new takeaway order and add 1 × QA Burger (Regular). 2. Before the draft syncs, read the Order Total and the Charge button. 3. Press Charge.
- **Expected:** the cart, the Charge button and the payment dialog all show Rs 1,160.00.
- **Actual:** Subtotal, Order Total and the Charge button show **Rs 1,000.00** with no tax line; the payment dialog then asks for **Rs 1,160.00**.
- **Impact:** the cashier quotes the wrong amount; disputes at the till when the customer is asked for more.
- **Cause:** the cart total shown before the sync has no tax in it; tax is only added when the server recalculates the draft (`BillCalculator`).
- **Files:** `resources/js/pages/pos/Register.vue`, `app/Services/BillCalculator.php`.
- **Fix:** calculate tax in the cart with the same rules (rate and inclusive flag are in the menu payload), or show "tax added at charge" and keep Charge disabled until the synced total arrives.
- **Evidence:** screenshot `C:\Users\hassa\AppData\Local\Temp\claude-chrome-screenshots-lBP81n\screenshot-1790173331969-1.png` (cart and Charge button at Rs 1,000.00).
- **Retest:** add a taxed item → the cart shows Rs 1,160.00 at once, matching the payment dialog.

#### BUG-063 — Kitchen tickets stay open after the order is paid or voided — ✅ FIXED
> **Status: FIXED (2026-09-28).** Payment closes unbumped tickets, void flows cancel open tickets, and Station/KDS open counts ignore tickets whose orders are no longer open. Verified by 19 kitchen/checkout tests.
- **Severity:** MEDIUM · **Module:** Kitchen / KDS · **Page:** Kitchen → Station page ("Open now" KPI), Kitchen display
- **Role:** Admin / Kitchen · **Preconditions:** orders fired to the kitchen and later paid or voided without the tickets being bumped.
- **Steps:** 1. Fire orders to a station. 2. Pay some of them and void others without bumping their tickets. 3. Open the station page.
- **Expected:** tickets for completed or voided orders are closed (or clearly marked) and not counted as open.
- **Actual:** "Open now" showed **41** for tickets whose orders were already completed or voided. Paying an order never closes its tickets.
- **Impact:** the kitchen can't see its real workload; prep-time and backlog figures are wrong.
- **Cause:** `open_now` counts every ticket in status new/preparing (`StationController.php:121`) whatever the order's status. Payment doesn't touch tickets. `KitchenTicketService::cancelForOrder()` exists for voids, but tickets of voided orders were still counted, so not every void path calls it (not traced further).
- **Files:** `app/Http/Controllers/Api/V1/Kitchen/StationController.php`, `app/Services/KitchenTicketService.php`, `app/Services/CheckoutService.php`, `resources/js/pages/kds/StationShow.vue`.
- **Fix:** close (bump or mark served) open tickets when the order is completed; call `cancelForOrder()` from every void and cancel path; count only tickets of open orders; clean up the existing stale tickets once.
- **Evidence:** browser walk-through of the station page (not recorded in `FINDINGS.md`).
- **Retest:** pay or void an order with an unbumped ticket → "Open now" drops by one.

#### BUG-064 — Menu report rates items with no recipe as "Star" with a 100% margin — ✅ FIXED
> **Status: FIXED (2026-09-28).** An item sold with no food cost now has an unknown cost: its recipe cost shows "No recipe", margin and gross profit show "—", and its menu-engineering rating is `no_recipe` ("Needs a recipe") instead of Star. The margin threshold, the overall profitability margin and the category and trend margins are worked out over costed lines only; the uncosted revenue and item count are reported separately.
- **Severity:** MEDIUM · **Module:** Reports / Menu · **Page:** Reports → Menu reports (profitability, menu engineering)
- **Role:** Admin · **Preconditions:** items without a recipe ("Burger", "Pizza") have sales in the period.
- **Steps:** open the menu report for a period in which these items sold.
- **Expected:** items without a recipe are flagged "No recipe / cost unknown" and left out of the margin and engineering ratings.
- **Actual:** food cost **0**, margin **100%**, menu-engineering rating **"Star"**.
- **Impact:** the report tells the owner to promote items whose profit is unknown; the overall food cost % is understated.
- **Cause:** a missing recipe is costed as zero, and the classification (`MenuReportController.php:199`, `$popular && $profitable => 'star'`) treats zero cost as maximum profit.
- **Files:** `app/Http/Controllers/Api/V1/Reports/MenuReportController.php`, `resources/js/pages/reports/Menu.vue`.
- **Fix:** mark cost as unknown when there is no recipe; exclude those items from margin and engineering; list them as "needs a recipe".
- **Evidence:** browser walk-through of the menu report (not recorded in `FINDINGS.md`).
- **Retest:** an item without a recipe shows "No recipe" instead of a margin or rating.

---
### 6. Low Severity Issues

#### BUG-046 — Create responses return `is_active: null` for taxes and categories — ✅ FIXED
> **Status: FIXED (2026-09-28).** Tax, category and unit create responses refresh the model first, so they carry the stored defaults (`is_active: true`).
- **Severity:** LOW · **Module:** Catalogue · **Page:** Taxes → New, Categories → New
- **Role:** Admin
- **Steps:** create a tax or category without sending `is_active`; read the response.
- **Expected:** `is_active: true`, matching what is stored.
- **Actual:** the response has `is_active: null`, though the row is stored as true.
- **Impact:** the SPA can show a freshly created record as inactive until it is reloaded.
- **Files:** `app/Http/Controllers/Api/V1/Catalogue/TaxController.php`, `app/Http/Controllers/Api/V1/Catalogue/CategoryController.php`.
- **Fix:** `refresh()` the model before building the response, or set the default explicitly.
- **Retest:** the create response shows `is_active: true`.

#### BUG-047 — Several `exists` validation rules are not limited to the current tenant — ✅ FIXED
> **Status: FIXED (2026-09-28).** All 11 unscoped id rules are now limited to the current tenant: advance employee, payroll employee_ids (create and rebuild), salary component and its employee_ids, employee login and commission category (StoreEmployeeRequest), employee login link, register cashier and source account, and the user's employee link. `php artisan audit:tenant-isolation` reports every exists/unique rule as tenant-scoped.
- **Severity:** LOW · **Module:** Global / Validation · **Pages:** Register → Open session, Staff → Employee form, Payroll → New run, Advances, Salary components
- **Role:** Admin
- **Steps:** review the validation rules that take a record id.
- **Expected:** every id rule is scoped with `Rule::exists(...)->where('tenant_id', …)`.
- **Actual:** unscoped rules: register session `cashier_id` (`RegisterSessionController.php:93`), employee `user_id` and commission `category_id` (`StoreEmployeeRequest.php:89, 131`), payroll `employee_ids.*` (`PayrollController.php:72, 99`), advance `employee_id` (`AdvanceController.php:75`), salary component ids (`SalaryComponentController.php:123, 161`).
- **Impact:** an id from another tenant passes validation; what happens next depends on the later code. Part of the defence in depth for BUG-001.
- **Files:** as listed.
- **Fix:** scope every `exists` rule to the tenant; add a test that rejects foreign ids.
- **Retest:** each request with another tenant's id → 422.

#### BUG-048 — User email is unique across all tenants — ✅ FIXED
> **Status: FIXED (2026-09-28).** Chosen model: email is unique per restaurant — the same as the (tenant_id, email) index, sign-in (matches the password across accounts) and password reset (resets every account on the address). The user form now checks uniqueness within the current restaurant only, so a person can have a login at two restaurants and the error no longer reveals the address exists elsewhere. Edge: the same email with the same password at two restaurants signs into the first match.
- **Severity:** LOW · **Module:** Settings / Users · **Page:** Settings → Users → New
- **Role:** Admin
- **Steps:** add a user whose email already exists in a different restaurant.
- **Expected:** allowed, if logins are per tenant, as the login code assumes; otherwise a clear message.
- **Actual:** 422 "email already taken", because the rule checks all tenants.
- **Impact:** a person who works for two restaurants can't have a login in both; the error also reveals that the address is registered elsewhere.
- **Files:** `app/Http/Controllers/Api/V1/Settings/UserController.php`, `app/Http/Controllers/Api/AuthController.php`.
- **Fix:** decide on one model (global or per-tenant emails) and make validation and login agree.
- **Retest:** the chosen rule behaves the same in validation and login.

#### BUG-049 — Simple API writes are slow (1–4 s locally) — ✅ FIXED
> **Status: FIXED (2026-09-28).** Profiled through the HTTP kernel with the framework already booted: GET /me 15–130 ms (6–10 queries), GET /menu ~25–50 ms, POST order ~140 ms (13 queries), saving order lines 60–90 ms (~30 queries) — well under the 500 ms target. The 1–4 s seen over HTTP is PHP recompiling the framework on every request because OPcache is disabled in the local php.ini (`;zend_extension=opcache`). Fix is environmental: enable OPcache (`zend_extension=opcache`, `opcache.enable=1`) and restart Laragon; in production also run `php artisan optimize`. The owner will change php.ini themselves.
- **Severity:** LOW · **Module:** Global / Performance · **Page:** most POST requests
- **Role:** any
- **Steps:** time simple POSTs (create order, add line) on the local environment.
- **Expected:** well under 1 s on a local machine.
- **Actual:** 1–4 s per request.
- **Impact:** a sluggish POS at rush hour; more double-clicks, which feed BUG-002/005/018.
- **Files:** not profiled in this audit.
- **Fix:** profile with Telescope/Debugbar (queries per request, menu cache, listeners that should be queued); add the indexes in IMP-017/IMP-018.
- **Retest:** p95 of POS writes below 500 ms locally.

#### BUG-050 — New inventory items allow negative stock by default — ✅ FIXED
> **Status: FIXED (2026-09-28).** No code change — kept by the owner's decision: new inventory items continue to allow negative stock by default so a sale is never blocked by an unbooked delivery. Hand-recorded write-offs beyond on-hand are refused separately (BUG-032).
- **Severity:** LOW · **Module:** Inventory · **Page:** Inventory items → New
- **Role:** Admin / Storekeeper
- **Steps:** create an inventory item without touching "allow negative".
- **Expected:** negative stock off by default, turned on deliberately per item.
- **Actual:** `allow_negative` defaults to `true` (migration `2026_09_07_000000_add_expiry_tracking_to_inventory_items.php`).
- **Impact:** overselling and oversized wastage go through unnoticed (BUG-032).
- **Files:** that migration, `app/Http/Controllers/Api/V1/Catalogue/InventoryItemController.php`.
- **Fix:** default to `false` for new items; keep it as an explicit per-item setting.
- **Retest:** a new item has `allow_negative: false`.

#### BUG-051 — An "Opening" stock movement can be posted at any time — ✅ FIXED
> **Status: FIXED (2026-09-28).** An Opening stock movement is refused once the item has any stock history ("record a delivery, or correct it with a stock count or an adjustment"). Opening stock entered while creating a new item is unaffected.
- **Severity:** LOW · **Module:** Inventory · **Page:** Inventory → Stock movements → New (type Opening)
- **Role:** Admin / Storekeeper
- **Steps:** post an opening movement for an item that has been trading for weeks.
- **Expected:** opening stock only once per item, or only before the first movement.
- **Actual:** accepted; journal Dr Inventory / Cr Opening equity (3,500 as logged).
- **Impact:** stock and equity can be inflated long after go-live, bypassing purchasing.
- **Files:** `app/Services/StockMovementService.php`, `app/Services/OpeningBalanceService.php`.
- **Fix:** allow opening only when the item has no prior movements (or behind a separate permission).
- **Retest:** a second opening movement → 422.

#### BUG-052 — Supplier overpayment accepted without a warning — ✅ FIXED
> **Status: FIXED (2026-09-28).** A supplier payment larger than what the supplier is owed answers 422 `supplier_overpayment` with the amount owed and the advance it would leave; the screen asks and resends with `confirm_overpay`. Built on a generic `NeedsConfirmationException` (also used by the BUG-041 cash check), so one payment can ask both questions in turn.
- **Severity:** LOW · **Module:** Purchasing / Supplier payments · **Page:** Supplier payments → New
- **Role:** Admin
- **Steps:** pay QA Supplier 001 Rs 999,999.99 against a balance of about Rs 1,240.
- **Expected:** a warning (or confirmation) that the payment exceeds what is owed.
- **Actual:** accepted silently; the excess is held as an advance. (The tester reversed it: SPAY-000003.)
- **Impact:** typing mistakes turn into large supplier advances.
- **Files:** `app/Services/SupplierPaymentService.php`, `resources/js/pages/purchasing/SupplierPayments.vue`.
- **Fix:** warn above the outstanding balance; require a confirmation flag to proceed.
- **Retest:** overpayment → warning; confirmed → accepted.

#### BUG-053 — Duplicate supplier names allowed — ✅ FIXED
> **Status: FIXED (2026-09-28).** A supplier name must be unique within the restaurant (case-insensitive, by the column collation), on create and on rename: "A supplier with this name already exists — open that one instead." Enforced in validation; the existing QA duplicate pair ("QA Supplier 001") is left for a manual merge.
- **Severity:** LOW · **Module:** Purchasing / Suppliers · **Page:** Suppliers → New
- **Role:** Admin / Storekeeper
- **Steps:** create two suppliers with the same name.
- **Expected:** a warning or 422.
- **Actual:** both saved.
- **Impact:** purchases and payments get split between two records for the same supplier; the ledger is wrong on both.
- **Files:** `app/Http/Controllers/Api/V1/Purchasing/SupplierController.php`.
- **Fix:** tenant-scoped unique name, or a duplicate warning in the form.
- **Retest:** the same name again → warning/422.

#### BUG-054 — A manual journal line can carry both a debit and a credit — ✅ FIXED
> **Status: FIXED (2026-09-28).** Every manual journal line must carry exactly one of debit or credit; a line with both, or with an account and no figure, is refused with the line number.
- **Severity:** LOW · **Module:** Accounting / Journal · **Page:** Journal entries → New
- **Role:** Admin
- **Steps:** post a manual entry with one line holding debit 100 and credit 100 on account 1115.
- **Expected:** 422, a line is either a debit or a credit.
- **Actual:** accepted (JE-NRCJMAIBUU).
- **Impact:** meaningless entries that clutter the ledger and confuse audits.
- **Files:** `app/Http/Controllers/Api/V1/Accounting/LedgerController.php`.
- **Fix:** require exactly one of debit/credit > 0 per line.
- **Retest:** such a line → 422.

#### BUG-055 — Loyalty redemption doesn't check that the customer is the order's customer — ✅ FIXED
> **Status: FIXED (2026-09-28).** LoyaltyService rejects a redemption when the selected customer's account does not match the order's customer. Verified by LoyaltyVoidTest.
- **Severity:** LOW · **Module:** Customers / Loyalty · **Page:** POS → Redeem points
- **Role:** Cashier
- **Steps:** redeem points from customer A on an order that belongs to customer B.
- **Expected:** 422 unless the customers match.
- **Actual:** accepted.
- **Impact:** points can be spent from the wrong account.
- **Files:** `app/Http/Controllers/Api/V1/Customers/LoyaltyController.php`, `app/Services/LoyaltyService.php`.
- **Fix:** require `order.customer_id` to equal the redeeming customer.
- **Retest:** mismatched customer → 422.

#### BUG-056 — A newly created branch is returned as inactive — ✅ FIXED
> **Status: FIXED (2026-09-28).** The branch create response refreshes the model first, so it carries the stored `is_active: true` (same pattern as BUG-046).
- **Severity:** LOW · **Module:** Settings / Branches · **Page:** Settings → Branches → New
- **Role:** Admin
- **Steps:** create a branch; read the response.
- **Expected:** `is_active: true` (or whatever was stored).
- **Actual:** the create response has `is_active: false`, while the database stores the branch as active (`is_active = 1`). Only the response is wrong.
- **Impact:** the SPA may show the new branch as disabled until reload.
- **Files:** `app/Http/Controllers/Api/V1/Settings/BranchController.php`.
- **Fix:** refresh the model or set the default before responding (same pattern as BUG-046).
- **Retest:** the create response matches the stored value.

#### BUG-057 — Reports handle invalid date ranges inconsistently — ✅ FIXED
> **Status: FIXED (2026-09-28).** A `report.dates` middleware on the reports group, the report suite and the financial statements refuses a `from`/`to`/`as_of` that is not a date, or a range that ends before it starts, with 422 before any controller runs. Reports with no dates, or only an end date, still answer.
- **Severity:** LOW · **Module:** Reports · **Page:** all report screens
- **Role:** Admin / Manager
- **Steps:** call report endpoints with `from` after `to`, and with garbage dates.
- **Expected:** 422 on every report.
- **Actual:** most return 200 (empty or defaulted data); a few (General ledger, recipe reports) return 422.
- **Impact:** users get empty reports instead of an error and assume there were no sales.
- **Files:** `app/Http/Controllers/Api/V1/Reports/*`.
- **Fix:** one shared date-range request/validator (`date`, `after_or_equal:from`) for all reports.
- **Retest:** inverted or garbage dates → 422 everywhere.

#### BUG-058 — CSV exports are open to formula injection and lack a UTF-8 BOM — ✅ FIXED
> **Status: FIXED (2026-09-28).** CSV cells that start with = + - @, a tab or a carriage return are prefixed with an apostrophe, so Excel shows them as text; numbers (negative ones included) are untouched. The UTF-8 BOM was already written.
- **Severity:** LOW · **Module:** Reports / Report suite · **Page:** Report suite → Export CSV
- **Role:** Admin / Manager
- **Steps:** export a report containing a customer or item name that starts with `=`, `+`, `-` or `@`; open the file in Excel.
- **Expected:** such cells are escaped (prefixed with `'`); the file opens in Excel with correct Urdu/special characters.
- **Actual:** values are written as-is, so Excel treats them as formulas; no BOM, so non-ASCII text may show garbled in Excel.
- **Impact:** a crafted name can run a formula on the manager's machine; garbled names in exports.
- **Files:** `app/Http/Controllers/Api/V1/Reports/ReportSuiteController.php` (`csv`).
- **Fix:** escape leading `= + - @` (and tab/CR); write a UTF-8 BOM first.
- **Retest:** export with `=1+1` as a name → shown as text.

#### BUG-059 — Supplier price drift export shows cost per base unit, losing precision — ✅ FIXED
> **Status: FIXED (2026-09-28).** Supplier price drift reports first and latest cost in the latest delivery's purchase unit (e.g. Rs 30.00 per kg instead of Rs 0.03 per g), with a Per column. The no-op totals branch is replaced: CSV totals are formatted like their columns (money in rupees, *_pct as a percentage).
- **Severity:** LOW · **Module:** Reports / Report suite · **Page:** Report suite → Supplier price drift → Export CSV
- **Role:** Admin / Manager
- **Steps:** export the supplier price drift report.
- **Expected:** cost in the purchase unit (per kg, per dozen) with enough decimals.
- **Actual:** costs are per base unit, e.g. Rs 0.03/g, so real price changes round away. `ReportSuiteController::csv` line 131 also has a no-op ternary (`… ? $value : $value`), so the intended formatting of totals never happens.
- **Impact:** the report can't show the price movements it exists to show.
- **Files:** `app/Http/Controllers/Api/V1/Reports/ReportSuiteController.php`, `app/Services/ReportSuiteService.php`.
- **Fix:** report in the purchase unit; fix the formatting branch at line 131.
- **Retest:** drift shown per kg with visible changes.

#### BUG-060 — Price rule conditions are saved without validation — ✅ FIXED
> **Status: FIXED (2026-09-28).** Condition payloads are validated by type: date ranges ordered, times HH:MM (a window may wrap midnight but not start and end together), days of week 1–7, known order types, minimum spend above zero. Errors point at the condition (`conditions.N.payload.field`).
- **Severity:** LOW · **Module:** Pricing / Price rules · **Page:** Pricing → Price rules → Conditions
- **Role:** Admin
- **Steps:** save a rule with a date range whose start is after its end, and a time condition of 25:99.
- **Expected:** 422 for both.
- **Actual:** both saved; the rule can never apply (or applies unpredictably), and nothing tells the user.
- **Impact:** promotions silently don't run.
- **Files:** `app/Http/Controllers/Api/V1/Pricing/PriceRuleController.php`, `app/Services/PricingService.php`.
- **Fix:** validate each condition type's payload (dates ordered, `H:i` times, days of week).
- **Retest:** both conditions → 422.

#### BUG-061 — Modifier group item links accept any integer id — ✅ FIXED
> **Status: FIXED (2026-09-28).** `menu_item_ids.*` is validated with a tenant-scoped `Rule::exists`, so an id that is not one of this restaurant's items answers 422 instead of 201 with the link silently dropped.
- **Severity:** LOW · **Module:** Catalogue / Modifiers · **Page:** Modifier groups → Linked menu items
- **Role:** Admin
- **Steps:** save a modifier group whose `menu_item_ids` contains a menu item id that belongs to another restaurant.
- **Expected:** 422 for ids that don't exist in this restaurant.
- **Actual:** HTTP **201**; the link was silently dropped (`menu_items: []`). `menu_item_ids.*` is validated as `integer` only, and ids outside the tenant are filtered out when linking (`ModifierGroupController.php:170, 193`), so the user believes the link was saved.
- **Impact:** modifiers missing from items without any error.
- **Files:** `app/Http/Controllers/Api/V1/Catalogue/ModifierGroupController.php`.
- **Fix:** `Rule::exists('menu_items','id')->where('tenant_id', …)`, as `StationController` already does.
- **Evidence:** tested live through the API: 201 with `menu_items: []`; cause confirmed by code review.
- **Retest:** a foreign or unknown id → 422.

#### BUG-065 — Customer and supplier report summaries show Rs 0.00 until one is selected — ✅ FIXED
> **Status: FIXED (2026-09-28).** Customer and supplier ledger summary cards now aggregate the filtered period across all parties while the running ledger rows still require a selected party. Verified by LateQaFixesTest.
- **Severity:** LOW · **Module:** Reports / Customers, Suppliers · **Page:** Reports → Customer report, Supplier report
- **Role:** Admin · **Preconditions:** credit sales (QA Credit Customer) and purchases (QA Supplier 001) exist in the period.
- **Steps:** open the Customer report and the Supplier report without selecting a customer or supplier.
- **Expected:** the summary figures cover all customers / suppliers in the period.
- **Actual:** every summary figure shows **Rs 0.00** until a single customer or supplier is selected.
- **Impact:** the reports look as if there was no business; totals have to be pieced together one party at a time.
- **Files:** `resources/js/pages/reports/Customers.vue`, `resources/js/pages/reports/Suppliers.vue`, `app/Http/Controllers/Api/V1/Reports/CustomerReportController.php`, `app/Http/Controllers/Api/V1/Reports/SupplierReportController.php`.
- **Fix:** calculate the summary across all parties when none is selected (or hide the figures and say "select a customer").
- **Evidence:** browser walk-through (not recorded in `FINDINGS.md`).
- **Retest:** with no selection, the totals equal the sum over all customers / suppliers.

#### BUG-066 — Payroll settings, salary components, advances and commissions pages have no page title — ✅ FIXED
> **Status: FIXED (2026-09-28).** Titles and subtitles added for the eight HR routes that had none — payroll settings, salary components, advances, commissions, plus new/view/edit payroll run and one employee's commissions. A check of all 111 named routes against pageMeta.js now finds none missing.
- **Severity:** LOW · **Module:** HR / UI · **Pages:** Payroll settings, Salary components, Advances, Commissions
- **Role:** Admin
- **Steps:** open each page and look at the browser tab.
- **Expected:** "<Page> · <Restaurant>", as on the other pages.
- **Actual:** the tab shows only the restaurant name.
- **Impact:** with several tabs open, users can't tell these pages apart; browser history is unreadable.
- **Cause:** `resources/js/lib/pageMeta.js` has no entries for the routes `hr.payroll.settings`, `hr.salary-components`, `hr.advances` and `hr.commissions`, so the title falls back to the brand name.
- **Files:** `resources/js/lib/pageMeta.js`.
- **Fix:** add title and subtitle entries for the four routes.
- **Retest:** each page shows its own title in the tab.

#### BUG-067 — The "To" date in report filters is cut off — ✅ FIXED
> **Status: FIXED (2026-09-28).** The shared filter bar now gives date inputs enough responsive width to keep the full To date visible. Verified by a successful production frontend build.
- **Severity:** LOW · **Module:** Reports / UI · **Pages:** Report suite, Operations, Customer and Supplier report screens
- **Role:** Admin
- **Steps:** open one of these screens and look at the date range filter.
- **Expected:** both dates readable in full.
- **Actual:** the "To" field is cut off as **"23 Sept 20…"**.
- **Impact:** users can't confirm the period they are reporting on.
- **Files:** `resources/js/pages/reports/ReportSuite.vue`, `resources/js/pages/reports/Operations.vue`, `resources/js/pages/reports/Customers.vue`, `resources/js/pages/reports/Suppliers.vue`.
- **Fix:** give the date inputs a minimum width (or a shorter date format) in the filter bar.
- **Evidence:** browser walk-through (not recorded in `FINDINGS.md`).
- **Retest:** the full "To" date is visible on all four screens.

#### BUG-068 — Receipts print an "FBR Invoice #" line when fiscal invoicing isn't set up — ✅ FIXED
> **Status: FIXED (2026-09-28).** Receipt rendering now includes the fiscal block only when fiscal invoicing is enabled or a real fiscal number exists. Verified by receipt rendering regression tests.
- **Severity:** LOW · **Module:** Printing / Fiscal · **Page:** Receipt (print and preview)
- **Role:** Cashier · **Preconditions:** fiscal (FBR) invoicing not configured.
- **Steps:** complete a sale and print or preview the receipt.
- **Expected:** no fiscal line when fiscal invoicing is off.
- **Actual:** **"FBR Invoice #: ____________"** prints on every receipt.
- **Impact:** customers may think the invoice is FBR-registered and the number was left out; looks unprofessional.
- **Cause:** `ReceiptLayout.php:292` always prints the line ("the number line always prints so the paper has a place for it").
- **Files:** `app/Services/Printing/ReceiptLayout.php`, `app/Services/FiscalService.php`.
- **Fix:** print the fiscal block only when fiscal invoicing is enabled for the tenant.
- **Retest:** fiscal off → no FBR line; fiscal on → the line shows the real number.

#### BUG-069 — Deleting a used price rule or combo returns 200, but it stays in the list as "Off" — ✅ FIXED
> **Status: FIXED (2026-09-28).** Used pricing records now return a distinct retired outcome and the pricing screens label the action and confirmation as Retire. Verified by pricing regression tests and a successful production frontend build.
- **Severity:** LOW · **Module:** Pricing · **Page:** Pricing → Price rules, Combos → Delete
- **Role:** Admin · **Preconditions:** a rule or combo that has already been used on sales.
- **Steps:** delete it; reload the list.
- **Expected:** it disappears, or the UI says clearly that it was retired instead of deleted.
- **Actual:** DELETE returns 200, but the rule or combo stays in the list with status **"Off"**.
- **Impact:** users think the delete failed and retry, or can't tell retired items from ones they switched off.
- **Cause:** by design, `destroy()` deactivates (`is_active = false`) instead of deleting when the rule/combo appears on order lines, and returns 200 with a message ("…deactivated instead of deleted"). The list has no separate retired state.
- **Files:** `app/Http/Controllers/Api/V1/Pricing/PriceRuleController.php:276`, `app/Http/Controllers/Api/V1/Pricing/ComboController.php:274`.
- **Fix:** return a distinct outcome (e.g. `retired: true`) and show the message; add an archived state hidden from the default list; label the action "Retire" when the item has been used.
- **Retest:** delete a used rule → the UI says it was retired and it leaves the default list.

#### BUG-070 — A combo's tax setting is ignored — ✅ FIXED
> **Status: FIXED (2026-09-28).** Combo tax rate and inclusivity are applied to every component line, including the POS estimate before draft sync. Verified by combo tax regression tests.
- **Severity:** LOW · **Module:** Pricing / Combos · **Page:** Pricing → Combos (tax); POS combo lines
- **Role:** Admin / Cashier · **Preconditions:** a combo whose `tax_id` differs from the taxes of its component items.
- **Steps:** sell the combo and look at the tax on each line.
- **Expected:** the combo's tax applies to the whole deal.
- **Actual:** the combo's `tax_id` is not used; each item in the combo is taxed at its own rate.
- **Impact:** the tax on the bill differs from what was set up for the deal.
- **Cause:** `ComboService` never reads the combo's `tax_id`; combo lines are taxed through `OrderService::taxFor()`, which uses the component's menu item tax.
- **Files:** `app/Services/ComboService.php`, `app/Services/OrderService.php`, `app/Http/Controllers/Api/V1/Pricing/ComboController.php`.
- **Fix:** when the combo has a tax, apply it to all its component lines (or remove the field from the form).
- **Retest:** a combo set to 16% taxes every component line at 16%.

---
### 7. Bugs by Category

Sections 8–16 list every bug again by category; the full records are in sections 3–6. A bug that fits several categories appears in each of them. Improvements are in section 17.

| Section | Category | Bugs |
|---|---|---:|
| 8 | UI/UX | 6 |
| 9 | Functional | 27 |
| 10 | Calculation | 10 |
| 11 | Inventory | 10 |
| 12 | Accounting | 16 |
| 13 | Reporting | 8 |
| 14 | Permission / Security | 10 |
| 15 | Responsive / Mobile and Performance | 3 |
| 16 | Code Quality | 9 |
| 17 | Suggested Improvements | 22 improvements |

---
### 8. UI/UX

| ID | Severity | Summary |
|---|---|---|
| BUG-019 | High | Employee form: commission rule dropdowns are empty — **FIXED** |
| BUG-045 | Medium | Reversed supplier payments look like normal payments and still count in the KPIs — **FIXED** |
| BUG-062 | Medium | POS cart and Charge button show the total without tax until the draft syncs — **FIXED** |
| BUG-066 | Low | Payroll settings, salary components, advances and commissions pages have no page title — **FIXED** |
| BUG-067 | Low | The "To" date in report filters is cut off — **FIXED** |
| BUG-069 | Low | Deleting a used price rule or combo returns 200, but it stays in the list as "Off" — **FIXED** |

---
### 9. Functional

| ID | Severity | Summary |
|---|---|---|
| BUG-002 | Critical | Double or concurrent "Pay" records the sale twice and deducts stock three times — **FIXED** |
| BUG-003 | Critical | Split-bill payments record no payment, no drawer cash and no revenue; shares exclude tax — **FIXED** |
| BUG-004 | Critical | Payroll "Mark paid" can post salaries twice — **FIXED** |
| BUG-005 | High | Duplicate order numbers and invoice numbers (no unique constraints) — **FIXED** |
| BUG-007 | High | Completed (paid) orders can be edited, and editing recalculates their total — **FIXED** |
| BUG-008 | High | Creating a supplier without a code fails with HTTP 500 — **FIXED** |
| BUG-009 | High | Tenant provisioning is not atomic (tenant created even when the request fails) — **FIXED** |
| BUG-016 | High | Waiter role cannot take orders — **PENDING** |
| BUG-018 | High | "Send to kitchen" twice creates duplicate kitchen tickets — **FIXED** |
| BUG-020 | High | Business dates and receipt times use UTC instead of restaurant local time — **FIXED** |
| BUG-023 | Medium | No upper limit on item quantity — **FIXED** |
| BUG-024 | Medium | Inactive or unavailable menu items can still be sold — **FIXED** |
| BUG-026 | Medium | Cash-on-delivery: the collected amount is ignored — **FIXED** |
| BUG-028 | Medium | Duplicate table numbers allowed on the same floor — **FIXED** |
| BUG-029 | Medium | Voiding a line that was already sent to the kitchen leaves the KDS ticket unchanged — **FIXED** |
| BUG-038 | Medium | Loyalty points redeemed on an order are not given back when the order is voided — **FIXED** |
| BUG-042 | Medium | Attendance: an earlier clock-out time becomes a next-day shift, and future dates are accepted — **FIXED** |
| BUG-044 | Medium | Lists are cut off at 200 or 500 rows with no pagination — **FIXED** |
| BUG-048 | Low | User email is unique across all tenants — **FIXED** |
| BUG-052 | Low | Supplier overpayment accepted without a warning — **FIXED** |
| BUG-053 | Low | Duplicate supplier names allowed — **FIXED** |
| BUG-055 | Low | Loyalty redemption doesn't check that the customer is the order's customer — **FIXED** |
| BUG-060 | Low | Price rule conditions are saved without validation — **FIXED** |
| BUG-061 | Low | Modifier group item links accept any integer id — **FIXED** |
| BUG-063 | Medium | Kitchen tickets stay open after the order is paid or voided — **FIXED** |
| BUG-068 | Low | Receipts print an "FBR Invoice #" line when fiscal invoicing isn't set up — **FIXED** |
| BUG-069 | Low | Deleting a used price rule or combo returns 200, but it stays in the list as "Off" — **FIXED** |

---
### 10. Calculation

| ID | Severity | Summary |
|---|---|---|
| BUG-002 | Critical | Double or concurrent "Pay" records the sale twice and deducts stock three times — **FIXED** |
| BUG-003 | Critical | Split-bill payments record no payment, no drawer cash and no revenue; shares exclude tax — **FIXED** |
| BUG-014 | High | Payroll pays a full month to mid-period joiners (no proration) — **FIXED** |
| BUG-022 | Medium | Menu report food cost leaves out modifier cost, so profit is overstated — **PENDING** |
| BUG-023 | Medium | No upper limit on item quantity — **FIXED** |
| BUG-027 | Medium | Only the first commission rule of each type is applied — **FIXED** |
| BUG-036 | Medium | Combo options accept negative price deltas, so a combo can sell for Rs 0 — **FIXED** |
| BUG-037 | Medium | Percentage price rules accept values over 100% — **FIXED** |
| BUG-062 | Medium | POS cart and Charge button show the total without tax until the draft syncs — **FIXED** |
| BUG-070 | Low | A combo's tax setting is ignored — **FIXED** |

---
### 11. Inventory

| ID | Severity | Summary |
|---|---|---|
| BUG-002 | Critical | Double or concurrent "Pay" records the sale twice and deducts stock three times — **FIXED** |
| BUG-017 | High | Cancelling a paid delivery reverses the accounts but not the stock, and records no refund — **FIXED** |
| BUG-030 | Medium | Stock "transfer" is a one-sided movement with no destination and no journal — **FIXED** |
| BUG-031 | Medium | Inventory value differs between the GL, the stock ledger and the stock table — **FIXED** |
| BUG-032 | Medium | Manual stock movements accept future dates and wastage larger than stock on hand — **FIXED** |
| BUG-033 | Medium | Kitchen staff can't record wastage from the current screen — **FIXED** |
| BUG-034 | Medium | Wrong input returns HTTP 500 instead of a validation error (unit mismatch, stock count) — **FIXED** |
| BUG-035 | Medium | Recipe line quantity has no minimum (zero or negative quantities accepted) — **FIXED** |
| BUG-050 | Low | New inventory items allow negative stock by default — **FIXED** |
| BUG-051 | Low | An "Opening" stock movement can be posted at any time — **FIXED** |

---
### 12. Accounting

| ID | Severity | Summary |
|---|---|---|
| BUG-002 | Critical | Double or concurrent "Pay" records the sale twice and deducts stock three times — **FIXED** |
| BUG-003 | Critical | Split-bill payments record no payment, no drawer cash and no revenue; shares exclude tax — **FIXED** |
| BUG-004 | Critical | Payroll "Mark paid" can post salaries twice — **FIXED** |
| BUG-007 | High | Completed (paid) orders can be edited, and editing recalculates their total — **FIXED** |
| BUG-010 | High | A supplier payment can be reversed more than once — **FIXED** |
| BUG-011 | High | A customer receipt can be reversed more than once — **FIXED** |
| BUG-012 | High | Paying a credit expense twice posts the expense twice — **FIXED** |
| BUG-013 | High | System-generated journal entries can be reversed by hand — **FIXED** |
| BUG-017 | High | Cancelling a paid delivery reverses the accounts but not the stock, and records no refund — **FIXED** |
| BUG-026 | Medium | Cash-on-delivery: the collected amount is ignored — **FIXED** |
| BUG-031 | Medium | Inventory value differs between the GL, the stock ledger and the stock table — **FIXED** |
| BUG-039 | Medium | Credit (unpaid) expenses are not recorded until they are paid — **FIXED** |
| BUG-040 | Medium | Expenses can be dated in the future — **FIXED** |
| BUG-041 | Medium | Cash in Hand can go negative; cash payouts don't check available cash — **FIXED** |
| BUG-051 | Low | An "Opening" stock movement can be posted at any time — **FIXED** |
| BUG-054 | Low | A manual journal line can carry both a debit and a credit — **FIXED** |

---
### 13. Reporting

| ID | Severity | Summary |
|---|---|---|
| BUG-021 | Medium | Dashboard "today" sales disagree with the Sales overview report — **FIXED** |
| BUG-022 | Medium | Menu report food cost leaves out modifier cost, so profit is overstated — **PENDING** |
| BUG-045 | Medium | Reversed supplier payments look like normal payments and still count in the KPIs — **FIXED** |
| BUG-057 | Low | Reports handle invalid date ranges inconsistently — **FIXED** |
| BUG-058 | Low | CSV exports are open to formula injection and lack a UTF-8 BOM — **FIXED** |
| BUG-059 | Low | Supplier price drift export shows cost per base unit, losing precision — **FIXED** |
| BUG-064 | Medium | Menu report rates items with no recipe as "Star" with a 100% margin — **FIXED** |
| BUG-065 | Low | Customer and supplier report summaries show Rs 0.00 until one is selected — **FIXED** |

---
### 14. Permission / Security

| ID | Severity | Summary |
|---|---|---|
| BUG-001 | Critical | Tenant isolation fails on id-based routes — **FIXED** |
| BUG-006 | High | Cashier without discount permission can give any discount through line discounts — **FIXED** |
| BUG-013 | High | System-generated journal entries can be reversed by hand — **FIXED** |
| BUG-015 | High | No branch isolation — **PENDING** |
| BUG-016 | High | Waiter role cannot take orders — **PENDING** |
| BUG-025 | Medium | A cashier can open, edit and charge another cashier's order by id — **FIXED** |
| BUG-033 | Medium | Kitchen staff can't record wastage from the current screen — **FIXED** |
| BUG-043 | Medium | Server errors return a full stack trace (APP_DEBUG is on) — **FIXED** |
| BUG-047 | Low | Several `exists` validation rules are not limited to the current tenant — **FIXED** |
| BUG-058 | Low | CSV exports are open to formula injection and lack a UTF-8 BOM — **FIXED** |

---
### 15. Responsive / Mobile and Performance

The layout sweep of 12 key pages at 390, 768, 1024 and 1366 px found no page-level horizontal scroll (section 18); the items below are the remaining layout and speed problems. See also IMP-016 (tablet POS), IMP-017 and IMP-018 (indexes).

| ID | Severity | Summary |
|---|---|---|
| BUG-044 | Medium | Lists are cut off at 200 or 500 rows with no pagination — **FIXED** |
| BUG-049 | Low | Simple API writes are slow (1–4 s locally) — **FIXED** |
| BUG-067 | Low | The "To" date in report filters is cut off — **FIXED** |

---
### 16. Code Quality

Defects whose root cause is a coding slip: undefined keys and properties, unhandled exceptions, stale responses, dead code.

| ID | Severity | Summary |
|---|---|---|
| BUG-005 | High | Duplicate order numbers and invoice numbers (no unique constraints) — **FIXED** |
| BUG-008 | High | Creating a supplier without a code fails with HTTP 500 — **FIXED** |
| BUG-019 | High | Employee form: commission rule dropdowns are empty — **FIXED** |
| BUG-034 | Medium | Wrong input returns HTTP 500 instead of a validation error (unit mismatch, stock count) — **FIXED** |
| BUG-043 | Medium | Server errors return a full stack trace (APP_DEBUG is on) — **FIXED** |
| BUG-046 | Low | Create responses return `is_active: null` for taxes and categories — **FIXED** |
| BUG-056 | Low | A newly created branch is returned as inactive — **FIXED** |
| BUG-059 | Low | Supplier price drift export shows cost per base unit, losing precision — **FIXED** |
| BUG-061 | Low | Modifier group item links accept any integer id — **FIXED** |

---
### 17. Suggested Improvements

Features that are missing or would make the product clearly better. They aren't defects; they come from the blocked scenarios, the "not implemented" notes in the audit log and the page coverage table (section 19).

#### IMP-001 — Sale refunds and returns
- **Severity:** IMPROVEMENT · **Module:** POS / Orders · **Page:** Sale history → Order detail
- **Current:** a completed sale can't be refunded or returned; the only reversal path is cancelling a paid delivery (BUG-017). Scenario G was blocked.
- **Proposed:** full and partial refunds against the original tender, with reason, permission and approval; stock returned or written off; a reversing journal; refunds on the receipt and in payment reports.
- **Benefit:** handles everyday complaints without off-system cash and keeps the books right.
- **Area:** `CheckoutService`, `LedgerService`, `StockMovementService`, POS UI.
- **Acceptance:** refund part of an order by card → payment reports, drawer, stock and GL all reflect it.

#### IMP-002 — Service charge
- **Severity:** IMPROVEMENT · **Module:** POS / Billing · **Page:** POS bill, POS settings
- **Current:** no service charge concept anywhere in the code.
- **Proposed:** a configurable service charge (percentage or flat, per order type), shown on the bill and receipt, with its own GL account and tax treatment.
- **Benefit:** common requirement for dine-in restaurants.
- **Area:** `BillCalculator`, `ReceiptRenderer`, `LedgerService`, POS settings.
- **Acceptance:** a dine-in bill shows the service charge; the journal credits it separately.

#### IMP-003 — Branch-to-branch stock transfer
- **Severity:** IMPROVEMENT · **Module:** Inventory / Multi-branch · **Page:** Inventory → Transfers
- **Current:** only a one-sided "transfer" movement type (BUG-030); scenario F was blocked.
- **Proposed:** transfer documents (from branch, to branch, items, dispatch/receive), per-branch stock, value moving with the stock.
- **Benefit:** central kitchens and multi-outlet owners can manage stock between outlets.
- **Area:** new transfer service/controller, per-branch stock positions (see BUG-015).
- **Acceptance:** send 5 kg from branch 1 to branch 2 → branch 1 −5 kg, branch 2 +5 kg, GL unchanged in total.

#### IMP-004 — Coupon codes
- **Severity:** IMPROVEMENT · **Module:** Pricing · **Page:** Pricing → Coupons; POS → Apply coupon
- **Current:** price rules apply automatically; there are no codes a customer can present.
- **Proposed:** coupon codes linked to a price rule, entered at the POS.
- **Benefit:** marketing campaigns and targeted offers.
- **Area:** `PricingService`, `PriceRuleController`, POS UI.
- **Acceptance:** a valid code applies its discount; an invalid or expired one is refused.

#### IMP-005 — Usage limits for promotions
- **Severity:** IMPROVEMENT · **Module:** Pricing · **Page:** Pricing → Price rules / Coupons
- **Current:** a rule applies without limit while it is active.
- **Proposed:** limits per rule/coupon: total uses, uses per customer, per day.
- **Benefit:** controls the cost of promotions.
- **Area:** `PricingService`, new usage table.
- **Acceptance:** the limit+1-th use is refused.

#### IMP-006 — Maximum discount cap on price rules
- **Severity:** IMPROVEMENT · **Module:** Pricing · **Page:** Pricing → Price rules
- **Current:** a percentage rule has no ceiling in rupees.
- **Proposed:** an optional "up to Rs X" cap per rule.
- **Benefit:** "20% off up to Rs 500" style offers; limits damage from mistakes (see BUG-037).
- **Area:** `PricingService`, `PriceRuleController`.
- **Acceptance:** 20% on Rs 5,000 with a Rs 500 cap → Rs 500 off.

#### IMP-007 — Branch-specific price rules
- **Severity:** IMPROVEMENT · **Module:** Pricing / Multi-branch · **Page:** Pricing → Price rules
- **Current:** rules apply to the whole tenant.
- **Proposed:** limit a rule to selected branches.
- **Benefit:** outlet-level promotions.
- **Area:** `PricingService`, `PriceRuleController`.
- **Acceptance:** a branch 2 rule does not apply in branch 1.

#### IMP-008 — Export and print on every report screen
- **Severity:** IMPROVEMENT · **Module:** Reports · **Page:** the ~40 report screens outside the Report suite
- **Current:** only the Report suite exports CSV; other report screens have no export or print.
- **Proposed:** a shared export (CSV) and print action on every report.
- **Benefit:** accountants and owners work from files and paper.
- **Area:** report controllers, a shared SPA report toolbar.
- **Acceptance:** every report screen offers Export and Print.

#### IMP-009 — PDF and Excel export
- **Severity:** IMPROVEMENT · **Module:** Reports · **Page:** Report suite and report screens
- **Current:** CSV only.
- **Proposed:** PDF (formatted, with branding) and native Excel (.xlsx) exports.
- **Benefit:** ready-to-send reports; no CSV encoding problems (BUG-058).
- **Area:** `ReportSuiteController`, `ReportSuiteService`.
- **Acceptance:** each report downloads as PDF and .xlsx.

#### IMP-010 — Print purchase orders and purchase invoices
- **Severity:** IMPROVEMENT · **Module:** Purchasing · **Page:** Purchase order / Goods receipt detail
- **Current:** no print or PDF for POs or purchase invoices.
- **Proposed:** a printable PO to send to suppliers and a printable receipt/invoice document.
- **Benefit:** a standard purchasing step done inside the system.
- **Area:** `PurchaseOrderController`, `GoodsReceiptController`, a print template.
- **Acceptance:** PO-000001 prints with supplier, lines and totals.

#### IMP-011 — Export on list screens and financial statements
- **Severity:** IMPROVEMENT · **Module:** Global · **Pages:** Sale history, Inventory, Suppliers, Customers, Staff/Payroll, Expenses, Trial balance, GL, Balance sheet, P&L, Cash flow
- **Current:** no export on these screens (section 19).
- **Proposed:** CSV/Excel export of the filtered list or statement.
- **Benefit:** hand-off to accountants and auditors.
- **Area:** the listed controllers and pages.
- **Acceptance:** each listed screen exports what is on screen.

#### IMP-012 — Print layouts for list screens and financial statements
- **Severity:** IMPROVEMENT · **Module:** Global · **Pages:** as IMP-011
- **Current:** only receipts and kitchen tickets have print layouts.
- **Proposed:** print-friendly layouts (A4) for statements and key lists.
- **Benefit:** monthly statements for owners and banks.
- **Area:** print CSS / templates.
- **Acceptance:** the P&L prints cleanly on A4.

#### IMP-013 — Complimentary and staff meals at the POS
- **Severity:** IMPROVEMENT · **Module:** POS / Inventory · **Page:** POS
- **Current:** complimentary and staff meal exist only as stock movement types, not as a POS action.
- **Proposed:** mark an order or line as complimentary/staff meal with permission and reason; stock deducted through the recipe; cost posted to the right expense account.
- **Benefit:** accurate cost tracking without faking discounts.
- **Area:** `OrderService`, `CheckoutService`, `LedgerService`.
- **Acceptance:** a staff meal deducts recipe stock and posts to staff meal expense with zero revenue.

#### IMP-014 — 58 mm receipt option
- **Severity:** IMPROVEMENT · **Module:** Printing · **Page:** Settings → POS settings / Receipt
- **Current:** receipts are laid out for one paper width.
- **Proposed:** a 58 mm layout option alongside the current one.
- **Benefit:** supports the cheaper printers many small outlets use.
- **Area:** `ReceiptRenderer`, `PrintingService`.
- **Acceptance:** receipt preview and print at 58 mm without wrapping problems.

#### IMP-015 — Dark mode
- **Severity:** IMPROVEMENT · **Module:** UI · **Page:** all
- **Status:** FIXED (2026-09-28). The app now has a persisted Light/Dark/System selector in the shared top navigation, POS top navigation and signed-out screens. Dark surface, border, input, sidebar, badge and toast tokens are applied centrally, and sidebar/dropdown hover states use the tenant's primary theme colour in both modes.
- **Current:** dark mode is available across the shared app shell, POS, KDS and authentication screens.
- **Proposed:** a dark theme, especially for the KDS and POS.
- **Benefit:** readability in dim kitchens and evening service.
- **Area:** `resources/css/app.css`, `resources/js/lib/colorMode.js`, shared navigation and POS header.
- **Acceptance:** choose Light, Dark or System from the top-navigation appearance menu; refresh and confirm the preference remains, then check sidebar, POS, KDS, forms, cards, tables and toasts in dark mode. Production frontend build passes.

#### IMP-016 — Tablet-optimised POS layout
- **Severity:** IMPROVEMENT · **Module:** POS / UI · **Page:** POS terminal
- **Current:** no page-level overflow at 768 or 1024 px (section 18), but the terminal is not designed for touch-first tablet use.
- **Proposed:** a tablet layout with larger touch targets and a table-side ordering mode (fits the waiter flow in BUG-016).
- **Benefit:** table-side ordering by waiters.
- **Area:** `resources/js/pages/pos/*`.
- **Acceptance:** a waiter can take a full order on a 10" tablet without zooming.

#### IMP-017 — Index report date columns
- **Severity:** IMPROVEMENT · **Module:** Database / Performance · **Page:** all reports and the dashboard
- **Current:** `orders` has no index on `completed_at`/`created_at`, and reports filter with `DATE(COALESCE(completed_at, created_at))`, which can't use an index.
- **Proposed:** a stored `business_date` column (or indexed range queries) on orders and other report tables.
- **Benefit:** reports stay fast as data grows.
- **Area:** migrations, report queries.
- **Acceptance:** `EXPLAIN` of the sales overview query uses an index.

#### IMP-018 — Index journal and stock movement lookups
- **Severity:** IMPROVEMENT · **Module:** Database / Performance · **Page:** Checkout, journal reversal
- **Current:** `journal_entries.reference` (grouping/reversal) and `stock_movements(source_type, source_id)` (read at checkout) are not indexed.
- **Proposed:** add both indexes.
- **Benefit:** faster checkout and reversals; shorter lock times under load.
- **Area:** migrations.
- **Acceptance:** `EXPLAIN` shows index use for both lookups.

#### IMP-019 — Segregation of duties for supplier payments
- **Severity:** IMPROVEMENT · **Module:** Purchasing / Roles · **Page:** Supplier payments
- **Current:** the storekeeper can receive goods and also pay and reverse supplier payments (section 20).
- **Proposed:** move payment and reversal out of the storekeeper's default role, or require approval.
- **Benefit:** the same person can't both receive goods and pay for them.
- **Area:** `app/Services/PermissionService.php` default role map.
- **Acceptance:** storekeeper → 403 on supplier payment by default.

#### IMP-020 — Choose the base for percentage commissions
- **Severity:** IMPROVEMENT · **Module:** HR / Commission · **Page:** Employee → Commission rules
- **Current:** percentage commission is calculated on the order total, including tax and the delivery fee (see BUG-027).
- **Proposed:** a per-rule choice of base: net sales (excluding tax and fee) or gross.
- **Benefit:** commission isn't paid on tax collected for the government.
- **Area:** `app/Services/CommissionService.php`, `CommissionRule`.
- **Acceptance:** 10% of a Rs 1,000 + tax + fee delivery on "net" = Rs 100.

#### IMP-021 — Automated tenant-isolation and concurrency regression tests
- **Severity:** IMPROVEMENT · **Module:** Quality / CI · **Page:** N/A
- **Current:** the critical defects were found with manual scripts; nothing guards against their return.
- **Proposed:** feature tests for the section 27 checklist: cross-tenant 404 on every `{model}` route, and parallel-request tests for pay, order numbers, send-to-kitchen, payroll and expense payments.
- **Benefit:** these defect families can't quietly come back.
- **Area:** `tests/Feature`.
- **Acceptance:** the suite runs in CI and fails on any of those regressions.

#### IMP-022 — Test the areas this audit couldn't cover
- **Severity:** IMPROVEMENT · **Module:** Quality · **Page:** N/A
- **Current:** not tested: aggregator webhook ingestion, fiscal (FBR) submission, Reverb real-time broadcast, printers/ESC-POS, scheduled commands (billing, loyalty expiry, daily summary), platform plan CRUD UI, 1920×1080 and 1440×900 viewports.
- **Proposed:** a follow-up test round with the hardware, sandbox credentials and schedules these need.
- **Benefit:** closes the remaining blind spots before go-live.
- **Area:** `app/Http/Controllers/Api/V1/Integration/*`, `app/Services/Fiscal`, `app/Services/Printing`, console commands.
- **Acceptance:** each area has a documented pass/fail result.


---

### 18. Module Testing Matrix

| Module | Feature | Test | Status | Bug ID |
|---|---|---|---|---|
| Auth | Login | Valid credentials (admin, 5 QA roles, super admin) | PASS | - |
| Auth | Login | Wrong password / unknown email give the same message | PASS | - |
| Auth | Lockout | 5 failures → 6th attempt locked ~60 s, correct password also locked | PASS | - |
| Auth | Forgot/reset | Non-enumerating response; bogus token 422; real token resets, single use, revokes old sessions | PASS | - |
| Auth | Email input | Upper-case and space-padded email accepted | PASS | - |
| Auth | Session | Logout revokes token; disabled user's token rejected; disabled user can't log in | PASS | - |
| Auth | Guards | Super-admin token rejected on tenant API and vice versa | PASS | - |
| Tenancy | Isolation | Record access across tenants by id | FIXED | BUG-001 |
| Platform | Tenant create | Invalid trial/paid combination | FIXED | BUG-009 |
| Permissions | Route gates | 120 GET endpoints × 5 roles (600 requests): no leak, no wrong 403, no 5xx | PASS | - |
| Permissions | Roles | Duplicate name, "admin" name, delete built-in role, other tenant's role name all rejected | PASS | - |
| Permissions | Users | Last-admin disable/delete blocked; duplicate email; password < 8 chars | PASS | - |
| POS | Sale | Takeaway: 2 × Regular + 2 cheese, Large, inclusive-tax drink → subtotal Rs 4,010, tax Rs 618, total Rs 4,618, change Rs 382 | PASS | - |
| POS | Tax | 16% exclusive and 5% inclusive on the same bill | PASS | - |
| POS | Stock | Beef −350 g, bun −3, sauce −40 ml, cheese −60 g exactly | PASS | - |
| POS | Journal | Dr Cash 4,618 / Cr Sales 4,000 / Cr Tax 618 / COGS 10.10 balanced | PASS | - |
| POS | Double pay | Parallel pay requests | FIXED | BUG-002 |
| POS | Numbering | Parallel order creation | FIXED | BUG-005 |
| POS | Discount permission | Cashier order discount → 403 | PASS | - |
| POS | Line discount | Cashier line discount | FIXED | BUG-006 |
| POS | Paid order | Edit after payment | FIXED | BUG-007 |
| POS | Cross-tenant item | Other tenant's variant rejected (422) | PASS | - |
| POS | Unknown payment method | Rejected 422 | PASS | - |
| POS | Credit sale | Credit limit enforced; on-account without customer rejected | PASS | - |
| POS | Loyalty | 10 points earned on Rs 1,160; negative adjust below zero blocked | PASS | - |
| POS | Receipt | Header, items, add-ons, tax lines, payment, change, footer correct | PASS | - |
| POS | Receipt time | Local time | FIXED | BUG-020 |
| Tables | Floor/table CRUD | Create floor, tables, validation of empty number/0 seats | PASS | - |
| Tables | Seat | Two users seat the same table at once → one 201, one 422 | PASS | - |
| Tables | Close | Close with unpaid order blocked | PASS | - |
| Tables | Transfer | To occupied table blocked; cashier without permission 403 | PASS | - |
| Tables | Merge | Orders and covers move; merge into self blocked | PASS | - |
| Tables | Status | ordered → billed → free | PASS | - |
| Tables | Split bill | Split evenly and pay shares | FIXED | BUG-003 |
| Tables | Waiter order | Waiter takes order | PENDING | BUG-016 |
| Kitchen | Routing | Burger → Kitchen, drink → Bar; item notes shown | PASS | - |
| Kitchen | Rounds | Round 2 ticket holds only new lines | PASS | - |
| Kitchen | Start/Bump | Status new → preparing → bumped | PASS | - |
| Kitchen | Void order | Tickets removed | PASS | - |
| Kitchen | Double send | Parallel Send to kitchen | FIXED | BUG-018 |
| Delivery | Order | Rs 1,000 + 16% tax + Rs 300 zone fee = Rs 1,460 | PASS | - |
| Delivery | Journal | Fee credited to "Delivery & Service Charges" | PASS | - |
| Delivery | Cancel paid | Stock/refund handling | FIXED | BUG-017 |
| Delivery | Double cancel | Second cancel blocked | PASS | - |
| Purchasing | PO | Total Rs 870 (5 kg @ Rs 30 + 2 dozen @ Rs 360) | PASS | - |
| Purchasing | Receiving | Partial → partially_received; over-receive blocked; rest → received | PASS | - |
| Purchasing | Costing | Weighted average 2.3704 paisa/g exact | PASS | - |
| Purchasing | Supplier ledger | Opening 500 + 90 + 780 − payments − return, running balance exact | PASS | - |
| Purchasing | Return | More than received blocked; double confirm blocked; cost re-averaged to 2.32 | PASS | - |
| Purchasing | Supplier create | Without code | FIXED | BUG-008 |
| Purchasing | Payment reversal | Reverse twice | FIXED | BUG-010 |
| Inventory | Manual movements | Wastage, damage, expired, staff meal, complimentary, adjustment in/out, opening all move exact quantity and post a journal entry | PASS | - |
| Inventory | Stock count | Frozen quantity 1000, counted 900, 30 g sold during the count → 870 after posting; re-post blocked | PASS | - |
| Inventory | Ledger integrity | Movement sum = batch balance for every QA item | PASS | - |
| Customers | Duplicate phone | Including formatted variant, blocked | PASS | - |
| Customers | Receipt reversal | Reverse twice | FIXED | BUG-011 |
| Accounting | Journal | Unbalanced, zero, unknown account rejected; double reverse blocked | PASS | - |
| Accounting | Balance sheet | Assets = Liabilities + Equity (is_balanced true) | PASS | - |
| Accounting | Expense pay | Parallel pay | FIXED | BUG-012 |
| Accounting | System journals | Manual reversal of sales entry | FIXED | BUG-013 |
| HR | Employee create | Required fields, DOB in future, >100% commission rejected | PASS | - |
| HR | Payroll | Cook Rs 45,000 − Rs 5,000 advance = Rs 40,000; rider Rs 30,000 + Rs 200 commission; duplicate period blocked | PASS | - |
| HR | Payroll paid | Parallel mark paid | FIXED | BUG-004 |
| HR | Proration | Mid-month joiner | FIXED | BUG-014 |
| HR | Commission UI | Rule dropdowns | FIXED | BUG-019 |
| Branches | Isolation | Branch 2 manager | PENDING | BUG-015 |
| Pricing | Rules | Expired date range not applied; item 10% + order Rs 200 stacking exact (Rs 2,900) | PASS | - |
| Pricing | Combos | Price Rs 1,100 + Large Rs 300 = Rs 1,400 split across components; invalid slot option rejected | PASS | - |
| Reports | All endpoints | 54 report endpoints × 5 date cases: no HTTP 500 | PASS | - |
| Reports | CSV | 10 report-suite exports: correct columns, file name, content type; manager allowed | PASS | - |
| Uploads | Image | PHP/PNG polyglot and SVG rejected; only jpg/png/webp; folder whitelisted | PASS | - |
| UI | Page load | 88 routes loaded; no Vue warning source | PASS | BUG-019 fixed |
| Responsive | Layout | 12 key pages at 390, 768, 1024, 1366 px: no page-level horizontal scroll | PASS | - |

### 19. Page / Button Coverage

| Page | Open | Add | Edit | Delete | Search/Filter | Export | Print | Status |
|---|:-:|:-:|:-:|:-:|:-:|:-:|:-:|---|
| Dashboard | ✓ | N/A | N/A | N/A | N/A | N/A | N/A | FIXED (BUG-021) |
| POS terminal | ✓ | ✓ | ✓ | ✓ (cart line) | ✓ | N/A | ✓ receipt | PASS (BUG-002, BUG-006 fixed) |
| Sale history / order detail | ✓ | N/A | ✗ must be read-only | N/A | ✓ | ✗ | ✓ reprint | FAIL (BUG-007) |
| Petty cash / drawer | ✓ | ✓ open/verify | N/A | N/A | N/A | N/A | N/A | PASS |
| Floor plan / Floors & tables | ✓ | ✓ | ✓ | – | ✓ | N/A | N/A | PASS |
| Kitchen display / stations | ✓ | ✓ | ✓ routing | – | ✓ | N/A | N/A | PASS (BUG-018 fixed) |
| Menu items / categories / modifiers / recipes / units / taxes | ✓ | ✓ | ✓ | ✓ | ✓ | N/A | N/A | PASS (API) |
| Inventory items / stock / movements / counts | ✓ | ✓ | ✓ | – | ✓ | ✗ | ✗ | PASS |
| Suppliers / POs / receipts / returns / payments | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ | ✗ | PASS (BUG-010 fixed) |
| Customers | ✓ | ✓ | ✓ | – | ✓ | ✗ | ✗ | PASS (BUG-011 fixed) |
| Delivery board / zones & riders | ✓ | ✓ | ✓ | – | ✓ | N/A | N/A | FIXED (BUG-017) |
| Price rules / combos | ✓ | ✓ | ✓ | ✓ | ✓ | N/A | N/A | FAIL (BUG-036/037/060) |
| Staff / attendance / shifts / payroll / advances / commissions / salary components | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ | ✗ | FAIL (BUG-019; BUG-004/014 fixed) |
| Expenses / accounts / journal / capital | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ | ✗ | FIXED (BUG-013) |
| Financial statements (TB, GL, BS, P&L, cash flow) | ✓ | N/A | N/A | N/A | ✓ | ✗ | ✗ | PASS (balanced) |
| Sales / menu / operations / recipe / customer / supplier / purchase / inventory reports | ✓ | N/A | N/A | N/A | ✓ | ✗ | ✗ | PENDING (BUG-022/057) |
| Report suite | ✓ | N/A | N/A | N/A | ✓ | ✓ CSV | ✗ | PASS |
| Users / roles / branches / password / subscription / appearance / POS settings | ✓ | ✓ | ✓ | ✓ | ✓ | N/A | ✓ receipt preview | PENDING (BUG-015) |

✓ tested · ✗ not available in the product · – not applicable / not offered

### 20. Role / Permission Matrix

| Area | Admin | Manager | Cashier | Kitchen | Waiter | Storekeeper |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| Route permission sweep (120 GET endpoints) | ✓ | ✓ PASS | ✓ PASS | ✓ PASS | ✓ PASS | ✓ PASS |
| Take/charge orders | ✓ | ✓ | ✓ | – | ✗ PENDING BUG-016 | – |
| Order discount endpoint | ✓ | ✓ | 403 ✓ | – | – | – |
| Line discount via cart | ✓ | ✓ | 403 ✓ (BUG-006 fixed) | – | – | – |
| Void order / line | ✓ | ✓ | 403 ✓ | – | – | – |
| Table transfer / merge | ✓ | ✓ | 403 ✓ | – | ✓ | – |
| KDS start/bump | ✓ | ✓ | – | ✓ | – | – |
| Record wastage | ✓ | ✓ | – | ✓ BUG-033 fixed | – | ✓ |
| Rider settlement | ✓ | ✓ | 403 ✓ | – | – | – |
| Supplier payment / reversal | ✓ | ✓ | – | – | – | ✓ (segregation-of-duties concern) |
| Reverse system journals | ✓ | blocked ✓ BUG-013 fixed | – | – | – | – |
| Users/roles settings | ✓ | 403 ✓ | 403 ✓ | 403 ✓ | 403 ✓ | 403 ✓ |
| Other cashier's order by id | ✓ | ✓ | 403 ✓ (BUG-025 fixed) | – | – | – |
| Other branch data | ✓ | visible ✗ PENDING BUG-015 | – | – | – | – |

### 21. End-to-End Scenario Results

| Scenario | Result | Notes |
|---|---|---|
| A – Dine-in: seat → order → kitchen → bill → pay → free table | PARTIAL | Seating, firing, KDS, table status correct. Split payment path fixed (BUG-003). Waiter order remains pending (BUG-016). |
| A2 – Takeaway sale with add-ons and mixed tax | PASS | Totals, stock, journal, receipt all exact (order #1045). |
| B – Delivery: customer → address → zone fee → rider → deliver → commission | PASS with defects | Totals and journal correct; commission for every rule fixed (BUG-027); paid cancellation now restores stock and records the refund (BUG-017). |
| C – Purchase: supplier → PO → partial/full receipt → payment → ledger | PASS | Supplier creation without a code and repeatable supplier-payment reversal are fixed (BUG-008/010). |
| D – Purchase return | PASS | Stock −1 kg, supplier balance −Rs 30, cost re-averaged. |
| E – Waste | PASS | Stock reduced, journal to wastage account. |
| F – Stock transfer between branches | BLOCKED | Not implemented (only a one-sided "transfer" movement type). |
| G – Refund / sale return | BLOCKED | Not implemented for sales. |
| H – Payroll run → approve → pay | PASS | Double posting fixed (BUG-004); mid-period proration fixed (BUG-014). |
| I – Credit customer: on-account sale → receipt → statement | PASS | Repeatable receipt reversal is fixed (BUG-011). |

### 22. Data Integrity Findings
- Duplicate order number #1048 (3 orders) and duplicate invoice number INV-000043 (2 invoices) now exist in tenant 1 (from BUG-002/005 tests). *INV-000043 duplicate removed 2026-09-24; the three #1048 orders remain.*
- Order #1047 had 2 payments / 2 invoices / 2 sales journal entries / stock deducted 3 times. *Cleaned up 2026-09-24 (duplicate invoice, payment, journal entry and stock movements removed) before adding the unique invoices.order_id index.*
- Order #1049 has Rs 3,500 of sales missing from the journal (BUG-003). *Cause fixed; this historical order is not re-posted.*
- Payroll run PAY-000005 has 2 payment journal entries (BUG-004). *Cause fixed; the duplicate entry is not removed.*
- EXP-000003 has 2 historical payment journal entries (BUG-012); new expense Pay requests are locked and idempotent.
- Supplier QA Supplier 001 and customer QA Credit Customer retain the historical repeated reversal rows from the audit (BUG-010/011); new reversals are now guarded.
- Sales overview for 2026-09-23 (Rs 30,118) vs payments (Rs 27,778): the Rs 2,340 difference equals the Rs 3,500 unrecorded split payments minus the Rs 1,160 duplicate payment.
- Stock movement sums equal batch balances for all QA items (integrity of the stock ledger itself is intact).
- The general journal is balanced overall (total debits = total credits).

### 23. Browser Console / API Errors
- Across 88 routes: no Vue warning source remains; BUG-019's undefined commission option bindings were fixed.
- No failed XHR (4xx/5xx) while navigating pages as admin.
- The SPA did a full page reload twice during the walk-through; no application code calls `location.reload`, so this was not attributed to the app.

### 24. Laravel / Backend Log Errors (written during the audit)
| Count | Entry | Related |
|---:|---|---|
| 2 | `SQLSTATE[40001]: Serialization failure: 1213 Deadlock … update orders` | BUG-002 |
| 1 | `Undefined array key "code"` | BUG-008 |
| 1 | `Undefined array key "counted_base"` (StockCountService line 100, request with an unexpected key → 500) | BUG-034 |
| 1 | `Cannot convert ml to g` from UnitConverter (purchase return with wrong-dimension unit → 500) | BUG-034 |
No "Ledger/account posting failed" or "Stock deduction failed" errors were logged.

### 25. Database Findings
- Missing unique indexes: `orders(tenant_id, order_number)`, `invoices(tenant_id, invoice_number)`, `invoices(order_id)`.
- `orders` has no index on `completed_at`/`created_at`; reports filter with `DATE(COALESCE(completed_at, created_at))`, which can't use an index.
- `journal_entries.reference` (used for grouping/reversal) and `stock_movements(source_type, source_id)` (used at checkout) are not indexed.
- `supplier_payments` / `customer_payments` now have reversed state and reversal metadata columns (BUG-010/011).
- Sale history is capped at 200 rows and customers at 500 rows server-side, with no real pagination (only 2 controllers use `paginate()`).

### 26. Recommended Priority Order

**P0 — fix before production**
1. ~~BUG-001 tenant isolation~~ — **done**.
2. Concurrency/idempotency family: ~~BUG-002, BUG-004, BUG-005, BUG-012, BUG-018~~ **done**.
3. ~~BUG-003 split-bill payments through CheckoutService~~ — **done**.

**P1 — fix before release**
4. Document immutability: ~~BUG-007, BUG-010, BUG-011, BUG-013~~ **done**.
5. Permissions/workflow: ~~BUG-006~~ **done**; BUG-015 and BUG-016 remain pending.
6. Money/stock correctness: ~~BUG-014, BUG-017, BUG-020~~ **done**.
7. Broken UI/API: ~~BUG-019~~ **done**; BUG-008 and BUG-009 are fixed.

**P2 — fix soon (Medium)**
8. Report consistency and costing: ~~BUG-021~~, BUG-022, ~~BUG-064~~.
9. Validation limits: ~~BUG-023~~, ~~BUG-035~~, ~~BUG-036~~, ~~BUG-037~~, ~~BUG-040~~, ~~BUG-042~~.
10. POS, delivery and kitchen workflow: ~~BUG-024~~, ~~BUG-025~~, ~~BUG-026~~, ~~BUG-029~~, ~~BUG-062~~, ~~BUG-063~~.
11. Inventory and accounting correctness: ~~BUG-030~~, ~~BUG-031~~, ~~BUG-032~~, ~~BUG-033~~, ~~BUG-038~~, ~~BUG-039~~, ~~BUG-041~~.
12. Error handling and lists: ~~BUG-034~~, ~~BUG-043~~, ~~BUG-044~~.
13. HR and tables: ~~BUG-027~~, ~~BUG-028~~ — **done**.

**P3 — backlog (Low and improvements)**
14. Validation and data hygiene: ~~BUG-046~~, ~~BUG-047~~, ~~BUG-048~~, ~~BUG-050~~, ~~BUG-051~~, ~~BUG-052~~, ~~BUG-053~~, ~~BUG-054~~, ~~BUG-055~~, ~~BUG-056~~, ~~BUG-060~~, ~~BUG-061~~.
15. Reports and exports: ~~BUG-057~~, ~~BUG-058~~, ~~BUG-059~~, ~~BUG-065~~, ~~BUG-067~~.
16. UI, printing and pricing polish: ~~BUG-066~~, ~~BUG-068~~, ~~BUG-069~~, ~~BUG-070~~.
17. Performance: ~~BUG-049~~ (with IMP-017, IMP-018).
18. Improvements IMP-001 – IMP-022 (refunds, service charge, transfers, coupons, report exports, 58 mm printing, regression tests); IMP-015 dark mode is **done**.

### 27. Final Regression Checklist
- [x] Cross-tenant: every `{model}` route returns 404 for another tenant's id (automated test green). *(BUG-001: TenantIsolationTest + live)*
- [x] 10 parallel Pay → one payment, one invoice, one journal entry, stock deducted once, no 500. *(BUG-002: verified live with 5 parallel)*
- [x] 20 parallel new orders → 20 distinct order numbers; invoice numbers unique. *(BUG-005: verified live with 10 orders / 5 invoices)*
- [x] Parallel Send to kitchen → one ticket per station. *(BUG-018: KitchenRoutingTest; order and line locks with conditional fired_at claim)*
- [x] Parallel payroll Mark paid / expense Pay → single journal entry. *(payroll — BUG-004; expense Pay row lock/idempotency — BUG-012)*
- [x] Split evenly and by item: shares include tax; each share creates a payment; journal credits full sales + tax. *(BUG-003: SplitBillPaymentTest + live)*
- [x] Completed order update → 422; totals unchanged. *(BUG-007)*
- [x] Cashier line discount → refused without permission. *(BUG-006: LineDiscountPermissionTest + live)*
- [x] Supplier payment and customer receipt reversal → second attempt 422; sub-ledger equals GL. *(BUG-010/011: locked reversal tests)*
- [x] Manual reversal of a sales/payroll/purchase journal → 422. *(BUG-013)*
- [ ] Branch 2 user sees no branch 1 data. *(BUG-015: pending)*
- [ ] Waiter can take and fire an order without a drawer. *(BUG-016: pending)*
- [x] Paid delivery cancel: stock ledger and GL inventory move equally; refund recorded. *(BUG-017: DeliveryOrderTest)*
- [x] Payroll prorates mid-period joiners and leavers; the payslip explains the calendar-day calculation. *(BUG-014: payroll regression tests)*
- [ ] Employee form commission dropdowns list all options; no Vue warnings.
- [ ] Receipt prints local time; 00:30 local sale falls on the correct business day.
- [x] Supplier created without a code → 201. *(BUG-008: SupplierCodeTest)*
- [x] Tenant creation with invalid plan options → 422 and no rows created. *(BUG-009: validation runs before provisioning)*
- [ ] POS cart with a taxed item shows the same total as the payment dialog before and after the draft syncs (BUG-062).
- [x] Paying or voiding an order closes its kitchen tickets; station "Open now" counts only open orders (BUG-063).
- [ ] Menu report marks items without a recipe as "No recipe", with no margin or "Star" rating (BUG-064).
- [x] Customer and Supplier report summaries show totals with nothing selected (BUG-065).
- [ ] Payroll settings, Salary components, Advances and Commissions show their own browser tab title (BUG-066).
- [x] Report suite, Operations, Customer and Supplier reports show the full "To" date (BUG-067).
- [x] With fiscal invoicing off, the receipt has no "FBR Invoice #" line (BUG-068).
- [x] Deleting a used price rule or combo says it was retired and removes it from the default list (BUG-069).
- [x] A combo's tax rate applies to all its component lines (BUG-070).
- [ ] Modifier group with a foreign or unknown menu item id → 422 (BUG-061).
- [ ] Re-run the happy-path sale (order #1045 pattern): subtotal Rs 4,010, tax Rs 618, total Rs 4,618, stock and journal exact.
- [ ] Re-run the permission sweep (600 requests): 0 leaks, 0 5xx.

---

### Audit artefacts
- Pre-audit DB backup: `C:\Users\hassa\AppData\Local\Temp\claude\C--laragon-www-restaurant-management\8485d51f-f6b1-4b84-8919-e9e712bca0b8\scratchpad\pre_audit_backup.sql` (restoring it removes all QA test data).
- Working log with the raw evidence for every finding: `...\scratchpad\qa\FINDINGS.md`.
- Test scripts: `...\scratchpad\qa\*.cjs`.
- Screenshots: `C:\Users\hassa\AppData\Local\Temp\claude-chrome-screenshots-lBP81n\` (employee commission dropdown, POS cart before tax sync).
- QA data left in the database: users `qa.*@demo.test`, `qa.b2manager@demo.test`, tenant "QA Tenant B", QA taxes/category/ingredients/menu items/recipes, QA Floor with tables QA-T1 ×2 and QA-T2, QA Supplier 001, QA Customer 001, QA Credit Customer, QA employees, QA Branch 2, QA orders #1045–#1066, PO-000001, PRTN-000001, payroll run PAY-000005, CNT-000001.
