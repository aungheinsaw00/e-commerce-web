<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Null preserves the existing inventory-derived availability of every legacy product.
            $table->string('availability_status', 24)->nullable()->index();
            $table->unsignedSmallInteger('delivery_min_days')->nullable();
            $table->unsignedSmallInteger('delivery_max_days')->nullable();
            $table->date('expected_arrival_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['availability_status']);
            $table->dropColumn(['availability_status', 'delivery_min_days', 'delivery_max_days', 'expected_arrival_date']);
        });
    }
};
