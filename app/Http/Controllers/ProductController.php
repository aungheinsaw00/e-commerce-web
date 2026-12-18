<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\PricingService;
use App\Support\CatalogQuery;
use App\Support\StoreCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $categories = Cache::remember(StoreCache::CATEGORIES_ACTIVE, 3600, fn () => Category::where('is_active', true)->get());
        $query = CatalogQuery::products();
        if ($request->filled('category')) {
            $query->where('category_id', (int) $request->input('category'));
        }

        // Ignoring guest price filters prevents discovering private prices by probing ranges.
        if ($request->user()?->canViewCatalogDetails()) {
            $filters = $request->validate([
                'min_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
                'max_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            ]);
            $rate = (float) app(PricingService::class)->currentRate();
            foreach (['min_price' => '>=', 'max_price' => '<='] as $field => $operator) {
                if (isset($filters[$field])) {
                    $query->where('base_price', $operator, (float) $filters[$field] / $rate);
                }
            }
        }

        $products = $query->paginate(20)->withQueryString();

        return view('products', compact('products', 'categories'));
    }

    public function show(Product $product)
    {
        $product = CatalogQuery::products()->whereKey($product->id)->firstOrFail();

        return view('product_detail', compact('product'));
    }
}
