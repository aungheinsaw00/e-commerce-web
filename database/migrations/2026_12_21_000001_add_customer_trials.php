<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Existing customers are preserved; only new registrations opt into eligibility.
            $table->boolean('trial_eligible')->default(false);
            $table->timestamp('trial_started_at')->nullable();
            $table->timestamp('trial_expires_at')->nullable()->index();
        });
        Schema::create('membership_trial_claims', function (Blueprint $table) {
            $table->id();
            $table->char('email_digest', 64)->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('claimed_at');
            $table->timestamp('expires_at');
        });
        Schema::create('membership_expiry_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('access_expires_at');
            $table->string('stage', 20);
            $table->timestamp('notified_at');
            $table->unique(['user_id', 'access_expires_at', 'stage'], 'membership_expiry_notice_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_expiry_notices');
        Schema::dropIfExists('membership_trial_claims');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['trial_expires_at']);
            $table->dropColumn(['trial_eligible', 'trial_started_at', 'trial_expires_at']);
        });
    }
};
