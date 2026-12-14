# Branch Flow Implementation Specification

Status: specification approved for step-by-step implementation

Current implementation decision: the chart of accounts is tenant-wide, not
branch-wise. It is created once when the tenant is provisioned. Creating a new
branch must not duplicate, split, or assign a second account tree. Branch-aware
transactions reference the shared chart through `account_id` and carry their
own `branch_id`.

This document defines the complete branch flow for the Restaurant Management
System. It is the source of truth for the database changes, backend rules,
frontend selector, permissions, branch relationships, migration order, and QA
acceptance criteria.

The behavior is based on the branch flow in `inventory-pos`, adapted to the
current Restaurant Management System's Laravel API, Sanctum authentication,
Pinia frontend, and existing database schema.

The first implementation slice is now delivered:

1. `users.current_branch_id` stores the active top-navigation branch and is
   backfilled from the existing `users.branch_id`.
2. The tenant session exposes the active branch and accessible active branches.
3. A reusable selector is available in the administration and POS headers.
4. `POST /api/v1/me/branch` validates access and changes the branch context.
5. Models that declare `branch_id` receive a central branch scope; shared
   models such as the chart of accounts remain tenant-wide.
6. Conflicting client-provided branch IDs are rejected with a JSON toast error.
7. The `branch_user` pivot backfills existing user assignments and supports
   multiple active branches with one default branch.
8. Settings > Users can assign multiple branches, and non-admin switching is
   checked against those assignments.
9. Employees can belong to multiple branches through `branch_employee`; the
   migration backfills the existing employee default branch, and the HR list,
   create form, and edit form use that membership.

The current compatibility phase keeps `users.branch_id` as the legacy/default
column for older controllers. Customer membership is now implemented as the
next shared-record phase; rider and delivery membership remain later work.

---

## 1. Objective

The system must allow one tenant to operate multiple restaurant branches while
ensuring that:

1. A user only sees branches assigned to them.
2. A user can switch their active branch from the top navigation.
3. Branch-owned data is automatically filtered by the active branch.
4. A user cannot send another branch's ID to bypass access control.
5. Administrators can view all permitted branches.
6. A cashier or employee can work in more than one branch.
7. A customer can be served by more than one branch.
8. A rider follows the branches assigned to their employee record.
9. Shared master data is not unnecessarily duplicated.
10. Reports can operate on one branch or all branches the user is allowed to see.

---

## 2. Current system baseline

The current application already contains:

- `tenants` and `branches` tables.
- `TenantContext` and `TenantScope` for tenant isolation.
- `users.branch_id` as a single legacy branch assignment.
- `branch_id` on many operational tables.
- Tenant API authentication using Sanctum tokens.
- `/api/v1/me` session payloads.
- Pinia authentication state in `resources/js/stores/auth.js`.
- `TenantLayout.vue`, `SidebarLayout.vue`, and a full-screen POS register.
- A `multi_branch` billing/module configuration.
- Branch settings CRUD under `/api/v1/settings/branches`.

The current system does not yet contain the complete branch layer:

- `users.current_branch_id` is now available for the active branch context.
- `branch_user` membership is now available and backfilled from `users.branch_id`.
- `branch_employee` membership is now available and backfilled from the
  existing employee `branch_id`.
- `customer_branch` membership is available and backfilled for customers.
- `EnsureBranchContext` now validates the active branch for tenant API routes.
- `BranchScope` now filters models that declare `branch_id`.
- A global branch selector now exists in the tenant and POS top navigation.
- Branch codes are generated sequentially by the backend as `BR-###`; branch
  forms do not accept or edit a code.
- Branch creation can optionally create a branch-manager login with the
  built-in `manager` role when manager credentials are supplied. The default
  manager role has all catalogue permissions except the branch-management
  permissions.
- Tenant provisioning creates one protected `Main Branch` with the `MAIN` code.
  Additional branches receive generated `BR-###` codes, and the main branch
  cannot be closed or deleted.
- Several controllers still use `user.branch_id` directly.
- Some endpoints accept a client-provided `branch_id`.
- Some existing branch columns are nullable and are not automatically scoped.

---

## 3. Branch terminology

### Tenant

The restaurant company or organization. All users, branches, shared masters,
and operational records belong to a tenant.

