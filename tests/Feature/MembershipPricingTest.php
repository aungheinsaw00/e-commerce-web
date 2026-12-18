<?php

namespace Tests\Feature;

use App\Models\Discount;
use App\Models\ExchangeRate;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AnalyticsService;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PricingService;
use App\Services\UserAnalyticsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MembershipPricingTest extends TestCase
{
    use RefreshDatabase;

    private function stockedVariant(array $productAttributes = [], array $variantAttributes = []): ProductVariant
    {
        $product = Product::factory()->create(array_merge(['base_price' => '25.00'], $productAttributes));
        $variant = ProductVariant::factory()->create(array_merge(['product_id' => $product->id], $variantAttributes));
        Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => 50, 'reserved_quantity' => 0]);

        return $variant;
    }

    private function cartFor(User $user, ProductVariant $variant, int $quantity = 1)
    {
        $cart = app(CartService::class)->getOrCreateCart($user);
        app(CartService::class)->addItem($cart, $variant->id, $quantity);

        return $cart;
    }

    public function test_initial_rate_and_variant_override_are_converted_from_thb(): void
    {
        $variant = $this->stockedVariant([], ['price_override' => '30.50']);

        $this->assertSame('160.0000', app(PricingService::class)->currentRate());
        $this->assertSame('25.00', $variant->product->base_price);
        $this->assertSame('30.50', $variant->price_override);
        $this->assertEquals(4000, $variant->product->effective_price);
        $this->assertEquals(4880, $variant->effective_price);
    }

    public function test_fractional_exchange_rates_round_half_up_to_two_decimal_places(): void
    {
        $pricing = app(PricingService::class);
        $this->assertEquals(1.60, $pricing->convert('0.01', '160.1250'));
        $this->assertEquals(160.13, $pricing->convert('1.00', '160.1250'));
        $this->assertEquals(4001.52, $pricing->convert('24.99', '160.1250'));
    }

    public function test_admin_updates_rate_and_next_catalog_and_cart_read_use_it(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->activeMember()->create();
        $variant = $this->stockedVariant();
        $cart = $this->cartFor($member, $variant, 2);
        $pricing = app(PricingService::class);
        $this->assertEquals(8000, app(CartService::class)->getCartSummary($cart)['total']);

        $this->actingAs($admin)->patch(route('admin.exchange-rates.update'), ['rate' => '175.5000'])
            ->assertRedirect(route('admin.exchange-rates.edit'));

        $this->assertSame('175.5000', $pricing->currentRate());
        $this->assertEquals(4387.5, $variant->product->effective_price);
        $summary = app(CartService::class)->getCartSummary($cart);
        $this->assertSame('MMK', $summary['currency']);
        $this->assertEquals(8775, $summary['total']);
        $this->assertDatabaseHas('exchange_rates', ['updated_by' => $admin->id]);
    }

    public function test_guests_and_members_cannot_manage_global_rate(): void
    {
        $this->get(route('admin.exchange-rates.edit'))->assertRedirect(route('login'));
        $this->patch(route('admin.exchange-rates.update'), ['rate' => 200])->assertRedirect(route('login'));
        $member = User::factory()->activeMember()->create();
        $this->actingAs($member)->get(route('admin.exchange-rates.edit'))->assertForbidden();
        $this->patch(route('admin.exchange-rates.update'), ['rate' => 200])->assertForbidden();
        $this->assertSame('160.0000', app(PricingService::class)->currentRate());
    }

    public function test_invalid_rates_are_rejected_without_changing_current_rate(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['0', '-5', 'abc', '1.12345', '1000001'] as $rate) {
            $this->actingAs($admin)->patch(route('admin.exchange-rates.update'), compact('rate'))
                ->assertSessionHasErrors('rate');
        }
        $this->assertSame('160.0000', app(PricingService::class)->currentRate());
    }

    public function test_checkout_records_mmk_prices_thb_price_and_rate_then_preserves_them_after_confirmation(): void
    {
        $member = User::factory()->activeMember()->create();
        $variant = $this->stockedVariant([], ['price_override' => '30.50']);
        $cart = $this->cartFor($member, $variant, 2);
        $orders = app(OrderService::class);
        $order = $orders->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
        $payment = app(PaymentService::class)->initiatePayment($order);
        app(PaymentService::class)->verifyPayment($payment);
        $order->refresh();

        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame('MMK', $order->currency);
        $this->assertSame('160.0000', $order->exchange_rate_snapshot);
        $this->assertSame('9760.00', $order->total);
        $this->assertSame('30.50', $order->orderItems->first()->unit_price_thb_snapshot);
        $this->assertSame('4880.00', $order->orderItems->first()->unit_price);
        $this->assertSame('9760.00', $payment->fresh()->amount);
        $this->assertSame('MMK', $payment->fresh()->currency);

        ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->update(['rate' => 250]);
        $variant->product->update(['base_price' => 100]);
        $variant->update(['price_override' => 200]);

        $order->refresh();
        $this->assertSame('9760.00', $order->total);
        $this->assertSame('160.0000', $order->exchange_rate_snapshot);
        $this->assertSame('4880.00', $order->orderItems->first()->final_price);
        $this->assertEquals(50000, $variant->effective_price);
    }

    public function test_checkout_does_not_reprice_pending_orders_when_rate_changes(): void
    {
        $member = User::factory()->activeMember()->create();
        $variant = $this->stockedVariant();
        $cart = $this->cartFor($member, $variant);
        $order = app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
        ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->update(['rate' => 300]);
        $payment = app(PaymentService::class)->initiatePayment($order->fresh());

        $this->assertSame('4000.00', $payment->amount);
        $this->assertSame('160.0000', $order->fresh()->exchange_rate_snapshot);
    }

    public function test_fixed_thb_discounts_use_the_same_rate_and_snapshot_totals_match(): void
    {
        $member = User::factory()->activeMember()->create();
        $variant = $this->stockedVariant();
        Discount::factory()->create([
            'product_id' => $variant->product_id, 'category_id' => null,
            'type' => 'fixed', 'value' => 5, 'min_quantity' => 1,
        ]);
        $cart = $this->cartFor($member, $variant, 3);
        $order = app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);

        $this->assertSame('12000.00', $order->subtotal);
        $this->assertSame('2400.00', $order->discount_total);
        $this->assertSame('9600.00', $order->total);
        $this->assertEquals((float) $order->total, $order->orderItems->sum(fn ($item) => $item->line_total));
    }

    public function test_expired_member_cannot_bypass_http_middleware_by_calling_checkout_service(): void
    {
        $member = User::factory()->create(['membership_expires_at' => now()]);
        $variant = $this->stockedVariant();
        $cart = $this->cartFor($member, $variant);

        $this->expectException(AuthorizationException::class);
        app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
    }

    public function test_member_cannot_checkout_another_members_cart(): void
    {
        $owner = User::factory()->activeMember()->create();
        $other = User::factory()->activeMember()->create();
        $cart = $this->cartFor($owner, $this->stockedVariant());

        $this->expectException(AuthorizationException::class);
        app(OrderService::class)->createFromCart($other, $cart, PaymentMethod::factory()->create()->id);
    }

    public function test_inactive_catalog_items_cannot_be_ordered(): void
    {
        $member = User::factory()->activeMember()->create();
        $variant = $this->stockedVariant(['is_active' => false]);
        $cart = $this->cartFor($member, $variant);

        $this->expectException(\RuntimeException::class);
        app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
    }

    public function test_legacy_orders_keep_original_currency_and_are_excluded_from_mmk_reports(): void
    {
        $member = User::factory()->activeMember()->create();
        $legacy = Order::factory()->create([
            'user_id' => $member->id, 'currency' => 'USD', 'total' => 100,
            'status' => Order::STATUS_PAID,
        ]);
        Order::factory()->create(['user_id' => $member->id, 'currency' => 'MMK', 'total' => 5000, 'status' => Order::STATUS_PAID]);
        ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->update(['rate' => 250]);

        $this->assertSame('USD', $legacy->fresh()->currency);
        $this->assertNull($legacy->fresh()->exchange_rate_snapshot);
        $this->assertSame('100.00', $legacy->fresh()->total);
        $this->assertEquals(5000, app(AnalyticsService::class)->getMonthlyEarnings(now()->year, now()->month));
        $this->assertEquals(5000, app(AnalyticsService::class)->getYearlyEarningsByMonth(now()->year)[now()->month]);
        $profile = app(UserAnalyticsService::class)->getUserProfile($member->id);
        $this->assertSame('MMK', $profile['metrics']['currency']);
        $this->assertEquals(5000, $profile['metrics']['total_spent']);
        $this->assertEquals(5000, $profile['metrics']['average_order_value']);
        $this->assertEquals(2, $profile['metrics']['total_orders']);
    }
}
