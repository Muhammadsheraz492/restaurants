<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PasswordCheckController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\Platform\AuthController as PlatformAuthController;
use App\Http\Controllers\Api\Platform\MetricController;
use App\Http\Controllers\Api\Platform\ModuleController;
use App\Http\Controllers\Api\Platform\PlanController;
use App\Http\Controllers\Api\Platform\SubscriptionController;
use App\Http\Controllers\Api\Platform\TenantController;
use App\Http\Controllers\Api\V1\AuthController as TenantAuthController;
use App\Http\Controllers\Api\V1\BillingController;
use App\Http\Controllers\Api\V1\BranchContextController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ImageUploadController;
use App\Http\Controllers\Api\V1\Catalogue\CategoryController;
use App\Http\Controllers\Api\V1\Catalogue\InventoryItemController;
use App\Http\Controllers\Api\V1\Catalogue\MenuController;
use App\Http\Controllers\Api\V1\Catalogue\MenuItemController;
use App\Http\Controllers\Api\V1\Catalogue\ModifierGroupController;
use App\Http\Controllers\Api\V1\Catalogue\RecipeController;
use App\Http\Controllers\Api\V1\Catalogue\TaxController;
use App\Http\Controllers\Api\V1\Catalogue\UnitController;
use App\Http\Controllers\Api\V1\Ordering\CheckoutController;
use App\Http\Controllers\Api\V1\Ordering\OrderController;
use App\Http\Controllers\Api\V1\Ordering\PaymentMethodController;
use App\Http\Controllers\Api\V1\Inventory\StockController;
use App\Http\Controllers\Api\V1\Inventory\StockCountController;
use App\Http\Controllers\Api\V1\Inventory\StockMovementController;
use App\Http\Controllers\Api\V1\Inventory\WastageController;
use App\Http\Controllers\Api\V1\Purchasing\GoodsReceiptController;
use App\Http\Controllers\Api\V1\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Api\V1\Purchasing\PurchaseReturnController;
use App\Http\Controllers\Api\V1\Purchasing\SupplierController;
use App\Http\Controllers\Api\V1\Purchasing\SupplierPaymentController;
use App\Http\Controllers\Api\V1\Kitchen\KdsController;
use App\Http\Controllers\Api\V1\Kitchen\KitchenTicketController;
use App\Http\Controllers\Api\V1\Kitchen\StationController;
use App\Http\Controllers\Api\V1\Register\CashMovementController;
use App\Http\Controllers\Api\V1\Register\RegisterSessionController;
use App\Http\Controllers\Api\V1\Reports\InventoryReportController;
use App\Http\Controllers\Api\V1\Tables\DiningTableController;
use App\Http\Controllers\Api\V1\Tables\FloorController;
use App\Http\Controllers\Api\V1\Tables\OrderSplitController;
use App\Http\Controllers\Api\V1\Tables\TableSessionController;
use App\Http\Controllers\Api\V1\Reports\TableReportController;
use App\Http\Controllers\Api\V1\Reports\PricingReportController;
use App\Http\Controllers\Api\V1\Integration\AggregatorController;
use App\Http\Controllers\Api\V1\Integration\FiscalController;
use App\Http\Controllers\Api\V1\Accounting\CapitalController;
use App\Http\Controllers\Api\V1\Accounting\ExpenseController;
use App\Http\Controllers\Api\V1\Accounting\LedgerController;
use App\Http\Controllers\Api\V1\Hr\AttendanceController;
use App\Http\Controllers\Api\V1\Hr\EmployeeController;
use App\Http\Controllers\Api\V1\Hr\AdvanceController;
use App\Http\Controllers\Api\V1\Hr\CommissionController;
use App\Http\Controllers\Api\V1\Hr\PayrollController;
use App\Http\Controllers\Api\V1\Hr\SalaryComponentController;
use App\Http\Controllers\Api\V1\Hr\ShiftController;
use App\Http\Controllers\Api\V1\Reports\ReportSuiteController;
use App\Http\Controllers\Api\V1\Customers\CustomerController;
use App\Http\Controllers\Api\V1\Customers\CustomerPaymentController;
use App\Http\Controllers\Api\V1\Customers\LoyaltyController;
use App\Http\Controllers\Api\V1\Delivery\DeliveryController;
use App\Http\Controllers\Api\V1\Reports\DeliveryReportController;
use App\Http\Controllers\Api\V1\Pricing\ComboController;
use App\Http\Controllers\Api\V1\Pricing\PriceRuleController;
use App\Http\Controllers\Api\V1\Reports\KitchenReportController;
use App\Http\Controllers\Api\V1\Reports\RegisterReportController;
use App\Http\Controllers\Api\V1\Reports\ReportDocumentPdfController;
use App\Http\Controllers\Api\V1\Reports\SalesReportController;
use App\Http\Controllers\Api\V1\Reports\OperationsReportController;
use App\Http\Controllers\Api\V1\Reports\RecipeReportController;
use App\Http\Controllers\Api\V1\Reports\CustomerReportController;
use App\Http\Controllers\Api\V1\Reports\SupplierReportController;
use App\Http\Controllers\Api\V1\Reports\PurchaseReportController;
use App\Http\Controllers\Api\V1\Reports\MenuReportController;
use App\Http\Controllers\Api\V1\Settings\BranchController;
use App\Http\Controllers\Api\V1\Settings\BrandingController;
use App\Http\Controllers\Api\V1\Settings\PosSettingsController;
use App\Http\Controllers\Api\V1\Settings\RoleController;
use App\Http\Controllers\Api\V1\Settings\UserController as SettingsUserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Unified sign-in — one login for super admins and tenant users
|--------------------------------------------------------------------------
| The response `type` ('super_admin' | 'user') tells the SPA where to go.
*/
Route::post('login', [AuthController::class, 'login']);
Route::post('login/remember', [AuthController::class, 'remember'])->middleware('throttle:30,1');
Route::post('password/check', PasswordCheckController::class)->middleware('throttle:30,1');
Route::middleware('throttle:10,1')->group(function () {
    Route::post('forgot-password', [PasswordResetController::class, 'forgot']);
    Route::post('reset-password', [PasswordResetController::class, 'reset']);
});

/*
|--------------------------------------------------------------------------
| Platform API (/api/platform) — super admins, `super_admin` guard
|--------------------------------------------------------------------------
*/
Route::prefix('platform')->group(function () {
    Route::middleware(['auth:super_admin', 'idempotency'])->group(function () {
        Route::get('me', [PlatformAuthController::class, 'me']);
        Route::post('logout', [PlatformAuthController::class, 'logout']);

        // Platform metrics
        Route::get('metrics', [MetricController::class, 'index']);

        // Modules a plan is built from (read-only: seeded from config).
        Route::get('modules', [ModuleController::class, 'index']);

        // Plan CRUD
        Route::apiResource('plans', PlanController::class);

        // Tenants + lifecycle
        Route::get('tenants', [TenantController::class, 'index']);
        Route::post('tenants', [TenantController::class, 'store']);
        Route::get('tenants/{id}', [TenantController::class, 'show']);
        Route::put('tenants/{id}', [TenantController::class, 'update']);
        Route::delete('tenants/{id}', [TenantController::class, 'destroy']);
        Route::post('tenants/{id}/activate', [TenantController::class, 'activate']);
        Route::post('tenants/{id}/suspend', [TenantController::class, 'suspend']);
        Route::post('tenants/{id}/reactivate', [TenantController::class, 'reactivate']);
        Route::post('tenants/{id}/cancel', [TenantController::class, 'cancel']);

        // Subscriptions: grant a new one, renew, extend the trial, end it.
        Route::post('tenants/{id}/subscription', [SubscriptionController::class, 'assign']);
        Route::post('tenants/{id}/subscription/renew', [SubscriptionController::class, 'renew']);
        Route::post('tenants/{id}/subscription/extend-trial', [SubscriptionController::class, 'extendTrial']);
        Route::post('tenants/{id}/subscription/end', [SubscriptionController::class, 'end']);
        Route::get('tenants/{id}/invoices', [SubscriptionController::class, 'invoices']);

    });
});

