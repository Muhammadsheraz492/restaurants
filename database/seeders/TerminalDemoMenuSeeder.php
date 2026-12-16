<?php

namespace Database\Seeders;

use App\Services\MenuService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A small menu WITH photos, for trying the POS terminal by hand.
 *
 *   php artisan db:seed --class=TerminalDemoMenuSeeder
 *   TENANT_ID=3 php artisan db:seed --class=TerminalDemoMenuSeeder
 *
 * Photos come from TheMealDB (looked up by dish name) and are saved on the
 * public disk under menu/, exactly where an upload would land. If a photo
 * cannot be fetched, a plain coloured tile with the dish name is drawn instead,
 * so the seeder still works offline.
 *
 * Safe to run more than once: categories are matched by name and items by SKU,
 * so a second run adds nothing it already added.
 */
class TerminalDemoMenuSeeder extends Seeder
{
    /**
     * category => [ [name, TheMealDB search term, [variant => price in rupees], half & half], ... ]
     *
     * @var array<string, array<int, array{0: string, 1: string, 2: array<string, int>, 3?: bool}>>
     */
    private const MENU = [
        'Burgers' => [
            ['Classic Beef Burger', 'Big Mac', ['Single' => 450, 'Double' => 650]],
            ['Kofta Burger', 'kofta burgers', ['Regular' => 420]],
            ['Aussie Burger', 'Aussie Burgers', ['Regular' => 520]],
            ['Lamb Tzatziki Burger', 'Lamb Tzatziki Burgers', ['Regular' => 560]],
        ],
        'Shawarma & Wraps' => [
            ['Chicken Shawarma', 'Chicken Shawarma with homemade garlic herb yoghurt sauce', ['Small' => 250, 'Large' => 380]],
            ['Beef Shawarma Wrap', 'Shawarma chuck roast wrap', ['Regular' => 420]],
            ['Chicken Fajita Wrap', 'Chicken Fajita', ['Regular' => 480]],
        ],
        'Chicken' => [
            ['Crispy Fried Chicken', 'Kentucky Fried Chicken', ['2 Piece' => 480, '4 Piece' => 900]],
            ['Crispy Wings', 'Extra crispy chicken wings', ['6 Piece' => 380, '12 Piece' => 700]],
            ['Chicken Karaage', 'Chicken Karaage', ['Regular' => 520]],
            ['Tandoori Chicken', 'Tandoori chicken', ['Quarter' => 450, 'Half' => 850]],
            ['Adana Kebab', 'Adana kebab', ['Regular' => 600]],
        ],
        'Rice & Curry' => [
            ['Lamb Biryani', 'Lamb Biryani', ['Single' => 550, 'Full' => 1000]],
            ['Chicken Handi', 'Chicken Handi', ['Half' => 900, 'Full' => 1700]],
        ],
        'Pizza & Pasta' => [
            ['Margherita Pizza', 'Pizza Express Margherita', ['Small' => 700, 'Medium' => 1100, 'Large' => 1500], true],
            ['Spaghetti Bolognese', 'Spaghetti Bolognese', ['Regular' => 750]],
            ['Beef Lasagne', 'Lasagne', ['Regular' => 850]],
            ['Fajita Mac & Cheese', 'Chicken Fajita Mac and Cheese', ['Regular' => 700]],
        ],
        'Desserts' => [
            ['Chocolate Gateau', 'Chocolate Gateau', ['Slice' => 350]],
            ['New York Cheesecake', 'New York cheesecake', ['Slice' => 450]],
            ['Raspberry Brownie', 'Chocolate Raspberry Brownies', ['Regular' => 300]],
            ['Apple Pie', 'Apple Pie', ['Slice' => 320]],
            ['Sticky Toffee Pudding', 'Sticky Toffee Pudding', ['Regular' => 400]],
            ['Pancake Stack', 'Pancakes', ['Regular' => 380]],
        ],
    ];

