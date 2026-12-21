<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ProductImportPhotoController extends Controller
{
    public function __invoke(Product $product, string $hash)
    {
        Gate::authorize('update', $product);
        $candidate = collect($product->import_metadata['photo_candidates'] ?? [])->firstWhere('sha256', $hash);
        $path = $candidate['path'] ?? null;
        abort_unless(is_string($path) && preg_match('/\Aproducts\/facebook\/'.$hash.'\.(jpg|png|gif|webp)\z/', $path), 404);
        $disk = Storage::disk('private');
        abort_unless($disk->exists($path), 404);
        $mime = $disk->mimeType($path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true), 404);

        return $disk->response($path, null, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
