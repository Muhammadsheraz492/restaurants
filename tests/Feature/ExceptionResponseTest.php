<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class ExceptionResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_unexpected_json_errors_do_not_expose_debug_details(): void
    {
        Route::middleware('api')->get('/api/v1/qa-unexpected-json-error', function () {
            throw new RuntimeException('secret stack trace and database path');
        });

        $this->getJson('/api/v1/qa-unexpected-json-error')
            ->assertStatus(500)
            ->assertJson(['message' => 'The server could not complete that request. Please try again.'])
            ->assertDontSee('secret stack trace')
            ->assertDontSee('database path');
    }

    public function test_deadlocks_are_reported_as_retryable_conflicts(): void
    {
        Route::middleware('api')->get('/api/v1/qa-deadlock', function () {
            throw new QueryException(
                'mysql',
                'select 1',
                [],
                new PDOException('Deadlock found when trying to get lock', 1213),
            );
        });

        $this->getJson('/api/v1/qa-deadlock')
            ->assertStatus(409)
            ->assertJson(['message' => 'Another transaction is in progress. Please retry.'])
            ->assertDontSee('Deadlock found');
    }
}
