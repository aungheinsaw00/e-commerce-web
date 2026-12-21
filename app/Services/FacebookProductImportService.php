<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\StoreCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

class FacebookProductImportService
{
    public function run(string $file, bool $apply = false): array
    {
        if (! is_file($file) || ! is_readable($file) || filesize($file) > 2 * 1024 * 1024) {
            throw new RuntimeException('Choose a readable local JSON file smaller than 2 MB.');
        }
        $rows = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > 1000) {
            throw new RuntimeException('The import must be a JSON list of 1 to 1,000 product candidates.');
        }
        $this->validateRows($rows);
        if ($apply && ! Schema::hasColumn('products', 'import_metadata')) {
            throw new RuntimeException('Run php artisan migrate before applying the import.');
        }
        $process = function () use ($rows, $apply) {
            $result = ['created' => 0, 'skipped' => 0, 'items' => []];
            $seenSlugs = [];
            foreach ($rows as $row) {
                $slug = Str::slug($row['name']) ?: Str::lower($row['sku']);
                $category = Category::where('slug', $row['category_slug'])->where('is_active', true)->first();
                $duplicate = isset($seenSlugs[$slug])
                    || Product::withTrashed()->where(fn ($q) => $q->where('slug', $slug)->orWhere('name', $row['name']))->exists()
                    || ProductVariant::where('sku', $row['sku'])->exists();
                if (! $category || $duplicate) {
                    $result['skipped']++;
                    $result['items'][] = ['sku' => $row['sku'], 'name' => $row['name'], 'action' => 'skipped', 'reason' => $duplicate ? 'Existing name, slug or SKU (including archived records).' : 'Missing active category: '.$row['category_slug']];

                    continue;
                }
                $seenSlugs[$slug] = true;
                if ($apply) {
                    $this->createDraft($row, $category, $slug);
                }
                $result['created']++;
                $result['items'][] = ['sku' => $row['sku'], 'name' => $row['name'], 'action' => $apply ? 'created' : 'preview'];
            }

            return $result;
        };
        $result = $apply ? DB::transaction($process) : $process();
        if ($apply && $result['created']) {
            StoreCache::forgetProducts();
            StoreCache::forgetCategories();
        }

        return $result;
    }

    public function validateRows(array $rows): void
    {
        if (! array_is_list($rows) || count($rows) < 1 || count($rows) > 1000) {
            throw new RuntimeException('The import must contain 1 to 1,000 candidates.');
        }
        $facebookUrl = function ($attribute, $value, $fail) {
            $parts = is_string($value) ? parse_url($value) : false;
            if (! $parts || ($parts['scheme'] ?? null) !== 'https'
                || ! in_array(strtolower($parts['host'] ?? ''), ['facebook.com', 'www.facebook.com', 'm.facebook.com'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                $fail('Source links must be HTTPS Facebook page or photo URLs.');
            }
        };
        Validator::make(['rows' => $rows], [
            'rows.*' => ['required', 'array'],
            'rows.*.sku' => ['required', 'string', 'max:100', 'regex:/\AFB333-[A-Z0-9-]+\z/', 'distinct:ignore_case'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.description' => ['required', 'string', 'max:10000'],
            'rows.*.category_slug' => ['required', 'string', 'max:255', 'regex:/\A[a-z0-9-]+\z/'],
            'rows.*.brand' => ['nullable', 'string', 'max:255'],
            'rows.*.compatibility_notes' => ['required', 'string', 'max:2000'],
            'rows.*.source' => ['required', 'string', 'max:2048', 'url', $facebookUrl],
            'rows.*.source_photo_links' => ['sometimes', 'array', 'max:50'],
            'rows.*.source_photo_links.*' => ['required', 'string', 'max:2048', 'url', $facebookUrl],
            'rows.*.price_thb' => ['nullable', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'rows.*.stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'rows.*.oem_number' => ['nullable', 'string', 'max:100'],
            'rows.*.status' => ['nullable', 'in:review'],
        ])->validate();
    }

    public function createDraft(array $row, Category $category, string $slug, bool $sourceIdentityOnly = false): Product
    {
        $brand = ! empty($row['brand']) ? Brand::whereRaw('LOWER(name) = ?', [mb_strtolower($row['brand'])])->where('is_active', true)->first() : null;
        if ($sourceIdentityOnly) {
            $brand = null;
        }
        $product = Product::create([
            'name' => $row['name'], 'slug' => $slug, 'description' => $row['description'],
            'category_id' => $category->id, 'brand_id' => $brand?->id,
            // Required column only: zero remains an unconfirmed inactive placeholder.
            'base_price' => 0, 'images' => [], 'is_active' => false,
            'import_metadata' => [
                'source' => 'facebook_333', 'source_url' => $row['source'],
                'source_photo_links' => array_values(array_unique($row['source_photo_links'] ?? [])),
                'compatibility_notes' => $row['compatibility_notes'],
                'source_brand' => $row['brand'] ?? null, 'temporary_sku' => true,
                'price_confirmed' => false, 'stock_confirmed' => false,
                'source_price_thb' => $row['price_thb'] ?? null,
                'source_stock_quantity' => $row['stock_quantity'] ?? null,
                'oem_number' => $row['oem_number'] ?? null,
                'imported_at' => now()->toIso8601String(),
            ],
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'sku' => $row['sku'], 'name' => 'Default', 'is_active' => true,
        ]);
        Inventory::create(['variant_id' => $variant->id, 'stock_quantity' => 0, 'reserved_quantity' => 0]);

        return $product;
    }
}
