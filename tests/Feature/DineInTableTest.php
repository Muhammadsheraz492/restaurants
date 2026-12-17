<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Models\RegisterSession;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A dine-in order rung up at the till: it has to name a table, and naming
 * one marks the table occupied on the floor plan — the same visit the plan
 * itself would open by seating guests there.
 */
class DineInTableTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected User $user;

    protected DiningTable $table;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Dine-in Test Restaurant',
            'slug' => 'dine-in-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@dinein.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($this->tenant->id);

        $this->user = User::where('tenant_id', $this->tenant->id)->firstOrFail();
        $branch = Branch::where('tenant_id', $this->tenant->id)->firstOrFail();

        // An open drawer — no order is taken without one.
        RegisterSession::create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $branch->id,
            'cashier_id' => $this->user->id,
            'opened_by' => $this->user->id,
            'business_date' => now()->toDateString(),
            'status' => RegisterSession::STATUS_OPEN,
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        $floor = Floor::create(['tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'name' => 'Main', 'sort_order' => 0, 'is_active' => true]);
        $this->table = DiningTable::create([
            'tenant_id' => $this->tenant->id, 'branch_id' => $branch->id, 'floor_id' => $floor->id,
            'number' => 'T1', 'seats' => 4, 'x' => 10, 'y' => 10, 'shape' => 'square',
            'status' => DiningTable::STATUS_FREE, 'is_active' => true,
        ]);
    }

    protected function open(array $payload)
    {
        return $this->actingAs($this->user, 'user')->postJson('/api/v1/orders', $payload);
    }

    public function test_a_dine_in_order_without_a_table_is_refused(): void
    {
        $this->open(['order_type' => 'dine_in'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pick a table for a dine-in order.');
    }

    public function test_picking_a_table_at_the_till_seats_it(): void
    {
        $response = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated();

        $session = TableSession::where('dining_table_id', $this->table->id)->where('status', TableSession::STATUS_OPEN)->first();

        $this->assertNotNull($session, 'A visit is opened on the table');
        $response->assertJsonPath('data.table_session_id', $session->id);
        $this->assertNotSame(DiningTable::STATUS_FREE, $this->table->fresh()->status);
    }

    public function test_a_table_with_an_open_bill_refuses_a_second_order(): void
    {
        $sessionId = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data.table_session_id');

        // By table number (the till) and by visit (the floor plan) alike.
        $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'already has an open order'));
        $this->open(['order_type' => 'dine_in', 'table_session_id' => $sessionId])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'already has an open order'));

        $this->assertCount(1, Order::where('dining_table_id', $this->table->id)->get());

        // The till's table list flags it so the dropdown can leave it out.
        $this->actingAs($this->user, 'user')->getJson('/api/v1/tables')
            ->assertOk()
            ->assertJsonPath('data.0.has_open_order', true);
    }

    public function test_an_empty_bill_left_open_stops_holding_its_table(): void
    {
        // Go.Eleven: T1 and T2 were opened, nothing was rung up, and the empty
        // bills kept both tables off the till's Dine-in list overnight.
        $left = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data.id');

        $listed = fn () => collect($this->actingAs($this->user, 'user')->getJson('/api/v1/tables')->assertOk()->json('data'))
            ->firstWhere('id', $this->table->id)['has_open_order'];

        // Fresh, it still holds the table: another till may be ringing it up.
        $this->assertTrue($listed());

        $this->travel(\App\Models\Order::ABANDONED_EMPTY_AFTER_MINUTES + 1)->minutes();

        $this->assertFalse($listed(), 'An old empty bill no longer hides the table.');

        $next = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data.id');

        $this->assertNotSame($left, $next);
        $this->assertSame(\App\Models\Order::STATUS_VOIDED, \App\Models\Order::find($left)->status, 'The empty bill is voided, not left open.');
    }

    public function test_freeing_a_table_voids_an_empty_bill_instead_of_refusing(): void
    {
        $bill = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data');

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/table-sessions/{$bill['table_session_id']}/close")
            ->assertOk();

        $this->assertSame(\App\Models\Order::STATUS_VOIDED, \App\Models\Order::find($bill['id'])->status);
        $this->assertSame(DiningTable::STATUS_FREE, $this->table->fresh()->status);
    }

    public function test_a_seated_table_with_no_open_bill_takes_the_next_order(): void
    {
        $first = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data');

        // Guests paid (or the bill was voided) but the table was not freed yet.
        Order::whereKey($first['id'])->update(['status' => Order::STATUS_VOIDED]);

        $second = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data');

        $this->assertSame($first['table_session_id'], $second['table_session_id']);
    }

    public function test_voiding_the_tables_only_order_does_not_show_it_as_paid(): void
    {
        // Run 2: QA-T1's only order voided from the POS -> the table read 'Paid'.
        $id = $this->open(['order_type' => 'dine_in', 'table_label' => 'T1'])->assertCreated()->json('data.id');

        $this->actingAs($this->user, 'user')
            ->postJson("/api/v1/orders/{$id}/void", ['reason' => 'Guest changed their mind'])->assertOk();

        // The guests are still seated, with nothing ordered and nothing paid.
        $this->assertSame(DiningTable::STATUS_SEATED, $this->table->fresh()->status);
    }

    public function test_a_takeaway_never_touches_a_table(): void
    {
        $this->open(['order_type' => 'takeaway'])->assertCreated()->assertJsonPath('data.table_session_id', null);

        $this->assertSame(DiningTable::STATUS_FREE, $this->table->fresh()->status);
    }

    public function test_switching_an_open_bill_to_dine_in_seats_its_table(): void
    {
        $id = $this->open(['order_type' => 'takeaway'])->json('data.id');

        $this->actingAs($this->user, 'user')
            ->putJson("/api/v1/orders/{$id}", ['order_type' => 'dine_in', 'table_label' => 'T1'])
            ->assertOk()
            ->assertJsonPath('data.table_session_id', fn ($v) => $v !== null);

        $this->assertNotSame(DiningTable::STATUS_FREE, $this->table->fresh()->status);
    }
}
