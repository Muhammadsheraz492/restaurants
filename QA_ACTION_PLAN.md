# QA Action Plan

Source: `RESTAURANT_SYSTEM_FULL_QA_REPORT.md` (audit of 2026-09-23). Grouped by root cause so each fix closes several bugs at once.

## P0 — Fix immediately before production

**Progress (2026-09-24):** BUG-001, BUG-002, BUG-003, BUG-004, BUG-005, BUG-012 and BUG-018 fixed and verified. No P0 items from this action plan remain open.

### 1. Tenant isolation (BUG-001) — ✅ DONE
- **Done:** tenant resolved before route-model binding; `TenantIsolationTest` added. Not done: fail-closed `TenantScope` (breaks Sanctum user lookup) and the tenant-scoped `exists` rules (BUG-047).
- Run tenant resolution before route-model binding (middleware priority in `bootstrap/app.php`).
- Make `TenantScope` fail closed for authenticated tenant users with no context.
- Scope every `Rule::exists` / `Rule::unique` to the tenant.
- Add an automated test that hits every `{model}` route with a foreign-tenant id and expects 404.

### 2. Concurrency and double submission (BUG-002, BUG-004, BUG-005, BUG-012, BUG-018) — ✅ DONE
- **Done:** BUG-002 (order lock, stock-listener lock, idempotency on pay, offline re-pay, unique `invoices(order_id)`), BUG-004 (payroll approve/paid locks), BUG-005 (per-tenant cache lock for order, invoice and all document numbers — no migration, inventory-pos approach), BUG-012 (expense row lock, status re-check, idempotency on Pay, and drawer source posting), and BUG-018 (`KitchenTicketService::fire` order/line locks plus conditional `fired_at` claim and regression coverage).
- Pattern for every money/stock/kitchen action: one DB transaction → `lockForUpdate()` on the document → re-check status → write.
- Apply to: `CheckoutService::pay`, `DeductStockForOrder`, `PayrollService` mark-paid, `ExpenseController@pay`, `KitchenTicketService::fire`, `OrderNumberService`.
- Add unique indexes: `orders(tenant_id, order_number)`, `invoices(tenant_id, invoice_number)`, `invoices(order_id)` (clean existing duplicates first: #1048, INV-000043).
- Attach the existing `Idempotency` middleware to all POST/PUT money routes; send an `Idempotency-Key` from `lib/http.js` per user action and from the offline replay queue.
- Frontend: early-return in `onPay` / `sendToKitchen` when busy.

### 3. Split-bill payments (BUG-003) — ✅ DONE (API; Split button stays out of the till)
- Split shares from the full bill total (tax, fee, rounding).
- Each share goes through `CheckoutService` (tender, Payment row, drawer, tax share); post the sale journal once when fully settled.

## P1 — Fix before release

### 4. Immutable finished documents (BUG-007, BUG-010, BUG-011, BUG-013)
- ✅ Block updates/recalculation on non-open orders (BUG-007, fixed 2026-09-24).
- ✅ Supplier payments and customer receipts have a reversed state, row lock, and one-reversal guard (BUG-010/011, fixed 2026-09-24).
- ✅ BUG-013 fixed 2026-09-28: only manual General/Adjustment entries can be reversed from the journal screen; source-backed system postings are rejected.

### 5. Permissions and workflow (BUG-006, BUG-015, BUG-016)
- ✅ Line discounts require `pos.register.discount` (BUG-006, fixed 2026-09-24); not yet audited with an approval record.
- ⏳ Branch scope for branch-bound users; branch filters in reports; per-branch stock (BUG-015, pending).
- ⏳ Allow waiters to take and fire orders without a drawer (BUG-016, pending).

### 6. Money and stock correctness (BUG-014, BUG-017, BUG-020)
- ✅ Prorate monthly payroll by joining/leaving date and show the calendar-day basis on the payslip (BUG-014, fixed 2026-09-24).
- ✅ Paid delivery cancellation: matching stock + journal handling and a refund record (BUG-017, fixed 2026-09-24; DeliveryOrderTest).
- Tenant timezone setting used for business dates, receipts and reports.

### 7. Broken screens/API (BUG-008, BUG-009, BUG-019)
- ✅ Supplier codes are generated server-side and are null-safe (BUG-008, fixed 2026-09-24).
- ✅ Validate the plan's trial/paid combination before provisioning and wrap tenant plus initial subscription assignment in one transaction (BUG-009, fixed 2026-09-24).
- Define `basisOptions` / `rateTypeOptions` in `EmployeeForm.vue`.

## P2 — Fix soon (Medium)

### 8. Report consistency and costing (BUG-021, BUG-022, BUG-064) — ✅ BUG-064 fixed 2026-09-28 (uncosted items flagged, left out of margins)
- One definition of business-day sales and of net (excluding tax) shared by the dashboard and Sales overview.
- Menu report: include modifier recipe cost; show items without a recipe as "No recipe" instead of 100% margin / "Star".

### 9. Validation limits (BUG-023, BUG-035, BUG-036, BUG-037, BUG-040, BUG-042) — ✅ BUG-035, BUG-036 fixed 2026-09-24 (recipe quantity > 0; combo option discounts cannot make a combo free); BUG-037, BUG-040 fixed 2026-09-24 (percent rules ≤ 100%; no future-dated expenses); BUG-042 fixed 2026-09-28 (overnight clock-out capped at 16h; no future attendance)
- Maximum line quantity; recipe quantity > 0; combo deltas that can't take a combo below zero; percentage rules ≤ 100%.
- No future-dated expenses or attendance; confirm or refuse a clock-out earlier than the clock-in.

### 10. POS, delivery and kitchen workflow (BUG-024, BUG-025, BUG-026, BUG-029, BUG-062, BUG-063) — ✅ BUG-029 fixed 2026-09-24 (voided lines come off the KDS ticket); BUG-062 fixed 2026-09-28 (cart shows the taxed total before sync); BUG-063 fixed 2026-09-28 (paid orders close tickets; stale KDS counts are ignored)
- Refuse inactive/unavailable items; scope show/update/pay to the order's owner (manager take-over audited).
- COD: reject short collections before delivery is marked complete; record a full collection through the normal COD checkout.
- KDS: mark voided lines on tickets; close tickets when the order is paid or voided; clean up the existing stale tickets.
- POS cart shows the taxed total before the draft syncs.

### 11. Inventory and accounting correctness (BUG-030, BUG-031, BUG-032, BUG-033, BUG-038, BUG-039, BUG-041) — ✅ BUG-030, BUG-031, BUG-032 fixed 2026-09-24 (no hand transfers, on-hand and date limits, return draws its own batch, `inventory:reconcile`); BUG-033 fixed 2026-09-28 (kitchen users can record wastage without stock-adjust permission); BUG-038, BUG-039 fixed 2026-09-24 (loyalty reversed on void; credit expenses accrued); BUG-041 fixed 2026-09-28 (cash payouts beyond Cash in Hand need confirming)
- Hide the one-sided Transfer type until IMP-003; reconcile GL inventory with the stock ledger.
- No future-dated or beyond-on-hand manual movements; let kitchen staff record wastage.
- BUG-033 fixed 2026-09-28: kitchen users can record wastage from the shared stock-movement screen; other adjustment types remain restricted.
- Restore loyalty points on void; accrue credit expenses; warn on cash payouts beyond the cash balance.

### 12. Error handling and lists (BUG-034, BUG-043, BUG-044) — ✅ BUG-034 fixed 2026-09-24 (unit mismatch and bad count lines answer 422); BUG-043 fixed 2026-09-28 (safe API errors and retryable deadlocks); BUG-044 fixed 2026-09-28 (server-side pagination)
- Domain errors → 422 instead of 500; `APP_DEBUG=false` outside local.
- Server-side pagination on the capped lists.

### 13. HR and tables (BUG-027, BUG-028) — ✅ BUG-027 fixed 2026-09-24 (every commission rule pays)
- Apply every commission rule (or allow one per basis); unique table numbers per floor.

## P3 — Backlog

### 14. Validation and data hygiene (BUG-046, BUG-047, BUG-048, BUG-050, BUG-051, BUG-052, BUG-053, BUG-054, BUG-055, BUG-056, BUG-060, BUG-061) — ✅ BUG-046, BUG-047, BUG-053 fixed 2026-09-28 (fresh create responses; tenant-scoped id rules; unique supplier names); BUG-048, BUG-050, BUG-051, BUG-056 fixed 2026-09-28 (per-restaurant emails; negative stock default kept by owner decision; opening stock only before history; branch create response); BUG-052, BUG-054, BUG-055, BUG-060 fixed 2026-09-28 (overpayment confirmed; journal lines debit xor credit; loyalty ownership enforced; rule conditions validated); BUG-061 fixed 2026-09-28 (modifier links refuse foreign ids)
- Correct `is_active` in create responses; tenant-scoped `exists` rules everywhere (including modifier group items).
- Settle the email-uniqueness model; `allow_negative` off by default; opening movements only once.
- Warnings for supplier overpayment and duplicate supplier names; one-sided journal lines; loyalty customer check; price rule condition validation.

### 15. Reports and exports (BUG-057, BUG-058, BUG-059, BUG-065, BUG-067) — ✅ BUG-057 fixed 2026-09-28 (one date-range rule for every report); BUG-058, BUG-059 fixed 2026-09-28 (safe CSV cells; drift per purchase unit); BUG-065 fixed 2026-09-28 (unfiltered customer/supplier ledger summaries); BUG-067 fixed 2026-09-28 (full report date filters)
- Shared date-range validation; CSV escaping + BOM; drift in purchase units; customer/supplier summaries stay useful with no party selected (BUG-065 fixed 2026-09-28).
- BUG-067 fixed 2026-09-28: shared report date inputs now keep the full To date visible.
- Customer/Supplier report totals with nothing selected; full "To" date in the filter bar.

### 16. UI, printing and pricing polish (BUG-066, BUG-068, BUG-069, BUG-070) — ✅ BUG-066 fixed 2026-09-28 (every route has a page title)
- Page titles for the four HR pages; FBR line only when fiscal is enabled.
- BUG-068, BUG-069 and BUG-070 fixed 2026-09-28: conditional fiscal output, retired pricing outcomes, and combo tax applied to component lines.
- Clear "retired" outcome for used price rules/combos; apply a combo's tax to its lines.

### 17. Performance (BUG-049, IMP-017, IMP-018) — ✅ BUG-049 resolved 2026-09-28 (cause: OPcache off in the local php.ini; app handles requests in 15–140 ms)
- Profile slow writes; index report dates, `journal_entries.reference` and `stock_movements(source_type, source_id)`.

### 18. Improvements (IMP-001 – IMP-022)
- Sale refunds/returns, service charge, branch-to-branch transfer, coupons/usage limits/caps/branch rules, export and print everywhere (CSV/Excel/PDF), PO print, complimentary/staff meals at the POS, 58 mm receipts, dark mode, tablet POS layout, segregation of duties for supplier payments, commission base option, automated regression tests, and testing the areas this audit didn't cover.

## Verification
Run the regression checklist in section 27 of the full report after each group is merged.
