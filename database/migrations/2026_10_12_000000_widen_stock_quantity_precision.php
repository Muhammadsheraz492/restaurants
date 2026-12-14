<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock quantities in an item's base unit, kept to 8 decimals instead of 4.
     *
     * An item stocked by the dozen and used by the piece moves in twelfths:
     * 1 pc = 0.083333… dozen. At 4 decimals that was cut to 0.0833, so every
     * sale took slightly too little — 2 pc off 10 dozen read 9.8334, and a
     * dozen sold piece by piece left 9.0004 instead of 9. Screens still show
     * 4 decimals; the extra ones only stop the drift.
     *
     * @var array<string, array<string, array{nullable?: bool, default?: int}>>
     */
    protected array $columns = [
        'inventory_items' => ['on_hand_base' => ['default' => 0], 'reorder_level_base' => ['default' => 0]],
        'recipe_lines' => ['quantity_base' => []],
        'stock_movements' => ['quantity_base' => []],
        'stocks' => ['quantity_base' => ['default' => 0]],
        'purchase_order_lines' => ['quantity_base' => [], 'received_quantity_base' => ['default' => 0]],
        'goods_receipt_lines' => ['quantity_base' => [], 'returned_quantity_base' => ['default' => 0]],
        'purchase_return_lines' => ['quantity_base' => []],
        'wastage_lines' => ['quantity_base' => []],
        'stock_count_lines' => [
            'theoretical_base' => ['default' => 0],
            'counted_base' => ['nullable' => true],
            'variance_base' => ['default' => 0],
        ],
    ];

    public function up(): void
    {
        $this->resize(20, 8);

        // A recipe line's base quantity was saved already cut to 4 decimals.
        // Work it out again from what was typed (quantity in its own unit).
        $units = DB::table('units')->get(['id', 'is_base', 'conversion_factor'])->keyBy('id');
        $factor = fn ($id) => isset($units[$id])
            ? ($units[$id]->is_base ? 1.0 : (float) $units[$id]->conversion_factor)
            : null;

        DB::table('recipe_lines')
            ->join('inventory_items', 'inventory_items.id', '=', 'recipe_lines.inventory_item_id')
            ->select('recipe_lines.id', 'recipe_lines.quantity', 'recipe_lines.unit_id', 'inventory_items.base_unit_id')
            ->orderBy('recipe_lines.id')
            ->chunk(500, function ($lines) use ($factor) {
                foreach ($lines as $line) {
                    $from = $factor($line->unit_id);
                    $to = $factor($line->base_unit_id);

                    if (! $from || ! $to || (int) $line->unit_id === (int) $line->base_unit_id) {
                        continue;
                    }

                    DB::table('recipe_lines')->where('id', $line->id)
                        ->update(['quantity_base' => round((float) $line->quantity * $from / $to, 8)]);
                }
            });
    }

    public function down(): void
    {
        $this->resize(16, 4);
    }

    protected function resize(int $total, int $places): void
    {
        foreach ($this->columns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns, $total, $places) {
                foreach ($columns as $column => $options) {
                    if (! Schema::hasColumn($table, $column)) {
                        continue;
                    }

                    $definition = $blueprint->decimal($column, $total, $places);
                    if ($options['nullable'] ?? false) {
                        $definition->nullable();
                    }
                    if (array_key_exists('default', $options)) {
                        $definition->default($options['default']);
                    }
                    $definition->change();
                }
            });
        }
    }
};
