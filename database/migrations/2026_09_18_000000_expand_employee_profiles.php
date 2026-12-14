<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('first_name')->nullable()->after('name');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('email')->nullable()->after('last_name');
            $table->string('mobile')->nullable()->after('phone');
            $table->string('national_id')->nullable()->after('cnic');
            $table->date('date_of_birth')->nullable()->after('national_id');
            $table->string('gender', 20)->nullable()->after('date_of_birth');
            $table->string('city')->nullable()->after('gender');
            $table->text('address')->nullable()->after('city');
            $table->string('department')->nullable()->after('designation');
            $table->string('position')->nullable()->after('department');
            $table->string('employee_type', 30)->nullable()->after('position');
            $table->date('joining_date')->nullable()->after('joined_on');
            $table->index(['tenant_id', 'code']);
        });

        Schema::table('salary_structures', function (Blueprint $table) {
            $table->string('bank_name')->nullable()->after('overtime_hourly');
            $table->string('account_number')->nullable()->after('bank_name');
            $table->string('account_title')->nullable()->after('account_number');
        });
    }

    public function down(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'account_number', 'account_title']);
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex('employees_tenant_id_code_index');
            $table->dropColumn([
                'first_name', 'last_name', 'email', 'mobile', 'national_id',
                'date_of_birth', 'gender', 'city', 'address', 'department',
                'position', 'employee_type', 'joining_date',
            ]);
        });
    }
};