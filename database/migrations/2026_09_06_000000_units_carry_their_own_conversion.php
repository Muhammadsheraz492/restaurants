<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A unit now carries its own conversion (req: mirror the inventory-pos
     * unit of measure).
     *
     * Conversions used to live in a table of their own, as free-standing
     * from → to pairs. That allowed things a unit system should not permit: a
     * kilogram converting to a litre, two conflicting factors for the same
     * pair, a chain nobody could follow. The flow is simpler and stricter now —
     * a unit is either a BASE unit or is created FROM one, and it says on its
     * own row how many of the base it is worth. One row, one truth.
     */
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            // Null on a base unit — it IS the base.
            $table->foreignId('base_unit_id')->nullable()->after('dimension')
                ->constrained('units')->nullOnDelete();
            // 1 of this unit = conversion_factor of its base. Always 1 on a base.
            $table->decimal('conversion_factor', 15, 6)->default(1)->after('base_unit_id');
            $table->boolean('is_active')->default(true)->after('is_base');
        });

        if (Schema::hasTable('unit_conversions')) {
            $this->carryConversionsOntoUnits();
        }

        // The pairs table has served its purpose; leaving it would be a second
        // answer to the same question.
        Schema::dropIfExists('unit_conversions');
    }

    /**
     * Move every existing conversion onto the unit it describes, then adopt
     * whatever is left over so no unit is stranded without a base.
     */
    protected function carryConversionsOntoUnits(): void
    {
        $units = DB::table('units')->get();
        $baseByDimension = [];

        foreach ($units as $unit) {
            if ($unit->is_base) {
                $baseByDimension[$unit->tenant_id.'|'.$unit->dimension] ??= $unit->id;
            }
        }

        foreach ($units as $unit) {
            if ($unit->is_base) {
                DB::table('units')->where('id', $unit->id)
                    ->update(['base_unit_id' => null, 'conversion_factor' => 1]);

                continue;
            }

            // "1 of me = factor of the base" is exactly what was recorded.
            $conversion = DB::table('unit_conversions')
                ->where('from_unit_id', $unit->id)
                ->whereIn('to_unit_id', array_values($baseByDimension))
                ->first();

            $baseId = $baseByDimension[$unit->tenant_id.'|'.$unit->dimension] ?? null;

            DB::table('units')->where('id', $unit->id)->update([
                'base_unit_id' => $conversion->to_unit_id ?? $baseId,
                // A unit with no conversion on file and a base to point at is
                // worth one of it; with no base at all it becomes its own.
                'conversion_factor' => $conversion->factor ?? 1,
                'is_base' => ($conversion === null && $baseId === null) ? true : $unit->is_base,
            ]);
        }
    }

    public function down(): void
    {
        Schema::create('unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('from_unit_id')->constrained('units')->cascadeOnDelete();
            $table->foreignId('to_unit_id')->constrained('units')->cascadeOnDelete();
            $table->decimal('factor', 16, 6);
            $table->timestamps();

            $table->unique(['tenant_id', 'from_unit_id', 'to_unit_id']);
        });

        foreach (DB::table('units')->whereNotNull('base_unit_id')->get() as $unit) {
            DB::table('unit_conversions')->insert([
                'tenant_id' => $unit->tenant_id,
                'from_unit_id' => $unit->id,
                'to_unit_id' => $unit->base_unit_id,
                'factor' => $unit->conversion_factor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('units', function (Blueprint $table) {
            $table->dropConstrainedForeignId('base_unit_id');
            $table->dropColumn(['conversion_factor', 'is_active']);
        });
    }
};
