Project root: C:\laragon\www\restaurant-system — do all work inside this folder.

Build a multi-tenant restaurant POS.
Backend: Laravel 11 API, MySQL 8, Redis, Reverb. Frontend: Vue 3 + Vite + Pinia + Tailwind SPA.
Currency PKR (store money as integer paisa). Tenancy: single shared database, tenant_id column on every table.

Work phase by phase, in order. Do not start a phase until the one before it is done and tested.

PHASE 0 — TENANCY FOUNDATION
Tables: tenants (name, slug, status, trial_ends_at, suspended_at, suspension_reason), branches, settings, users (hashed manager_pin), super_admins.
Sanctum auth on two guards: super_admin (platform, /api/platform/*) and user (tenant, /api/v1/*).
TenantScope global scope resolving tenant from the logged-in user. EnsureTenantActive middleware.
Roles via spatie/laravel-permission: admin, manager, cashier, kitchen, waiter, storekeeper.
Money cast with allocate(), BusinessDayService, Idempotency middleware, approvals table, activitylog, Horizon, Reverb.
Tenant provisioning: create tenant, seed roles/units/settings, create first admin user.
Vue: app shell, router guards, auth store, axios interceptor, Tailwind tokens (primary #5B4FCF, accent #F2542D, white surfaces), useMoney, MoneyDisplay, ManagerApprovalDialog.

PHASE 1 — PLATFORM ADMIN (plans, subscriptions, tenant on/off)
Tables: plans, plan_features, subscriptions, subscription_invoices, plan_changes.
Feature gates: max_branches, max_users, max_terminals, plus flags for kitchen_display, delivery, loyalty, inventory, multi_branch. Enforced by middleware and reflected in the Vue UI.
Tenant lifecycle: create, activate, suspend with reason, reactivate, cancel, delete after retention.
Scheduled job: expire trials, move overdue subscriptions to grace then suspended.
Super-admin Vue area: tenant list and detail, plan CRUD, subscription assignment, activate/suspend buttons, platform metrics.

PHASE 2 — PRODUCTS, RECIPES, VARIANTS, MODIFIERS
Tables: units, unit_conversions, categories, inventory_items, menu_items, menu_item_variants, modifier_groups, modifiers, menu_item_modifier_group (min/max, required), recipes, recipe_lines, taxes.
Recipes at three levels: variant recipe; modifier recipe (extra cheese +40g, no onion −15g); half-and-half (two half_selections, each a variant at 0.5 multiplier).
Unit conversion: base_unit per inventory item (g/ml/piece), conversion factors (1 bag = 20000 g, 1 crate = 24 piece). Everything converts to base units on write.
GET /menu — one Redis-cached payload per tenant, invalidated on catalogue writes.
Screens: catalogue CRUD, modifier group builder, recipe builder with live food cost %.

PHASE 3 — CASHIER, PRINTING, INVOICE
Tables: orders (UUID pk, order_type: dine_in/takeaway/delivery/self_order), order_items, order_item_modifiers, order_item_halves, payments, payment_methods, invoices, print_jobs.
Snapshot name, price, tax rate and cost onto every order line.
Tax finalised at payment, not at line-add. Split payments get per-payment tax attribution.
Manager PIN + reason required for: void line, void order, manual discount, price override, reprint.
Printing: queued job, ESC/POS via mike42/escpos-php to network printer port 9100, retry, cash drawer kick. 80mm layout with an empty fiscal number + QR block reserved for Phase 11, and the rounding adjustment line.
Reports: daily sales, sales by payment method, voids by cashier, discounts by cashier.

PHASE 4 — REGISTER SESSIONS, PETTY CASH, DAY CLOSE
Tables: register_sessions (opening_float, expected_cash, counted_cash, variance), cash_movements (petty_cash_out, payout, safe_drop, cash_in, refund; reason_code, attachment).
No order without an open session. Closed sessions are immutable — corrections are new rows.
Blind close: cashier enters counted cash before expected cash is shown.
Reports: X-report, Z-report (printed), cash variance by cashier.

PHASE 5 — KITCHEN DISPLAY
Tables: stations, station_menu_item, kitchen_tickets, kitchen_ticket_items (prep_started_at, bumped_at, recalled_at).
Reverb broadcast on order confirm, tenant+station scoped channels. Items route by station map. Modifiers and half-and-half shown prominently. Ageing colours. Bump and recall. Optional station KOT printing.
Reports: prep time by station and item.

PHASE 6 — INVENTORY, PURCHASING, WASTAGE, STOCK COUNT
Queued listener on order-completed deducts stock through the recipe.
Tables: stock_movements (append-only: purchase, sale, wastage, transfer, adjustment, count_correction), suppliers, purchase_orders + lines, goods_receipts + lines, supplier_bills, supplier_payments, wastage + lines, stock_counts + lines.
PO → GRN → Bill as three separate documents. PO lines in purchase units (2 bags flour, 24 pcs sprite), converted to base units.
Wastage reason codes: spoilage, breakage, staff meal, complaint, training, expiry.
Stock count: freeze theoretical, enter counted, note variances, post count_correction movements.
Weighted average cost per item, recalculated on each GRN.
Reports: stock on hand and valuation, theoretical vs actual variance, wastage by reason, food cost %, supplier price drift, payables ageing.

PHASE 7 — TABLES, FLOOR PLAN, SPLIT AND MERGE
Tables: floors, dining_tables (number, seats, x/y, status), table_sessions, order_splits.
Drag-positioned floor plan with status colours. Waiter flow: seat, order, kitchen, bill, settle.
Split bill by item and evenly by N people using allocate(). Merge tables. Transfer between tables and waiters, both approval-logged.
Reports: table turn time, sales by waiter, average cover value.

PHASE 8 — PRICING, DEALS, COMBOS
Tables: price_rules, price_rule_conditions (day, time window, date range, order type, min spend), combos + combo_slots + combo_slot_options.
Combos: fixed price, components chosen at sale time, each resolving its own recipe.
Time windows evaluated against business_date and clock time; price locked at line-add. day_start_time and rule windows overridable by date range for Ramadan.
order_items gets price_rule_id and discount_source (rule / manual / loyalty).
Reports: promotion uptake and margin, discount split by source.

PHASE 9 — CUSTOMERS, LOYALTY, DELIVERY, RIDERS
Tables: customers (phone as key), customer_addresses, loyalty_accounts, loyalty_transactions, delivery_zones, riders, deliveries.
Phone-first lookup at the till pulling addresses and order history.
Loyalty: integer points, configurable earn/burn, expiry, redemption as a discount.
Rider settlement posts as a cash_movement into the register session. Track float, orders out, cash expected vs collected.
Reports: repeat customer rate, delivery time by zone, rider settlement, COD outstanding.

PHASE 10 — ADMIN, HR, PAYROLL, ACCOUNTS, REPORTS
Tables: employees, attendance, shifts + shift_assignments, salary_structures, advances, deductions, payroll_runs + payroll_lines, expense_categories, expenses, accounts, journal_entries.
Report suite filtered by tenant_id + branch_id + business_date, Excel export: hourly sales heatmap, item mix with margin, food cost trend, voids and discounts by cashier, cash variance by cashier, supplier price drift, wastage by reason, payroll vs sales %, P&L summary.
Scheduled daily summary to the owner.

PHASE 11 — FISCAL, AGGREGATORS, OFFLINE, HARDENING
Fiscal (FBR): per-tenant credentials and enable flag, fiscal_invoices table, queued job with retry, sale completes and prints even when the API is down, populate the receipt fields reserved in Phase 3, daily reconciliation report. Ask me for the current API spec before building.
Aggregators: ingestion endpoint mapping aggregator SKUs to menu items, order_type = aggregator, same kitchen and stock path.
Offline cashier: Dexie queue for menu snapshot and unsynced orders, syncing on reconnect. Not allowed offline: day close, fiscal invoicing.
Hardening: nightly MySQL backups, per-tenant export, printer and queue failure alerts, rate limiting per tenant, index review, KDS load test, cross-tenant leakage audit on every endpoint.

END OF PROJECT.

Start with Phase 0. Tell me when each phase is done before moving to the next.