### Branch

A physical restaurant outlet. Examples: Main Branch, DHA Branch, Clifton Branch.

### Default branch

The branch used when a user, employee, or customer is first created or when no
active branch has been selected yet.

### Current branch

The branch currently selected in the top navigation. It is stored on the user
as `current_branch_id` and is the branch used for new transactions.

### Accessible branches

The branches the current user is permitted to view. For an administrator this
can be every active branch. For a normal employee it comes from `branch_user`.

### All branches

For reports and read-only screens, this means all branches the user is allowed
to access. It does not mean every branch in the tenant for a restricted user.

Creating a sale, expense, payment, stock movement, or other transaction is not
allowed while the current context is `All branches`.

---

## 4. Final data ownership classification

### 4.1 Directly branch-wise records

These records must have a branch context and must be filtered by the current
branch unless a permitted all-branch report is running.

#### Point of sale and cash

- Orders
- Invoices
- Register sessions
- Cash movements
- Fiscal invoices
- Print jobs
- Approvals connected to branch transactions

#### Tables and service

- Floors
- Dining tables
- Table sessions
- Table-related order activity

#### Kitchen

- Stations
- Kitchen tickets
- Kitchen ticket branch activity

#### Inventory

- Stocks
- Stock movements
- Stock counts
- Wastage
- Inventory adjustments

#### Purchasing

- Purchase orders
- Goods receipts
- Purchase returns
- Supplier payments
- Supplier transactions

The supplier master itself remains shared and can be created or edited from
the All Branches context; it has no branch membership. Its purchasing
documents, payments, and financial transactions remain branch-wise and must
use the active branch, so a restricted user cannot see another branch's
financial activity.

#### Delivery

- Delivery zones
- Delivery runs
- Delivery reports
- Rider settlement activity

Delivery zones are branch-wise because delivery fees, minimum order values, ETA,
and service coverage may differ between outlets.

#### Accounting

- Expenses
- Journal entries
- Opening balances
- Expense categories

The chart of accounts is tenant-wide and shared by every branch. A tenant has
one account tree, so account codes, parent relationships, system accounts, and
account configuration are not duplicated when a branch is created. Branch
ownership applies to the transactions and balances posted against those
accounts: journal entries, expenses, opening balances, and reports carry the
branch context while their `account_id` points to the shared tenant chart.

Expense categories remain separate from the chart and are branch-owned. A new
category is created in the active branch, while existing NULL-branch categories
remain visible as legacy shared categories so no historical selection breaks.
Category codes are generated server-side and remain tenant-unique. Every
category still points to an account in the tenant-wide chart.

Accounting screens must always apply the active branch scope to transactions:
journal entries, expenses, opening balances, capital investments, withdrawals,
account debit/credit totals, and financial reports. The chart list itself is
not duplicated per branch; it shows the shared account definitions with the
balance calculated from journal rows visible in the selected branch context.

#### HR and payroll

- Employees through branch membership
- Shifts
- Shift assignments
- Attendance
- Advances
- Employee salary component assignments
- Payroll runs
- Commissions

An employee can work in multiple branches. Therefore, employee branch access
must not depend only on `employees.branch_id`.

---

### 4.2 Shared master data

These remain tenant-wide and should not be duplicated for every branch:

- Menu items
- Menu item variants
- Menu categories
- Modifier groups
- Modifiers
- Recipes
- Units
- Unit conversions
- Taxes
- Combos
- Pricing rules
- Payment methods
- Supplier profiles
- Customer addresses
- Roles
- Permissions
- Aggregator configuration

Branch-specific availability or pricing can be added later through a separate
branch relation, but the base catalogue remains shared in this phase.

---

### 4.3 Shared records with branch membership

#### Users

A user can belong to multiple branches through `branch_user`.

The existing `users.branch_id` remains as the default/legacy branch. The new
`users.current_branch_id` stores the active navigation context.

#### Employees

An employee can work in multiple branches through `branch_employee`.

The existing `employees.branch_id` remains the default branch for compatibility.
The employee pivot is the authoritative access relationship.

#### Customers

The customer identity is shared across the tenant, but the customer can belong
to multiple branches through `customer_branch`.

