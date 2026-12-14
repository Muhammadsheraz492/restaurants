<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('description')->nullable();
            // Core modules ship with every plan and cannot be switched off.
            $table->boolean('is_core')->default(false);
            $table->string('icon')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_module', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignId('module_id')->constrained('modules')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['plan_id', 'module_id']);
        });

        Schema::table('plans', function (Blueprint $table) {
            // `price` is the monthly price; the yearly one is its own figure so
            // a discount for paying up front is simply a smaller number.
            $table->unsignedBigInteger('price_yearly')->default(0)->after('price');
            $table->boolean('has_trial')->default(true)->after('trial_days');
            $table->boolean('is_popular')->default(false)->after('is_public');
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('code', 24)->nullable()->unique()->after('id');
            // monthly | yearly | custom
            $table->string('billing_cycle', 16)->default('monthly')->after('status');
            // What this subscription was sold at, in paisa. Zero for a trial.
            $table->unsignedBigInteger('price')->default(0)->after('billing_cycle');
            $table->timestamp('expired_at')->nullable()->after('cancelled_at');
            $table->string('cancellation_reason')->nullable()->after('expired_at');
            // Which super admin granted it (no FK across guard tables).
            $table->unsignedBigInteger('created_by')->nullable()->after('cancellation_reason');
        });

        Schema::create('tenant_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('module_id')->constrained('modules')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->boolean('is_enabled')->default(true);
            // plan   — came with the subscription's plan, re-synced on change
            // manual — granted (or revoked) by hand on the tenant's page
            $table->string('source', 16)->default('plan');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'module_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_modules');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->dropColumn(['code', 'billing_cycle', 'price', 'expired_at', 'cancellation_reason', 'created_by']);
        });
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['price_yearly', 'has_trial', 'is_popular']);
        });
        Schema::dropIfExists('plan_module');
        Schema::dropIfExists('modules');
    }

};