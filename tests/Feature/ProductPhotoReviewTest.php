<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductPhotoReviewTest extends TestCase
{
    use RefreshDatabase;

    private function candidate(int $width): array
    {
        $file = UploadedFile::fake()->image('source.jpg', $width, 40);
        $bytes = file_get_contents($file->getRealPath());
        $hash = hash('sha256', $bytes);
        $path = 'products/facebook/'.$hash.'.jpg';
        Storage::disk('private')->put($path, $bytes);

        return [
            'sha256' => $hash, 'path' => $path,
            'source_url' => 'https://www.facebook.com/triplethree333autoparts/photos/source-'.$width,
            'original_file' => 'photos/uncertain-group/source-'.$width.'.jpg', 'group' => 'uncertain-group',
        ];
    }

    private function draft(): Product
    {
        Storage::fake('private');
        $product = Product::factory()->create([
            'name' => 'Unverified catalogue product', 'base_price' => 0, 'images' => [], 'is_active' => false,
            'import_metadata' => [
                'source' => 'facebook_333', 'photo_candidates' => [$this->candidate(40), $this->candidate(50)],
                'price_confirmed' => false, 'stock_confirmed' => false,
                'photos_confirmed' => false, 'photo_review_required' => true,
            ],
        ]);
        $this->actingAs(User::factory()->admin()->create());

        return $product;
    }

    private function payload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'name' => $product->name, 'description' => $product->description,
            'category_id' => $product->category_id, 'base_price' => 25, 'is_active' => 1,
            'confirm_import_price' => 1, 'confirm_import_stock' => 1,
        ], $overrides);
    }

    public function test_catalogue_publish_requires_explicit_photo_and_identity_review(): void
    {
        $product = $this->draft();
        $hash = $product->import_metadata['photo_candidates'][0]['sha256'];
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'review_photos_submitted' => 1, 'review_photo_hashes' => [$hash],
        ]))->assertSessionHasErrors(['confirm_import_photos', 'confirm_import_identity']);
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame([], $product->fresh()->images);
        $this->assertFalse($product->fresh()->import_metadata['photos_confirmed']);
    }

    public function test_only_admin_selected_candidates_are_published_and_source_assets_stay_private(): void
    {
        $product = $this->draft();
        [$selected, $unselected] = $product->import_metadata['photo_candidates'];
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'review_photos_submitted' => 1, 'review_photo_hashes' => [$selected['sha256']],
            'confirm_import_photos' => 1, 'confirm_import_identity' => 1,
        ]))->assertRedirect(route('admin.products.index'));
        $product->refresh();
        $this->assertTrue($product->is_active);
        $this->assertSame([$selected['path']], $product->images);
        $this->assertSame([$selected['sha256']], $product->import_metadata['selected_photo_hashes']);
        $this->assertTrue($product->import_metadata['photos_confirmed']);
        $this->assertFalse($product->import_metadata['photo_review_required']);
        $this->assertNull($product->brand_id);
        $this->assertNull($product->oem_number);
        $this->assertNull($product->compatibility);
        $this->actingAs(User::factory()->activeMember()->create());
        $this->get(route('products.show', $product))->assertOk()->assertSee('4,000.00')
            ->assertDontSee($unselected['sha256'])->assertDontSee($selected['path'])->assertDontSee($selected['source_url']);
        $this->get(route('products.image', [$product, 0]))->assertOk();
        $this->get(route('products.image', [$product, 1]))->assertNotFound();
        $this->get(route('admin.products.import-photo', ['product' => $product, 'hash' => $unselected['sha256']]))->assertForbidden();
        Storage::disk('private')->assertExists($unselected['path']);
    }

    public function test_foreign_missing_or_invalid_private_photo_candidates_cannot_be_selected(): void
    {
        $product = $this->draft();
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'is_active' => 0, 'review_photos_submitted' => 1, 'review_photo_hashes' => [str_repeat('a', 64)],
        ]))->assertSessionHasErrors('review_photo_hashes');
        $candidate = $product->import_metadata['photo_candidates'][0];
        Storage::disk('private')->delete($candidate['path']);
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'is_active' => 0, 'review_photo_hashes' => [$candidate['sha256']],
        ]))->assertSessionHasErrors('review_photo_hashes');
        Storage::disk('private')->put($candidate['path'], 'not an image');
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'is_active' => 0, 'review_photo_hashes' => [$candidate['sha256']],
        ]))->assertSessionHasErrors('review_photo_hashes');
        $this->assertSame([], $product->fresh()->images);
    }

    public function test_candidate_preview_is_admin_only_and_never_exposes_a_draft_to_members(): void
    {
        $product = $this->draft();
        $candidate = $product->import_metadata['photo_candidates'][0];
        $url = route('admin.products.import-photo', ['product' => $product, 'hash' => $candidate['sha256']]);
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee($url)
            ->assertSee('Photo matches require admin review')->assertSee('review_photo_hashes[]', false);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get(route('admin.products.import-photo', ['product' => $product, 'hash' => str_repeat('f', 64)]))->assertNotFound();
        $this->actingAs(User::factory()->activeMember()->create())->get($url)->assertForbidden();
        $this->get(route('products.image', $product))->assertForbidden();
        $this->get(route('products.show', $product))->assertNotFound();
        $this->assertSame([], $product->imageUrls());
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect('/login');
    }

    public function test_multiphoto_gallery_is_available_only_until_membership_expires(): void
    {
        Storage::fake('private');
        $first = $this->candidate(40);
        $second = $this->candidate(50);
        $product = Product::factory()->create(['images' => [$first['path'], $second['path']], 'base_price' => 25]);
        $urls = [route('products.image', [$product, 0]), route('products.image', [$product, 1])];
        $this->get(route('products.show', $product))->assertOk()->assertDontSee($urls[0])->assertDontSee($urls[1]);
        $this->assertSame([], $product->imageUrls());
        $member = User::factory()->activeMember()->create();
        $this->actingAs($member)->get(route('products.show', $product))->assertOk()
            ->assertSee($urls[0])->assertSee($urls[1])->assertSee('View product photo 2')->assertSee('4,000.00');
        $this->assertCount(2, $product->imageUrls());
        $this->get($urls[1])->assertOk();
        $member->forceFill(['membership_expires_at' => now()])->save();
        $this->get(route('products.show', $product))->assertOk()->assertDontSee($urls[0])->assertDontSee($urls[1])->assertDontSee('4,000.00');
        $this->get($urls[1])->assertForbidden();
        $this->assertSame([], $product->imageUrls());
    }

    public function test_multiple_manual_uploads_and_removal_preserve_shared_original_files(): void
    {
        Storage::fake('private');
        $shared = $this->candidate(40)['path'];
        $product = Product::factory()->create(['images' => [$shared]]);
        $other = Product::factory()->create(['images' => [$shared]]);
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('Archive product')
            ->assertSee('name="_method" value="DELETE"', false)->assertSee('Existing orders and shared private source photos are retained.');
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'images' => [UploadedFile::fake()->image('front.jpg'), UploadedFile::fake()->image('back.jpg')],
        ]))->assertRedirect();
        $this->assertCount(3, $product->fresh()->images);
        foreach ($product->fresh()->images as $path) {
            Storage::disk('private')->assertExists($path);
        }
        $this->put(route('admin.products.update', $product), $this->payload($product, ['remove_existing_images' => [0]]))->assertRedirect();
        $this->assertCount(2, $product->fresh()->images);
        $this->assertSame([$shared], $other->fresh()->images);
        Storage::disk('private')->assertExists($shared);
        $this->delete(route('admin.products.destroy', $product))->assertRedirect();
        $this->assertSoftDeleted($product);
        Storage::disk('private')->assertExists($shared);
        $this->assertCount(2, Product::withTrashed()->find($product->id)->images);
    }

    public function test_changing_catalogue_photos_without_confirmation_cannot_keep_product_published(): void
    {
        $product = $this->draft();
        [$first, $second] = $product->import_metadata['photo_candidates'];
        $metadata = array_merge($product->import_metadata, [
            'photos_confirmed' => true, 'identity_confirmed' => true, 'price_confirmed' => true,
            'stock_confirmed' => true, 'selected_photo_hashes' => [$first['sha256']],
        ]);
        $product->update(['is_active' => true, 'base_price' => 25, 'images' => [$first['path']], 'import_metadata' => $metadata]);
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'review_photos_submitted' => 1, 'review_photo_hashes' => [$second['sha256']],
        ]))->assertSessionHasErrors('confirm_import_photos');
        $this->assertSame([$first['path']], $product->fresh()->images);
    }

    public function test_verified_identity_fields_require_manual_confirmation_and_are_saved_without_guesses(): void
    {
        $product = $this->draft();
        $brand = Brand::create(['name' => 'Verified Maker', 'slug' => 'verified-maker', 'is_active' => true]);
        $details = ['is_active' => 0, 'brand_id' => $brand->id, 'oem_number' => 'OEM-123', 'compatibility' => "Verified vehicle 2015\nVerified vehicle 2018\nVerified vehicle 2015"];
        $this->put(route('admin.products.update', $product), $this->payload($product, $details))->assertSessionHasErrors('confirm_import_identity');
        $this->assertNull($product->fresh()->brand_id);
        $this->put(route('admin.products.update', $product), $this->payload($product, $details + ['confirm_import_identity' => 1]))->assertRedirect();
        $this->assertSame($brand->id, $product->fresh()->brand_id);
        $this->assertSame('OEM-123', $product->fresh()->oem_number);
        $this->assertSame(['Verified vehicle 2015', 'Verified vehicle 2018'], $product->fresh()->compatibility);
        $this->assertTrue($product->fresh()->import_metadata['identity_confirmed']);
    }

    public function test_failed_publish_does_not_create_brand_or_store_uploaded_photos(): void
    {
        $product = $this->draft();
        $before = Storage::disk('private')->allFiles();
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'brand_name' => 'Explicit Verified Brand', 'confirm_import_identity' => 1,
            'images' => [UploadedFile::fake()->image('new.jpg')],
        ]))->assertSessionHasErrors('confirm_import_photos');
        $this->assertDatabaseMissing('brands', ['slug' => 'explicit-verified-brand']);
        $this->assertSame($before, Storage::disk('private')->allFiles());
        $this->put(route('admin.products.update', $product), $this->payload($product, [
            'is_active' => 0, 'brand_name' => 'Explicit Verified Brand', 'confirm_import_identity' => 1,
        ]))->assertRedirect();
        $brand = Brand::where('slug', 'explicit-verified-brand')->sole();
        $this->assertSame($brand->id, $product->fresh()->brand_id);
        $this->assertNull($brand->country);
        $this->assertNull($product->fresh()->oem_number);
    }

    public function test_malformed_identity_values_are_rejected_without_changes_or_form_errors(): void
    {
        $product = $this->draft();
        $cases = [
            ['compatibility' => [['unverified' => 'invented fitment']]],
            ['compatibility' => 123],
            ['brand_id' => ['unexpected' => 'value']],
            ['brand_name' => ['unexpected' => 'value']],
            ['oem_number' => ['unexpected' => 'value']],
        ];
        foreach ($cases as $invalid) {
            $field = array_key_first($invalid);
            $error = $field === 'compatibility' && is_array($invalid[$field]) ? 'compatibility.0' : $field;
            $this->put(route('admin.products.update', $product), $this->payload($product, $invalid + [
                'is_active' => 0, 'confirm_import_identity' => 1,
            ]))->assertSessionHasErrors($error);
            $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('Please review the following errors:');
            $this->assertNull($product->fresh()->brand_id);
            $this->assertNull($product->fresh()->oem_number);
            $this->assertNull($product->fresh()->compatibility);
            $this->assertFalse($product->fresh()->is_active);
        }
    }

    public function test_members_cannot_edit_product_identity_upload_photos_or_archive_products(): void
    {
        $product = $this->draft();
        $this->actingAs(User::factory()->activeMember()->create());
        $this->get(route('admin.products.edit', $product))->assertForbidden();
        $this->put(route('admin.products.update', $product), $this->payload($product, ['confirm_import_identity' => 1]))->assertForbidden();
        $this->delete(route('admin.products.destroy', $product))->assertForbidden();
        $this->assertFalse($product->fresh()->is_active);
        $this->assertSame([], $product->fresh()->images);
    }
}
