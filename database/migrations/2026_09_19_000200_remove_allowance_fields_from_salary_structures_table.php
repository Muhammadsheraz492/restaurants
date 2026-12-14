<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->dropColumn(['housing_allowance', 'transport_allowance', 'other_allowance', 'overtime_hourly']);
        });
    }

    public function down(): void
    {
        Schema::table('salary_structures', function (Blueprint $table) {
            $table->bigInteger('housing_allowance')->default(0)->after('base_amount');
            $table->bigInteger('transport_allowance')->default(0)->after('housing_allowance');
            $table->bigInteger('other_allowance')->default(0)->after('transport_allowance');
            $table->bigInteger('overtime_hourly')->default(0)->after('other_allowance');
        });
    }
};
