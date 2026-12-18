<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('currency_pair', 7)->unique();
            $table->decimal('rate', 12, 4);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('exchange_rates')->insert([
            'currency_pair' => 'THB_MMK', 'rate' => '160.0000',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::table('orders', function (Blueprint $table) {
            // Null snapshots identify pre-membership orders; never reinterpret their currency or totals.
            $table->decimal('exchange_rate_snapshot', 12, 4)->nullable();
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('unit_price_thb_snapshot', 10, 2)->nullable();
        });

        // SQLite has no enforced decimal precision. Avoid rebuilding its parent tables,
        // which can cascade-delete related rows when an upgrade runs inside a transaction.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('subtotal', 18, 2)->change();
                $table->decimal('discount_total', 18, 2)->default(0)->change();
                $table->decimal('total', 18, 2)->change();
            });
            Schema::table('order_items', function (Blueprint $table) {
                $table->decimal('unit_price', 18, 2)->change();
                $table->decimal('discount_amount', 18, 2)->default(0)->change();
                $table->decimal('final_price', 18, 2)->change();
            });
            Schema::table('payments', fn (Blueprint $table) => $table->decimal('amount', 18, 2)->change());
            Schema::table('user_spending', fn (Blueprint $table) => $table->decimal('total_spent', 18, 2)->default(0)->change());
        }
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('unit_price_thb_snapshot'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('exchange_rate_snapshot'));
        Schema::dropIfExists('exchange_rates');
        // Keep widened monetary columns: shrinking them could truncate existing MMK orders.
    }
};
