<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ProductImageController extends Controller
{
    public function __invoke(Product $product, int $index = 0)
    {
        Gate::authorize('viewDetails', $product);
        $path = $product->images[$index] ?? null;
        abort_unless(is_string($path) && str_starts_with($path, 'products/') && ! str_contains($path, '..') && ! str_contains($path, '\\'), 404);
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
