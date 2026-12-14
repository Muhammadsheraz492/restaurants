<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Attendance and payroll already carry a branch. The roster and the
     * advance/loan ledger did not, which meant a shared employee could expose
     * another branch's schedule or outstanding balance. New HR transactions
     * use the active branch; nullable keeps old rows readable while they are
     * still on the legacy shared convention.
     */
    public function up(): void
    {
        Schema::table('shift_assignments', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->index(['tenant_id', 'branch_id', 'business_date'], 'shift_assignments_branch_date');
        });

        Schema::table('advances', function (Blueprint $table): void {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();
            $table->index(['tenant_id', 'branch_id', 'status'], 'advances_branch_status');
        });
    }

    public function down(): void
    {
        Schema::table('advances', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropIndex('advances_branch_status');
            $table->dropColumn('branch_id');
        });

        Schema::table('shift_assignments', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropIndex('shift_assignments_branch_date');
            $table->dropColumn('branch_id');
        });
    }
};
