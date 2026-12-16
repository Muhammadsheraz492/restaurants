<?php

namespace Database\Seeders;

use App\Services\MenuService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Go.Eleven's "Special Deals" poster (Deal 01 – Deal 12) as POS deals.
 *
 *   php artisan db:seed --class=GoElevenDealsSeeder
 *   TENANT_ID=2 php artisan db:seed --class=GoElevenDealsSeeder
 *
 * Works on a menu that already has these products under its own names
 * ("Reg Gol Burger", "Thender Filler burger", "Small - Shawarma" …): each
 * part is looked up by those names first, and only a product the menu does
 * not have yet is created. Existing deals are UPDATED, not duplicated: a deal
 * is matched by its code (GE-DEAL-01 …) or else by its name ("Deal 01" …),
 * and its contents, description and photo are rebuilt from the poster. Its
 * id stays, so past orders still point at it.
 *
 * Deal prices and contents are as printed on the poster. Products this
 * seeder creates get placeholder prices (the poster only prices the deals):
 * adjust them in Catalogue → Menu items. Existing products are not touched.
 *
 * Photos are cut from the poster (database/seeders/assets/go-eleven).
 * Safe to run more than once.
 */
class GoElevenDealsSeeder extends Seeder
{
    /**
     * Products the deals are made of, by key:
     *   names    existing menu names to use, first match wins (case-insensitive)
     *   create   [category, name, photo, [size => rupees], size to use]
     *            when no existing product matches
     */
    private const PARTS = [
        'zinger_burger' => ['names' => ['Zinger Burger'], 'create' => ['Burgers', 'Zinger Burger', 'deal05', ['Regular' => 450], null]],
        'goal_burger' => ['names' => ['Reg Gol Burger', 'Goal Burger', 'Gol Burger'], 'create' => ['Burgers', 'Goal Burger', 'deal04', ['Regular' => 250], null]],
        'patty_burger' => ['names' => ['Patty Burger', 'Petty Burger'], 'create' => ['Burgers', 'Patty Burger', 'deal09', ['Regular' => 300], null]],
        'chapli_burger' => ['names' => ['Chapli Burger'], 'create' => ['Burgers', 'Chapli Burger', 'deal10', ['Regular' => 400], null]],
        'thunder_filler' => ['names' => ['Thender Filler burger', 'Thunder Filler Burger', 'Thunder Filler'], 'create' => ['Burgers', 'Thunder Filler Burger', 'deal11', ['Regular' => 450], null]],
        'zinger_shawarma' => ['names' => ['Zinger - Shawarma', 'Zinger Shawarma'], 'create' => ['Shawarma & Wraps', 'Zinger Shawarma', 'deal01', ['Regular' => 300], null]],
        'small_shawarma' => ['names' => ['Small - Shawarma', 'Small Shawarma'], 'create' => ['Shawarma & Wraps', 'Shawarma', 'deal07', ['Small' => 200, 'Regular' => 280], 'Small']],
        'zinger_paratha' => ['names' => ['Zinger paratha'], 'create' => ['Shawarma & Wraps', 'Zinger Paratha', 'deal08', ['Regular' => 400], null]],
        'platter_shawarma' => ['names' => ['Platter Shawarma', 'Plater Shawarma', 'Shawarma Platter'], 'create' => ['Shawarma & Wraps', 'Platter Shawarma', 'deal12', ['Regular' => 850], null]],
        'nuggets_6' => ['names' => ['6 piece Nuggets'], 'create' => ['Chicken', 'Chicken Nuggets', 'deal06', ['6 Piece' => 350, '10 Piece' => 550], '6 Piece']],
        'wings_6' => ['names' => ['6 piece wings'], 'create' => ['Chicken', 'Chicken Wings', 'deal06', ['6 Piece' => 400, '12 Piece' => 750], '6 Piece']],
        // The poster's plain "Fries" is the regular (large) portion.
        'fries' => ['names' => ['Large Fries', 'Regular Fries'], 'create' => ['Sides & Drinks', 'Fries', 'fries', ['Small' => 150, 'Regular' => 250], 'Regular']],
        'small_fries' => ['names' => ['Small Fries'], 'create' => ['Sides & Drinks', 'Fries', 'fries', ['Small' => 150, 'Regular' => 250], 'Small']],
        'sauce' => ['names' => ['Dip Sauce', 'Sauce'], 'create' => ['Sides & Drinks', 'Dip Sauce', 'sauce', ['Regular' => 50], null]],
        'drink_nr' => ['names' => ['NR Bottle', 'cold drink NR'], 'create' => ['Sides & Drinks', 'Soft Drink', 'cola', ['NR Bottle' => 100, '1 Litre' => 180, '1.5 Litre' => 250], 'NR Bottle']],
        'drink_1l' => ['names' => ['1 Litre Bottle', 'cold drink 1 litre', 'cold drink coke 1'], 'create' => ['Sides & Drinks', 'Soft Drink', 'cola', ['NR Bottle' => 100, '1 Litre' => 180, '1.5 Litre' => 250], '1 Litre']],
        'drink_15l' => ['names' => ['cold drink coke 1.5', '1.5 Litre Bottle'], 'create' => ['Sides & Drinks', 'Soft Drink', 'cola', ['NR Bottle' => 100, '1 Litre' => 180, '1.5 Litre' => 250], '1.5 Litre']],
    ];

