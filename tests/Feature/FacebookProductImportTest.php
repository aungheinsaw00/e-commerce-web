<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FacebookProductImportTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function candidate(array $changes = []): array
    {
        return array_replace([
            'sku' => 'FB333-TEST-RAD',
            'name' => 'Source Reviewed Radiator',
            'category_slug' => 'radiators',
            'brand' => null,
            'compatibility_notes' => 'Engine and year require confirmation.',
            'description' => 'A candidate part from the supplied shop catalogue.',
            'source' => 'https://www.facebook.com/triplethree333autoparts/posts/test-source',
            'source_photo_links' => ['https://www.facebook.com/photo/?fbid=123456789'],
            'price_thb' => null,
            'stock_quantity' => null,
            'oem_number' => null,
            'status' => 'review',
        ], $changes);
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), '333-fb-import-');
        $this->assertNotFalse($path);
        $this->temporaryFiles[] = $path;
        file_put_contents($path, $contents);

        return $path;
    }

    private function fixture(array $rows): string
    {
        return $this->file(json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function category(): Category
    {
        return Category::factory()->create(['name' => 'Radiators', 'slug' => 'radiators']);
    }

    public function test_preview_does_not_create_catalog_or_inventory_records(): void
    {
        $category = $this->category();
        $original = $category->fresh()->getAttributes();

        $this->artisan('products:import-333-facebook', ['--file' => $this->fixture([$this->candidate()])])
            ->assertSuccessful();

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventories', 0);
        $this->assertDatabaseCount('brands', 0);
        $this->assertSame($original, $category->fresh()->getAttributes());
    }

    public function test_apply_creates_only_inactive_zero_stock_drafts_with_preserved_provenance(): void
    {
        $category = $this->category();
        $row = $this->candidate();

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture([$row])])
            ->assertSuccessful();

        $product = Product::firstOrFail();
        $variant = $product->variants()->firstOrFail();
        $this->assertSame($row['name'], $product->name);
        $this->assertSame($category->id, $product->category_id);
        $this->assertFalse($product->is_active);
        $this->assertSame('0.00', $product->base_price);
        $this->assertSame([], $product->images);
        $this->assertNull($product->brand_id);
        $this->assertSame($row['sku'], $variant->sku);
        $this->assertNull($variant->price_override);
        $this->assertSame(0, $variant->inventory->stock_quantity);
        $this->assertSame(0, $variant->inventory->reserved_quantity);
        $this->assertSame('facebook_333', $product->import_metadata['source']);
        $this->assertSame($row['source'], $product->import_metadata['source_url']);
        $this->assertSame($row['source_photo_links'], $product->import_metadata['source_photo_links']);
        $this->assertSame($row['compatibility_notes'], $product->import_metadata['compatibility_notes']);
        $this->assertTrue($product->import_metadata['temporary_sku']);
        $this->assertFalse($product->import_metadata['price_confirmed']);
        $this->assertFalse($product->import_metadata['stock_confirmed']);
        $this->assertNull($product->import_metadata['oem_number']);
        $this->get(route('products.show', $product))->assertNotFound();
        $this->get('/products')->assertOk()->assertDontSee($row['name']);
    }

    public function test_repeating_an_import_does_not_duplicate_or_modify_existing_drafts(): void
    {
        $this->category();
        $path = $this->fixture([$this->candidate()]);
        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $path])->assertSuccessful();
        $product = Product::firstOrFail();
        $product->forceFill(['base_price' => 125, 'description' => 'Reviewed by the shop.'])->save();
        $variant = $product->variants()->firstOrFail();
        $variant->inventory->update(['stock_quantity' => 7, 'reserved_quantity' => 2]);
        $before = $product->fresh()->getAttributes();

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $path])->assertSuccessful();

        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_variants', 1);
        $this->assertDatabaseCount('inventories', 1);
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertSame(7, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(2, $variant->inventory->fresh()->reserved_quantity);
    }

    public function test_existing_name_slug_sku_and_archived_collisions_are_skipped_without_overwrite(): void
    {
        $category = $this->category();
        $existingByName = Product::factory()->create(['category_id' => $category->id, 'name' => 'Existing Source Name', 'slug' => 'custom-original-slug']);
        Product::factory()->create(['category_id' => $category->id, 'name' => 'Original Name', 'slug' => 'source-slug-collision']);
        $archived = Product::factory()->create(['category_id' => $category->id, 'name' => 'Archived Source Part']);
        $archived->delete();
        $skuProduct = Product::factory()->create(['category_id' => $category->id]);
        ProductVariant::factory()->create(['product_id' => $skuProduct->id, 'sku' => 'FB333-TAKEN']);
        $before = Product::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();
        $rows = [
            $this->candidate(['name' => $existingByName->name]),
            $this->candidate(['name' => 'Source Slug Collision', 'sku' => 'FB333-SLUG']),
            $this->candidate(['name' => $archived->name, 'sku' => 'FB333-ARCHIVED']),
            $this->candidate(['name' => 'Different Source Part', 'sku' => 'FB333-TAKEN']),
        ];

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture($rows)])->assertSuccessful();

        $this->assertSame($before, Product::withTrashed()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('product_variants', 1);
        $this->assertDatabaseCount('inventories', 0);
    }

    public function test_missing_or_inactive_categories_are_skipped_without_inventing_categories(): void
    {
        $this->category();
        Category::factory()->create(['slug' => 'inactive-parts', 'is_active' => false]);
        $rows = [
            $this->candidate(['category_slug' => 'missing-parts', 'sku' => 'FB333-MISSING', 'name' => 'Missing Category Part']),
            $this->candidate(['category_slug' => 'inactive-parts', 'sku' => 'FB333-INACTIVE', 'name' => 'Inactive Category Part']),
            $this->candidate(),
        ];

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture($rows)])->assertSuccessful();

        $this->assertDatabaseCount('categories', 2);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('product_variants', ['sku' => 'FB333-TEST-RAD']);
        $this->assertDatabaseMissing('product_variants', ['sku' => 'FB333-MISSING']);
        $this->assertDatabaseMissing('product_variants', ['sku' => 'FB333-INACTIVE']);
    }

    public function test_existing_brand_is_reused_but_unknown_brands_are_not_created(): void
    {
        $this->category();
        $brand = Brand::create(['name' => 'Known Shop Brand', 'slug' => 'known-shop-brand']);
        $rows = [
            $this->candidate(['brand' => $brand->name]),
            $this->candidate(['brand' => 'Unconfirmed Shop Brand', 'sku' => 'FB333-UNKNOWN-BRAND', 'name' => 'Unknown Brand Candidate']),
        ];

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture($rows)])->assertSuccessful();

        $this->assertDatabaseCount('brands', 1);
        $this->assertSame($brand->id, Product::where('name', 'Source Reviewed Radiator')->firstOrFail()->brand_id);
        $unknown = Product::where('name', 'Unknown Brand Candidate')->firstOrFail();
        $this->assertNull($unknown->brand_id);
        $this->assertSame('Unconfirmed Shop Brand', $unknown->import_metadata['source_brand']);
    }

    public function test_invalid_row_is_rejected_before_any_row_in_the_batch_is_written(): void
    {
        $this->category();
        $rows = [$this->candidate(), $this->candidate(['sku' => 'FB333-INVALID', 'name' => ''])];

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture($rows)])->assertFailed();

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventories', 0);
    }

    public function test_malformed_json_is_rejected_without_database_changes(): void
    {
        $this->category();

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->file('{broken-json')])->assertFailed();

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('inventories', 0);
    }

    public function test_non_facebook_or_unsafe_source_links_are_rejected_before_import(): void
    {
        $this->category();
        $unsafeRows = [
            $this->candidate(['source' => 'https://www.facebook.com.evil.example/post']),
            $this->candidate(['source' => 'https://viewer@www.facebook.com/triplethree333autoparts/posts/example']),
            $this->candidate(['source' => 'https://www.facebook.com:8443/triplethree333autoparts/posts/example']),
            $this->candidate(['source_photo_links' => ['https://example.com/photo.jpg']]),
            $this->candidate(['source' => 'javascript:alert(1)']),
        ];

        foreach ($unsafeRows as $row) {
            $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture([$row])])->assertFailed();
        }

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
    }

    public function test_import_preserves_existing_catalog_inventory_and_confirmed_order_amounts(): void
    {
        $category = $this->category();
        $existing = Product::factory()->create(['category_id' => $category->id, 'base_price' => 250]);
        $variant = ProductVariant::factory()->create(['product_id' => $existing->id, 'price_override' => 240]);
        $inventory = Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => 50, 'reserved_quantity' => 3]);
        $order = Order::factory()->create(['status' => Order::STATUS_PAID, 'total' => 480, 'currency' => 'USD']);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $existing->id, 'variant_id' => $variant->id, 'unit_price' => 240, 'final_price' => 240, 'quantity' => 2]);
        $payment = Payment::factory()->verified()->create(['order_id' => $order->id, 'amount' => 480, 'currency' => 'USD']);
        $before = [];
        foreach (['products', 'product_variants', 'inventories', 'orders', 'order_items', 'payments'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture([$this->candidate()])])->assertSuccessful();

        foreach ($before as $table => $rows) {
            foreach ($rows as $row) {
                $this->assertSame($row, (array) DB::table($table)->where('id', $row['id'])->first());
            }
        }
        $this->assertSame('480.00', $order->fresh()->total);
        $this->assertSame('USD', $payment->fresh()->currency);
        $this->assertSame(50, $inventory->fresh()->stock_quantity);
        $this->assertSame('240.00', $item->fresh()->final_price);
    }

    public function test_source_metadata_is_not_serialized_or_exposed_in_the_public_catalog(): void
    {
        $this->category();
        $row = $this->candidate();
        $this->artisan('products:import-333-facebook', ['--apply' => true, '--file' => $this->fixture([$row])])->assertSuccessful();
        $product = Product::firstOrFail();
        $this->assertArrayNotHasKey('import_metadata', $product->toArray());
        $product->forceFill(['is_active' => true])->save();

        $this->get('/products')->assertOk()->assertSee($product->name)->assertDontSee($row['source'], false)->assertDontSee($row['source_photo_links'][0], false);
        $this->get(route('products.show', $product))->assertOk()->assertDontSee($row['source'], false)->assertDontSee($row['source_photo_links'][0], false);
    }
}
