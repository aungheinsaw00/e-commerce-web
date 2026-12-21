<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\StoreCache;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Product::class);

        $query = Product::with('category', 'variants.inventory')->withTrashed();

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->input('import_source') === 'facebook_333') {
            $query->where('import_metadata->source', 'facebook_333');
        }
        if ($request->input('status') === 'draft') {
            $query->where('is_active', false)->whereNull('deleted_at');
        }
        $products = $query->paginate(20)->withQueryString();
        $categories = Category::all();

        return view('admin.products.index', compact('products', 'categories'));
    }

    public function create()
    {
        $this->authorize('create', Product::class);

        $categories = Category::where('is_active', true)->get();

        return view('admin.products.create', compact('categories'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Product::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'base_price' => 'required|numeric|min:0|max:99999999.99|decimal:0,2',
            'category_id' => 'required|exists:categories,id',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,gif,webp|max:2048',
            'sku' => 'required|string|unique:product_variants,sku',
            'initial_stock' => 'required|integer|min:0',
        ]);

        $data = array_merge($request->only('name', 'description', 'base_price', 'category_id'), $this->validatedAvailability($request));
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'private');
            $data['images'] = [$path];
        }

        $product = Product::create($data);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => $validated['sku'],
            'name' => 'Default',
        ]);

        Inventory::create([
            'variant_id' => $variant->id,
            'stock_quantity' => $validated['initial_stock'],
        ]);

        StoreCache::forgetProducts();
        StoreCache::forgetCategories();

        return redirect()->route('admin.products.index')->with('success', 'Product created.');
    }

    public function edit(Product $product)
    {
        $this->authorize('update', $product);

        $product->load('variants.inventory');
        $categories = Category::where('is_active', true)->get();

        return view('admin.products.edit', compact('product', 'categories'));
    }

    public function update(Request $request, Product $product)
    {
        $this->authorize('update', $product);
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'base_price' => 'required|numeric|min:0|max:99999999.99|decimal:0,2',
            'category_id' => 'required|exists:categories,id',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,gif,webp|max:2048',
            'is_active' => 'boolean',
            'confirm_import_price' => 'sometimes|boolean',
            'confirm_import_stock' => 'sometimes|boolean',
        ]);
        $data = array_merge($request->only('name', 'description', 'base_price', 'category_id', 'is_active'), $this->validatedAvailability($request, $product));
        $metadata = $product->import_metadata ?? [];
        if (($metadata['source'] ?? null) === 'facebook_333') {
            $priceChanged = (float) $request->input('base_price') !== (float) $product->base_price;
            $metadata['price_confirmed'] = $request->has('confirm_import_price')
                ? $request->boolean('confirm_import_price')
                : (! $priceChanged && ($metadata['price_confirmed'] ?? false));
            $metadata['stock_confirmed'] = $request->has('confirm_import_stock')
                ? $request->boolean('confirm_import_stock')
                : ($metadata['stock_confirmed'] ?? false);
            if ($request->boolean('is_active', $product->is_active)) {
                $errors = [];
                if ((float) $request->input('base_price') <= 0 || ! $metadata['price_confirmed']) {
                    $errors['base_price'] = 'Enter and confirm a positive THB selling price before publishing an imported product.';
                }
                if (! $metadata['stock_confirmed']) {
                    $errors['confirm_import_stock'] = 'Check inventory and confirm the stock quantity before publishing.';
                }
                if (! $request->hasFile('image') && ! $this->hasPrivateProductPhoto($product)) {
                    $errors['image'] = 'Upload the correct product photo before publishing this imported product.';
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }
            if ($metadata['price_confirmed'] || $metadata['stock_confirmed']) {
                $metadata['reviewed_by'] = $request->user()->id;
                $metadata['reviewed_at'] = now()->toIso8601String();
            }
            $data['import_metadata'] = $metadata;
        }
        $path = null;
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'private');
            if (! $path) {
                throw ValidationException::withMessages(['image' => 'The product photo could not be stored. Please try again.']);
            }
            $data['images'] = [$path];
        }
        try {
            DB::transaction(fn () => $product->update($data));
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }
        StoreCache::forgetProducts();

        return redirect()->route('admin.products.index')->with('success', 'Product updated.');
    }

    private function validatedAvailability(Request $request, ?Product $product = null): array
    {
        $fields = ['availability_status', 'delivery_min_days', 'delivery_max_days', 'expected_arrival_date'];
        $data = $request->only($fields);
        if (! $data) {
            return [];
        }
        $dateRules = ['nullable', 'date_format:Y-m-d'];
        if (! empty($data['expected_arrival_date']) && $data['expected_arrival_date'] !== $product?->expected_arrival_date?->format('Y-m-d')) {
            $dateRules[] = 'after_or_equal:today';
        }
        $validator = Validator::make($data, [
            'availability_status' => ['nullable', Rule::in(array_keys(Product::AVAILABILITY_STATUSES))],
            'delivery_min_days' => ['nullable', 'integer', 'between:1,3650'],
            'delivery_max_days' => ['nullable', 'integer', 'between:1,3650'],
            'expected_arrival_date' => $dateRules,
        ]);
        $validator->after(function ($validator) use ($data, $product) {
            $min = array_key_exists('delivery_min_days', $data) ? $data['delivery_min_days'] : $product?->delivery_min_days;
            $max = array_key_exists('delivery_max_days', $data) ? $data['delivery_max_days'] : $product?->delivery_max_days;
            if ($min !== null && $max === null) {
                $validator->errors()->add('delivery_max_days', 'Enter both minimum and maximum delivery days.');
            } elseif ($max !== null && $min === null) {
                $validator->errors()->add('delivery_min_days', 'Enter both minimum and maximum delivery days.');
            } elseif (is_numeric($min) && is_numeric($max) && $max < $min) {
                $validator->errors()->add('delivery_max_days', 'Maximum delivery days must be at least the minimum.');
            }
        });

        return $validator->validate();
    }

    private function hasPrivateProductPhoto(Product $product): bool
    {
        $path = $product->image_path;
        if (! is_string($path) || ! str_starts_with($path, 'products/') || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }
        $disk = Storage::disk('private');

        return $disk->exists($path) && in_array($disk->mimeType($path), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    public function destroy(Product $product)
    {
        $this->authorize('delete', $product);

        $product->delete(); // soft delete

        StoreCache::forgetProducts();

        return redirect()->route('admin.products.index')->with('success', 'Product archived.');
    }
}