    /** Code => [name, rupees, poster text, [[part key, quantity], ...]] */
    private const DEALS = [
        'GE-DEAL-01' => ['Deal 01', 1140, '3 Zinger Shawarma + Fries + 1 Sauce + 1 litre bottle',
            [['zinger_shawarma', 3], ['fries', 1], ['sauce', 1], ['drink_1l', 1]]],
        'GE-DEAL-02' => ['Deal 02', 1180, '3 Small Shawarma + 2 Zinger Shawarma + 1 litre bottle',
            [['small_shawarma', 3], ['zinger_shawarma', 2], ['drink_1l', 1]]],
        'GE-DEAL-03' => ['Deal 03', 500, 'Zinger Burger + Fries + NR bottle',
            [['zinger_burger', 1], ['fries', 1], ['drink_nr', 1]]],
        'GE-DEAL-04' => ['Deal 04', 330, 'Goal Burger + Fries + NR bottle',
            [['goal_burger', 1], ['fries', 1], ['drink_nr', 1]]],
        'GE-DEAL-05' => ['Deal 05', 1750, '4 Zinger Burger + Small Fries + 1.5 litre bottle',
            [['zinger_burger', 4], ['small_fries', 1], ['drink_15l', 1]]],
        'GE-DEAL-06' => ['Deal 06', 750, '6 Nuggets + 6 Wings + Fries + NR bottle',
            [['nuggets_6', 1], ['wings_6', 1], ['fries', 1], ['drink_nr', 1]]],
        'GE-DEAL-07' => ['Deal 07', 780, '3 Small Shawarma + Small Fries + 1 Sauce + 1 litre bottle',
            [['small_shawarma', 3], ['small_fries', 1], ['sauce', 1], ['drink_1l', 1]]],
        'GE-DEAL-08' => ['Deal 08', 1550, '3 Zinger Paratha + 6 Nuggets + 1 Sauce + 1 litre bottle',
            [['zinger_paratha', 3], ['nuggets_6', 1], ['sauce', 1], ['drink_1l', 1]]],
        'GE-DEAL-09' => ['Deal 09', 1650, '5 Patty Burger + Small Fries + 1 Sauce + 1.5 litre bottle',
            [['patty_burger', 5], ['small_fries', 1], ['sauce', 1], ['drink_15l', 1]]],
        'GE-DEAL-10' => ['Deal 10', 2000, '4 Chapli Burger + 2 Thunder Filler + 1.5 litre bottle',
            [['chapli_burger', 4], ['thunder_filler', 2], ['drink_15l', 1]]],
        'GE-DEAL-11' => ['Deal 11', 860, '2 Thunder Filler + 2 NR bottles',
            [['thunder_filler', 2], ['drink_nr', 2]]],
        'GE-DEAL-12' => ['Deal 12', 750, 'Platter Shawarma',
            [['platter_shawarma', 1]]],
    ];

