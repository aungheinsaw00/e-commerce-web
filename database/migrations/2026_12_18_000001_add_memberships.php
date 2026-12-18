<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('membership_expires_at')->nullable()->index();
        });

        Schema::create('membership_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->string('payment_method_name');
            $table->string('transaction_reference', 120);
            $table->unsignedInteger('amount_mmk')->default(5000);
            $table->unsignedTinyInteger('duration_months')->default(6);
            $table->string('currency', 3)->default('MMK');
            $table->string('proof_path');
            $table->char('proof_hash', 64)->unique();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['payment_method_id', 'transaction_reference'], 'membership_transfer_reference_unique');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_payments');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['membership_expires_at']);
            $table->dropColumn('membership_expires_at');
        });
    }
};
