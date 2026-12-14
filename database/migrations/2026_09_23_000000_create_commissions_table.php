<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('salary_structure_id')->nullable()->constrained('salary_structures')->nullOnDelete();

            // What earned it: a Delivery, an Order, an Attendance shift, or
            // nothing (entered by hand). The id is a STRING because an order's
            // key is a uuid while a delivery's is an integer — the same column
            // has to hold both.
            $table->string('commissionable_type')->nullable();
            $table->string('commissionable_id')->nullable();
            // delivery | order | shift_sales | custom
            $table->string('basis', 30);
            // per_unit | percentage
            $table->string('rate_type', 20);
            // Paisa per event, or a whole-number percent — as it was when earned.
            $table->integer('rate_applied')->default(0);
            // The sale value it was worked out from (0 for a flat amount).
            $table->bigInteger('basis_amount')->default(0);
            $table->bigInteger('amount')->default(0);

            // The day it counts for, which decides the payroll period it lands in.
            $table->date('period_date');
            // pending | paid
            $table->string('status', 20)->default('pending');
            $table->foreignId('payroll_line_id')->nullable()->constrained('payroll_lines')->nullOnDelete();

            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            // A cancelled delivery or voided order hides its commission; the row stays.
            $table->softDeletes();

            $table->index(['tenant_id', 'employee_id', 'period_date']);
            $table->index(['tenant_id', 'status']);
            $table->index(['commissionable_type', 'commissionable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
    }
};