    private const ASSETS = __DIR__.'/assets/go-eleven';

    /** Category => names an existing menu may use for it. */
    private const CATEGORY_NAMES = [
        'Burgers' => ['Burgers', 'Burger'],
        'Shawarma & Wraps' => ['Shawarma & Wraps', 'Shawarma', 'Shawarmas'],
        'Chicken' => ['Chicken', 'Nuggets', 'Wings'],
        'Sides & Drinks' => ['Sides & Drinks', 'Drinks', 'Cold Drinks', 'Sides'],
    ];

    private int $tenantId;

    /** @var array<string, array{variant: int, label: string}> */
    private array $resolved = [];

    private int $itemsCreated = 0;

    public function run(): void
    {
        $this->tenantId = (int) (env('TENANT_ID') ?: DB::table('tenants')->orderBy('id')->value('id'));
        if (! $this->tenantId || ! DB::table('tenants')->where('id', $this->tenantId)->exists()) {
            $this->command?->error('No tenant found. Create one first, or pass TENANT_ID.');

            return;
        }

        [$created, $updated] = DB::transaction(function () {
            foreach (array_keys(self::PARTS) as $key) {
                $this->resolvePart($key);
            }

            return $this->seedDeals();
        });

        // The till reads a cached menu; drop it so everything shows at once.
        app(MenuService::class)->flush($this->tenantId);

        $this->command?->info("Tenant {$this->tenantId}: {$this->itemsCreated} products added, {$created} deals added, {$updated} deals updated.");
    }

