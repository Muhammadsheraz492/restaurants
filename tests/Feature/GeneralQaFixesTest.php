<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * GEN-005 as QA found it (the other General and UI issues are screen-only).
 */
class GeneralQaFixesTest extends TestCase
{
    public function test_an_unknown_page_is_a_real_404(): void
    {
        // The same "page not found" screen, now with the status to match.
        $this->get('/app/does-not-exist')->assertNotFound()->assertViewIs('app');
        $this->get('/app/catalogue/nothing-here')->assertNotFound();
        $this->get('/platform/nowhere')->assertNotFound();
        $this->get('/app/hr/payroll/not-a-number')->assertNotFound();

        // Real screens, with and without ids, still load.
        foreach (['/', '/login', '/forgot-password', '/app', '/app/pos', '/app/catalogue/menu-items',
            '/app/catalogue/menu-items/12/edit', '/app/hr/payroll/7', '/app/customers/3', '/platform/tenants/4/edit'] as $path) {
            $this->get($path)->assertOk();
        }
    }

    /* ---- GEN-004 --------------------------------------------------------- */

    public function test_background_prefetch_waits_for_the_first_screen(): void
    {
        app(\Illuminate\Foundation\Vite::class)->useHotFile(storage_path('framework/no-hot-file'));
        $html = $this->get('/app')->assertOk()->getContent();

        $this->assertStringContainsString('app:prefetch', $html);
        $this->assertStringNotContainsString("addEventListener('load'", $html);
    }
}