The customer profile is not duplicated. Orders, payments, ledger entries,
credit balances, and reports remain branch-specific.

The existing customer `current_balance` must not be used as a branch balance.
Branch balances must be calculated from branch-specific customer transactions,
matching the inventory POS behavior.

#### Riders

Riders remain linked to employees. No direct `riders.branch_id` is required.

A rider is visible in a branch when the linked employee is assigned to that
branch through `branch_employee`.

The rider list, rider detail, delivery assignment, and settlement endpoints
must verify the selected branch through the employee relationship.

---

### 4.4 Child records that inherit the parent branch

These do not need their own new branch column when their parent is already
branch-owned:

- Order items and order payments
- Kitchen ticket items
- Purchase order lines
- Goods receipt lines
- Purchase return lines
- Stock count lines
- Payroll lines
- Customer addresses
- Loyalty entries linked to a branch-owned order

Manual customer loyalty or balance adjustments must still receive the current
branch from the backend.

---

## 5. Database migration plan

Existing migration files must not be edited. All changes must use new
timestamped migrations.

### Migration 1: current branch on users

Suggested file:

`database/migrations/YYYY_MM_DD_HHMMSS_add_current_branch_id_to_users_table.php`

Add:

- Nullable `current_branch_id`.
- Foreign key to `branches` with `nullOnDelete`.
- Index on `current_branch_id`.

Keep the existing `users.branch_id` column for compatibility and default branch
behavior.

### Migration 2: user branch memberships (implemented)

Suggested file:

`database/migrations/YYYY_MM_DD_HHMMSS_create_branch_user_table.php`

Columns:

- `id`
- `branch_id`
- `user_id`
- `is_default`
- timestamps

Constraints:

- Unique `branch_id + user_id`.
- Foreign keys with cascade delete.
- Index for user/default branch lookup.

### Migration 3: employee branch memberships (implemented)

Suggested file:

`database/migrations/YYYY_MM_DD_HHMMSS_create_branch_employee_table.php`

Columns:

- `id`
- `branch_id`
- `employee_id`
- timestamps

Constraints:

- Unique `branch_id + employee_id`.
- Foreign keys with cascade delete.

The migration backfills one membership for every existing employee whose
legacy `branch_id` is set. The backfill is duplicate-safe.

### Migration 4: customer branch memberships (implemented)

File:

`database/migrations/2026_10_01_160000_create_customer_branch_table.php`

Add:

- Nullable `customers.branch_id` as the default/primary branch.
- New `customer_branch` pivot table.
- Unique `customer_id + branch_id`.
- Existing legacy rows keep their nullable branch values for compatibility;
  the normal customer flow assigns memberships for new and edited records.

### Migration 5: missing direct branch columns

Suggested file:

`database/migrations/YYYY_MM_DD_HHMMSS_add_branch_ids_to_branch_owned_records.php`

Add nullable branch IDs to the tables that currently lack them:

- `delivery_zones`
- `shift_assignments`
- `advances`
- `employee_salary_components`
- `expense_categories`
- `loyalty_transactions` where a manual entry cannot inherit a branch

The migration must also add appropriate tenant/branch indexes.

Do not add `branch_id` to `accounts` and do not change the tenant-wide account
code uniqueness. The chart is shared by all branches. Only branch-owned
transaction/category tables should receive branch indexes or branch-specific
uniqueness rules.

### Migration 6: branch data backfill

Suggested file:

`database/migrations/YYYY_MM_DD_HHMMSS_backfill_branch_ownership.php`

Backfill rules:

1. Use a branch with code `MAIN` when available.
2. Otherwise use the first active branch for the tenant.
3. Otherwise use the lowest existing branch ID.
4. Copy existing user `branch_id` values into `branch_user` and mark them
   default.
5. Copy existing employee `branch_id` values into `branch_employee`.
6. Copy existing customer `branch_id` values into `customer_branch`.
7. Assign old branch-owned records with missing branch IDs to the tenant
   default branch.
8. Keep genuinely tenant-wide settings with `branch_id = NULL`.
9. Leave the tenant chart of accounts unchanged; never copy or split account
   rows during branch backfill.

The migration must be idempotent-safe where possible and must not duplicate
pivot memberships.

---

## 6. Backend request flow

The request sequence is now:

