<?php

use App\Services\ImageCleanupService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('welcome');
});

// Safe fallback media route for `/storage/{path}` so uploaded avatars, logos,
// and product images continue serving even if `public/storage` symlink is missing.
Route::get('/storage/{path}', function (string $path) {
    $raw = str_replace('\\', '/', urldecode(trim($path)));
    if ($raw === '' || str_contains($raw, "\0") || str_contains($raw, '..')) {
        abort(404);
    }

    $normalized = ltrim($raw, '/');
    $segments = explode('/', $normalized);
    if (count($segments) < 2) {
        abort(404);
    }

    $allowedFolders = array_merge(ImageCleanupService::ALLOWED_FOLDERS, ['vouchers']);
    $folder = strtolower($segments[0]);
    if (!in_array($folder, $allowedFolders, true)) {
        abort(404);
    }

    foreach ($segments as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..' || str_starts_with($seg, '.')) {
            abort(404);
        }
    }

    $disk = Storage::disk('public');
    if (!$disk->exists($normalized)) {
        abort(404);
    }

    return $disk->response($normalized, null, [
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->where('path', '.*');
