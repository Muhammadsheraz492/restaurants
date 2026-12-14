<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['name', 'phone', 'cnic', 'designation', 'joined_on']);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('name')->default('')->after('code');
            $table->string('phone')->nullable()->after('name');
            $table->string('cnic')->nullable()->after('phone');
            $table->string('designation')->nullable()->after('cnic');
            $table->date('joined_on')->nullable()->after('designation');
        });
    }
};