1. Authenticate the user with Sanctum.
2. Resolve and validate the tenant.
3. Resolve and validate the active branch with `EnsureBranchContext`.
4. Apply tenant and branch scopes before the controller/service action.
5. Reject a conflicting client-provided `branch_id` with a JSON toast error.

The current compatibility phase supports an all-assigned-branches read context
for users with more than one assigned branch. Tenant admins see every active
tenant branch; other users remain limited to their assigned branches. Mutations
still require one concrete branch, and queued-job context handoff remains a
later phase.

---

## 7. Branch switching API

The tenant API exposes the branch context endpoint:

`POST /api/v1/me/branch`

Payload:

```json
{
  "branch_id": 12
}
```

For all permitted reporting context:

```json
{
  "branch_id": null
}
```

The endpoint currently:

- Confirms the branch belongs to the current tenant.
- Confirms the user can access the branch.
- Rejects inactive branches.
- Saves `current_branch_id` and synchronizes legacy `branch_id` during this
  compatibility phase.
- Returns JSON success/error messages with toast payloads.

Selecting `branch_id: null` is the all-assigned-branches read context. A
non-admin user sees only their assigned branches, while an admin sees the full
tenant. A create/update/delete request in that context returns a toast-ready
error and requires a concrete branch first.

Invalid or inaccessible branch requests are returned as toast-ready JSON, not
as unhandled frontend exceptions.

The `/api/v1/me` response will include:

- Current branch.
- Available branches.
- Default branch.
- Whether the user may view all accessible branches.
- Whether a transaction branch is required.

---

## 8. Backend write rules

The backend is always authoritative for branch selection.

For a new branch-owned record:

1. Read the current `BranchContext`.
2. Require one selected branch for transactional writes.
3. Set `branch_id` server-side.
4. Ignore a client-provided branch ID, or reject it if it conflicts with the
   current branch.

Examples:

- A cashier cannot create an order for another branch.
- A user cannot create an expense for another branch.
- A supplier payment always posts to the selected branch.
- A stock movement always uses the selected branch.
- A rider can only be assigned to a delivery in an allowed branch.
- A customer payment uses the selected branch for its ledger entry.

Reports may accept a branch filter only after it has been checked against the
user's accessible branches.

---

## 9. Model and scope design

Add:

- `app/Models/Scopes/BranchScope.php`
- `app/Models/Concerns/BelongsToTenant.php` branch-scope registration for models
  that declare `branch_id`

The current compatibility implementation applies the scope automatically to
tenant models whose fillable attributes declare `branch_id`. Direct
branch-owned models include:

- Order
- RegisterSession
- CashMovement
- Floor
- DiningTable
- TableSession
- Station
- KitchenTicket
- Stock
- StockMovement
- StockCount
- Wastage
- PurchaseOrder
- GoodsReceipt
- PurchaseReturn
- SupplierPayment
- SupplierTransaction
- Delivery
- Employee
- Shift
- Attendance
- Commission
- PayrollRun
- Expense
- JournalEntry
- FiscalProfile
- FiscalInvoice
- OpeningBalanceEntry
- CustomerPayment
- CustomerTransaction
- DeliveryZone

`Account` is deliberately absent: the chart of accounts is tenant-wide.
Expense categories are branch-owned transaction masters (with NULL retained for
legacy shared rows) and still point to the shared chart.

Models without direct branch columns must be filtered through their parent or
membership relationship.

Administrative provisioning queries may explicitly bypass the branch scope,
but this must be rare and documented.

---

## 10. User, employee, customer, and rider flow

### User flow

1. Admin opens Settings > Users.
2. Admin selects one or more branches.
3. Admin selects a default branch.
4. User logs in.
5. The default branch becomes current.
6. User can switch only among assigned branches.

Tenant creation creates the tenant, one default Main Branch, and the tenant
admin only. A later branch-creation action may create a manager login for that
branch; the manager credentials are optional but must be supplied as a pair.

### Employee flow (implemented)

1. Employee is created with a default branch.
2. Admin assigns additional branches.
3. The active top-navigation branch is always retained for create/update.
4. Employee attendance, shifts, salary assignments, advances, and commissions
   are created for a selected branch.
5. If the employee is a rider, the rider inherits those branch assignments.

