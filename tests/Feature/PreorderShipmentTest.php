<?php

namespace Tests\Feature;

use App\Exceptions\InvalidOrderTransitionException;
use App\Models\ExchangeRate;
use App\Models\Inventory;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CartService;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PreorderShipmentTest extends TestCase
{
    use RefreshDatabase;

    private function variant(string $status = 'preorder', int $stock = 0): ProductVariant
    {
        $product = Product::factory()->create(['base_price' => 25, 'availability_status' => $status, 'delivery_min_days' => 7, 'delivery_max_days' => 14]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => $stock, 'reserved_quantity' => 0]);

        return $variant;
    }

    private function order(User $user, ProductVariant $variant, int $quantity = 2): Order
    {
        $cart = app(CartService::class)->getOrCreateCart($user);
        app(CartService::class)->addItem($cart, $variant->id, $quantity);

        return app(OrderService::class)->createFromCart($user, $cart, PaymentMethod::factory()->create()->id);
    }

    private function pay(Order $order): void
    {
        $payment = app(PaymentService::class)->initiatePayment($order);
        app(PaymentService::class)->verifyPayment($payment);
    }

    private function tracking(): array
    {
        return ['carrier' => 'Test Delivery', 'tracking_number' => 'TRACK-333-001', 'tracking_url' => 'https://carrier.example/track/TRACK-333-001', 'estimated_delivery_date' => now()->addDays(3)->toDateString()];
    }

    public function test_preorder_checkout_and_payment_do_not_create_negative_or_reserved_stock(): void
    {
        $variant = $this->variant();
        $order = $this->order(User::factory()->activeMember()->create(), $variant);
        $this->assertSame('8000.00', $order->total);
        $item = $order->orderItems->first();
        $this->assertTrue($item->is_preorder);
        $this->assertSame('preorder', $item->availability_snapshot);
        $this->assertEquals(7, $item->delivery_min_days_snapshot);
        $this->pay($order);
        $this->assertSame(0, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $variant->inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertNull($item->fresh()->preorder_allocated_at);
    }

    public function test_special_orders_are_recorded_as_advance_orders(): void
    {
        $order = $this->order(User::factory()->activeMember()->create(), $this->variant('special_order'));
        $this->assertTrue($order->orderItems->first()->is_preorder);
        $this->assertSame('special_order', $order->orderItems->first()->availability_snapshot);
    }

    public function test_coming_soon_and_out_of_stock_cannot_bypass_cart_checks_at_checkout(): void
    {
        foreach (['coming_soon', 'out_of_stock'] as $status) {
            $variant = $this->variant($status);
            try {
                $this->order(User::factory()->activeMember()->create(), $variant);
                $this->fail('Unavailable item was ordered.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('cannot', $e->getMessage());
            }
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_mixed_order_deducts_only_in_stock_items_on_payment(): void
    {
        $member = User::factory()->activeMember()->create();
        $preorder = $this->variant();
        $available = $this->variant('in_stock', 10);
        $cart = app(CartService::class)->getOrCreateCart($member);
        app(CartService::class)->addItem($cart, $preorder->id, 2);
        app(CartService::class)->addItem($cart, $available->id, 3);
        $order = app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
        $this->assertSame(3, $available->inventory->fresh()->reserved_quantity);
        $this->pay($order);
        $this->assertSame(7, $available->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $preorder->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $available->inventory->fresh()->reserved_quantity);
    }

    public function test_admin_allocates_received_preorder_stock_once_without_repricing(): void
    {
        $variant = $this->variant();
        $order = $this->order(User::factory()->activeMember()->create(), $variant);
        $this->pay($order);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('admin.orders.preorders.allocate', $order))->assertSessionHasErrors('preorder');
        app(InventoryService::class)->adjustStock($variant->id, 5, 'Incoming preorder stock received');
        $this->post(route('admin.orders.preorders.allocate', $order))->assertRedirect();
        $this->assertSame(3, $variant->inventory->fresh()->stock_quantity);
        $this->assertNotNull($order->orderItems->first()->fresh()->preorder_allocated_at);
        $this->post(route('admin.orders.preorders.allocate', $order))->assertRedirect();
        $this->assertSame(3, $variant->inventory->fresh()->stock_quantity);
        ExchangeRate::where('currency_pair', 'THB_MMK')->update(['rate' => 250]);
        $variant->product->update(['base_price' => 100, 'delivery_min_days' => 1, 'delivery_max_days' => 2]);
        $this->assertSame('8000.00', $order->fresh()->total);
        $this->assertSame('160.0000', $order->fresh()->exchange_rate_snapshot);
        $this->assertEquals(7, $order->orderItems->first()->fresh()->delivery_min_days_snapshot);
    }

    public function test_allocation_is_atomic_when_one_preorder_item_lacks_stock(): void
    {
        $member = User::factory()->activeMember()->create();
        $first = $this->variant('preorder', 5);
        $second = $this->variant();
        $cart = app(CartService::class)->getOrCreateCart($member);
        app(CartService::class)->addItem($cart, $first->id, 2);
        app(CartService::class)->addItem($cart, $second->id, 2);
        $order = app(OrderService::class)->createFromCart($member, $cart, PaymentMethod::factory()->create()->id);
        $this->pay($order);
        $this->actingAs(User::factory()->admin()->create())->post(route('admin.orders.preorders.allocate', $order))->assertSessionHasErrors('preorder');
        $this->assertSame(5, $first->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $first->inventory->fresh()->reserved_quantity);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_paid_preorder_cannot_be_shipped_before_allocation_through_either_admin_route(): void
    {
        $order = $this->order(User::factory()->activeMember()->create(), $this->variant());
        $this->pay($order);
        $this->actingAs(User::factory()->admin()->create())->post(route('admin.orders.shipment.store', $order), $this->tracking())->assertSessionHasErrors('shipment');
        $this->patchJson(route('admin.orders.updateStatus', $order), ['status' => 'shipped'])->assertStatus(400);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_tracking_and_delivery_are_visible_only_to_the_order_owner_with_active_access(): void
    {
        $member = User::factory()->activeMember()->create();
        $variant = $this->variant('preorder', 5);
        $order = $this->order($member, $variant);
        $this->pay($order);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('admin.orders.preorders.allocate', $order))->assertRedirect();
        $this->post(route('admin.orders.shipment.store', $order), $this->tracking())->assertRedirect();
        $this->assertSame('shipped', $order->fresh()->status);
        $notice = Notification::where('user_id', $member->id)->where('type', 'ORDER_STATUS_UPDATED')->latest('id')->firstOrFail();
        $this->assertSame(route('orders.show', $order), $notice->route);
        $this->actingAs($member)->get(route('dashboard'))->assertOk()->assertSee('TRACK-333-001')->assertSee('Preorder tracking');
        $this->get(route('orders.show', $order))->assertOk()->assertSee('Test Delivery');
        $other = User::factory()->activeMember()->create();
        $this->actingAs($other)->get(route('dashboard'))->assertOk()->assertDontSee('TRACK-333-001');
        $this->get(route('orders.show', $order))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.orders.shipment.deliver', $order))->assertRedirect();
        $this->post(route('admin.orders.shipment.deliver', $order))->assertRedirect();
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertNotNull($order->shipment()->first()->delivered_at);
        $member->forceFill(['membership_expires_at' => now()->subDay()])->save();
        $this->actingAs($member)->get(route('dashboard'))->assertOk()->assertDontSee('TRACK-333-001');
        $this->get(route('orders.show', $order))->assertRedirect(route('membership.show'));
    }

    public function test_guests_and_members_cannot_manage_shipments_or_allocate_stock(): void
    {
        $order = $this->order(User::factory()->activeMember()->create(), $this->variant());
        $this->post(route('admin.orders.shipment.store', $order), $this->tracking())->assertRedirect('/login');
        $this->actingAs(User::factory()->activeMember()->create())->post(route('admin.orders.preorders.allocate', $order))->assertForbidden();
        $this->post(route('admin.orders.shipment.store', $order), $this->tracking())->assertForbidden();
    }

    public function test_cancelling_allocated_preorders_restores_stock_only_once(): void
    {
        $variant = $this->variant('preorder', 5);
        $order = $this->order(User::factory()->activeMember()->create(), $variant);
        $this->pay($order);
        app(OrderService::class)->allocatePreorders($order, User::factory()->admin()->create());
        app(OrderService::class)->updateStatus($order->fresh(), 'cancelled');
        $this->assertSame(5, $variant->inventory->fresh()->stock_quantity);
        $this->assertNotNull($order->orderItems->first()->fresh()->stock_returned_at);
        try {
            app(OrderService::class)->updateStatus($order->fresh(), 'cancelled');
            $this->fail('A terminal cancellation was repeated.');
        } catch (InvalidOrderTransitionException $e) {
            $this->assertSame(5, $variant->inventory->fresh()->stock_quantity);
        }
    }

    public function test_unpaid_orders_and_unsafe_tracking_links_cannot_be_dispatched(): void
    {
        $order = $this->order(User::factory()->activeMember()->create(), $this->variant());
        $this->actingAs(User::factory()->admin()->create())->post(route('admin.orders.shipment.store', $order), $this->tracking())->assertSessionHasErrors('shipment');
        $this->post(route('admin.orders.shipment.store', $order), array_merge($this->tracking(), ['tracking_url' => 'javascript:alert(1)']))->assertSessionHasErrors('tracking_url');
        $this->assertDatabaseCount('shipments', 0);
    }

    public function test_verified_new_customer_can_preorder_using_free_trial_and_loses_order_access_at_expiry(): void
    {
        $variant = $this->variant();
        $this->post('/register', [
            'name' => 'Trial Preorder Customer', 'email' => 'trial-preorder@example.com', 'password' => 'password123',
            'password_confirmation' => 'password123', 'phone_num' => '09123456789', 'address' => 'Yangon',
        ])->assertRedirect();
        $member = User::where('email', 'trial-preorder@example.com')->firstOrFail();
        $this->assertFalse($member->hasActiveMembership());
        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $member->id, 'hash' => sha1($member->email)]);
        $this->get($url)->assertRedirect();
        $member->refresh();
        $this->assertTrue($member->isOnTrial());
        $this->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertRedirect();
        $method = PaymentMethod::factory()->create();
        $this->post(route('orders.checkout.method'), ['payment_method_id' => $method->id])->assertRedirect();
        $this->get(route('orders.checkout.instructions'))->assertOk();
        $this->post(route('orders.store'), ['payment_method_id' => $method->id])->assertRedirect();
        $order = $member->orders()->firstOrFail();
        $this->assertTrue($order->orderItems->first()->is_preorder);
        $this->assertSame('8000.00', $order->total);
        $this->assertNull($member->membership_expires_at);
        $this->get(route('dashboard'))->assertOk()->assertSee('Preorder tracking')->assertSee('8,000.00');
        $this->travelTo($member->trial_expires_at);
        $this->getJson(route('orders.show', $order))->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('8,000.00');
    }

    public function test_preorder_cancellation_does_not_release_another_orders_stock_reservation(): void
    {
        $variant = $this->variant('in_stock', 5);
        $normal = $this->order(User::factory()->activeMember()->create(), $variant, 3);
        $variant->product->update(['availability_status' => 'preorder']);
        $preorder = $this->order(User::factory()->activeMember()->create(), $variant, 2);
        app(OrderService::class)->cancelOrder($preorder);
        $this->assertSame(3, $variant->inventory->fresh()->reserved_quantity);
        $this->assertSame(5, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame('pending_payment', $normal->fresh()->status);
    }

    public function test_preorder_allocation_respects_other_orders_reserved_quantity(): void
    {
        $variant = $this->variant('in_stock', 5);
        $this->order(User::factory()->activeMember()->create(), $variant, 3);
        $variant->product->update(['availability_status' => 'preorder']);
        $preorder = $this->order(User::factory()->activeMember()->create(), $variant, 3);
        $this->pay($preorder);
        $this->actingAs(User::factory()->admin()->create())->post(route('admin.orders.preorders.allocate', $preorder))->assertSessionHasErrors('preorder');
        $this->assertSame(5, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(3, $variant->inventory->fresh()->reserved_quantity);
    }

    public function test_manual_paid_transition_deducts_normal_stock_and_cancellation_restores_it(): void
    {
        $variant = $this->variant('in_stock', 10);
        $order = $this->order(User::factory()->activeMember()->create(), $variant, 3);
        app(OrderService::class)->updateStatus($order, 'pending');
        app(OrderService::class)->updateStatus($order, 'paid');
        $this->assertSame(7, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $variant->inventory->fresh()->reserved_quantity);
        $this->assertNotNull($order->orderItems()->first()->stock_deducted_at);
        app(OrderService::class)->updateStatus($order, 'cancelled');
        $this->assertSame(10, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $variant->inventory->fresh()->reserved_quantity);
    }

    public function test_payment_verification_after_cancellation_cannot_verify_or_consume_stock(): void
    {
        $variant = $this->variant('in_stock', 10);
        $order = $this->order(User::factory()->activeMember()->create(), $variant, 3);
        $payment = app(PaymentService::class)->initiatePayment($order);
        app(OrderService::class)->cancelOrder($order);
        app(PaymentService::class)->verifyPayment($payment);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(10, $variant->inventory->fresh()->stock_quantity);
        $this->assertSame(0, $variant->inventory->fresh()->reserved_quantity);
    }

    public function test_failed_stock_confirmation_rolls_back_payment_verification(): void
    {
        $variant = $this->variant('in_stock', 5);
        $order = $this->order(User::factory()->activeMember()->create(), $variant, 3);
        $payment = app(PaymentService::class)->initiatePayment($order);
        $variant->inventory->update(['stock_quantity' => 0]);
        try {
            app(PaymentService::class)->verifyPayment($payment);
            $this->fail('Confirmation consumed missing stock.');
        } catch (ValidationException $e) {
            $this->assertSame('pending_payment', $order->fresh()->status);
            $this->assertSame('pending', $payment->fresh()->status);
            $this->assertSame(0, $variant->inventory->fresh()->stock_quantity);
        }
    }
}
