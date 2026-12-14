<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ImageStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One upload endpoint shared by the catalogue and combo builders.
 *
 * The picture is uploaded first and the returned PATH is then saved as a plain
 * field on the form. That keeps the create flow working — a brand-new product
 * has no id to attach a file to yet — and keeps a slow photo upload from
 * blocking the rest of the form.
 */
class ImageUploadController extends Controller
{
    public function __construct(protected ImageStorageService $images)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // 4 MB: comfortably above a phone photo, far below anything that
            // would stall a till on a restaurant's DSL line.
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'folder' => ['sometimes', Rule::in(ImageStorageService::FOLDERS)],
        ]);

        $path = $this->images->store($data['image'], $data['folder'] ?? 'menu');

        return response()->json(['data' => [
            'path' => $path,
            'url' => $this->images->url($path),
        ]], 201);
    }
}
