<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Sample deals for trying the POS terminal, built from the items that
 * TerminalDemoMenuSeeder adds (it is run first if they are missing).
 *
 *   php artisan db:seed --class=TerminalDemoDealsSeeder
 *   TENANT_ID=3 php artisan db:seed --class=TerminalDemoDealsSeeder
 *
 * The deals cover each way a slot can be set up, so every path through the
 * deal dialog gets exercised:
 *   - a fixed part (one option, nothing to choose)
 *   - pick one of several
 *   - an upgrade that costs extra (price_delta)
 *   - a slot that gives two of what was picked (quantity 2)
 *   - pick two different ones (min = max = 2)
 *
 * Each deal's photo is a COPY of a menu photo under combos/, because deleting
 * a deal deletes its photo and must not take a menu item's picture with it.
 *
 * Safe to run more than once: deals are matched by code.
 */
class TerminalDemoDealsSeeder extends Seeder
{
    /**
     * Deals keyed by code. Prices in rupees. Each slot:
     *   [name, min, max, quantity, [ [item, size, upgrade rupees], ... ]]
     * A size of null means the item's first size.
     */
    private const DEALS = [
        'DEAL-BURGER-MEAL' => [
            'name' => 'Burger Meal',
            'description' => 'Any burger, 6 crispy wings and a dessert.',
            'price' => 750,
            'photo' => 'Classic Beef Burger',
            'slots' => [
                ['Burger', 1, 1, 1, [
                    ['Classic Beef Burger', 'Single', 0],
                    ['Kofta Burger', null, 0],
                    ['Aussie Burger', null, 50],
                    ['Lamb Tzatziki Burger', null, 80],
                    ['Classic Beef Burger', 'Double', 150],
                ]],
                ['Side', 1, 1, 1, [
                    ['Crispy Wings', '6 Piece', 0],
                ]],
                ['Dessert', 1, 1, 1, [
                    ['Raspberry Brownie', null, 0],
                    ['Apple Pie', null, 0],
                ]],
            ],
        ],
        'DEAL-SHAWARMA-DUO' => [
            'name' => 'Shawarma Duo',
            'description' => 'Two of the same shawarma or wrap.',
            'price' => 480,
            'photo' => 'Chicken Shawarma',
            'slots' => [
                ['Shawarma x2', 1, 1, 2, [
                    ['Chicken Shawarma', 'Small', 0],
                    ['Chicken Shawarma', 'Large', 100],
                    ['Beef Shawarma Wrap', null, 120],
                    ['Chicken Fajita Wrap', null, 150],
                ]],
            ],
        ],
        'DEAL-CHICKEN-BUCKET' => [
            'name' => 'Chicken Lovers Bucket',
            'description' => '4 piece fried chicken, 6 wings and karaage.',
            'price' => 1500,
            'photo' => 'Crispy Fried Chicken',
            'slots' => [
                ['Fried chicken', 1, 1, 1, [
                    ['Crispy Fried Chicken', '4 Piece', 0],
                ]],
                ['Wings', 1, 1, 1, [
                    ['Crispy Wings', '6 Piece', 0],
                    ['Crispy Wings', '12 Piece', 300],
                ]],
                ['Karaage', 1, 1, 1, [
                    ['Chicken Karaage', null, 0],
                ]],
            ],
        ],
        'DEAL-PIZZA-PASTA' => [
            'name' => 'Pizza & Pasta Night',
            'description' => 'A medium Margherita, any pasta and a dessert.',
            'price' => 1900,
            'photo' => 'Margherita Pizza',
            'slots' => [
                ['Pizza', 1, 1, 1, [
                    ['Margherita Pizza', 'Medium', 0],
                    ['Margherita Pizza', 'Large', 350],
                ]],
                ['Pasta', 1, 1, 1, [
                    ['Spaghetti Bolognese', null, 0],
                    ['Fajita Mac & Cheese', null, 0],
                    ['Beef Lasagne', null, 100],
                ]],
                ['Dessert', 1, 1, 1, [
                    ['Chocolate Gateau', null, 0],
                    ['New York Cheesecake', null, 80],
                ]],
            ],
        ],
        'DEAL-FAMILY-FEAST' => [
            'name' => 'Family Feast',
            'description' => 'Large pizza, chicken, full biryani and two desserts. Feeds 4.',
            'price' => 3600,
            'photo' => 'Lamb Biryani',
            'slots' => [
                ['Pizza', 1, 1, 1, [
                    ['Margherita Pizza', 'Large', 0],
                ]],
                ['Chicken', 1, 1, 1, [
                    ['Crispy Fried Chicken', '4 Piece', 0],
                    ['Tandoori Chicken', 'Half', 0],
                ]],
                ['Rice', 1, 1, 1, [
                    ['Lamb Biryani', 'Full', 0],
                ]],
                ['Desserts (pick 2)', 2, 2, 1, [
                    ['Chocolate Gateau', null, 0],
                    ['New York Cheesecake', null, 0],
                    ['Raspberry Brownie', null, 0],
                    ['Sticky Toffee Pudding', null, 0],
                ]],
            ],
        ],
        'DEAL-SWEET-TOOTH' => [
            'name' => 'Sweet Tooth Box',
            'description' => 'Any two desserts.',
            'price' => 650,
            'photo' => 'Chocolate Gateau',
            'slots' => [
                ['Desserts (pick 2)', 2, 2, 1, [
                    ['Chocolate Gateau', null, 0],
                    ['New York Cheesecake', null, 0],
                    ['Raspberry Brownie', null, 0],
                    ['Apple Pie', null, 0],
                    ['Sticky Toffee Pudding', null, 0],
                    ['Pancake Stack', null, 0],
                ]],
            ],
        ],
    ];

