<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        Storage::fake('private');
        $file = UploadedFile::fake()->image('cover.jpg');
        $path = $file->store('products', 'private');
        $product = Product::factory()->create(['base_price' => 987.65, 'images' => [$path]]);
        ProductVariant::factory()->create(['product_id' => $product->id, 'price_override' => 112.34]);

        return $product;
    }

    public function test_guest_catalog_queries_exclude_protected_fields_and_ignore_price_probing(): void
    {
        $product = $this->product();
        $response = $this->get('/products?min_price=99999999&max_price=99999999')->assertOk()->assertSee($product->name);
        $listed = $response->viewData('products')->first();
        $this->assertArrayNotHasKey('base_price', $listed->getAttributes());
        $this->assertArrayNotHasKey('images', $listed->getAttributes());
        $this->assertArrayNotHasKey('price_override', $listed->defaultVariant->getAttributes());
        $response->assertDontSee(route('products.image', $product))->assertDontSee('158,024.00');
        $this->assertNull($product->imageUrl());
        $this->get(route('products.image', $product))->assertRedirect('/login');
        $detail = $this->get(route('products.show', $product))->assertOk();
        $this->assertArrayNotHasKey('base_price', $detail->viewData('product')->getAttributes());
    }

    public function test_active_member_can_access_private_images_and_mmk_prices_until_expiry(): void
    {
        $product = $this->product();
        $user = User::factory()->activeMember()->create();
        $this->actingAs($user)->get(route('products.show', $product))->assertOk()->assertSee('158,024.00');
        $response = $this->get(route('products.image', $product))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $user->forceFill(['membership_expires_at' => now()])->save();
        $this->get(route('products.image', $product))->assertForbidden();
        $this->get(route('products.show', $product))->assertOk()->assertDontSee('158,024.00');
        $this->get('/cart')->assertRedirect(route('membership.show'));
        $this->get('/orders')->assertRedirect(route('membership.show'));
        $this->getJson('/cart')->assertForbidden();
        $this->postJson('/orders', [])->assertForbidden();
        $this->post('/cart', ['variant_id' => $product->variants->first()->id, 'quantity' => 1])->assertRedirect(route('membership.show'));
        $this->post('/orders', [])->assertRedirect(route('membership.show'));
    }

    public function test_inactive_member_cannot_access_protected_catalog(): void
    {
        $product = $this->product();
        $user = User::factory()->activeMember()->create(['is_active' => false]);
        $this->actingAs($user)->get(route('products.image', $product))->assertForbidden();
        $this->get('/products')->assertOk()->assertDontSee('158,024.00');
    }

    public function test_admin_access_and_image_path_validation(): void
    {
        $product = $this->product();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('products.image', $product))->assertOk();
        $this->get(route('products.image', [$product, 99]))->assertNotFound();
        $product->delete();
        $this->get(route('products.image', $product))->assertOk();
        $this->actingAs(User::factory()->activeMember()->create())->get(route('products.image', $product))->assertForbidden();
        $this->actingAs($admin);
        $product->restore();
        $product->update(['images' => ['../membership-proofs/secret.jpg']]);
        $this->get(route('products.image', $product))->assertNotFound();
        $admin->update(['is_active' => false]);
        $this->get('/admin')->assertForbidden();
    }

    public function test_serialized_products_and_variants_do_not_expose_private_fields(): void
    {
        $product = $this->product();
        $this->assertArrayNotHasKey('base_price', $product->toArray());
        $this->assertArrayNotHasKey('images', $product->toArray());
        $this->assertArrayNotHasKey('price_override', $product->variants->first()->toArray());
    }

    public function test_featured_products_also_redact_guest_fields_and_member_responses_are_not_cacheable(): void
    {
        $product = $this->product();
        Discount::factory()->create(['product_id' => $product->id, 'is_active' => true]);
        $response = $this->get('/')->assertOk();
        $listed = $response->viewData('discountedProducts')->first();
        $this->assertArrayNotHasKey('images', $listed->getAttributes());
        $this->assertArrayNotHasKey('base_price', $listed->getAttributes());
        $this->actingAs(User::factory()->activeMember()->create());
        $response = $this->get('/products')->assertOk()->assertSee('158,024.00');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
