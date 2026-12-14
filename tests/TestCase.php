<?php

namespace Tests;

use Database\Seeders\ModuleSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Plan modules are reference data every tenant is provisioned against;
        // a fresh test database has none until they are seeded.
        if (Schema::hasTable('modules') && \App\Models\Module::count() === 0) {
            (new ModuleSeeder)->run();
        }
    }
}