    public function run(): void
    {
        $tenantId = (int) (env('TENANT_ID') ?: DB::table('tenants')->orderBy('id')->value('id'));
        if (! $tenantId) {
            $this->command?->error('No tenant found. Create one first.');

            return;
        }

        // The deals are made of the demo menu, so make sure it is there.
        if (! DB::table('menu_items')->where('tenant_id', $tenantId)->where('sku', 'like', 'DEMO-%')->exists()) {
            $this->call(TerminalDemoMenuSeeder::class);
        }

        $now = now();
        $added = 0;
        $sort = (int) DB::table('combos')->where('tenant_id', $tenantId)->max('sort_order');

        foreach (self::DEALS as $code => $deal) {
            if (DB::table('combos')->where('tenant_id', $tenantId)->where('code', $code)->exists()) {
                continue;
            }

            // Resolve every option first: a deal with a missing part is
            // skipped whole rather than saved half-built.
            $slots = [];
            foreach ($deal['slots'] as [$slotName, $min, $max, $qty, $options]) {
                $resolved = [];
                foreach ($options as [$item, $size, $upgrade]) {
                    $variantId = $this->variant($tenantId, $item, $size);
                    if ($variantId === null) {
                        $this->command?->warn("  ! skipped {$deal['name']}: no \"{$item}".($size ? " ({$size})" : '').'" on the menu');

                        continue 3;
                    }
                    $resolved[] = [$variantId, $upgrade];
                }
                $slots[] = [$slotName, $min, $max, $qty, $resolved];
            }

            DB::transaction(function () use ($tenantId, $code, $deal, $slots, $now, &$sort) {
                $comboId = DB::table('combos')->insertGetId([
                    'tenant_id' => $tenantId,
                    'category_id' => null,
                    'tax_id' => null,
                    'name' => $deal['name'],
                    'code' => $code,
                    'description' => $deal['description'],
                    'image' => $this->photo($tenantId, $code, $deal['photo']),
                    'price' => $deal['price'] * 100, // paisa
                    'is_active' => true,
                    'sort_order' => ++$sort,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($slots as $s => [$slotName, $min, $max, $qty, $options]) {
                    $slotId = DB::table('combo_slots')->insertGetId([
                        'tenant_id' => $tenantId,
                        'combo_id' => $comboId,
                        'name' => $slotName,
                        'min_choices' => $min,
                        'max_choices' => $max,
                        'quantity' => $qty,
                        'sort_order' => $s,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    foreach ($options as $o => [$variantId, $upgrade]) {
                        DB::table('combo_slot_options')->insert([
                            'tenant_id' => $tenantId,
                            'combo_slot_id' => $slotId,
                            'menu_item_variant_id' => $variantId,
                            'price_delta' => $upgrade * 100,
                            'sort_order' => $o,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            });

            $added++;
            $this->command?->line("  + {$deal['name']}  (Rs {$deal['price']})");
        }

        $this->command?->info("Added {$added} deals for tenant {$tenantId}.");
    }

    /** The variant of a demo item by size; null size means its first size. */
    private function variant(int $tenantId, string $item, ?string $size): ?int
    {
        return DB::table('menu_item_variants as v')
            ->join('menu_items as m', 'm.id', '=', 'v.menu_item_id')
            ->where('m.tenant_id', $tenantId)
            ->where('m.name', $item)
            ->where('v.is_active', true)
            ->when($size !== null, fn ($q) => $q->where('v.name', $size))
            ->orderBy('v.sort_order')
            ->value('v.id');
    }

    /** Copy the named item's photo to combos/ for this deal. */
    private function photo(int $tenantId, string $code, string $item): ?string
    {
        $source = DB::table('menu_items')->where('tenant_id', $tenantId)->where('name', $item)->value('image');
        $disk = Storage::disk('public');

        if (! $source || ! $disk->exists($source)) {
            return null;
        }

        $path = 'combos/demo'.str_replace('-', '', Str::slug($code)).'.'.pathinfo($source, PATHINFO_EXTENSION);
        if (! $disk->exists($path)) {
            $disk->copy($source, $path);
        }

        return $path;
    }
}