### Customer flow (implemented)

1. Customer profile is created once per tenant.
2. Customer is linked to one or more branches.
3. Customer search only returns the customer for accessible branches.
4. The same customer can order from multiple branches.
5. Customer ledger entries remain branch-specific.
6. Customer branch balance is calculated from branch transactions.
7. Customer creation and editing require a concrete active branch; the current
   branch is always retained in the membership list.
8. Customer payments, POS account checks, receipts, statements, ageing, and
   list KPIs use the active/order branch balance.
9. All-branch read views show the shared customer and the balance across the
   viewer's assigned branches. Only admins see the tenant-wide balance. Creation
   and editing still return a branch-context error when no concrete branch is
   selected.

### Rider flow

1. Rider must be linked to an employee.
2. Employee must belong to one or more branches.
3. Rider list filters through employee branch membership.
4. Delivery assignment validates the delivery branch against the employee's
   assigned branches.
5. Rider settlement uses the delivery/register branch.

---

## 11. Frontend implementation

### New component

`resources/js/components/BranchSelector.vue` (implemented)

Behavior:

- Display branch name for a single accessible branch.
- Display dropdown for multiple branches.
- Show `All Branches` to any user with multiple accessible branches. For
  non-admin users, the option means all assigned branches rather than the whole
  tenant.
- Hide the selector when the user has no accessible branches.
- Automatically retain the current/default branch for restricted users.
- Keep the explicit all-branches state as `current_branch_id: null` rather
  than falling back to the legacy default branch.
- Show loading state during switching.
- Show active check mark.
- Display inactive branches as unavailable.

### Existing files to update

- `resources/js/stores/auth.js`
- `resources/js/layouts/SidebarLayout.vue`
- `resources/js/layouts/TenantLayout.vue`
- `resources/js/pages/pos/Register.vue`
- `resources/js/pages/settings/Users.vue`
- `resources/js/lib/settings.js` if user branch assignment API payloads change

The selector appears in:

- The shared tenant top navigation.
- The full-screen POS top navigation.

It does not appear in `PlatformLayout.vue`.

After switching:

- Refresh the session payload.
- Reload branch-dependent page data.
- Clear invalid branch filters.
- Prevent switching while an unsaved POS order would be lost.
- Keep an active register session tied to its original branch.

---

## 12. Branch lifecycle

### Creating a branch

1. Validate tenant branch limit.
2. Create branch.
3. Reuse the existing tenant-wide chart of accounts; do not create duplicate
   account rows or account trees for the new branch.
4. Create or copy branch-specific stations, zones, settings, and floor setup.
5. Do not duplicate shared menu, supplier, customer, payment method, or chart
   of accounts records.
6. Allow the administrator to assign users and employees.

### Closing a branch

- Do not delete branches with trading history.
- Mark them inactive.
- Prevent new branch context selection.
- Preserve historical records and reports.
- Require reassignment of users/employees before removing their only access.

### Reopening a branch

- Mark branch active.
- Restore it to permitted branch lists.
- Do not rewrite historical records.

---

## 13. Files expected during implementation

### New backend files

- `app/Http/Controllers/Api/V1/BranchContextController.php` (implemented)
- `app/Http/Middleware/EnsureBranchContext.php` (implemented)
- `app/Models/Scopes/BranchScope.php` (implemented)

### Existing backend files

- `app/Models/User.php` (active context methods implemented)
- `app/Models/Branch.php` (user assignment relationship implemented)
- `app/Models/Employee.php` (multi-branch relationship implemented)
- `app/Models/Customer.php` (branch membership and branch balance implemented)
- `app/Models/Branch.php` (customer relationship implemented)
- `app/Models/CustomerTransaction.php`
- `app/Http/Controllers/Api/V1/Customers/CustomerController.php`
- `app/Http/Controllers/Api/V1/Customers/CustomerPaymentController.php`
- `app/Services/CustomerService.php`
- `app/Services/CustomerLedgerService.php`
- `app/Services/CustomerAccountService.php`
- `app/Services/CheckoutService.php`
- `app/Services/ReceiptRenderer.php`
- `app/Models/Rider.php`
- `app/Support/SessionPayload.php`
- `bootstrap/app.php`
- `routes/api.php`
- `app/Http/Controllers/Api/V1/Settings/UserController.php`
- `app/Http/Controllers/Api/V1/Settings/BranchController.php`
- `app/Http/Controllers/Api/V1/Hr/EmployeeController.php` (membership API implemented)
- `app/Services/TenantProvisioningService.php`
- Branch-sensitive controllers and services under `app/Http/Controllers/Api/V1` and
  `app/Services`.

