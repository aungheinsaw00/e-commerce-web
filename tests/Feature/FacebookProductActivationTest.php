<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FacebookProductActivationTest extends TestCase
{
    use RefreshDatabase;

    private function draft(): Product
    {
        Storage::fake('private');
        $product = Product::factory()->create([
            'name' => 'Imported radiator to review', 'base_price' => 0, 'images' => [], 'is_active' => false,
            'import_metadata' => [
                'source' => 'facebook_333', 'source_url' => 'https://www.facebook.com/triplethree333autoparts/posts/source-test',
                'source_photo_links' => [], 'compatibility_notes' => 'Verify exact fitment', 'temporary_sku' => true,
                'price_confirmed' => false, 'stock_confirmed' => false,
            ],
        ]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => 0, 'reserved_quantity' => 0]);
        $this->actingAs(User::factory()->admin()->create());

        return $product;
    }

    private function payload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'name' => $product->name, 'description' => $product->description, 'category_id' => $product->category_id,
            'base_price' => 25, 'is_active' => 1,
        ], $overrides);
    }

    public function test_imported_drafts_are_easy_to_find_and_publicly_unavailable(): void
    {
        $product = $this->draft();
        Product::factory()->create(['name' => 'Unrelated existing product']);
        $this->get(route('admin.products.index', ['import_source' => 'facebook_333', 'status' => 'draft']))
            ->assertOk()->assertSee($product->name)->assertSee('Price awaiting review')->assertDontSee('Unrelated existing product');
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('confirm_import_price')->assertSee('confirm_import_stock')->assertSee('Open source post');
        $this->actingAs(User::factory()->activeMember()->create())->get(route('products.show', $product))->assertNotFound();
    }

    public function test_zero_placeholder_cannot_be_published_even_with_confirmations(): void
    {
        $product = $this->draft();
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'base_price' => 0, 'confirm_import_price' => 1, 'confirm_import_stock' => 1,
            'image' => UploadedFile::fake()->image('part.jpg'),
        ]))->assertSessionHasErrors('base_price');
        $this->assertFalse($product->fresh()->is_active);
        $this->assertEmpty($product->fresh()->images);
    }

    public function test_publishing_requires_explicit_price_and_stock_review(): void
    {
        $product = $this->draft();
        $this->put(route('admin.products.update', $product), $this->payload($product, ['image' => UploadedFile::fake()->image('part.jpg')]))
            ->assertSessionHasErrors(['base_price', 'confirm_import_stock']);
        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_publishing_requires_an_actual_private_photo(): void
    {
        $product = $this->draft();
        $this->put(route('admin.products.update', $product), $this->payload($product, ['confirm_import_price' => 1, 'confirm_import_stock' => 1]))
            ->assertSessionHasErrors('image');
        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_reviewed_product_can_publish_with_private_photo_without_exposing_source_links(): void
    {
        $product = $this->draft();
        $adminId = auth()->id();
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'confirm_import_price' => 1, 'confirm_import_stock' => 1, 'image' => UploadedFile::fake()->image('part.jpg'),
        ]))->assertRedirect(route('admin.products.index'));
        $product->refresh();
        $this->assertTrue($product->is_active);
        $this->assertTrue($product->import_metadata['price_confirmed']);
        $this->assertTrue($product->import_metadata['stock_confirmed']);
        $this->assertSame($adminId, $product->import_metadata['reviewed_by']);
        Storage::disk('private')->assertExists($product->image_path);
        $this->actingAs(User::factory()->activeMember()->create())->get(route('products.show', $product))
            ->assertOk()->assertSee('4,000.00')->assertDontSee('source-test')->assertDontSee('Verify exact fitment');
        $this->get(route('products.image', $product))->assertOk();
        $this->assertSame(0, $product->defaultVariant->inventory->stock_quantity);
    }

    public function test_posted_metadata_cannot_bypass_the_review_checks(): void
    {
        $product = $this->draft();
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'import_metadata' => ['source' => 'other', 'price_confirmed' => true, 'stock_confirmed' => true],
            'image' => UploadedFile::fake()->image('part.jpg'),
        ]))->assertSessionHasErrors(['base_price', 'confirm_import_stock']);
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame('facebook_333', $product->fresh()->import_metadata['source']);
    }

    public function test_admin_can_revoke_confirmations_while_leaving_a_product_inactive(): void
    {
        $product = $this->draft();
        $metadata = $product->import_metadata;
        $metadata['price_confirmed'] = true;
        $metadata['stock_confirmed'] = true;
        $product->update(['base_price' => 25, 'import_metadata' => $metadata]);
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'is_active' => 0, 'confirm_import_price' => 0, 'confirm_import_stock' => 0,
        ]))->assertRedirect(route('admin.products.index'));
        $this->assertFalse($product->fresh()->import_metadata['price_confirmed']);
        $this->assertFalse($product->fresh()->import_metadata['stock_confirmed']);
        $this->assertFalse($product->fresh()->is_active);
    }
}
