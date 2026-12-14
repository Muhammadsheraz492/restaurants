<?php

namespace App\Console\Commands;

use App\Services\TenantProvisioningService;
use Illuminate\Console\Command;

class ProvisionTenant extends Command
{
    protected $signature = 'tenant:provision
        {name : The tenant/business name}
        {admin_email : Email for the first admin user}
        {--slug= : Optional tenant slug (defaults to a slug of the name)}
        {--admin-name=Administrator : Name for the first admin user}
        {--admin-password=password : Password for the first admin user}
        {--trial-days=14 : Trial length in days}';

    protected $description = 'Provision a new tenant with its first branch, roles, settings and admin user';

    public function handle(TenantProvisioningService $service): int
    {
        $tenant = $service->provision([
            'name' => $this->argument('name'),
            'slug' => $this->option('slug') ?: null,
            'trial_days' => (int) $this->option('trial-days'),
            'admin_name' => $this->option('admin-name'),
            'admin_email' => $this->argument('admin_email'),
            'admin_password' => $this->option('admin-password'),
        ]);

        $this->info("Tenant '{$tenant->name}' provisioned.");
        $this->table(
            ['ID', 'Slug', 'Status', 'Trial ends', 'Admin email'],
            [[$tenant->id, $tenant->slug, $tenant->status, (string) $tenant->trial_ends_at, $this->argument('admin_email')]]
        );

        return self::SUCCESS;
    }
}