### New frontend file

- `resources/js/components/BranchSelector.vue` (implemented)

### Existing frontend files

- `resources/js/stores/auth.js`
- `resources/js/layouts/SidebarLayout.vue`
- `resources/js/layouts/TenantLayout.vue`
- `resources/js/pages/pos/Register.vue`
- `resources/js/pages/settings/Users.vue` (multi-branch assignment implemented)
- `resources/js/pages/hr/Employees.vue` (multi-branch display implemented)
- `resources/js/pages/hr/EmployeeForm.vue` (multi-branch assignment implemented)
- `resources/js/pages/customers/Customers.vue` (branch-aware list and access display)
- `resources/js/pages/customers/CustomerForm.vue` (multi-branch assignment)

### New tests

- `tests/Feature/BranchContextTest.php`
- `tests/Feature/BranchIsolationTest.php` (later membership phase)
- `tests/Feature/BranchMembershipTest.php` (later customer/rider membership phase)
- `tests/Feature/CustomerBranchMembershipTest.php` (customer membership and balance isolation)

Existing branch, tenant, POS, customer, delivery, accounting, and payroll tests
must be updated where they currently assume `users.branch_id` is the complete
branch context.

---

## 14. Security requirements

- Tenant scope must run before branch scope.
- A branch ID from the browser is never trusted by itself.
- Route model binding must not load another branch's record.
- Branch membership must be checked on every switch.
- Inactive branches cannot receive new transactions.
- “All branches” must be bounded to the user's accessible branch set.
- Transaction writes require a concrete branch.
- Admin bypasses must be explicit and limited to administration/reporting.
- Queued jobs must receive the source record's branch, not the current browser
  branch.

---

## 15. QA acceptance checklist

### Administrator

- Can see all active branches.
- Can switch branches.
- Can view all branches in reports.
- Cannot create a transaction without selecting a branch.

### Single-branch cashier

- Sees only the assigned branch.
- Does not see the branch dropdown when there is only one branch.
- Can see that branch's tables, riders, zones, customers, and register.
- Cannot access another branch by changing request parameters.

### Multi-branch cashier/employee

- Sees only assigned branches.
- Can switch among assigned branches.
- Sees only employees/riders/customers permitted for the selected branch.
- Cannot select “All branches” for a transaction.

### Employee assigned to multiple branches

- Can be scheduled in each assigned branch.
- Attendance is recorded against the selected branch.
- Rider availability follows employee branch membership.

### Customer assigned to multiple branches

- One customer profile exists.
- Customer appears in each assigned branch.
- Branch ledger balances remain separate.
- Payments in one branch do not appear as payments in another branch.

### Data isolation

- Branch A cannot read Branch B orders.
- Branch A cannot read Branch B stock.
- Branch A cannot read Branch B expenses.
- Branch A cannot assign Branch B riders or zones.
- Branch A cannot post a journal entry to Branch B.
- All-branch reports include only permitted branches.

### Technical verification

- All migrations run successfully on a fresh database.
- All migrations run successfully on an existing database with data.
- Backfill does not duplicate pivot rows.
- PHP feature tests pass.
- Frontend build passes.
- POS switching does not lose active order state.

---

## 16. Implementation order

1. Create and review migrations. (complete)
2. Add branch memberships and backfill existing data. (users, employees, and customers complete)
3. Add backend branch context and authorization.
4. Add model branch scopes.
5. Update controllers and services to use branch context.
6. Update user and employee flows. (complete)
7. Update rider and delivery flows. (customer flow complete)
8. Add the shared top-navigation selector. (complete)
9. Add the POS selector. (complete)
10. Add automated tests.
11. Run QA and manual branch-isolation testing.
12. Update the QA report only after verification passes.

No commit or push should happen until the migration, backend, frontend, and QA
checks are complete.

