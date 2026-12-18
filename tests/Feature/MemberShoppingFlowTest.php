<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\MembershipPayment;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemberShoppingFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_member_can_complete_transfer_checkout_and_retain_order_prices(): void
    {
        Storage::fake('private');
        $member = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $method = PaymentMethod::factory()->create();
        $product = Product::factory()->create(['base_price' => 25]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $inventory = Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => 10, 'reserved_quantity' => 0]);

        $this->actingAs($member)->get('/cart')->assertRedirect(route('membership.show'));
        $this->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id,
            'transaction_reference' => 'MEMBER-TRANSFER-001',
            'payment_proof' => UploadedFile::fake()->image('membership.jpg', 10, 10),
        ])->assertRedirect(route('membership.show'));
        $this->assertFalse($member->fresh()->hasActiveMembership());
        $this->actingAs($admin)->post(route('admin.membership-payments.approve', MembershipPayment::first()))->assertRedirect();

        $this->actingAs($member->fresh())->get(route('products.show', $product))->assertOk()->assertSee('4,000.00');
        $this->post(route('cart.add'), ['variant_id' => $variant->id, 'quantity' => 2])->assertRedirect(route('cart.index'));
        $this->get(route('cart.index'))->assertOk()->assertSee('8,000.00');
        $this->get(route('orders.create'))->assertOk()->assertSee($method->name);
        $this->post(route('orders.checkout.method'), ['payment_method_id' => $method->id])->assertRedirect(route('orders.checkout.instructions'));
        $this->get(route('orders.checkout.instructions'))->assertOk()->assertSee('8,000.00');
        $response = $this->post(route('orders.store'), ['payment_method_id' => $method->id]);
        $order = Order::where('user_id', $member->id)->firstOrFail();
        $response->assertRedirect(route('orders.payment', $order));
        $this->get(route('orders.payment', $order))->assertOk()->assertSee('8,000.00');
        $this->post(route('orders.payment.submit', $order), [
            'phone_num' => '09123456789', 'address' => 'Yangon, Myanmar',
            'payment_proof' => UploadedFile::fake()->image('order.jpg', 20, 20),
        ])->assertRedirect(route('orders.show', $order));

        $this->actingAs($admin)->post(route('admin.payments.verify', $order->latestPayment))->assertRedirect();
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(8, $inventory->fresh()->stock_quantity);
        $this->assertSame(0, $inventory->fresh()->reserved_quantity);
        $this->patch(route('admin.exchange-rates.update'), ['rate' => 175])->assertRedirect();
        $this->get(route('admin.analytics.index'))->assertOk();
        $this->actingAs($member->fresh())->get(route('orders.index'))->assertOk()->assertSee('8,000.00');
        $this->get(route('orders.show', $order))->assertOk()->assertSee('8,000.00');
        $this->get(route('products.show', $product))->assertOk()->assertSee('4,375.00');
        $this->assertSame('160.0000', $order->fresh()->exchange_rate_snapshot);
        $this->assertSame('8000.00', $order->fresh()->total);
    }
}
