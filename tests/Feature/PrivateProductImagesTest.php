<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivateProductImagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_images_are_verified_and_moved_without_changing_product_data(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Storage::disk('public')->put('products/legacy.jpg', 'original-bytes');
        Storage::disk('public')->put('products/orphan.jpg', 'orphan-bytes');
        Storage::disk('public')->put('categories/icon.png', 'public-category');
        $product = Product::factory()->create(['images' => ['products/legacy.jpg']]);
        $this->artisan('products:privatize-images --dry-run')->assertSuccessful();
        Storage::disk('public')->assertExists('products/legacy.jpg');
        Storage::disk('private')->assertMissing('products/legacy.jpg');
        $this->artisan('products:privatize-images')->assertSuccessful();
        $this->assertSame('original-bytes', Storage::disk('private')->get('products/legacy.jpg'));
        Storage::disk('private')->assertExists('products/orphan.jpg');
        Storage::disk('public')->assertMissing('products/legacy.jpg');
        Storage::disk('public')->assertExists('categories/icon.png');
        $this->assertSame(['products/legacy.jpg'], $product->fresh()->images);
        $this->artisan('products:privatize-images')->assertSuccessful();
    }

    public function test_conflicting_private_copy_preserves_both_files_and_reports_failure(): void
    {
        Storage::fake('public');
        Storage::fake('private');
        Storage::disk('public')->put('products/conflict.jpg', 'original');
        Storage::disk('private')->put('products/conflict.jpg', 'different');
        $this->artisan('products:privatize-images')->assertFailed();
        $this->assertSame('original', Storage::disk('public')->get('products/conflict.jpg'));
        $this->assertSame('different', Storage::disk('private')->get('products/conflict.jpg'));
    }

    public function test_admin_product_uploads_are_private_even_when_legacy_disk_is_public(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        config(['filesystems.product_disk' => 'public']);
        $product = Product::factory()->create();
        $this->actingAs(User::factory()->admin()->create())->put(route('admin.products.update', $product), [
            'name' => $product->name, 'description' => $product->description,
            'base_price' => 100, 'category_id' => $product->category_id,
            'is_active' => true, 'image' => UploadedFile::fake()->image('new.jpg'),
        ])->assertRedirect();
        $path = $product->fresh()->image_path;
        Storage::disk('private')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }
}