    /** @return array{0: int, 1: int} created, updated */
    private function seedDeals(): array
    {
        $now = now();
        $created = $updated = 0;
        $sort = (int) DB::table('combos')->where('tenant_id', $this->tenantId)->max('sort_order');

        foreach (self::DEALS as $code => [$name, $rupees, $description, $parts]) {
            $existing = DB::table('combos')->where('tenant_id', $this->tenantId)->where('code', $code)->first()
                ?? DB::table('combos')->where('tenant_id', $this->tenantId)->where('name', $name)->orderBy('id')->first();

            $photo = $this->photo('combos', 'deal'.substr($code, -2), "deal {$name}", $existing?->image);
            $fields = [
                'name' => $name,
                'code' => $code,
                'description' => $description,
                'price' => $rupees * 100, // paisa
                'image' => $photo,
                'updated_at' => $now,
            ];

            if ($existing) {
                DB::table('combos')->where('id', $existing->id)->update($fields);
                // The app's own edit screen rebuilds slots the same way; past
                // orders reference the deal, not its slots.
                DB::table('combo_slots')->where('combo_id', $existing->id)->delete();
                $comboId = $existing->id;
                $updated++;
                $verb = '~';
            } else {
                $comboId = DB::table('combos')->insertGetId($fields + [
                    'tenant_id' => $this->tenantId,
                    'category_id' => null,
                    'tax_id' => null,
                    'is_active' => true,
                    'sort_order' => ++$sort,
                    'created_at' => $now,
                ]);
                $created++;
                $verb = '+';
            }

            // Every part is fixed: one option, nothing for the guest to pick.
            foreach ($parts as $s => [$key, $qty]) {
                $part = $this->resolved[$key];
                $slotId = DB::table('combo_slots')->insertGetId([
                    'tenant_id' => $this->tenantId,
                    'combo_id' => $comboId,
                    'name' => $part['label'],
                    'min_choices' => 1,
                    'max_choices' => 1,
                    'quantity' => $qty,
                    'sort_order' => $s,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('combo_slot_options')->insert([
                    'tenant_id' => $this->tenantId,
                    'combo_slot_id' => $slotId,
                    'menu_item_variant_id' => $part['variant'],
                    'price_delta' => 0,
                    'sort_order' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $contents = collect($parts)->map(fn ($p) => ($p[1] > 1 ? "{$p[1]} x " : '').$this->resolved[$p[0]]['label'])->implode(', ');
            $this->command?->line("  {$verb} {$name}  Rs {$rupees}: {$contents}");
        }

        return [$created, $updated];
    }

    /** Find the product for a part on this menu, or create it. */
    private function resolvePart(string $key): void
    {
        ['names' => $names, 'create' => [$category, $name, $photo, $sizes, $size]] = self::PARTS[$key];

        // 1. A product the menu already has, under one of its known names.
        foreach ($names as $candidate) {
            $item = DB::table('menu_items')
                ->where('tenant_id', $this->tenantId)
                ->where('is_active', true)
                ->whereRaw('LOWER(TRIM(name)) = ?', [Str::lower(trim($candidate))])
                ->orderBy('id')
                ->first(['id', 'name']);
            if ($item && ($variant = $this->variantOf($item->id, null))) {
                $this->resolved[$key] = ['variant' => $variant, 'label' => trim($item->name)];

                return;
            }
        }

        // 2. One this seeder made before (matched by its SKU), else make it.
        $sku = 'GE-'.Str::upper(Str::slug($name));
        $itemId = DB::table('menu_items')->where('tenant_id', $this->tenantId)->where('sku', $sku)->value('id')
            ?? $this->createItem($category, $name, $photo, $sizes, $sku);

        $this->resolved[$key] = [
            'variant' => $this->variantOf($itemId, $size),
            'label' => $size && count($sizes) > 1 ? "{$name} ({$size})" : $name,
        ];
    }

    private function variantOf(int $itemId, ?string $size): ?int
    {
        return DB::table('menu_item_variants')
            ->where('menu_item_id', $itemId)
            ->where('is_active', true)
            ->when($size !== null, fn ($q) => $q->where('name', $size))
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->value('id');
    }

    /** @param  array<string, int>  $sizes */
    private function createItem(string $category, string $name, string $photo, array $sizes, string $sku): int
    {
        $now = now();
        // Use the menu's own category where it has one ("Shawarma" rather
        // than a second "Shawarma & Wraps"); create ours only if none fits.
        $categoryId = DB::table('categories')->where('tenant_id', $this->tenantId)
            ->whereIn(DB::raw('LOWER(name)'), array_map('strtolower', self::CATEGORY_NAMES[$category] ?? [$category]))
            ->orderByRaw('LOWER(name) = ? DESC', [strtolower($category)])
            ->value('id')
            ?? DB::table('categories')->insertGetId([
                'tenant_id' => $this->tenantId,
                'parent_id' => null,
                'name' => $category,
                'sort_order' => (int) DB::table('categories')->where('tenant_id', $this->tenantId)->max('sort_order') + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $itemId = DB::table('menu_items')->insertGetId([
            'tenant_id' => $this->tenantId,
            'category_id' => $categoryId,
            'tax_id' => null,
            'name' => $name,
            'description' => null,
            'sku' => $sku,
            'image' => $this->photo('menu', $photo, $name),
            'is_active' => true,
            'is_available' => true,
            'allows_half_and_half' => false,
            'sort_order' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $i = 0;
        foreach ($sizes as $sizeName => $rupees) {
            DB::table('menu_item_variants')->insert([
                'tenant_id' => $this->tenantId,
                'menu_item_id' => $itemId,
                'name' => $sizeName,
                'price' => $rupees * 100, // paisa
                'sku' => $sku.'-'.Str::upper(Str::slug($sizeName)),
                'is_default' => $i === 0,
                'is_active' => true,
                'sort_order' => $i++,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->itemsCreated++;
        $this->command?->line("  + product {$category} / {$name}");

        return $itemId;
    }

    /**
     * Put a poster photo on the public disk and return its path. A record
     * that already has a photo keeps it. Each record gets its own file
     * (deleting a deal deletes its photo); names are letters and digits only,
     * as the upload endpoint issues.
     */
    private function photo(string $dir, string $asset, string $for, ?string $current = null): ?string
    {
        $disk = Storage::disk('public');
        if ($current && $disk->exists($current)) {
            return $current;
        }

        $source = self::ASSETS."/{$asset}.jpg";
        if (! is_file($source)) {
            return $current;
        }

        $path = $dir.'/goeleven'.str_replace('-', '', Str::slug($for)).'.jpg';
        if (! $disk->exists($path)) {
            $disk->put($path, file_get_contents($source));
        }

        return $path;
    }
}
