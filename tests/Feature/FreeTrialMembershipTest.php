<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\FreeTrialService;
use App\Services\MembershipService;
use App\Services\NotificationService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class FreeTrialMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(10, 0, 0));
    }

    private function eligible(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['trial_eligible' => true], $attributes));
    }

    private function verifyUrl(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);
    }

    public function test_registration_creates_only_trial_eligibility_and_rejects_injected_access_fields(): void
    {
        $this->post('/register', [
            'name' => 'New Trial Customer', 'email' => 'trial@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'phone_num' => '09123456789', 'address' => 'Yangon',
            'trial_eligible' => false, 'trial_started_at' => now(), 'trial_expires_at' => now()->addYears(2),
            'membership_expires_at' => now()->addYears(3), 'email_verified_at' => now(), 'role' => 'admin',
        ])->assertRedirect();
        $user = User::where('email', 'trial@example.com')->firstOrFail();
        $this->assertTrue($user->trial_eligible);
        $this->assertNull($user->trial_started_at);
        $this->assertNull($user->trial_expires_at);
        $this->assertNull($user->membership_expires_at);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertFalse($user->hasActiveMembership());
        $this->assertFalse($user->isAdmin());
        $this->assertDatabaseCount('membership_trial_claims', 0);
    }

    public function test_verified_new_customer_receives_thirty_days_from_verification_and_trial_ui_renders(): void
    {
        $user = $this->eligible(['email_verified_at' => null]);
        $this->travel(3)->days();
        $verificationTime = now()->copy();
        $this->actingAs($user)->get($this->verifyUrl($user))->assertRedirect();
        $user->refresh();
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->isOnTrial());
        $this->assertTrue($user->hasActiveMembership());
        $this->assertSame($verificationTime->toDateTimeString(), $user->trial_started_at->toDateTimeString());
        $this->assertSame($verificationTime->addDays(30)->toDateTimeString(), $user->trial_expires_at->toDateTimeString());
        $this->assertNull($user->membership_expires_at);
        $this->assertFalse($user->trial_eligible);
        $this->assertDatabaseCount('membership_trial_claims', 1);
        $this->get(route('membership.show'))->assertOk()->assertSee('Free trial active');
    }

    public function test_invalid_verification_signature_cannot_claim_trial(): void
    {
        $user = $this->eligible(['email_verified_at' => null]);
        $this->actingAs($user)->get(str_replace('signature=', 'signature=bad', $this->verifyUrl($user)))->assertForbidden();
        $this->assertNull($user->fresh()->trial_started_at);
        $this->assertFalse($user->fresh()->hasActiveMembership());
        $this->assertDatabaseCount('membership_trial_claims', 0);
    }

    public function test_verification_retries_and_repeated_events_do_not_extend_or_duplicate_trial(): void
    {
        $user = $this->eligible(['email_verified_at' => null]);
        $this->actingAs($user)->get($this->verifyUrl($user))->assertRedirect();
        $expiry = $user->fresh()->trial_expires_at->toDateTimeString();
        $this->travel(5)->days();
        event(new Verified($user->fresh()));
        $this->get($this->verifyUrl($user))->assertRedirect();
        $this->assertSame($expiry, $user->fresh()->trial_expires_at->toDateTimeString());
        $this->assertDatabaseCount('membership_trial_claims', 1);
    }

    public function test_trial_permissions_match_paid_access_and_expire_at_exact_boundary(): void
    {
        Storage::fake('private');
        $user = $this->eligible();
        app(FreeTrialService::class)->grant($user);
        $path = UploadedFile::fake()->image('part.jpg')->store('products', 'private');
        $product = Product::factory()->create(['images' => [$path], 'base_price' => 25]);
        $this->actingAs($user)->get(route('products.show', $product))->assertOk()->assertSee('4,000.00');
        $this->get(route('products.image', $product))->assertOk();
        $this->get('/cart')->assertOk();
        $this->get('/orders')->assertOk();
        $this->travelTo($user->trial_expires_at->copy());
        $this->assertFalse($user->fresh()->hasActiveMembership());
        $this->assertFalse($user->fresh()->canViewCatalogDetails());
        $this->get(route('products.image', $product))->assertForbidden();
        $this->get('/cart')->assertRedirect(route('membership.show'));
        $this->get('/orders')->assertRedirect(route('membership.show'));
        $this->get(route('membership.show'))->assertOk()->assertSee('membership expired')->assertSee('5,000 MMK');
    }

    public function test_existing_customers_admins_inactive_and_unverified_accounts_are_not_given_new_trials(): void
    {
        $existing = User::factory()->create();
        event(new Verified($existing));
        $this->assertNull($existing->fresh()->trial_started_at);
        foreach ([['role' => 'admin'], ['is_active' => false], ['email_verified_at' => null]] as $attributes) {
            $user = $this->eligible($attributes);
            $this->assertFalse(app(FreeTrialService::class)->grant($user));
            $this->assertNull($user->fresh()->trial_expires_at);
        }
        $this->assertDatabaseCount('membership_trial_claims', 0);
    }

    public function test_email_changes_cannot_reset_trial_and_verification_restores_only_remaining_days(): void
    {
        $user = $this->eligible();
        app(FreeTrialService::class)->grant($user);
        $expiry = $user->trial_expires_at->toDateTimeString();
        $this->travel(4)->days();
        $user->forceFill(['email' => 'changed@example.com', 'email_verified_at' => null])->save();
        $this->assertFalse($user->hasActiveMembership());
        $this->actingAs($user)->get($this->verifyUrl($user))->assertRedirect();
        $this->assertSame($expiry, $user->fresh()->trial_expires_at->toDateTimeString());
        $this->assertTrue($user->fresh()->hasActiveMembership());
        $this->assertDatabaseCount('membership_trial_claims', 1);
    }

    public function test_account_deletion_and_same_normalized_email_reregistration_cannot_claim_again(): void
    {
        $first = $this->eligible(['email' => 'same@example.com']);
        app(FreeTrialService::class)->grant($first);
        $first->delete();
        $this->assertNull(DB::table('membership_trial_claims')->sole()->user_id);
        $replacement = $this->eligible(['email' => 'SAME@example.com']);
        $this->assertFalse(app(FreeTrialService::class)->grant($replacement));
        $this->assertNull($replacement->fresh()->trial_expires_at);
        $this->assertFalse($replacement->fresh()->trial_eligible);
        $this->assertDatabaseCount('membership_trial_claims', 1);
        $this->assertArrayNotHasKey('email', (array) DB::table('membership_trial_claims')->sole());
    }

    public function test_paid_renewal_extends_from_trial_end_and_retains_fixed_fee_and_idempotency(): void
    {
        Storage::fake('private');
        $user = $this->eligible();
        app(FreeTrialService::class)->grant($user);
        $trialExpiry = $user->trial_expires_at->copy();
        $payment = app(MembershipService::class)->submit($user, PaymentMethod::factory()->create(), 'TRIAL-RENEW', UploadedFile::fake()->image('proof.jpg'));
        $admin = User::factory()->admin()->create();
        app(MembershipService::class)->approve($payment, $admin);
        $this->assertSame(5000, $payment->fresh()->amount_mmk);
        $this->assertSame(6, $payment->fresh()->duration_months);
        $this->assertSame($trialExpiry->toDateTimeString(), $payment->fresh()->starts_at->toDateTimeString());
        $expected = $trialExpiry->copy()->addMonthsNoOverflow(6)->toDateTimeString();
        $this->assertSame($expected, $user->fresh()->membership_expires_at->toDateTimeString());
        $this->assertFalse($user->fresh()->isOnTrial());
        app(MembershipService::class)->approve($payment->fresh(), $admin);
        $this->assertSame($expected, $user->fresh()->membershipAccessExpiresAt()->toDateTimeString());
    }

    public function test_expired_trial_can_buy_six_months_starting_at_approval(): void
    {
        Storage::fake('private');
        $user = $this->eligible();
        app(FreeTrialService::class)->grant($user);
        $this->travel(31)->days();
        $payment = app(MembershipService::class)->submit($user, PaymentMethod::factory()->create(), 'AFTER-TRIAL', UploadedFile::fake()->image('proof.jpg'));
        app(MembershipService::class)->approve($payment, User::factory()->admin()->create());
        $this->assertSame(now()->addMonthsNoOverflow(6)->toDateTimeString(), $user->fresh()->membership_expires_at->toDateTimeString());
        $this->assertTrue($user->fresh()->hasActiveMembership());
    }

    public function test_expiry_notifications_are_deduplicated_per_stage_and_effective_period(): void
    {
        $user = User::factory()->create(['membership_expires_at' => now()->addDays(7)]);
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('membership_expiry_notices', 1);
        $this->assertSame('seven_days', $user->notifications()->sole()->data['stage']);
        $this->assertSame(route('membership.show'), $user->notifications()->sole()->route);
        $this->travel(6)->days();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('membership_expiry_notices', 2);
        $this->travel(1)->days();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('membership_expiry_notices', 3);
        $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'type' => 'MEMBERSHIP_EXPIRED']);
        $user->forceFill(['membership_expires_at' => now()->addDays(7)])->save();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('membership_expiry_notices', 4);
        $this->assertSame(4, $user->notifications()->count());
    }

    public function test_trial_expiry_notifies_but_future_paid_access_and_suspended_accounts_do_not(): void
    {
        $trial = $this->eligible();
        app(FreeTrialService::class)->grant($trial);
        $covered = $this->eligible(['membership_expires_at' => now()->addMonths(6)]);
        app(FreeTrialService::class)->grant($covered);
        User::factory()->create(['is_active' => false, 'membership_expires_at' => now()->subDay()]);
        User::factory()->admin()->create(['membership_expires_at' => now()->subDay()]);
        $this->travel(30)->days();
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['user_id' => $trial->id, 'type' => 'MEMBERSHIP_EXPIRED']);
        $this->assertSame(0, $covered->notifications()->count());
    }

    public function test_pruning_read_notifications_does_not_reissue_same_expiry_notice(): void
    {
        $user = User::factory()->create(['membership_expires_at' => now()->subDays(20)]);
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        Notification::query()->update(['read_at' => now()->subDays(15)]);
        app(NotificationService::class)->pruneReadOlderThan(10);
        $this->assertDatabaseCount('notifications', 0);
        $this->artisan('memberships:notify-expiring')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('membership_expiry_notices', 1);
    }
}
