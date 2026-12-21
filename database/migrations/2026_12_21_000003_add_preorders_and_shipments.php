<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_preorder')->default(false)->index();
            $table->string('availability_snapshot', 30)->nullable();
            $table->unsignedSmallInteger('delivery_min_days_snapshot')->nullable();
            $table->unsignedSmallInteger('delivery_max_days_snapshot')->nullable();
            $table->date('expected_arrival_date_snapshot')->nullable();
            $table->timestamp('preorder_allocated_at')->nullable();
            $table->timestamp('stock_deducted_at')->nullable();
            $table->timestamp('stock_returned_at')->nullable();
        });
        Schema::create('shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('carrier', 120);
            $table->string('tracking_number', 120);
            $table->string('tracking_url', 2048)->nullable();
            $table->date('estimated_delivery_date')->nullable();
            $table->timestamp('shipped_at');
            $table->timestamp('delivered_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipments');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['is_preorder']);
            $table->dropColumn(['is_preorder', 'availability_snapshot', 'delivery_min_days_snapshot', 'delivery_max_days_snapshot', 'expected_arrival_date_snapshot', 'preorder_allocated_at', 'stock_deducted_at', 'stock_returned_at']);
        });
    }
};
