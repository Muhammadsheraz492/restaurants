<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu items already carry an `image` path; combos did not. Both store a
     * path relative to the `public` disk (e.g. "combos/abc123.jpg"), never a
     * full URL, so moving the app to another domain does not break the photos.
     */
    public function up(): void
    {
        Schema::table('combos', function (Blueprint $table) {
            $table->string('image')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('combos', function (Blueprint $table) {
            $table->dropColumn('image');
        });
    }
};
