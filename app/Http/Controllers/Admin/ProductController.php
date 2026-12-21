<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Brand;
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
use Illuminate\Support\Str;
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
        $brands = Brand::where('is_active', true)->orderBy('name')->get();

        return view('admin.products.create', compact('categories', 'brands'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Product::class);
        $validated = $request->validate($this->rules() + [
            'sku' => ['required', 'string', 'unique:product_variants,sku'],
            'initial_stock' => ['required', 'integer', 'min:0'],
        ]);
        [$identity, $newBrand, $identityChanged] = $this->identity($request);
        if (($identityChanged || $newBrand) && ! $request->boolean('confirm_import_identity')) {
            throw ValidationException::withMessages(['confirm_import_identity' => 'Confirm the brand, OEM and vehicle details, or leave unknown values blank.']);
        }
        $data = array_merge($request->only('name', 'description', 'base_price', 'category_id'), $identity, $this->validatedAvailability($request));
        $stored = [];
        try {
            $data['images'] = $this->uploadPhotos($request, [], $stored);
            DB::transaction(function () use ($data, $newBrand, $validated) {
                if ($newBrand) {
                    $data['brand_id'] = $this->verifiedBrand($newBrand)->id;
                }
                $product = Product::create($data);
                $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => $validated['sku'], 'name' => 'Default']);
                Inventory::create(['variant_id' => $variant->id, 'stock_quantity' => $validated['initial_stock']]);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }
        StoreCache::forgetProducts();
        StoreCache::forgetCategories();

        return redirect()->route('admin.products.index')->with('success', 'Product created.');
    }

    public function edit(Product $product)
    {
        $this->authorize('update', $product);
        $product->load('variants.inventory');
        $categories = Category::where('is_active', true)->get();
        $brands = Brand::where('is_active', true)->orWhere('id', $product->brand_id)->orderBy('name')->get();

        return view('admin.products.edit', compact('product', 'categories', 'brands'));
    }

    public function update(Request $request, Product $product)
    {
        $this->authorize('update', $product);
        $request->validate($this->rules());
        $stored = [];
        try {
            DB::transaction(function () use ($request, $product, &$stored) {
                $product = Product::lockForUpdate()->findOrFail($product->id);
                [$identity, $newBrand, $identityChanged] = $this->identity($request, $product);
                if (($identityChanged || $newBrand) && ! $request->boolean('confirm_import_identity')) {
                    throw ValidationException::withMessages(['confirm_import_identity' => 'Confirm the brand, OEM and vehicle details, or leave unknown values blank.']);
                }
                $data = array_merge($request->only('name', 'description', 'base_price', 'category_id', 'is_active'), $identity, $this->validatedAvailability($request, $product));
                $metadata = $product->import_metadata ?? [];
                [$photos, $selectedHashes, $photosChanged] = $this->reviewedPhotos($request, $product);
                $hasUpload = $request->hasFile('image') || $request->hasFile('images');
                if (($metadata['source'] ?? null) === 'facebook_333') {
                    $priceChanged = (float) $request->input('base_price') !== (float) $product->base_price;
                    $metadata['price_confirmed'] = $request->has('confirm_import_price') ? $request->boolean('confirm_import_price') : (! $priceChanged && ($metadata['price_confirmed'] ?? false));
                    $metadata['stock_confirmed'] = $request->has('confirm_import_stock') ? $request->boolean('confirm_import_stock') : ($metadata['stock_confirmed'] ?? false);
                    $catalogue = ! empty($metadata['photo_candidates']);
                    if ($catalogue) {
                        $metadata['photos_confirmed'] = $request->has('confirm_import_photos') ? $request->boolean('confirm_import_photos') : (! $photosChanged && ! $hasUpload && ($metadata['photos_confirmed'] ?? false));
                        $metadata['identity_confirmed'] = $request->has('confirm_import_identity') ? $request->boolean('confirm_import_identity') : (! $identityChanged && ($metadata['identity_confirmed'] ?? false));
                        $metadata['photo_review_required'] = ! $metadata['photos_confirmed'];
                        $metadata['selected_photo_hashes'] = $selectedHashes;
                    }
                    if ($request->boolean('is_active', $product->is_active)) {
                        $errors = [];
                        if ((float) $request->input('base_price') <= 0 || ! $metadata['price_confirmed']) {
                            $errors['base_price'] = 'Enter and confirm a positive THB selling price before publishing an imported product.';
                        }
                        if (! $metadata['stock_confirmed']) {
                            $errors['confirm_import_stock'] = 'Check inventory and confirm the stock quantity before publishing.';
                        }
                        if ($catalogue && ! $metadata['photos_confirmed']) {
                            $errors['confirm_import_photos'] = 'Review and confirm which photos belong to this product before publishing.';
                        }
                        if ($catalogue && ! $metadata['identity_confirmed']) {
                            $errors['confirm_import_identity'] = 'Review the brand, OEM and fitment information; leave unknown values blank.';
                        }
                        if ((! $hasUpload && ! $photos) || collect($photos)->contains(fn ($path) => ! $this->validPrivatePhoto($path))) {
                            $errors['image'] = 'Upload or select the correct private product photo before publishing this imported product.';
                        }
                        if ($errors) {
                            throw ValidationException::withMessages($errors);
                        }
                    }
                    if ($metadata['price_confirmed'] || $metadata['stock_confirmed'] || ($metadata['photos_confirmed'] ?? false)) {
                        $metadata['reviewed_by'] = $request->user()->id;
                        $metadata['reviewed_at'] = now()->toIso8601String();
                    }
                    $data['import_metadata'] = $metadata;
                }
                if ($hasUpload || $photosChanged) {
                    $data['images'] = $this->uploadPhotos($request, $photos, $stored);
                }
                if ($newBrand) {
                    $data['brand_id'] = $this->verifiedBrand($newBrand)->id;
                }
                $product->update($data);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }
        StoreCache::forgetProducts();

        return redirect()->route('admin.products.index')->with('success', 'Product updated.');
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'], 'description' => ['required', 'string'],
            'base_price' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'category_id' => ['required', 'exists:categories,id'], 'is_active' => ['sometimes', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
            'images' => ['sometimes', 'array', 'max:20'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
            'remove_existing_images' => ['sometimes', 'array', 'max:50'], 'remove_existing_images.*' => ['integer', 'min:0', 'distinct'],
            'review_photo_hashes' => ['sometimes', 'array', 'max:50'], 'review_photo_hashes.*' => ['string', 'regex:/\A[a-f0-9]{64}\z/', 'distinct'],
            'review_photos_submitted' => ['sometimes', 'boolean'],
            'confirm_import_photos' => ['sometimes', 'boolean'], 'confirm_import_identity' => ['sometimes', 'boolean'],
            'confirm_import_price' => ['sometimes', 'boolean'], 'confirm_import_stock' => ['sometimes', 'boolean'],
        ];
    }

    private function identity(Request $request, ?Product $product = null): array
    {
        $input = $request->only('brand_id', 'brand_name', 'oem_number', 'compatibility');
        if (isset($input['compatibility']) && is_string($input['compatibility'])) {
            $input['compatibility'] = preg_split('/\r\n|\r|\n/', $input['compatibility']);
        }
        if (array_key_exists('compatibility', $input) && (is_array($input['compatibility']) || $input['compatibility'] === null)) {
            $input['compatibility'] = array_values(array_unique(array_filter(array_map(fn ($value) => is_string($value) ? trim($value) : $value, $input['compatibility'] ?? []), fn ($value) => $value !== ''), SORT_REGULAR));
        }
        $valid = Validator::make($input, [
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'], 'brand_name' => ['nullable', 'string', 'max:255'],
            'oem_number' => ['nullable', 'string', 'max:100'], 'compatibility' => ['nullable', 'array', 'max:50'], 'compatibility.*' => ['string', 'max:255'],
        ])->validate();
        $newBrand = isset($valid['brand_name']) ? trim($valid['brand_name']) : '';
        if ($newBrand !== '' && Str::slug($newBrand) === '') {
            throw ValidationException::withMessages(['brand_name' => 'Enter a brand name with a usable identifier.']);
        }
        unset($valid['brand_name']);
        $changed = $newBrand !== '';
        foreach ($valid as $field => $value) {
            if ($field === 'compatibility') {
                $changed = $changed || ($value ?: []) !== ($product?->compatibility ?: []);
            } else {
                $changed = $changed || (string) ($value ?? '') !== (string) ($product?->{$field} ?? '');
            }
        }

        return [$valid, $newBrand, $changed];
    }

    private function verifiedBrand(string $name): Brand
    {
        return Brand::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name, 'is_active' => true]);
    }

    private function reviewedPhotos(Request $request, Product $product): array
    {
        $old = array_values($product->images ?? []);
        foreach ($request->input('remove_existing_images', []) as $index) {
            if (! array_key_exists($index, $old)) {
                throw ValidationException::withMessages(['remove_existing_images' => 'An image no longer belongs to this product.']);
            }
        }
        $photos = array_values(array_filter($old, fn ($path, $index) => ! in_array($index, array_map('intval', $request->input('remove_existing_images', [])), true), ARRAY_FILTER_USE_BOTH));
        $metadata = $product->import_metadata ?? [];
        $selected = $metadata['selected_photo_hashes'] ?? [];
        if ($request->boolean('review_photos_submitted') || $request->has('review_photo_hashes')) {
            $selected = $request->input('review_photo_hashes', []);
            $candidates = collect($metadata['photo_candidates'] ?? [])->keyBy('sha256');
            $candidatePaths = $candidates->pluck('path')->all();
            $photos = array_values(array_filter($photos, fn ($path) => ! in_array($path, $candidatePaths, true)));
            foreach ($selected as $hash) {
                $candidate = $candidates->get($hash);
                if (! $candidate || ! $this->validPrivatePhoto($candidate['path'] ?? null)) {
                    throw ValidationException::withMessages(['review_photo_hashes' => 'Select only available photos supplied for this product.']);
                }
                $photos[] = $candidate['path'];
            }
        }
        $photos = array_values(array_unique($photos));

        return [$photos, $selected, $photos !== $old];
    }

    private function uploadPhotos(Request $request, array $photos, array &$stored): array
    {
        $files = $request->file('images', []);
        if ($request->hasFile('image')) {
            $photos = [];
            array_unshift($files, $request->file('image'));
        }
        if (count($photos) + count($files) > 50) {
            throw ValidationException::withMessages(['images' => 'A product can have at most 50 photos.']);
        }
        foreach ($files as $file) {
            $path = $file->store('products', 'private');
            if (! $path) {
                throw ValidationException::withMessages(['images' => 'A product photo could not be stored. Please retry.']);
            }
            $stored[] = $path;
            $photos[] = $path;
        }

        return array_values(array_unique($photos));
    }

    private function validPrivatePhoto(mixed $path): bool
    {
        if (! is_string($path) || ! str_starts_with($path, 'products/') || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }
        $disk = Storage::disk('private');

        if (! $disk->exists($path)) {
            return false;
        }
        $image = @getimagesizefromstring($disk->get($path));

        return is_array($image) && in_array($image['mime'] ?? null, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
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

    public function destroy(Product $product)
    {
        $this->authorize('delete', $product);
        $product->delete();
        StoreCache::forgetProducts();

        return redirect()->route('admin.products.index')->with('success', 'Product archived. Shared private photos and order history are retained.');
    }
}
