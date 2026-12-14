<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stores catalogue photos (menu items, combos) on the `public` disk and hands
 * back the path to save on the record.
 *
 * Only a RELATIVE path is ever persisted ("menu/ab12….jpg") and only a relative
 * URL is ever returned ("/storage/menu/ab12….jpg"). The till is reached on
 * several hosts in this project — the Laragon vhost, `php artisan serve`, a
 * tablet on the LAN — and an absolute URL baked from APP_URL would point at the
 * wrong one from all but a single machine.
 *
 * Requires `php artisan storage:link` so `public/storage` reaches the disk.
 */
class ImageStorageService
{
    /** Folders an upload is allowed to land in. */
    public const FOLDERS = ['menu', 'combos', 'branding'];
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** Store an upload and return its path on the public disk. */
    public function store(UploadedFile $file, string $folder): string
    {
        $folder = in_array($folder, self::FOLDERS, true) ? $folder : self::FOLDERS[0];

        // Random name: the original file name is attacker-controlled and two
        // branches uploading "pizza.jpg" must not overwrite each other. The
        // extension comes from the file's detected content, never from the
        // name the uploader chose (SEC-010), so a picture called x.phtml is
        // still stored as .png on the web-served disk.
        $extension = self::EXTENSIONS[$file->getMimeType()] ?? null;
        if ($extension === null) {
            throw new InvalidArgumentException('Only JPG, PNG or WebP images can be stored.');
        }

        return $file->storeAs($folder, Str::random(32).'.'.$extension, 'public');
    }

    /**
     * Delete a stored image. Silently ignores a path that is already gone, and
     * refuses anything outside the known folders so a crafted path cannot make
     * this delete arbitrary files off the disk.
     */
    public function delete(?string $path): void
    {
        if (! $this->isManaged($path)) {
            return;
        }

        Storage::disk('public')->delete($path);
    }

    /** The URL the browser loads, relative to whatever host it is on. */
    public function url(?string $path): ?string
    {
        return $this->isManaged($path) ? '/storage/'.ltrim($path, '/') : null;
    }

    protected function isManaged(?string $path): bool
    {
        if (! $path || str_contains($path, '..')) {
            return false;
        }

        $folder = Str::before(ltrim($path, '/'), '/');

        return in_array($folder, self::FOLDERS, true);
    }
}