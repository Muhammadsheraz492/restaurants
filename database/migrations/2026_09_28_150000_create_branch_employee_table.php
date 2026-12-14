<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branch_employee')) {
            Schema::create('branch_employee', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['branch_id', 'employee_id']);
            });
        }

        // Existing employees keep their current home branch and gain the same
        // membership so the new relationship is immediately usable.
        $now = now();
        DB::table('employees')
            ->select(['id', 'branch_id'])
            ->whereNotNull('branch_id')
            ->orderBy('id')
            ->chunkById(500, function ($employees) use ($now): void {
                $rows = $employees->map(fn ($employee) => [
                    'branch_id' => $employee->branch_id,
                    'employee_id' => $employee->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                if ($rows) {
                    DB::table('branch_employee')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_employee');
    }
};
