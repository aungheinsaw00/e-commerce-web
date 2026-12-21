<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function variant(?string $status = null, int $stock = 5, array $attributes = []): ProductVariant
    {
        $product = Product::factory()->create(array_merge(['availability_status' => $status, 'base_price' => 25], $attributes));
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => $stock, 'reserved_quantity' => 0]);

        return $variant->load('product', 'inventory');
    }

    private function updatePayload(Product $product, array $extra = []): array
    {
        return array_merge(['name' => $product->name, 'description' => $product->description, 'base_price' => $product->base_price, 'category_id' => $product->category_id, 'is_active' => $product->is_active], $extra);
    }

    public function test_legacy_availability_continues_to_follow_real_stock(): void
    {
        $variant = $this->variant(null, 5);
        $this->assertNull($variant->product->availability_status);
        $this->assertSame(Product::AVAILABILITY_IN_STOCK, $variant->product->availabilityFor($variant));
        $this->assertTrue($variant->product->canOrderVariant($variant, 5));
        $this->assertFalse($variant->product->canOrderVariant($variant, 6));
        $variant->inventory->update(['reserved_quantity' => 5]);
        $variant->refresh();
        $this->assertSame(Product::AVAILABILITY_OUT_OF_STOCK, $variant->product->availabilityFor($variant));
    }

    public function test_advance_orders_allow_zero_stock_but_coming_soon_and_out_of_stock_do_not(): void
    {
        foreach ([Product::AVAILABILITY_PREORDER, Product::AVAILABILITY_SPECIAL_ORDER] as $status) {
            $variant = $this->variant($status, 0);
            $this->assertTrue($variant->product->isAdvanceOrder());
            $this->assertTrue($variant->product->canOrderVariant($variant, 3));
        }
        foreach ([Product::AVAILABILITY_COMING_SOON, Product::AVAILABILITY_OUT_OF_STOCK] as $status) {
            $variant = $this->variant($status, 10);
            $this->assertFalse($variant->product->canOrderVariant($variant));
        }
        $variant = $this->variant(Product::AVAILABILITY_IN_STOCK, 0);
        $this->assertSame(Product::AVAILABILITY_OUT_OF_STOCK, $variant->product->availabilityFor($variant));
        $this->assertFalse($variant->product->canOrderVariant($variant));
    }

    public function test_inactive_variants_or_products_cannot_be_advance_ordered(): void
    {
        $variant = $this->variant(Product::AVAILABILITY_PREORDER, 0);
        $variant->update(['is_active' => false]);
        $this->assertFalse($variant->product->canOrderVariant($variant));
        $variant->update(['is_active' => true]);
        $variant->product->update(['is_active' => false]);
        $this->assertFalse($variant->product->canOrderVariant($variant));
    }

    public function test_eta_labels_use_only_configured_estimates_and_flag_stale_dates(): void
    {
        $variant = $this->variant(Product::AVAILABILITY_PREORDER, 0, ['delivery_min_days' => 3, 'delivery_max_days' => 7]);
        $this->assertSame('Estimated delivery: 3-7 days', $variant->product->etaLabel());
        $variant->product->update(['expected_arrival_date' => today()->addDays(10)]);
        $this->assertSame('Expected arrival: '.today()->addDays(10)->format('d M Y'), $variant->product->etaLabel());
        $variant->product->update(['expected_arrival_date' => today()->subDay()]);
        $this->assertSame('Arrival estimate awaiting update', $variant->product->etaLabel());
    }

    public function test_guests_see_availability_and_eta_without_private_price_or_image_fields(): void
    {
        $variant = $this->variant(Product::AVAILABILITY_PREORDER, 0, ['delivery_min_days' => 3, 'delivery_max_days' => 7, 'images' => ['products/private.jpg']]);
        $response = $this->get('/products')->assertOk()->assertSee('Preorder')->assertSee('Estimated delivery: 3-7 days')->assertDontSee('4,000.00')->assertDontSee('products/private.jpg');
        $listed = $response->viewData('products')->first();
        $this->assertArrayNotHasKey('base_price', $listed->getAttributes());
        $this->assertArrayNotHasKey('images', $listed->getAttributes());
        $this->get(route('products.show', $variant->product))->assertOk()->assertSee('Preorder')->assertSee('Estimated delivery: 3-7 days')->assertDontSee('4,000.00');
    }

    public function test_admin_can_create_a_preorder_with_delivery_estimates(): void
    {
        $category = Category::factory()->create();
        $this->actingAs(User::factory()->admin()->create())->post(route('admin.products.store'), [
            'name' => 'Preorder radiator', 'description' => 'A radiator supplied on advance order.', 'base_price' => 25,
            'category_id' => $category->id, 'sku' => 'PRE-AVAIL-001', 'initial_stock' => 0,
            'availability_status' => 'preorder', 'delivery_min_days' => 5, 'delivery_max_days' => 12,
            'expected_arrival_date' => today()->addDays(12)->format('Y-m-d'),
        ])->assertRedirect(route('admin.products.index'));
        $this->assertDatabaseHas('products', ['name' => 'Preorder radiator', 'availability_status' => 'preorder', 'delivery_min_days' => 5, 'delivery_max_days' => 12]);
    }

    public function test_invalid_availability_or_eta_cannot_be_saved(): void
    {
        $variant = $this->variant();
        $this->actingAs(User::factory()->admin()->create());
        foreach ([
            [['availability_status' => 'invalid'], 'availability_status'],
            [['delivery_min_days' => 9, 'delivery_max_days' => 2], 'delivery_max_days'],
            [['delivery_min_days' => 4], 'delivery_max_days'],
            [['delivery_min_days' => 0, 'delivery_max_days' => 2], 'delivery_min_days'],
            [['expected_arrival_date' => today()->subDay()->format('Y-m-d')], 'expected_arrival_date'],
        ] as [$fields, $error]) {
            $this->put(route('admin.products.update', $variant->product), $this->updatePayload($variant->product, $fields))->assertSessionHasErrors($error);
        }
        $this->assertNull($variant->product->fresh()->availability_status);
    }

    public function test_legacy_admin_updates_preserve_existing_availability_and_past_eta_can_be_left_unchanged(): void
    {
        $variant = $this->variant('special_order', 0, ['delivery_min_days' => 5, 'delivery_max_days' => 8, 'expected_arrival_date' => today()->subDay()]);
        $this->actingAs(User::factory()->admin()->create())->put(route('admin.products.update', $variant->product), $this->updatePayload($variant->product))->assertRedirect();
        $this->assertSame('special_order', $variant->product->fresh()->availability_status);
        $this->assertSame(5, $variant->product->fresh()->delivery_min_days);
        $this->put(route('admin.products.update', $variant->product), $this->updatePayload($variant->product, ['expected_arrival_date' => today()->subDay()->format('Y-m-d')]))->assertRedirect();
    }

    public function test_active_members_can_add_advance_order_items_and_cart_has_tracking_estimates(): void
    {
        $variant = $this->variant('preorder', 0, ['delivery_min_days' => 4, 'delivery_max_days' => 9]);
        $member = User::factory()->activeMember()->create();
        $this->actingAs($member)->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 3])->assertRedirect(route('cart.index'));
        $summary = app(CartService::class)->getCartSummary($member->cart);
        $this->assertTrue($summary['can_checkout']);
        $this->assertTrue($summary['has_preorders']);
        $this->assertTrue($summary['items'][0]['can_order']);
        $this->assertSame(4, $summary['items'][0]['delivery_min_days']);
        $this->assertSame(9, $summary['items'][0]['delivery_max_days']);
        $this->get(route('cart.index'))->assertOk()->assertSee('Preorder')->assertSee('Estimated delivery: 4-9 days');
    }

    public function test_coming_soon_cart_add_is_rejected_and_stale_cart_stops_checkout(): void
    {
        $variant = $this->variant('coming_soon', 10);
        $member = User::factory()->activeMember()->create();
        $this->actingAs($member)->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 1])->assertSessionHasErrors('quantity');
        $variant->product->update(['availability_status' => 'preorder']);
        $this->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertRedirect();
        $variant->product->update(['availability_status' => 'out_of_stock']);
        $this->get(route('cart.index'))->assertOk()->assertSee('Resolve unavailable cart items')->assertDontSee('Proceed to Checkout');
    }

    public function test_cart_add_counts_existing_quantity_against_inventory(): void
    {
        $variant = $this->variant(null, 5);
        $member = User::factory()->activeMember()->create();
        $this->actingAs($member)->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 4])->assertRedirect();
        $this->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertSessionHasErrors('quantity');
        $this->assertSame(4, $member->cart->items()->first()->quantity);
    }
}
