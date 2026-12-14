# App Functionality Report — resto.sheraian.com

Generated: 2026-09-10
Tenant tested: **Zingo Clock** (Trial), logged in as `zingoclock@admin.test` (Administrator / Admin role)
Method: manual smoke-test across every sidebar module via live browser (Chrome extension), plus targeted validation checks on key "create" forms.

## Summary

- **40 sub-pages** checked across 12 modules (Dashboard, POS, Tables, Customers & Delivery, Pricing & Deals, Catalogue, Kitchen, Inventory, Staff & Payroll, Purchasing, Accounting, Integrations, Settings)
- **37 pages**: load correctly, no console errors, sensible empty states, no bugs found
- **1 real bug**: Kitchen Display never establishes its live connection
- **2 minor UX notes**: slow initial load with plain "Loading…" text (no skeleton) on two pages
- **1 validated create flow**: Customer creation tested end-to-end (works correctly, then cleaned up)
- **1 confirmed-correct behavior**: Menu Item form's Save button is properly disabled until required fields are filled (initially looked suspicious, verified not a bug)

## Issues found

### 🔴 Kitchen Display stuck on "Connecting…" (real bug)

`/app/kds` — the kitchen display header shows a status dot that stays on **"Connecting…"** indefinitely (confirmed after 6+ seconds, no change). This is presumably the real-time (WebSocket) connection used to push new tickets to the screen live.

- No errors appear in the browser console tied to the app itself (the only console errors present are from unrelated browser extensions).
- Practical impact: kitchen staff may not see new orders appear automatically and would need to manually refresh the page to see current tickets — defeats the purpose of a live kitchen display.
- Recommend: check the WebSocket/broadcast service (Reverb/Pusher/Soketi) configuration on the server for this tenant/environment.

![Kitchen Display stuck connecting](test-artifacts/functionality/05-kitchen-display-stuck-connecting.jpg)

### 🟡 Slow initial load with bare "Loading…" text (minor UX)

Two pages show unstyled plain-text **"Loading…"** for 3–5+ seconds before rendering (no skeleton/spinner):

- `/app/pos/session` (Petty Cash)
- `/app/tables` (Floor Plan)

Both resolve correctly once loaded — not broken, just an inconsistent/rough loading state compared to the rest of the app (which mostly loads fast with clean empty states).

| Stuck loading | Resolved |
|---|---|
| ![Petty cash loading](test-artifacts/functionality/02-petty-cash-stuck-loading.jpg) | ![Petty cash resolved](test-artifacts/functionality/03-petty-cash-resolved.jpg) |

## Validation checks performed

### Customer creation (`/app/customers`) — ✅ works correctly, tested end-to-end

- "New customer" modal correctly **disables** the Save button until required fields (Phone + Name) are filled — confirmed via direct pixel comparison of the disabled vs. enabled button color, not just visual guess.
- Filled in a real test record (`Test Customer QA` / `03001234567`), saved it, confirmed it appeared correctly in the customer list with an auto-generated code (`CUS-00001`) and correct stats update (Customers on file: 0 → 1).
- **Cleaned up afterward** — deleted the test record via the row's "..." menu → Delete, using the app's own custom confirmation dialog ("A customer with orders, receipts or a balance cannot be deleted — they will be closed instead"). Confirmed the delete worked (count back to 0).

### Menu Item creation (`/app/catalogue/menu-items/create`) — ✅ correctly validated, no bug

- Initially looked like the "Save item" button was enabled even with an empty Name field (clicking it did nothing, no request fired, no error shown).
- Investigated properly: zoomed into the button pixels and compared the disabled shade (light purple) against the enabled shade (solid purple, confirmed by typing a name and watching it darken). **The button was correctly disabled** — the earlier "did nothing" was an actual disabled-button click, not a silent failure.
- No test data left behind (cancelled out without saving).

![Menu item form — Save disabled until Name is filled](test-artifacts/functionality/06-menu-item-form-disabled-save.jpg)

## Everything else checked (no issues)

All of the following loaded correctly with no console errors and sensible empty states (this is a fresh trial account with no transactional data yet, so "0 / Rs 0.00" everywhere is expected, not a bug):

**Point of Sale** — POS Terminal, Sale History, Sales Reports
**Tables** — Floor Plan, Floors & Tables, Table Reports
**Customers & Delivery** — Customers, Delivery Board, Zones & Riders, Delivery Reports
**Pricing & Deals** — Price Rules, Combos, Promotion Reports
**Catalogue** — Menu Items, Categories, Modifiers, Recipes, Inventory Items, Units, Taxes
**Kitchen** — Stations, Prep-time Reports
**Inventory** — Stock Levels, Stock Movements, Stock Counts, Inventory Reports
**Staff & Payroll** — Staff, Attendance, Payroll
**Purchasing** — Suppliers, Purchase Orders, Deliveries, Purchase Returns, Supplier Payments
**Accounting** — Chart of Accounts (103 accounts, well pre-seeded), Journal Entries, Capital, Expenses, Trial Balance (balanced ✓), Balance Sheet (balanced ✓), Profit & Loss, Cash Flow, Report Suite
**Integrations** — Fiscal Invoicing, Aggregators
**Settings** — Branches, Appearance (receipt preview renders correctly with sample data), Users, Roles & Permissions (6 built-in roles, permission counts look sane)

## Screenshots

Additional reference screenshots:

![POS Terminal](test-artifacts/functionality/01-pos-terminal.jpg)
![Inventory reports](test-artifacts/functionality/07-inventory-reports.jpg)
![Report suite](test-artifacts/functionality/08-report-suite.jpg)

## Notes / caveats

- This was a manual functional smoke test, not automated — re-running it requires repeating the browser walkthrough (unlike `TEST_REPORT.md`, which `npm test` regenerates automatically for the login flow).
- Testing was limited to what's reachable with one Admin account on a trial tenant with no real transactional data. Deeper flows (actually ringing up a sale, receiving a purchase order, running payroll, delivery dispatch) were not exercised — only that the pages themselves load and their empty/create states behave sensibly.
- If you want any of these deeper flows (e.g. a full POS sale → kitchen ticket → payment cycle) turned into an automated Playwright suite like the login one, let me know and I'll scope it similarly.