/*
|--------------------------------------------------------------------------
| Aggregator ingestion (/api/integrations) — Phase 11
|--------------------------------------------------------------------------
| Authenticated by the AGGREGATOR's own token rather than a user session:
| nobody is signed in when foodpanda pushes an order at 2am. The middleware
| resolves the aggregator and sets the tenant context from it. Rate limited
| per aggregator so one noisy integration cannot drown the others.
*/
Route::prefix('integrations')
    ->middleware(['aggregator.token', 'throttle:aggregator'])
    ->group(function () {
        Route::post('orders', [AggregatorController::class, 'ingest']);
    });

/*
|--------------------------------------------------------------------------
| Tenant API (/api/v1) — tenant users, `user` guard + active-tenant gate
|--------------------------------------------------------------------------
|
| Every screen is gated by the `perm:` middleware against a permission from
| App\Support\Permissions — the same catalogue the Roles & permissions screen
| renders. The convention throughout this block is:
|
|   * a `perm:module.view` group around a block gates reaching the screen;
|   * an action-named permission on the route gates the action itself, e.g.
|     `perm:pos.register.void_line`, `perm:tables.plan.merge`.
|
| Abilities are named for what someone DOES, not for a database verb — "delete a
| POS Terminal" means nothing in a restaurant. Group and route middleware both
| apply, so voiding a line needs `pos.register.view` AND `pos.register.void_line`
| together — which is what "can work the till and void a line on it" means.
|
| Tenant admins bypass all of it (AppServiceProvider's Gate::before), so an
| owner can never lock themselves out of their own restaurant.
*/
Route::prefix('v1')->group(function () {
    // What a tenant may call even when its subscription has run out: who am
    // I (which is how the SPA learns it is locked out), the billing page that
    // says why and what to do, and signing out.
    Route::middleware(['auth:user', 'tenant.resolve', 'idempotency'])->group(function () {
        Route::get('me', [TenantAuthController::class, 'me']);
        Route::post('logout', [TenantAuthController::class, 'logout']);
        Route::get('billing', [BillingController::class, 'show'])
            ->middleware('perm:settings.subscription.view');
    });

    Route::middleware(['auth:user', 'tenant.active', 'idempotency'])->group(function () {
        // Session basics are never permission-gated — a user with no
        // permissions still has to be able to sign in and find that out.
        Route::put('me/profile', [TenantAuthController::class, 'updateProfile']);
        Route::put('me/password', [TenantAuthController::class, 'updatePassword']);
        Route::post('me/branch', [BranchContextController::class, 'update']);
    });

    Route::middleware(['auth:user', 'tenant.active', 'branch.context', 'idempotency'])->group(function () {

        // Today's real numbers for the landing screen. What comes back depends
        // on what the caller may see — a cashier gets their own takings.
        Route::get('dashboard', [DashboardController::class, 'index'])
            ->middleware('perm:dashboard.view');

        // Cashier/self-order menu (Redis-cached). Read by the till, the
        // catalogue screens and the kitchen alike.
        Route::get('menu', [MenuController::class, 'index'])
            ->middleware('perm:pos.register.view|catalogue.menu-items.view|kds.board.view');
        // Today's prices with live rules applied, so the till's cart matches
        // the bill.
        Route::get('menu/prices', [MenuController::class, 'prices'])
            ->middleware('perm:pos.register.view');

        // Product/deal photos. One endpoint for both builders: it hands back a
        // stored path that the form then saves like any other field.
        Route::post('uploads/image', [ImageUploadController::class, 'store'])
            ->middleware('perm:catalogue.menu-items.create|catalogue.menu-items.edit|pricing.combos.create|pricing.combos.edit');

        // Catalogue management (Phase 2)
        Route::prefix('catalogue')->group(function () {
            // Units + conversions
            // The recipe editor measures every line in a unit, so whoever may
            // build a recipe may read the unit list.
            Route::get('units', [UnitController::class, 'index'])
                ->middleware('perm:catalogue.units.view|catalogue.recipes.edit');

            Route::middleware('perm:catalogue.units.view')->group(function () {
                Route::post('units', [UnitController::class, 'store'])->middleware('perm:catalogue.units.create');
                Route::put('units/{unit}', [UnitController::class, 'update'])->middleware('perm:catalogue.units.edit');
                Route::delete('units/{unit}', [UnitController::class, 'destroy'])->middleware('perm:catalogue.units.delete');
            });

            Route::get('categories', [CategoryController::class, 'index'])
                ->middleware('perm:catalogue.categories.view|catalogue.recipes.view|catalogue.inventory.view');

            Route::middleware('perm:catalogue.categories.view')->group(function () {
                Route::post('categories', [CategoryController::class, 'store'])->middleware('perm:catalogue.categories.create');
                Route::put('categories/{category}', [CategoryController::class, 'update'])->middleware('perm:catalogue.categories.edit');
                Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->middleware('perm:catalogue.categories.delete');
            });

            Route::middleware('perm:catalogue.taxes.view')->group(function () {
                Route::get('taxes', [TaxController::class, 'index']);
                Route::post('taxes', [TaxController::class, 'store'])->middleware('perm:catalogue.taxes.create');
                Route::put('taxes/{tax}', [TaxController::class, 'update'])->middleware('perm:catalogue.taxes.edit');
                Route::delete('taxes/{tax}', [TaxController::class, 'destroy'])->middleware('perm:catalogue.taxes.delete');
            });

            // The recipe editor picks its ingredients from this list too.
            Route::get('inventory-items', [InventoryItemController::class, 'index'])
                ->middleware(['perm:catalogue.inventory.view|inventory.stock.view|inventory.wastage.record|catalogue.recipes.edit', 'costs']);

            Route::middleware('perm:catalogue.inventory.view')->group(function () {
                // One item in full — its details, its batches and its ledger.
                Route::get('inventory-items/{inventory_item}', [InventoryItemController::class, 'show'])->middleware('costs');
                Route::post('inventory-items', [InventoryItemController::class, 'store'])->middleware('perm:catalogue.inventory.create');
                Route::put('inventory-items/{inventory_item}', [InventoryItemController::class, 'update'])->middleware('perm:catalogue.inventory.edit');
                Route::delete('inventory-items/{inventory_item}', [InventoryItemController::class, 'destroy'])->middleware('perm:catalogue.inventory.delete');
            });

            Route::middleware('perm:catalogue.modifier-groups.view')->group(function () {
                Route::get('modifier-groups', [ModifierGroupController::class, 'index']);
                Route::get('modifier-groups/{modifier_group}', [ModifierGroupController::class, 'show']);
                Route::post('modifier-groups', [ModifierGroupController::class, 'store'])->middleware('perm:catalogue.modifier-groups.create');
                Route::put('modifier-groups/{modifier_group}', [ModifierGroupController::class, 'update'])->middleware('perm:catalogue.modifier-groups.edit');
                Route::delete('modifier-groups/{modifier_group}', [ModifierGroupController::class, 'destroy'])->middleware('perm:catalogue.modifier-groups.delete');
            });

            Route::middleware('perm:catalogue.menu-items.view')->group(function () {
                Route::get('menu-items', [MenuItemController::class, 'index']);
                Route::get('menu-items/{menu_item}', [MenuItemController::class, 'show']);
                Route::post('menu-items', [MenuItemController::class, 'store'])->middleware('perm:catalogue.menu-items.create');
                // Copying an item creates one, so it needs the create ability.
                Route::post('menu-items/{menu_item}/duplicate', [MenuItemController::class, 'duplicate'])
                    ->middleware('perm:catalogue.menu-items.create');
                Route::put('menu-items/{menu_item}', [MenuItemController::class, 'update'])->middleware('perm:catalogue.menu-items.edit');
                Route::delete('menu-items/{menu_item}', [MenuItemController::class, 'destroy'])->middleware('perm:catalogue.menu-items.delete');
            });

            // Recipe builder (variant + modifier levels)
            Route::middleware('perm:catalogue.recipes.view')->group(function () {
                Route::get('recipes', [RecipeController::class, 'index'])->middleware('costs');
                Route::get('variants/{variant}/recipe', [RecipeController::class, 'showForVariant'])->middleware('costs');
                Route::put('variants/{variant}/recipe', [RecipeController::class, 'saveForVariant'])->middleware('perm:catalogue.recipes.edit');
                Route::get('modifiers/{modifier}/recipe', [RecipeController::class, 'showForModifier'])->middleware('costs');
                Route::put('modifiers/{modifier}/recipe', [RecipeController::class, 'saveForModifier'])->middleware('perm:catalogue.recipes.edit');
            });
        });

        // Tender types. The till has to read them to take payment at all, so
        // viewing follows the register rather than the settings screen.
        Route::middleware('perm:settings.payment-methods.view|pos.register.view')->group(function () {
            Route::get('payment-methods', [PaymentMethodController::class, 'index']);
            Route::post('payment-methods', [PaymentMethodController::class, 'store'])->middleware('perm:settings.payment-methods.create');
            Route::put('payment-methods/{payment_method}', [PaymentMethodController::class, 'update'])->middleware('perm:settings.payment-methods.edit');
            Route::delete('payment-methods/{payment_method}', [PaymentMethodController::class, 'destroy'])->middleware('perm:settings.payment-methods.delete');
        });

        // Cashier / ordering (Phase 3)
        Route::prefix('orders')->group(function () {
            Route::get('/', [OrderController::class, 'index'])->middleware('perm:pos.history.view|pos.register.view');
            Route::get('{order}', [OrderController::class, 'show'])->middleware('perm:pos.history.view|pos.register.view');

            Route::post('/', [OrderController::class, 'store'])->middleware('perm:pos.register.sell');
            Route::put('{order}', [OrderController::class, 'update'])->middleware('perm:pos.register.sell');
            Route::post('{order}/confirm', [OrderController::class, 'confirm'])->middleware('perm:pos.register.sell');
            Route::post('{order}/send-out', [OrderController::class, 'sendOut'])->middleware('perm:pos.register.sell');
            Route::post('{order}/hand-over', [OrderController::class, 'handOver'])->middleware('perm:pos.register.sell');
            // Phase 8: sell a combo — its components become one line each.
            Route::post('{order}/combo', [OrderController::class, 'addCombo'])->middleware('perm:pos.register.sell');
            Route::post('{order}/pay', [CheckoutController::class, 'pay'])->middleware('perm:pos.payment.take');

            // Voids, discounts and reprints still ask for a manager PIN; this
            // only decides who may be prompted for one in the first place.
            Route::post('{order}/void', [OrderController::class, 'voidOrder'])->middleware('perm:pos.register.void_order|pos.history-all.void');
            Route::post('{order}/discount', [OrderController::class, 'discount'])->middleware('perm:pos.register.discount');
            Route::post('{order}/reprint', [OrderController::class, 'reprint'])->middleware('perm:pos.history.reprint');
            Route::post('{order}/items/{item}/void', [OrderController::class, 'voidItem'])->middleware('perm:pos.register.void_line');
            Route::post('{order}/items/{item}/price-override', [OrderController::class, 'priceOverride'])->middleware('perm:pos.register.price_override');
        });

        /*
        | Register sessions, petty cash, day close (Phase 4).
        |
        | The drawer is a two-person handshake and the permissions say so:
        | `open` and `close` are the manager's half, `verify` and `declare` are
        | the cashier's. Nobody needs all four, and a role holding both halves is
        | a deliberate choice an owner makes rather than the default.
        */
        // Your own drawer, and counting the float in it, are NOT permissioned.
        // A cashier handed a drawer must verify it before the till will sell, so
        // gating that step would only create a way to switch off something
        // mandatory — and the prompt has to work for whoever was handed the
        // drawer, whatever else their role covers. Ownership is the guard: the
        // service refuses a session that was opened for somebody else.
        Route::get('register/current', [RegisterSessionController::class, 'current']);
        Route::post('register/sessions/{session}/verify', [RegisterSessionController::class, 'verify']);

        Route::prefix('register')->middleware('perm:pos.session.view|pos.supervision.view')->group(function () {
            // Source selection belongs to petty-cash management, not to the
            // wider accounting-ledger permission.
            Route::get('sources', [RegisterSessionController::class, 'sources'])
                ->middleware('perm:pos.supervision.open');
            Route::get('staff', [RegisterSessionController::class, 'staff'])
                ->middleware('perm:pos.supervision.open');

            // Scoped to the caller's own drawers unless they hold supervision.
            Route::get('sessions', [RegisterSessionController::class, 'index']);
            Route::get('sessions/{session}', [RegisterSessionController::class, 'show']);

            // Manager: open a drawer for a named cashier with a set float.
            Route::post('sessions', [RegisterSessionController::class, 'store'])
                ->middleware('perm:pos.supervision.open');

            // Cashier: submit the blind end-of-day count.
            Route::post('sessions/{session}/declare', [RegisterSessionController::class, 'declare'])
                ->middleware('perm:pos.session.declare');

            // Manager: scrap a drawer that was never taken up.
            Route::delete('sessions/{session}', [RegisterSessionController::class, 'destroy'])
                ->middleware('perm:pos.supervision.open');

            // Manager: verify the cash against expected, then close.
            Route::post('sessions/{session}/close', [RegisterSessionController::class, 'close'])
                ->middleware('perm:pos.supervision.close');

            // A mid-shift read shows expected cash, so it is a manager's report.
            Route::get('sessions/{session}/x-report', [RegisterSessionController::class, 'xReport'])
                ->middleware('perm:pos.supervision.close|pos.supervision.view');

            // Append-only cash-drawer ledger.
            Route::get('sessions/{session}/movements', [CashMovementController::class, 'index']);
            Route::post('sessions/{session}/movements', [CashMovementController::class, 'store'])
                ->middleware('perm:pos.session.movement');
        });

        // Reports (Phase 3). Every report refuses a date that is not one, or a
        // range that ends before it starts (BUG-057).
        Route::prefix('reports')->middleware('report.dates')->group(function () {
            Route::post('document-pdf', ReportDocumentPdfController::class);
            Route::prefix('operations')->group(function () {
                Route::get('branches', [OperationsReportController::class, 'branches'])
                    ->middleware('perm:reports.tables.view|reports.delivery.view|reports.promotions.view|reports.kitchen.view');
                Route::get('tables', [OperationsReportController::class, 'tables'])
                    ->middleware('perm:reports.tables.view');
                Route::get('delivery', [OperationsReportController::class, 'delivery'])
                    ->middleware('perm:reports.delivery.view');
                Route::get('kitchen', [OperationsReportController::class, 'kitchen'])
                    ->middleware('perm:reports.kitchen.view');
            });

            Route::middleware('perm:reports.sales.view')->group(function () {
                Route::get('sales-overview', [SalesReportController::class, 'overview']);
                Route::get('sales-by-menu-item', [SalesReportController::class, 'salesByMenuItem']);
                Route::get('sales-by-category', [SalesReportController::class, 'salesByCategory']);
                Route::get('sales-by-customer', [SalesReportController::class, 'salesByCustomer']);
                Route::get('sales-by-channel', [SalesReportController::class, 'salesByChannel']);
                Route::get('daily-sales', [SalesReportController::class, 'dailySales']);
                Route::get('sales-by-payment-method', [SalesReportController::class, 'salesByPaymentMethod']);
                Route::get('voids-by-cashier', [SalesReportController::class, 'voidsByCashier']);
                Route::get('discounts-by-cashier', [SalesReportController::class, 'discountsByCashier']);
            });
            Route::get('menu-reports', [MenuReportController::class, 'index'])
                ->middleware('perm:reports.menu.view');

            // Phase 4: cash variance by cashier over a date range.
            Route::get('cash-variance-by-cashier', [RegisterReportController::class, 'cashVarianceByCashier'])
                ->middleware('perm:reports.sales.view');

            // Phase 5: the ticket list (one row per ticket, like Sale history)
            // plus the prep-time aggregates by station and by item.
            Route::middleware('perm:reports.kitchen.view')->group(function () {
                Route::get('kitchen-tickets', [KitchenReportController::class, 'tickets']);
                Route::get('prep-time-by-station', [KitchenReportController::class, 'prepTimeByStation']);
                Route::get('prep-time-by-item', [KitchenReportController::class, 'prepTimeByItem']);
            });

            // Phase 6: inventory, purchasing and wastage analytics.
            Route::middleware('perm:reports.inventory.view')->group(function () {
                Route::get('stock-valuation', [InventoryReportController::class, 'stockValuation']);
                Route::get('theoretical-vs-actual', [InventoryReportController::class, 'theoreticalVsActual']);
                Route::get('wastage-by-reason', [InventoryReportController::class, 'wastageByReason']);
                Route::get('food-cost-percent', [InventoryReportController::class, 'foodCostPercent']);
                Route::get('supplier-price-drift', [InventoryReportController::class, 'supplierPriceDrift']);
                Route::get('payables-ageing', [InventoryReportController::class, 'payablesAgeing']);
                Route::get('inventory-reports', [InventoryReportController::class, 'inventoryReport']);
            });
            Route::get('recipe-reports', [RecipeReportController::class, 'index'])
                ->middleware('perm:reports.recipes.view');

            // Customer and supplier account reports have their own permissions,
            // apart from the statement screens on the accounts themselves.
            Route::get('customer-reports', [CustomerReportController::class, 'index'])
                ->middleware(['module:customers', 'perm:reports.customers.view']);

            Route::get('supplier-reports', [SupplierReportController::class, 'index'])
                ->middleware(['module:purchasing', 'perm:reports.suppliers.view']);

            // Received purchases and confirmed supplier returns form one book.
            Route::get('purchase-reports', [PurchaseReportController::class, 'index'])
                ->middleware(['module:purchasing', 'perm:reports.purchases.view']);

            // Phase 9: customers, delivery and rider cash.
            Route::middleware('perm:reports.delivery.view')->group(function () {
                Route::get('repeat-customers', [DeliveryReportController::class, 'repeatCustomers']);
                Route::get('delivery-time-by-zone', [DeliveryReportController::class, 'deliveryTimeByZone']);
                Route::get('rider-settlement', [DeliveryReportController::class, 'riderSettlement']);
                Route::get('cod-outstanding', [DeliveryReportController::class, 'codOutstanding']);
            });

            // Phase 8: promotions and where discounts came from.
            Route::middleware('perm:reports.promotions.view')->group(function () {
                Route::get('promotion-uptake', [PricingReportController::class, 'promotionUptake']);
                Route::get('discounts-by-source', [PricingReportController::class, 'discountsBySource']);
            });

            // Phase 7: table service performance.
            Route::middleware('perm:reports.tables.view')->group(function () {
                Route::get('table-turn-time', [TableReportController::class, 'turnTime']);
                Route::get('sales-by-waiter', [TableReportController::class, 'salesByWaiter']);
                Route::get('average-cover-value', [TableReportController::class, 'averageCoverValue']);
            });
        });

        // Kitchen Display (Phase 5)
        Route::prefix('kitchen')->middleware('module:kitchen')->group(function () {
            Route::get('board', [KdsController::class, 'board'])->middleware('perm:kds.board.view');

            Route::middleware('perm:kds.stations.view')->group(function () {
                Route::get('stations', [StationController::class, 'index']);
                Route::post('stations', [StationController::class, 'store'])->middleware('perm:kds.stations.create');
                Route::get('stations/{station}', [StationController::class, 'show']);
                Route::put('stations/{station}', [StationController::class, 'update'])->middleware('perm:kds.stations.edit');
                Route::delete('stations/{station}', [StationController::class, 'destroy'])->middleware('perm:kds.stations.delete');
                Route::get('stations/{station}/menu-items', [StationController::class, 'menuItems']);
                Route::put('stations/{station}/menu-items', [StationController::class, 'syncMenuItems'])->middleware('perm:kds.stations.route_items');
            });

            Route::middleware('perm:kds.board.view')->group(function () {
                Route::get('tickets', [KitchenTicketController::class, 'index']);
                Route::post('tickets/{ticket}/start', [KitchenTicketController::class, 'start'])->middleware('perm:kds.board.start');
                Route::post('tickets/{ticket}/bump', [KitchenTicketController::class, 'bump'])->middleware('perm:kds.board.bump');
                Route::post('tickets/{ticket}/recall', [KitchenTicketController::class, 'recall'])->middleware('perm:kds.board.recall');
            });
        });

        // Inventory — stock ledger, on-hand & valuation (Phase 6a),
        // wastage and stock counts (Phase 6c).
        Route::prefix('inventory')->middleware('module:inventory')->group(function () {
            Route::middleware('perm:inventory.stock.view')->group(function () {
                Route::get('stock', [StockController::class, 'onHand'])->middleware('costs');
                Route::post('stock/adjust', [StockController::class, 'adjust'])->middleware('perm:inventory.stock.adjust');
                Route::get('stock/items/{inventoryItem}/movements', [StockController::class, 'movements'])->middleware('costs');
                // One item's whole stock position: its batches, its ledger.
                Route::get('stock/items/{inventoryItem}', [StockController::class, 'show'])->middleware('costs');
                // What "low stock" means for an item — set from the screen that
                // reads it, under the same ability that corrects a quantity.
                Route::put('stock/items/{inventoryItem}/reorder-level', [StockMovementController::class, 'setReorderLevel'])
                    ->middleware('perm:inventory.stock.adjust');

                // The stock ledger as its own screen. Recording a movement by
                // hand — wastage, breakage, a staff meal — writes off stock and
                // posts the cost, so it needs the adjust ability.
                Route::get('movements', [StockMovementController::class, 'index'])->middleware('costs');
                Route::get('movements/{stockMovement}', [StockMovementController::class, 'show'])->middleware('costs');
                Route::post('movements', [StockMovementController::class, 'store'])
                    ->middleware('perm:inventory.wastage.record|inventory.stock.adjust');
            });

            // Wastage documents. The screen that created these was folded into
            // Stock Movements (wastage is now a movement type), but the history
            // they hold is still readable.
            Route::middleware('perm:inventory.wastage.view')->group(function () {
                Route::get('wastages', [WastageController::class, 'index']);
                Route::post('wastages', [WastageController::class, 'store'])->middleware('perm:inventory.wastage.record');
                Route::get('wastages/{wastage}', [WastageController::class, 'show']);
            });

            // Stock counts: open (freezes theoretical) -> save counted -> post.
            Route::middleware('perm:inventory.counts.view')->group(function () {
                Route::get('stock-counts', [StockCountController::class, 'index']);
                Route::post('stock-counts', [StockCountController::class, 'store'])->middleware('perm:inventory.counts.start');
                Route::get('stock-counts/{stockCount}', [StockCountController::class, 'show']);
                Route::put('stock-counts/{stockCount}', [StockCountController::class, 'update'])->middleware('perm:inventory.counts.enter');
                Route::post('stock-counts/{stockCount}/post', [StockCountController::class, 'post'])->middleware('perm:inventory.counts.post');
                Route::post('stock-counts/{stockCount}/cancel', [StockCountController::class, 'cancel'])->middleware('perm:inventory.counts.cancel');
            });
        });

        // Fiscal & aggregators (Phase 11).
        Route::prefix('fiscal')->middleware(['module:integrations', 'perm:integrations.fiscal.view'])->group(function () {
            Route::get('profile', [FiscalController::class, 'profile']);
            Route::put('profile', [FiscalController::class, 'saveProfile'])->middleware('perm:integrations.fiscal.configure');
            Route::get('invoices', [FiscalController::class, 'invoices']);
            Route::post('invoices/{fiscalInvoice}/retry', [FiscalController::class, 'retry'])->middleware('perm:integrations.fiscal.retry');
            Route::get('reconciliation', [FiscalController::class, 'reconciliation']);
        });

        Route::prefix('aggregators')->middleware(['module:integrations', 'perm:integrations.aggregators.view'])->group(function () {
            Route::get('/', [AggregatorController::class, 'index']);
            Route::post('/', [AggregatorController::class, 'store'])->middleware('perm:integrations.aggregators.create');
            Route::put('{aggregator}', [AggregatorController::class, 'update'])->middleware('perm:integrations.aggregators.edit');
            Route::delete('{aggregator}', [AggregatorController::class, 'destroy'])->middleware('perm:integrations.aggregators.delete');
            Route::get('{aggregator}/skus', [AggregatorController::class, 'skus']);
            Route::post('{aggregator}/skus', [AggregatorController::class, 'storeSku'])->middleware('perm:integrations.aggregators.map_skus');
            Route::delete('{aggregator}/skus/{sku}', [AggregatorController::class, 'destroySku'])->middleware('perm:integrations.aggregators.delete');
        });

        // HR & payroll (Phase 10).
        Route::prefix('hr')->middleware('module:hr')->group(function () {
            Route::middleware('perm:hr.employees.view')->group(function () {
                Route::get('employees', [EmployeeController::class, 'index']);
                // Before employees/{employee}, or "form-meta" reads as an id.
                Route::get('employees/form-meta', [EmployeeController::class, 'formMeta']);
                Route::post('employees', [EmployeeController::class, 'store'])->middleware('perm:hr.employees.create');
                Route::get('employees/{employee}', [EmployeeController::class, 'show']);
                Route::put('employees/{employee}', [EmployeeController::class, 'update'])->middleware('perm:hr.employees.edit');
                Route::delete('employees/{employee}', [EmployeeController::class, 'destroy'])->middleware('perm:hr.employees.delete');
                Route::post('employees/{employee}/activate', [EmployeeController::class, 'activate'])->middleware('perm:hr.employees.edit');
                Route::get('employees/{employee}/assignable-users', [EmployeeController::class, 'assignableUsers']);
                Route::post('employees/{employee}/user', [EmployeeController::class, 'assignUser'])->middleware('perm:hr.employees.edit');
                Route::post('employees/{employee}/salary', [EmployeeController::class, 'storeSalary'])->middleware('perm:hr.employees.manage_pay');
                Route::post('employees/{employee}/deductions', [EmployeeController::class, 'storeDeduction'])->middleware('perm:hr.employees.manage_pay');
            });

            // Attendance.
            Route::middleware('perm:hr.attendance.view')->group(function () {
                Route::get('attendance', [AttendanceController::class, 'index']);
                Route::get('attendance/existing', [AttendanceController::class, 'existing']);
                Route::get('attendance/report', [AttendanceController::class, 'report']);
                Route::get('attendance/employee/{employee}', [AttendanceController::class, 'employeeReport']);
                Route::get('attendance/settings', [AttendanceController::class, 'settings']);
                Route::put('attendance/settings', [AttendanceController::class, 'updateSettings'])->middleware('perm:hr.attendance.settings');
                Route::middleware('perm:hr.attendance.mark')->group(function () {
                    Route::post('attendance/clock-in', [AttendanceController::class, 'clockIn']);
                    Route::post('attendance/clock-out', [AttendanceController::class, 'clockOut']);
                    Route::post('attendance/bulk', [AttendanceController::class, 'bulkStore']);
                });
                Route::get('attendance/{attendance}', [AttendanceController::class, 'show'])->whereNumber('attendance');
                Route::put('attendance/{attendance}', [AttendanceController::class, 'update'])->whereNumber('attendance')->middleware('perm:hr.attendance.edit');
                Route::delete('attendance/{attendance}', [AttendanceController::class, 'destroy'])->whereNumber('attendance')->middleware('perm:hr.attendance.edit');
            });

            // Shifts and the weekly roster. Attendance reads the shift list too.
            Route::get('shifts', [ShiftController::class, 'index'])->middleware('perm:hr.shifts.view|hr.attendance.view');
            Route::middleware('perm:hr.shifts.view')->group(function () {
                Route::post('shifts', [ShiftController::class, 'store'])->middleware('perm:hr.shifts.create');
                Route::put('shifts/{shift}', [ShiftController::class, 'update'])->middleware('perm:hr.shifts.edit');
                Route::delete('shifts/{shift}', [ShiftController::class, 'destroy'])->middleware('perm:hr.shifts.delete');
                Route::get('roster', [ShiftController::class, 'planner']);
                Route::post('roster', [ShiftController::class, 'assign'])->middleware('perm:hr.shifts.assign');
                Route::delete('roster', [ShiftController::class, 'unassign'])->middleware('perm:hr.shifts.assign');
                Route::post('roster/copy-week', [ShiftController::class, 'copyWeek'])->middleware('perm:hr.shifts.assign');
            });

            // Payroll runs. The settings route is declared before
            // payroll/{payrollRun} so "settings" is never read as a run id.
            Route::middleware('perm:hr.payroll.view')->group(function () {
                Route::get('payroll/settings', [PayrollController::class, 'settings']);
                Route::put('payroll/settings', [PayrollController::class, 'updateSettings'])->middleware('perm:hr.payroll.settings');

                Route::get('payroll/candidates', [PayrollController::class, 'candidates'])->middleware('perm:hr.payroll.create');

                Route::get('payroll', [PayrollController::class, 'index']);
                Route::post('payroll', [PayrollController::class, 'store'])->middleware('perm:hr.payroll.create');
                Route::get('payroll/{payrollRun}', [PayrollController::class, 'show']);
                Route::put('payroll/{payrollRun}', [PayrollController::class, 'update'])->middleware('perm:hr.payroll.create');
                Route::get('payroll/{payrollRun}/payslip/{line}', [PayrollController::class, 'payslip']);
                Route::delete('payroll/{payrollRun}', [PayrollController::class, 'destroy'])->middleware('perm:hr.payroll.delete');
                Route::post('payroll/{payrollRun}/recalculate', [PayrollController::class, 'recalculate'])->middleware('perm:hr.payroll.create');
                Route::post('payroll/{payrollRun}/approve', [PayrollController::class, 'approve'])->middleware('perm:hr.payroll.approve');
                Route::post('payroll/{payrollRun}/cancel', [PayrollController::class, 'cancel'])->middleware('perm:hr.payroll.delete');
                Route::post('payroll/{payrollRun}/paid', [PayrollController::class, 'markPaid'])->middleware('perm:hr.payroll.mark_paid');
            });

            // Salary components: the catalogue of earnings and deductions, and
            // who gets which. A bonus is an earning assigned for one month.
            Route::middleware('perm:hr.salary-components.view')->group(function () {
                Route::get('salary-components', [SalaryComponentController::class, 'index']);
                Route::get('salary-components/{salaryComponent}/assignees', [SalaryComponentController::class, 'assignees']);
                Route::get('employees/{employee}/components', [SalaryComponentController::class, 'forEmployee']);

                Route::middleware('perm:hr.salary-components.manage')->group(function () {
                    Route::post('salary-components', [SalaryComponentController::class, 'store']);
                    Route::put('salary-components/{salaryComponent}', [SalaryComponentController::class, 'update']);
                    Route::delete('salary-components/{salaryComponent}', [SalaryComponentController::class, 'destroy']);

                    Route::post('salary-components/{salaryComponent}/assign', [SalaryComponentController::class, 'assignMany']);
                    Route::post('employees/{employee}/components', [SalaryComponentController::class, 'assign']);
                    Route::put('salary-assignments/{assignment}', [SalaryComponentController::class, 'updateAssignment']);
                    Route::delete('salary-assignments/{assignment}', [SalaryComponentController::class, 'removeAssignment']);
                });
            });

            // Advances and loans. Payroll recovers them; this is issuing one,
            // taking a repayment in cash, and writing one off.
            Route::middleware('perm:hr.advances.view')->group(function () {
                Route::get('advances', [AdvanceController::class, 'index']);
                Route::get('advances/{advance}', [AdvanceController::class, 'show']);

                Route::middleware('perm:hr.advances.manage')->group(function () {
                    Route::post('advances', [AdvanceController::class, 'store']);
                    Route::post('advances/{advance}/repay', [AdvanceController::class, 'repay']);
                    Route::post('advances/{advance}/write-off', [AdvanceController::class, 'writeOff']);
                    Route::delete('advances/{advance}', [AdvanceController::class, 'destroy']);
                });
            });

            Route::post('employees/{employee}/advances', [EmployeeController::class, 'storeAdvance'])
                ->middleware('perm:hr.advances.manage');

            // The commission ledger. Rows are written by deliveries, orders and
            // shifts — there is nothing to create here by hand.
            Route::middleware('perm:hr.commissions.view')->group(function () {
                Route::get('commissions/summary', [CommissionController::class, 'summary']);
                Route::get('commissions', [CommissionController::class, 'index']);
                Route::delete('commissions/{commission}', [CommissionController::class, 'destroy'])->middleware('perm:hr.commissions.delete');
            });
        });

        // Expenses & accounts (Phase 10).
        Route::prefix('accounting')->middleware('module:accounting')->group(function () {
            Route::middleware('perm:accounting.expenses.view')->group(function () {
                Route::get('expense-categories', [ExpenseController::class, 'categories']);
                Route::post('expense-categories', [ExpenseController::class, 'storeCategory'])->middleware('perm:accounting.expenses.manage_categories');
                Route::put('expense-categories/{category}', [ExpenseController::class, 'updateCategory'])->middleware('perm:accounting.expenses.manage_categories');

                Route::get('expenses', [ExpenseController::class, 'index']);
                Route::post('expenses', [ExpenseController::class, 'store'])->middleware('perm:accounting.expenses.record');
                // Unpaid (credit) expenses are drafts: editable and deletable
                // until they are settled through Pay.
                Route::put('expenses/{expense}', [ExpenseController::class, 'update'])->middleware('perm:accounting.expenses.record');
                Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('perm:accounting.expenses.record');
                Route::post('expenses/{expense}/pay', [ExpenseController::class, 'pay'])->middleware('perm:accounting.expenses.record');
            });

            Route::middleware('perm:accounting.ledger.view')->group(function () {
                Route::get('accounts', [LedgerController::class, 'accounts']);
                // Declared before nothing collides: {account} is a numeric id,
                // so the two GETs below are unambiguous either way.
                Route::get('accounts/{account}', [LedgerController::class, 'showAccount']);
                Route::post('accounts', [LedgerController::class, 'storeAccount'])->middleware('perm:accounting.ledger.manage_accounts');
                Route::put('accounts/{account}', [LedgerController::class, 'updateAccount'])->middleware('perm:accounting.ledger.manage_accounts');
                Route::delete('accounts/{account}', [LedgerController::class, 'destroyAccount'])->middleware('perm:accounting.ledger.manage_accounts');
                Route::get('journal', [LedgerController::class, 'entries']);
                Route::post('journal', [LedgerController::class, 'post'])->middleware('perm:accounting.ledger.post_journal');
                // Undoing a posting IS a posting (the mirror image), so it
                // needs the same ability. The {reference} is a JE-XXXXXXXXXX.
                Route::post('journal/{reference}/reverse', [LedgerController::class, 'reverse'])
                    ->middleware('perm:accounting.ledger.post_journal');
                Route::get('trial-balance', [LedgerController::class, 'trialBalance']);

                // Owner capital — investments and withdrawals post straight to
                // the journal, so both writes need the post_journal ability.
                Route::get('capital', [CapitalController::class, 'index']);
                Route::post('capital/invest', [CapitalController::class, 'invest'])
                    ->middleware('perm:accounting.ledger.post_journal');
                Route::post('capital/withdraw', [CapitalController::class, 'withdraw'])
                    ->middleware('perm:accounting.ledger.post_journal');

                // Opening balance worksheet (draft -> finalize -> locked).
                Route::get('capital/opening', [CapitalController::class, 'opening']);
                Route::post('capital/opening/save', [CapitalController::class, 'saveOpening'])
                    ->middleware('perm:accounting.ledger.post_journal');
                Route::post('capital/opening/finalize', [CapitalController::class, 'finalizeOpening'])
                    ->middleware('perm:accounting.ledger.post_journal');
            });
            Route::middleware(['perm:accounting.reports.view', 'report.dates'])->group(function () {
                Route::get('reports/trial-balance', [LedgerController::class, 'reportTrialBalance']);
                Route::get('reports/general-ledger', [LedgerController::class, 'generalLedger']);
                Route::get('reports/profit-loss', [LedgerController::class, 'reportProfitLoss']);
                Route::get('reports/balance-sheet', [LedgerController::class, 'reportBalanceSheet']);
                Route::get('reports/cash-flow', [LedgerController::class, 'reportCashFlow']);
            });
        });

        // The Phase 10 report suite: one shape, CSV export on every report.
        // `?export=csv` additionally needs reports.suite.export, which the
        // controller checks — it is a query param, not a route of its own.
        Route::middleware(['perm:reports.suite.view', 'report.dates'])->group(function () {
            Route::get('report-suite', [ReportSuiteController::class, 'index']);
            Route::get('report-suite/{report}', [ReportSuiteController::class, 'show']);
        });

        // Customers & loyalty (Phase 9). `lookup` is the till's phone-first hop.
        //
        // A customer is also an ACCOUNT: the statement, receipts and balance
        // routes are the mirror of the supplier ones under /purchasing.
        Route::prefix('customers')->middleware(['module:customers', 'perm:customers.index.view|pos.register.view'])->group(function () {
            Route::get('/', [CustomerController::class, 'index']);
            // Static segments first — otherwise {customer} swallows them.
            Route::get('filters', [CustomerController::class, 'filters']);
            Route::post('lookup', [CustomerController::class, 'lookup']);
            Route::post('/', [CustomerController::class, 'store'])->middleware('perm:customers.index.create');
            Route::get('{customer}', [CustomerController::class, 'show']);
            Route::put('{customer}', [CustomerController::class, 'update'])->middleware('perm:customers.index.edit');
            Route::delete('{customer}', [CustomerController::class, 'destroy'])->middleware('perm:customers.index.delete');
            Route::get('{customer}/history', [CustomerController::class, 'history']);

            // The account half.
            Route::get('{customer}/statement', [CustomerController::class, 'statement'])
                ->middleware('perm:customers.index.view_ledger');
            Route::get('{customer}/documents', [CustomerController::class, 'documents'])
                ->middleware('perm:customers.index.view_ledger');

            Route::post('{customer}/addresses', [CustomerController::class, 'storeAddress'])->middleware('perm:customers.index.create');
            Route::put('{customer}/addresses/{address}', [CustomerController::class, 'updateAddress'])->middleware('perm:customers.index.edit');
            Route::delete('{customer}/addresses/{address}', [CustomerController::class, 'destroyAddress'])->middleware('perm:customers.index.delete');

            Route::get('{customer}/loyalty', [LoyaltyController::class, 'show']);
            Route::post('{customer}/loyalty/redeem', [LoyaltyController::class, 'redeem'])->middleware('perm:customers.index.redeem_points');
            // Handing out points by hand is an owner/manager action rather than
            // a till action, so it sits one notch above redeeming.
            Route::post('{customer}/loyalty/adjust', [LoyaltyController::class, 'adjust'])->middleware('perm:customers.index.adjust_points');
        });

        // Money in against a tab. Receiving it is a cash-handling act, so it is
        // gated one notch above simply reading the statement.
        Route::middleware('perm:customers.index.view_ledger')->group(function () {
            Route::get('customer-payments', [CustomerPaymentController::class, 'index']);
            Route::post('customer-payments', [CustomerPaymentController::class, 'store'])
                ->middleware('perm:customers.index.record_payment');
            Route::post('customer-payments/{customerPayment}/reverse', [CustomerPaymentController::class, 'reverse'])
                ->middleware('perm:customers.index.record_payment');
        });

        // Delivery: zones, riders and runs (Phase 9).
        Route::prefix('delivery')->middleware('module:delivery')->group(function () {
            Route::middleware('perm:delivery.setup.view|delivery.board.view|pos.register.view')->group(function () {
                Route::get('zones', [DeliveryController::class, 'zones']);
                Route::post('zones', [DeliveryController::class, 'storeZone'])->middleware('perm:delivery.setup.manage_zones');
                Route::put('zones/{zone}', [DeliveryController::class, 'updateZone'])->middleware('perm:delivery.setup.manage_zones');
                Route::delete('zones/{zone}', [DeliveryController::class, 'destroyZone'])->middleware('perm:delivery.setup.delete');
                // Every employee's name and mobile: rider setup only.
                Route::get('rider-employees', [DeliveryController::class, 'riderEmployees'])->middleware('perm:delivery.setup.manage_riders');
            });

            // The dispatch board needs the rider list too, so reading it is
            // allowed from either screen.
            Route::get('riders', [DeliveryController::class, 'riders'])->middleware('perm:delivery.setup.view|delivery.board.view|pos.register.view');
            Route::post('riders', [DeliveryController::class, 'storeRider'])->middleware('perm:delivery.setup.manage_riders');
            Route::put('riders/{rider}', [DeliveryController::class, 'updateRider'])->middleware('perm:delivery.setup.manage_riders');
            Route::get('riders/{rider}/settlement', [DeliveryController::class, 'settlementOrders'])
                ->middleware('perm:delivery.setup.view|delivery.board.view|pos.register.view');
            Route::get('riders/{rider}', [DeliveryController::class, 'rider'])
                ->middleware('perm:delivery.setup.view|delivery.board.view|pos.register.view');
            // Settling posts a cash_in movement into the caller's open drawer.
            Route::post('riders/{rider}/settle', [DeliveryController::class, 'settle'])->middleware('perm:delivery.board.settle|pos.payment.take');

            Route::middleware('perm:delivery.board.view')->group(function () {
                Route::get('runs', [DeliveryController::class, 'index']);
                Route::post('runs', [DeliveryController::class, 'store'])->middleware('perm:delivery.board.create');
                Route::post('runs/{delivery}/assign', [DeliveryController::class, 'assign'])->middleware('perm:delivery.board.assign');
                Route::put('runs/{delivery}/zone', [DeliveryController::class, 'updateRunZone'])->middleware('perm:delivery.board.assign');
                Route::post('runs/{delivery}/dispatch', [DeliveryController::class, 'dispatchRun'])->middleware('perm:delivery.board.dispatch');
                Route::post('runs/{delivery}/deliver', [DeliveryController::class, 'deliver'])->middleware('perm:delivery.board.complete');
                Route::post('runs/{delivery}/fail', [DeliveryController::class, 'fail'])->middleware('perm:delivery.board.complete');
            });
        });

        // Pricing, deals and combos (Phase 8).
        Route::prefix('pricing')->middleware('module:pricing')->group(function () {
            Route::middleware('perm:pricing.rules.view')->group(function () {
                // Static path before the parameterised routes.
                Route::get('price-rules/preview', [PriceRuleController::class, 'preview']);
                Route::get('price-rules', [PriceRuleController::class, 'index']);
                Route::get('price-rules/{price_rule}', [PriceRuleController::class, 'show']);
                Route::post('price-rules', [PriceRuleController::class, 'store'])->middleware('perm:pricing.rules.create');
                Route::put('price-rules/{price_rule}', [PriceRuleController::class, 'update'])->middleware('perm:pricing.rules.edit');
                Route::delete('price-rules/{price_rule}', [PriceRuleController::class, 'destroy'])->middleware('perm:pricing.rules.delete');
            });

            // The till reads combos in order to sell them, so viewing follows
            // the register as well as the combo screen.
            Route::middleware('perm:pricing.combos.view|pos.register.view')->group(function () {
                Route::get('combos', [ComboController::class, 'index']);
                Route::post('combos/{combo}/preview', [ComboController::class, 'preview']);
                Route::get('combos/{combo}', [ComboController::class, 'show']);
                Route::post('combos', [ComboController::class, 'store'])->middleware('perm:pricing.combos.create');
                Route::put('combos/{combo}', [ComboController::class, 'update'])->middleware('perm:pricing.combos.edit');
                Route::delete('combos/{combo}', [ComboController::class, 'destroy'])->middleware('perm:pricing.combos.delete');
            });
        });

        // Table service — floor plan, waiter flow, split & merge (Phase 7).
        Route::prefix('tables')->middleware('module:tables')->group(function () {
            // One-shot read the floor plan bootstraps from.
            Route::get('plan', [DiningTableController::class, 'plan'])->middleware('perm:tables.plan.view');
            Route::get('floors', [FloorController::class, 'index'])->middleware('perm:tables.manage.view|tables.plan.view');

            Route::middleware('perm:tables.manage.view')->group(function () {
                Route::post('floors', [FloorController::class, 'store'])->middleware('perm:tables.manage.create');
                Route::put('floors/{floor}', [FloorController::class, 'update'])->middleware('perm:tables.manage.edit');
                Route::delete('floors/{floor}', [FloorController::class, 'destroy'])->middleware('perm:tables.manage.delete');
            });

            Route::get('/', [DiningTableController::class, 'index'])->middleware('perm:tables.manage.view|tables.plan.view|pos.register.view');
            Route::post('/', [DiningTableController::class, 'store'])->middleware('perm:tables.manage.create');
            // Declared before {diningTable} so the static path wins.
            Route::put('positions', [DiningTableController::class, 'positions'])->middleware('perm:tables.manage.arrange');
            Route::put('{diningTable}', [DiningTableController::class, 'update'])->middleware('perm:tables.manage.edit');
            Route::delete('{diningTable}', [DiningTableController::class, 'destroy'])->middleware('perm:tables.manage.delete');
        });

        // Table visits: seat -> order -> bill -> settle. Transfers are approval-gated.
        Route::prefix('table-sessions')->middleware(['module:tables', 'perm:tables.plan.view|pos.register.view'])->group(function () {
            Route::get('/', [TableSessionController::class, 'index']);
            Route::post('/', [TableSessionController::class, 'store'])->middleware('perm:tables.plan.seat');
            Route::get('{tableSession}', [TableSessionController::class, 'show']);
            Route::put('{tableSession}', [TableSessionController::class, 'update'])->middleware('perm:tables.plan.seat');
            Route::post('{tableSession}/transfer-table', [TableSessionController::class, 'transferTable'])->middleware('perm:tables.plan.transfer');
            Route::post('{tableSession}/transfer-waiter', [TableSessionController::class, 'transferWaiter'])->middleware('perm:tables.plan.transfer');
            Route::post('{tableSession}/merge', [TableSessionController::class, 'merge'])->middleware('perm:tables.plan.merge');
            Route::post('{tableSession}/close', [TableSessionController::class, 'close'])->middleware('perm:tables.plan.close|pos.register.sell');
        });

        // Split bills, nested under the order they belong to.
        Route::prefix('orders/{order}/splits')->middleware('perm:tables.plan.view|pos.register.view')->group(function () {
            Route::get('/', [OrderSplitController::class, 'index']);
            Route::post('evenly', [OrderSplitController::class, 'evenly'])->middleware('perm:tables.plan.split');
            Route::post('by-item', [OrderSplitController::class, 'byItem'])->middleware('perm:tables.plan.split');
            Route::post('{split}/pay', [OrderSplitController::class, 'pay'])->middleware('perm:pos.payment.take');
            Route::delete('/', [OrderSplitController::class, 'destroy'])->middleware('perm:tables.plan.split');
        });

        // Purchasing — PO -> GRN -> Bill as three separate documents (Phase 6b).
        Route::prefix('purchasing')->middleware('module:purchasing')->group(function () {
            Route::middleware('perm:purchasing.suppliers.view')->group(function () {
                Route::get('suppliers', [SupplierController::class, 'index']);
                // Static segments before the wildcard, or `filters` binds as a
                // supplier id and 404s.
                Route::get('suppliers/filters', [SupplierController::class, 'filters']);
                Route::get('suppliers/{supplier}', [SupplierController::class, 'show']);
                // The supplier statement and the documents behind it.
                Route::get('suppliers/{supplier}/statement', [SupplierController::class, 'statement'])
                    ->middleware('perm:purchasing.suppliers.view_ledger');
                Route::get('suppliers/{supplier}/documents', [SupplierController::class, 'documents']);
                Route::post('suppliers', [SupplierController::class, 'store'])->middleware('perm:purchasing.suppliers.create');
                Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('perm:purchasing.suppliers.edit');
                Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->middleware('perm:purchasing.suppliers.delete');
            });

            Route::middleware('perm:purchasing.orders.view')->group(function () {
                Route::get('purchase-orders', [PurchaseOrderController::class, 'index']);
                Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('perm:purchasing.orders.create');
                Route::get('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show']);
                Route::put('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])->middleware('perm:purchasing.orders.edit');
                Route::delete('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'destroy'])->middleware('perm:purchasing.orders.cancel');
                Route::post('purchase-orders/{purchaseOrder}/confirm', [PurchaseOrderController::class, 'confirm'])->middleware('perm:purchasing.orders.confirm');
                Route::post('purchase-orders/{purchaseOrder}/revert', [PurchaseOrderController::class, 'revert'])->middleware('perm:purchasing.orders.confirm');
                Route::post('purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel'])->middleware('perm:purchasing.orders.cancel');
            });

            // Receiving is what moves stock and recalculates weighted-avg cost.
            Route::middleware('perm:purchasing.receipts.view')->group(function () {
                Route::get('goods-receipts', [GoodsReceiptController::class, 'index']);
                Route::post('goods-receipts', [GoodsReceiptController::class, 'store'])->middleware('perm:purchasing.receipts.receive');
                Route::get('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show']);
            });

            // Goods going back. A return belongs to the SUPPLIER — pick the
            // supplier and what is still on its shelves; the FIFO allocation
            // prices each slice at the delivery it came from.
            Route::middleware('perm:purchasing.returns.view')->group(function () {
                Route::get('purchase-returns', [PurchaseReturnController::class, 'index']);
                // Declared before the parameterised route so the model binder
                // never swallows it.
                Route::get('purchase-returns/returnable', [PurchaseReturnController::class, 'returnableItems']);
                Route::get('purchase-returns/{purchaseReturn}', [PurchaseReturnController::class, 'show']);
                Route::post('purchase-returns', [PurchaseReturnController::class, 'store'])
                    ->middleware('perm:purchasing.returns.create');
                Route::put('purchase-returns/{purchaseReturn}', [PurchaseReturnController::class, 'update'])
                    ->middleware('perm:purchasing.returns.create');
                Route::delete('purchase-returns/{purchaseReturn}', [PurchaseReturnController::class, 'destroy'])
                    ->middleware('perm:purchasing.returns.create');
                Route::post('purchase-returns/{purchaseReturn}/confirm', [PurchaseReturnController::class, 'confirm'])
                    ->middleware('perm:purchasing.returns.confirm');
            });

            // Settling up. Buying is always on credit, so a payment goes
            // against the supplier's running balance, never against an invoice.
            Route::middleware('perm:purchasing.payments.view')->group(function () {
                Route::get('supplier-payments', [SupplierPaymentController::class, 'index']);
                Route::post('supplier-payments', [SupplierPaymentController::class, 'store'])->middleware('perm:purchasing.payments.record');
                Route::post('supplier-payments/{supplierPayment}/reverse', [SupplierPaymentController::class, 'reverse'])
                    ->middleware('perm:purchasing.payments.reverse');
            });
        });

        /*
        | Settings — staff logins and the permission matrix itself.
        |
        | Only a tenant admin reaches these by default. An admin hands them to
        | someone else by granting settings.users / settings.roles to a role,
        | which is exactly the "give access to another user" path.
        */
        Route::prefix('settings')->group(function () {
            Route::middleware('perm:settings.users.view')->group(function () {
                Route::get('users', [SettingsUserController::class, 'index']);
                Route::post('users', [SettingsUserController::class, 'store'])->middleware('perm:settings.users.create');
                Route::get('users/{user}', [SettingsUserController::class, 'show']);
                Route::put('users/{user}', [SettingsUserController::class, 'update'])->middleware('perm:settings.users.edit');
                Route::delete('users/{user}', [SettingsUserController::class, 'destroy'])->middleware('perm:settings.users.disable');
                Route::post('users/{user}/restore', [SettingsUserController::class, 'restore'])->middleware('perm:settings.users.disable');
            });

            Route::middleware('perm:settings.roles.view')->group(function () {
                Route::get('roles', [RoleController::class, 'index']);
                Route::post('roles', [RoleController::class, 'store'])->middleware('perm:settings.roles.create');
                Route::get('roles/{role}', [RoleController::class, 'show']);
                Route::put('roles/{role}', [RoleController::class, 'update'])->middleware('perm:settings.roles.edit');
                Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware('perm:settings.roles.delete');
            });

            // Branches — the restaurant's outlets. Until now only the platform
            // provisioner could create one, so an owner opening a second
            // location had no way to add it.
            Route::middleware(['module:multi_branch', 'perm:settings.branches.view'])->group(function () {
                Route::get('branches', [BranchController::class, 'index']);
                Route::post('branches', [BranchController::class, 'store'])->middleware('perm:settings.branches.create');
                Route::get('branches/{branch}', [BranchController::class, 'show']);
                Route::put('branches/{branch}', [BranchController::class, 'update'])->middleware('perm:settings.branches.edit');
                Route::delete('branches/{branch}', [BranchController::class, 'destroy'])->middleware('perm:settings.branches.close');
                Route::post('branches/{branch}/restore', [BranchController::class, 'restore'])->middleware('perm:settings.branches.close');
            });

            Route::middleware('perm:settings.pos.view')->group(function () {
                Route::get('pos', [PosSettingsController::class, 'show']);
                Route::put('pos', [PosSettingsController::class, 'update'])->middleware('perm:settings.pos.edit');
            });

            // Appearance — logo, theme colours and receipt wording.
            Route::middleware('perm:settings.appearance.view')->group(function () {
                Route::get('appearance', [BrandingController::class, 'show']);
                Route::get('appearance/receipt-preview', [BrandingController::class, 'preview']);
                Route::put('appearance/branding', [BrandingController::class, 'updateBranding'])->middleware('perm:settings.appearance.edit');
                Route::put('appearance/receipt', [BrandingController::class, 'updateReceipt'])->middleware('perm:settings.appearance.edit');
                Route::post('appearance/reset-colours', [BrandingController::class, 'resetColours'])->middleware('perm:settings.appearance.edit');
            });
        });

        // Broadcasting auth for private channels (token-authenticated SPA).
        Route::post('broadcasting/auth', fn (Request $request) => Broadcast::auth($request));
    });
});