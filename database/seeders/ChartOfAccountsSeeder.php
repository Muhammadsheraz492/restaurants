<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/**
 * The default chart of accounts every new tenant starts with.
 *
 * Shaped for a restaurant rather than a general trader: stock is split into
 * food / beverage / consumables so food-cost percentage is a real number, sales
 * are split the same way so the two sides line up, and the write-off reasons a
 * kitchen actually has (wastage, spoilage, staff meals) each get their own line
 * instead of being buried in cost of sales.
 *
 * Two levels of grouping: `is_header` rows group and are never posted to; leaf
 * rows are what journal entries name. `is_system` marks the accounts the
 * posting code depends on, which is why they cannot be deleted.
 *
 * Seeding is idempotent — running it again fills in accounts a tenant is
 * missing and leaves the names they have edited alone.
 */
class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        // Standalone `db:seed` run: top up every tenant that exists.
        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) {
            app(TenantContext::class)->runAs($tenant->id, fn () => $this->seedTenant($tenant->id));
        });
    }

    /** Seed (or top up) one tenant's books. */
    public function seedTenant(int $tenantId): void
    {
        foreach (self::tree() as $group) {
            $parent = $this->upsert($tenantId, $group, null, 1);

            foreach ($group['children'] ?? [] as $child) {
                if (isset($child['children'])) {
                    $sub = $this->upsert($tenantId, $child, $parent, 2);

                    foreach ($child['children'] as $leaf) {
                        $this->upsert($tenantId, $leaf, $sub, 3);
                    }

                    continue;
                }

                $this->upsert($tenantId, $child, $parent, 2);
            }
        }
    }

    /**
     * Create the account unless this tenant already has that code. An existing
     * row keeps the name the tenant gave it — only the parent link, level and
     * system flag are repaired, because the posting code relies on all three.
     */
    protected function upsert(int $tenantId, array $data, ?Account $parent, int $level): Account
    {
        $existing = Account::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('code', $data['code'])
            ->first();

        if ($existing) {
            $existing->forceFill([
                'parent_id' => $parent?->id,
                'level' => $level,
                'is_system' => $data['is_system'] ?? true,
            ])->save();

            return $existing;
        }

        return Account::forceCreate([
            'tenant_id' => $tenantId,
            'parent_id' => $parent?->id,
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'type' => $data['type'],
            'subtype' => $data['subtype'] ?? null,
            'normal_balance' => $data['normal_balance'] ?? Account::defaultNormalBalance($data['type']),
            'level' => $level,
            'is_header' => $data['is_header'] ?? false,
            'is_system' => $data['is_system'] ?? true,
            'is_cash' => $data['is_cash'] ?? false,
            'is_bank_account' => $data['is_bank_account'] ?? false,
            'is_active' => true,
        ]);
    }

    /**
     * The default tree. Codes are spaced so a tenant can slot their own
     * accounts in between without renumbering anything.
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(): array
    {
        $asset = Account::TYPE_ASSET;
        $liability = Account::TYPE_LIABILITY;
        $equity = Account::TYPE_EQUITY;
        $income = Account::TYPE_INCOME;
        $expense = Account::TYPE_EXPENSE;
        $credit = ['normal_balance' => Account::BALANCE_CREDIT];
        $debit = ['normal_balance' => Account::BALANCE_DEBIT];
        $header = ['is_header' => true];

        return [
            // ---------------------------------------------------------- ASSETS
            ['code' => '1000', 'name' => 'Assets', 'type' => $asset] + $header + ['children' => [
                ['code' => '1100', 'name' => 'Current Assets', 'type' => $asset] + $header + ['children' => [
                    ['code' => '1110', 'name' => 'Cash in Hand', 'type' => $asset, 'subtype' => 'cash', 'is_cash' => true, 'description' => 'Till floats and the safe'],
                    ['code' => '1115', 'name' => 'Petty Cash', 'type' => $asset, 'subtype' => 'cash', 'is_cash' => true],
                    ['code' => '1120', 'name' => 'Cash at Bank', 'type' => $asset, 'subtype' => 'bank', 'is_cash' => true, 'is_bank_account' => true],
                    ['code' => '1125', 'name' => 'Card Settlement Receivable', 'type' => $asset, 'subtype' => 'accounts_receivable', 'description' => 'Card takings the acquirer has not settled yet'],
                    ['code' => '1130', 'name' => 'Accounts Receivable', 'type' => $asset, 'subtype' => 'accounts_receivable', 'description' => 'Account customers and corporate tabs'],
                    ['code' => '1135', 'name' => 'Aggregator Receivable', 'type' => $asset, 'subtype' => 'accounts_receivable', 'description' => 'Owed by the delivery platforms'],
                    ['code' => '1140', 'name' => 'Inventory — Food', 'type' => $asset, 'subtype' => 'inventory'],
                    ['code' => '1145', 'name' => 'Inventory — Beverage', 'type' => $asset, 'subtype' => 'inventory'],
                    ['code' => '1150', 'name' => 'Inventory — Consumables', 'type' => $asset, 'subtype' => 'inventory', 'description' => 'Packaging, cleaning, disposables'],
                    ['code' => '1160', 'name' => 'Prepaid Expenses', 'type' => $asset, 'subtype' => 'prepaid_expense'],
                    ['code' => '1165', 'name' => 'Security Deposits', 'type' => $asset, 'subtype' => 'other_asset', 'description' => 'Rent and utility deposits'],
                    ['code' => '1170', 'name' => 'Input Sales Tax', 'type' => $asset, 'subtype' => 'input_tax', 'description' => 'Sales tax paid on purchases, reclaimable'],
                    ['code' => '1175', 'name' => 'Advance Tax (Withholding)', 'type' => $asset, 'subtype' => 'advance_tax', 'description' => 'Tax deducted at source'],
                    ['code' => '1180', 'name' => 'Advance to Supplier', 'type' => $asset, 'subtype' => 'supplier_advance', 'description' => 'Paid before the goods arrived'],
                    ['code' => '1190', 'name' => 'Advance to Employee', 'type' => $asset, 'subtype' => 'employee_advance'],
                ]],
                ['code' => '1200', 'name' => 'Fixed Assets', 'type' => $asset] + $header + ['children' => [
                    ['code' => '1210', 'name' => 'Kitchen Equipment', 'type' => $asset, 'subtype' => 'fixed_asset'],
                    ['code' => '1215', 'name' => 'Accumulated Depreciation — Kitchen Equipment', 'type' => $asset, 'subtype' => 'fixed_asset'] + $credit,
                    ['code' => '1220', 'name' => 'Furniture & Fixtures', 'type' => $asset, 'subtype' => 'fixed_asset'],
                    ['code' => '1225', 'name' => 'Accumulated Depreciation — Furniture', 'type' => $asset, 'subtype' => 'fixed_asset'] + $credit,
                    ['code' => '1230', 'name' => 'Crockery, Cutlery & Utensils', 'type' => $asset, 'subtype' => 'fixed_asset'],
                    ['code' => '1240', 'name' => 'Vehicles', 'type' => $asset, 'subtype' => 'fixed_asset'],
                    ['code' => '1245', 'name' => 'Accumulated Depreciation — Vehicles', 'type' => $asset, 'subtype' => 'fixed_asset'] + $credit,
                    ['code' => '1250', 'name' => 'Computer & POS Equipment', 'type' => $asset, 'subtype' => 'fixed_asset'],
                    ['code' => '1255', 'name' => 'Accumulated Depreciation — Computer & POS', 'type' => $asset, 'subtype' => 'fixed_asset'] + $credit,
                    ['code' => '1260', 'name' => 'Leasehold Improvements', 'type' => $asset, 'subtype' => 'fixed_asset', 'description' => 'Fit-out of a rented premises'],
                    ['code' => '1265', 'name' => 'Accumulated Depreciation — Leasehold', 'type' => $asset, 'subtype' => 'fixed_asset'] + $credit,
                ]],
            ]],

            // ----------------------------------------------------- LIABILITIES
            ['code' => '2000', 'name' => 'Liabilities', 'type' => $liability] + $header + ['children' => [
                ['code' => '2100', 'name' => 'Current Liabilities', 'type' => $liability] + $header + ['children' => [
                    ['code' => '2110', 'name' => 'Accounts Payable', 'type' => $liability, 'subtype' => 'accounts_payable', 'description' => 'Owed to suppliers — the control account behind every supplier statement'],
                    ['code' => '2120', 'name' => 'Wages Payable', 'type' => $liability, 'subtype' => 'payroll_liability', 'description' => 'Net pay owed to staff'],
                    ['code' => '2125', 'name' => 'Payroll Deductions Payable', 'type' => $liability, 'subtype' => 'payroll_liability'],
                    ['code' => '2130', 'name' => 'Output Sales Tax', 'type' => $liability, 'subtype' => 'output_tax', 'description' => 'Sales tax charged to guests, owed onward'],
                    ['code' => '2140', 'name' => 'Withholding Tax Payable', 'type' => $liability, 'subtype' => 'tax_payable'],
                    ['code' => '2150', 'name' => 'Income Tax Payable', 'type' => $liability, 'subtype' => 'tax_payable'],
                    ['code' => '2160', 'name' => 'Accrued Expenses', 'type' => $liability, 'subtype' => 'current_liability'],
                    ['code' => '2170', 'name' => 'Tips Payable', 'type' => $liability, 'subtype' => 'current_liability', 'description' => 'Service charge collected and owed to staff'],
                    ['code' => '2180', 'name' => 'Customer Advances & Deposits', 'type' => $liability, 'subtype' => 'customer_advance', 'description' => 'Function and catering bookings paid up front'],
                    ['code' => '2185', 'name' => 'Gift Card & Loyalty Liability', 'type' => $liability, 'subtype' => 'current_liability', 'description' => 'Sold or earned but not yet redeemed'],
                    ['code' => '2190', 'name' => 'Short Term Loans', 'type' => $liability, 'subtype' => 'current_liability'],
                ]],
                ['code' => '2200', 'name' => 'Long Term Liabilities', 'type' => $liability] + $header + ['children' => [
                    ['code' => '2210', 'name' => 'Long Term Loans', 'type' => $liability, 'subtype' => 'long_term_liability'],
                    ['code' => '2220', 'name' => 'Lease Liability', 'type' => $liability, 'subtype' => 'long_term_liability'],
                ]],
            ]],

            // ---------------------------------------------------------- EQUITY
            ['code' => '3000', 'name' => 'Equity', 'type' => $equity] + $header + ['children' => [
                ['code' => '3100', 'name' => "Owner's Capital", 'type' => $equity, 'subtype' => 'owner_equity'],
                ['code' => '3200', 'name' => 'Retained Earnings', 'type' => $equity, 'subtype' => 'retained_earnings'],
                ['code' => '3300', 'name' => 'Current Year Earnings', 'type' => $equity, 'subtype' => 'retained_earnings'],
                ['code' => '3400', 'name' => "Owner's Drawings", 'type' => $equity, 'subtype' => 'owner_equity'] + $debit,
                ['code' => '3500', 'name' => 'Opening Balance Equity', 'type' => $equity, 'subtype' => 'opening_balance', 'description' => 'The other side of balances carried in when the system went live'],
            ]],

            // --------------------------------------------------------- REVENUE
            ['code' => '4000', 'name' => 'Revenue', 'type' => $income] + $header + ['children' => [
                ['code' => '4100', 'name' => 'Food Sales', 'type' => $income, 'subtype' => 'sales'],
                ['code' => '4110', 'name' => 'Beverage Sales', 'type' => $income, 'subtype' => 'sales'],
                ['code' => '4120', 'name' => 'Delivery & Service Charges', 'type' => $income, 'subtype' => 'sales'],
                ['code' => '4130', 'name' => 'Aggregator Sales', 'type' => $income, 'subtype' => 'sales', 'description' => 'Orders taken through the delivery platforms'],
                ['code' => '4300', 'name' => 'Sales Returns & Voids', 'type' => $income, 'subtype' => 'sales_return'] + $debit,
                ['code' => '4400', 'name' => 'Sales Discounts', 'type' => $income, 'subtype' => 'sales_discount'] + $debit,
                ['code' => '4600', 'name' => 'Other Income', 'type' => $income, 'subtype' => 'other_income'],
                ['code' => '4700', 'name' => 'Inventory Adjustment Gain', 'type' => $income, 'subtype' => 'inventory_gain', 'description' => 'Stock found by a count — kept out of sales'],
            ]],

            // --------------------------------------------------- COST OF SALES
            ['code' => '5000', 'name' => 'Cost of Sales', 'type' => $expense] + $header + ['children' => [
                ['code' => '5100', 'name' => 'Cost of Sales — Food', 'type' => $expense, 'subtype' => 'cost_of_goods_sold'],
                ['code' => '5110', 'name' => 'Cost of Sales — Beverage', 'type' => $expense, 'subtype' => 'cost_of_goods_sold'],
                ['code' => '5150', 'name' => 'Cost of Sales — Consumables', 'type' => $expense, 'subtype' => 'cost_of_goods_sold', 'description' => 'Packaging used on delivery and takeaway'],
                ['code' => '5200', 'name' => 'Purchase Returns & Allowances', 'type' => $expense, 'subtype' => 'purchase_return'] + $credit,
                ['code' => '5300', 'name' => 'Purchase Discounts', 'type' => $expense, 'subtype' => 'purchase_discount'] + $credit,
                ['code' => '5400', 'name' => 'Freight & Carriage In', 'type' => $expense, 'subtype' => 'cost_of_goods_sold'],
                // One account per reason stock leaves without being sold, so a
                // write-off never hides inside cost of sales.
                ['code' => '5500', 'name' => 'Inventory Adjustment Loss', 'type' => $expense, 'subtype' => 'inventory_loss', 'description' => 'Shortfall found by a stock count'],
                ['code' => '5600', 'name' => 'Wastage & Spoilage', 'type' => $expense, 'subtype' => 'wastage', 'description' => 'Prep waste, spoilage, expired stock'],
                ['code' => '5700', 'name' => 'Staff Meals', 'type' => $expense, 'subtype' => 'staff_meals'],
                ['code' => '5800', 'name' => 'Complimentary & Marketing Meals', 'type' => $expense, 'subtype' => 'complimentary'],
            ]],

            // ---------------------------------------------- OPERATING EXPENSES
            ['code' => '6000', 'name' => 'Operating Expenses', 'type' => $expense] + $header + ['children' => [
                ['code' => '6100', 'name' => 'Salaries & Wages', 'type' => $expense, 'subtype' => 'salary_expense'],
                ['code' => '6110', 'name' => 'Staff Benefits & Welfare', 'type' => $expense, 'subtype' => 'payroll_expense'],
                ['code' => '6120', 'name' => 'EOBI & Social Security', 'type' => $expense, 'subtype' => 'payroll_expense'],
                ['code' => '6130', 'name' => 'Staff Uniforms', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6200', 'name' => 'Rent', 'type' => $expense, 'subtype' => 'rent_expense'],
                ['code' => '6210', 'name' => 'Utilities — Electricity & Gas', 'type' => $expense, 'subtype' => 'utilities_expense'],
                ['code' => '6215', 'name' => 'Utilities — Water', 'type' => $expense, 'subtype' => 'utilities_expense'],
                ['code' => '6220', 'name' => 'Telephone & Internet', 'type' => $expense, 'subtype' => 'utilities_expense'],
                ['code' => '6300', 'name' => 'Kitchen Supplies & Small Wares', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6310', 'name' => 'Cleaning & Sanitation', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6320', 'name' => 'Laundry & Linen', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6330', 'name' => 'Printing & Stationery', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6350', 'name' => 'General Operating Expenses', 'type' => $expense, 'subtype' => 'operating_expense', 'description' => 'Where uncategorised operating spend lands'],
                ['code' => '6400', 'name' => 'Insurance', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6500', 'name' => 'Depreciation', 'type' => $expense, 'subtype' => 'depreciation'],
                ['code' => '6600', 'name' => 'Repairs & Maintenance', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6700', 'name' => 'Transport & Fuel', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6800', 'name' => 'Marketing & Advertising', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6900', 'name' => 'Professional & Legal Fees', 'type' => $expense, 'subtype' => 'operating_expense'],
                ['code' => '6950', 'name' => 'Licences & Regulatory Fees', 'type' => $expense, 'subtype' => 'operating_expense', 'description' => 'Food authority, music, signage'],
            ]],

            // -------------------------------------------------- OTHER EXPENSES
            ['code' => '7000', 'name' => 'Other Expenses', 'type' => $expense] + $header + ['children' => [
                ['code' => '7100', 'name' => 'Bank Charges', 'type' => $expense, 'subtype' => 'other_expense'],
                ['code' => '7150', 'name' => 'Card Processing Fees', 'type' => $expense, 'subtype' => 'other_expense'],
                ['code' => '7200', 'name' => 'Aggregator Commission', 'type' => $expense, 'subtype' => 'other_expense', 'description' => 'Commission the delivery platforms keep'],
                ['code' => '7300', 'name' => 'Interest Expense', 'type' => $expense, 'subtype' => 'other_expense'],
                ['code' => '7400', 'name' => 'Bad Debt Expense', 'type' => $expense, 'subtype' => 'other_expense'],
                ['code' => '7500', 'name' => 'Miscellaneous Expense', 'type' => $expense, 'subtype' => 'other_expense'],
                ['code' => '7600', 'name' => 'Cash Over & Short', 'type' => $expense, 'subtype' => 'cash_variance', 'description' => 'Till variance found at close'],
            ]],

            // ------------------------------------------------------------- TAX
            ['code' => '8000', 'name' => 'Tax Expenses', 'type' => $expense] + $header + ['children' => [
                ['code' => '8100', 'name' => 'Income Tax Expense', 'type' => $expense, 'subtype' => 'tax_expense'],
                ['code' => '8200', 'name' => 'Further Tax & Excise Duty', 'type' => $expense, 'subtype' => 'tax_expense'],
            ]],
        ];
    }
}