    public function run(): void
    {
        $tenantId = (int) (env('TENANT_ID') ?: DB::table('tenants')->orderBy('id')->value('id'));
        if (! $tenantId) {
            $this->command?->error('No tenant found. Create one first.');

            return;
        }

        $now = now();
        $added = 0;
        $categorySort = (int) DB::table('categories')->where('tenant_id', $tenantId)->max('sort_order');

        foreach (self::MENU as $categoryName => $items) {
            $categoryId = DB::table('categories')
                ->where('tenant_id', $tenantId)
                ->where('name', $categoryName)
                ->value('id');

            $categoryId ??= DB::table('categories')->insertGetId([
                'tenant_id' => $tenantId,
                'parent_id' => null,
                'name' => $categoryName,
                'sort_order' => ++$categorySort,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($items as $sort => $item) {
                [$name, $search, $variants] = $item;
                $sku = 'DEMO-'.Str::upper(Str::slug($name));

                if (DB::table('menu_items')->where('tenant_id', $tenantId)->where('sku', $sku)->exists()) {
                    continue;
                }

                $itemId = DB::table('menu_items')->insertGetId([
                    'tenant_id' => $tenantId,
                    'category_id' => $categoryId,
                    'tax_id' => null,
                    'name' => $name,
                    'description' => null,
                    'sku' => $sku,
                    'image' => $this->photo($name, $search),
                    'is_active' => true,
                    'is_available' => true,
                    'allows_half_and_half' => (bool) ($item[3] ?? false),
                    'sort_order' => $sort,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $i = 0;
                foreach ($variants as $variantName => $rupees) {
                    DB::table('menu_item_variants')->insert([
                        'tenant_id' => $tenantId,
                        'menu_item_id' => $itemId,
                        'name' => $variantName,
                        'price' => $rupees * 100, // stored in paisa
                        'sku' => $sku.'-'.Str::upper(Str::slug($variantName)),
                        'is_default' => $i === 0,
                        'is_active' => true,
                        'sort_order' => $i++,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $added++;
                $this->command?->line("  + {$categoryName} / {$name}");
            }
        }

        // The till reads a cached menu; drop it so the new items show at once.
        app(MenuService::class)->flush($tenantId);

        $this->command?->info("Added {$added} menu items for tenant {$tenantId}.");
    }

    /** Fetch the dish photo onto the public disk; fall back to a drawn tile. */
    private function photo(string $name, string $search): string
    {
        $path = 'menu/demo'.str_replace('-', '', Str::slug($name)).'.jpg';
        $disk = Storage::disk('public');

        if ($disk->exists($path)) {
            return $path;
        }

        try {
            $meals = Http::timeout(15)
                ->get('https://www.themealdb.com/api/json/v1/1/search.php', ['s' => $search])
                ->json('meals') ?? [];

            $thumb = collect($meals)->firstWhere('strMeal', $search)['strMealThumb']
                ?? $meals[0]['strMealThumb']
                ?? null;

            if ($thumb) {
                // The "/medium" variant is 350px — plenty for a POS tile.
                $image = Http::timeout(20)->get($thumb.'/medium');
                if (! $image->successful()) {
                    $image = Http::timeout(20)->get($thumb);
                }
                if ($image->successful() && str_starts_with((string) $image->header('Content-Type'), 'image/')) {
                    $disk->put($path, $image->body());

                    return $path;
                }
            }
        } catch (\Throwable $e) {
            $this->command?->warn("  ! no photo for {$name}: {$e->getMessage()}");
        }

        $disk->put($path, $this->placeholder($name));

        return $path;
    }

    /** A 400x300 coloured JPEG with the dish name, for when there is no photo. */
    private function placeholder(string $name): string
    {
        $img = imagecreatetruecolor(400, 300);
        $hue = crc32($name) % 360;
        [$r, $g, $b] = $this->hsl($hue, 0.55, 0.55);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));

        $white = imagecolorallocate($img, 255, 255, 255);
        $font = 5;
        $lines = explode("\n", wordwrap($name, 24, "\n", true));
        $y = (int) (150 - count($lines) * imagefontheight($font) / 2);
        foreach ($lines as $line) {
            $x = (int) ((400 - strlen($line) * imagefontwidth($font)) / 2);
            imagestring($img, $font, $x, $y, $line, $white);
            $y += imagefontheight($font) + 4;
        }

        ob_start();
        imagejpeg($img, null, 85);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function hsl(int $h, float $s, float $l): array
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (intdiv($h, 60)) {
            0 => [$c, $x, 0], 1 => [$x, $c, 0], 2 => [0, $c, $x],
            3 => [0, $x, $c], 4 => [$x, 0, $c], default => [$c, 0, $x],
        };

        return [(int) (($r + $m) * 255), (int) (($g + $m) * 255), (int) (($b + $m) * 255)];
    }
}
