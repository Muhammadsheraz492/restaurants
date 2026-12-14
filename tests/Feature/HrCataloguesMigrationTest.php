<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Support\DeduplicateBeforeUnique;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The branch migrations add unique (tenant, branch, name/code) keys. On the
 * staging server make_hr_catalogues_branch_scoped failed: QA had made "QA-Day"
 * twice in one branch before HR-010 refused duplicates. Duplicates are renamed
 * before each key is added now (shifts, stations, floors).
 */
class HrCataloguesMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function tenantWithTwoBranches(): array
    {
        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Migration Restaurant', 'slug' => 'migration-test',
            'admin_name' => 'Admin', 'admin_email' => 'admin@migration.test', 'admin_password' => 'password',
        ]);
        app(TenantContext::class)->set($tenant->id);

        return [
            $tenant,
            Branch::where('tenant_id', $tenant->id)->firstOrFail(),
            Branch::create(['tenant_id' => $tenant->id, 'name' => 'Second', 'code' => 'SECOND', 'is_active' => true]),
        ];
    }

    /** Back to before a key existed; a plain tenant index first, as the tenant foreign key leans on it. */
    protected function withoutKey(string $table, string $key): void
    {
        Schema::table($table, fn ($t) => $t->index('tenant_id', "{$key}_tenant_tmp"));
        Schema::table($table, fn ($t) => $t->dropUnique($key));
    }

    public function test_duplicate_shift_names_are_renamed_so_the_unique_key_can_be_added(): void
    {
        [$tenant, $branch, $other] = $this->tenantWithTwoBranches();
        $this->withoutKey('shifts', 'shifts_tenant_branch_name_unique');

        $shift = fn (int $branchId, string $name) => DB::table('shifts')->insertGetId([
            'tenant_id' => $tenant->id, 'branch_id' => $branchId, 'name' => $name, 'starts_at' => '09:00', 'ends_at' => '17:00',
        ]);
        // The server's data: "QA-Day" twice in one branch, plus a different-case copy.
        $first = $shift($branch->id, 'QA-Day');
        $second = $shift($branch->id, 'QA-Day');
        $third = $shift($branch->id, 'qa-day');
        // The same name in another branch is allowed and left alone.
        $elsewhere = $shift($other->id, 'QA-Day');

        // What the migration does: rename duplicates, then add the key.
        $this->assertSame(2, DeduplicateBeforeUnique::run('shifts', 'name'));
        Schema::table('shifts', fn ($t) => $t->unique(['tenant_id', 'branch_id', 'name'], 'shifts_tenant_branch_name_unique'));

        $name = fn (int $id) => DB::table('shifts')->where('id', $id)->value('name');
        $this->assertSame('QA-Day', $name($first));
        $this->assertSame('QA-Day (2)', $name($second));
        $this->assertSame('qa-day (3)', $name($third));
        $this->assertSame('QA-Day', $name($elsewhere));

        // The key is in place: a new duplicate is refused by the database.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $shift($branch->id, 'QA-Day');
    }

    public function test_duplicate_station_codes_get_a_numbered_code(): void
    {
        [$tenant, $branch] = $this->tenantWithTwoBranches();
        $this->withoutKey('stations', 'stations_tenant_branch_code_unique');
        $this->withoutKey('stations', 'stations_tenant_branch_name_unique');

        $station = fn (string $name, string $code) => DB::table('stations')->insertGetId([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => $name, 'code' => $code,
        ]);
        // KDS-002 in Run 1: a second "Kitchen" with code "kitchen".
        $a = $station('Grill', 'grill');
        $b = $station('Grill line', 'GRILL');

        DeduplicateBeforeUnique::run('stations', 'name');
        DeduplicateBeforeUnique::run('stations', 'code', 'code');

        $this->assertSame('grill', DB::table('stations')->where('id', $a)->value('code'));
        $this->assertSame('GRILL-2', DB::table('stations')->where('id', $b)->value('code'));
    }
}
