<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioningService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * SEC-010: a stored image's extension comes from its detected content, never
 * from the name the uploader gave it.
 */
class ImageUploadTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $tenant = app(TenantProvisioningService::class)->provision([
            'name' => 'Upload Restaurant',
            'slug' => 'upload-test',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@upload.test',
            'admin_password' => 'password',
        ]);

        app(TenantContext::class)->set($tenant->id);
        $this->user = User::where('tenant_id', $tenant->id)->firstOrFail();
    }

    protected function upload(UploadedFile $file)
    {
        return $this->actingAs($this->user, 'user')->post('/api/v1/uploads/image', ['image' => $file, 'folder' => 'menu'], ['Accept' => 'application/json']);
    }

    public function test_the_stored_extension_follows_the_content_not_the_name(): void
    {
        // A real PNG whose name claims JPEG.
        $png = UploadedFile::fake()->image('photo.png', 20, 20);
        $renamed = new UploadedFile($png->getRealPath(), 'photo.jpg', 'image/jpeg', null, true);

        $path = $this->upload($renamed)->assertCreated()->json('data.path');

        $this->assertStringEndsWith('.png', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_a_jpeg_is_always_stored_as_jpg(): void
    {
        $path = $this->upload(UploadedFile::fake()->image('Menu Photo.JPEG', 20, 20))->assertCreated()->json('data.path');

        $this->assertMatchesRegularExpression('#^menu/[A-Za-z0-9]{32}\.jpg$#', $path);
    }

    public function test_a_script_extension_is_refused(): void
    {
        $png = UploadedFile::fake()->image('x.png', 20, 20);

        $this->upload(new UploadedFile($png->getRealPath(), 'x.phtml', 'image/png', null, true))->assertUnprocessable();
    }
}
