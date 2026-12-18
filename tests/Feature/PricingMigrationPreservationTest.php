<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PricingMigrationPreservationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_pricing_upgrade_preserves_existing_catalog_and_confirmed_order_data(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['base_price' => '123.45']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'price_override' => '110.25']);
        $order = Order::factory()->create([
            'user_id' => $user->id, 'status' => Order::STATUS_PAID, 'currency' => 'USD',
            'subtotal' => '220.50', 'discount_total' => '10.50', 'total' => '210.00',
        ]);
        $item = $order->orderItems()->create([
            'product_id' => $product->id, 'variant_id' => $variant->id,
            'product_name_snapshot' => 'Original name', 'sku_snapshot' => 'ORIGINAL-SKU',
            'unit_price' => '110.25', 'discount_amount' => '5.25', 'final_price' => '105.00', 'quantity' => 2,
        ]);
        $payment = Payment::factory()->create(['order_id' => $order->id, 'amount' => '210.00', 'currency' => 'USD']);
        DB::table('user_spending')->insert(['user_id' => $user->id, 'total_spent' => '210.00', 'tier' => 'bronze']);

        $migration = require database_path('migrations/2026_12_18_000002_add_exchange_rates_and_order_price_snapshots.php');
        $migration->down();
        $migration->up();

        $this->assertSame('123.45', $product->fresh()->base_price);
        $this->assertSame('110.25', $variant->fresh()->price_override);
        $this->assertSame('USD', $order->fresh()->currency);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame('210.00', $order->fresh()->total);
        $this->assertSame('220.50', $order->fresh()->subtotal);
        $this->assertSame('10.50', $order->fresh()->discount_total);
        $this->assertNull($order->fresh()->exchange_rate_snapshot);
        $this->assertSame('Original name', $item->fresh()->product_name_snapshot);
        $this->assertSame('105.00', $item->fresh()->final_price);
        $this->assertNull($item->fresh()->unit_price_thb_snapshot);
        $this->assertSame('USD', $payment->fresh()->currency);
        $this->assertSame('210.00', $payment->fresh()->amount);
        $this->assertDatabaseHas('user_spending', ['user_id' => $user->id, 'total_spent' => '210.00']);
        $this->assertDatabaseHas('exchange_rates', ['currency_pair' => 'THB_MMK', 'rate' => '160.0000']);
    }
}
