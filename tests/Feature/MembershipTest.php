<?php

namespace Tests\Feature;

use App\Models\MembershipPayment;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\MembershipService;
use App\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MembershipTest extends TestCase
{
    use RefreshDatabase;

    private int $receiptSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        Storage::fake('public');
        $this->travelTo(Carbon::parse('2026-08-31 10:00:00'));
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->image('receipt.png', 20 + ++$this->receiptSequence, 20);
    }

    private function pendingPayment(User $member): MembershipPayment
    {
        $method = PaymentMethod::factory()->create();

        return app(MembershipService::class)->submit($member, $method, 'TRANSFER-'.$method->id, $this->receipt());
    }

    public function test_guests_must_sign_in_to_view_or_submit_membership_payments(): void
    {
        $this->get(route('membership.show'))->assertRedirect(route('login'));
        $this->post(route('membership.payments.store'))->assertRedirect(route('login'));
    }

    public function test_new_accounts_are_unactivated_and_cannot_inject_membership_fields(): void
    {
        $this->post('/register', [
            'name' => 'New Member', 'email' => 'member@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'phone_num' => '09123456789', 'address' => 'Yangon',
            'membership_expires_at' => now()->addYears(10)->toDateTimeString(), 'role' => 'admin',
        ])->assertRedirect();

        $user = User::where('email', 'member@example.com')->firstOrFail();
        $this->assertNull($user->membership_expires_at);
        $this->assertFalse($user->hasActiveMembership());
        $this->assertFalse($user->isAdmin());
    }

    public function test_expired_members_can_access_renewal_but_not_cart_or_order_history(): void
    {
        $member = User::factory()->create(['membership_expires_at' => now()->subSecond()]);
        $this->actingAs($member)->get(route('membership.show'))->assertOk()->assertSee('membership expired');
        $this->get('/cart')->assertRedirect(route('membership.show'));
        $this->get('/orders')->assertRedirect(route('membership.show'));
        $this->getJson('/cart')->assertForbidden();
    }

    public function test_membership_expires_at_the_exact_expiry_without_a_scheduler(): void
    {
        $member = User::factory()->create(['membership_expires_at' => now()->addMinute()]);
        $this->assertTrue($member->hasActiveMembership());
        $this->actingAs($member)->get('/cart')->assertOk();
        $this->travel(1)->minutes();
        $this->assertFalse($member->fresh()->hasActiveMembership());
        $this->get('/cart')->assertRedirect(route('membership.show'));
    }

    public function test_payment_submission_uses_fixed_fee_and_private_receipt_without_activation(): void
    {
        $member = User::factory()->create();
        $method = PaymentMethod::factory()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'TX123',
            'payment_proof' => $this->receipt(), 'amount_mmk' => 1, 'status' => 'approved',
            'duration_months' => 120, 'membership_expires_at' => now()->addYears(10),
        ])->assertRedirect(route('membership.show'));

        $payment = MembershipPayment::sole();
        $this->assertSame(5000, $payment->amount_mmk);
        $this->assertSame(6, $payment->duration_months);
        $this->assertSame('MMK', $payment->currency);
        $this->assertSame('pending', $payment->status);
        $this->assertNull($member->fresh()->membership_expires_at);
        Storage::disk('private')->assertExists($payment->proof_path);
        Storage::disk('public')->assertMissing($payment->proof_path);
        $this->assertArrayNotHasKey('proof_path', $payment->toArray());
    }

    public function test_members_cannot_submit_another_payment_until_pending_receipt_is_reviewed(): void
    {
        $member = User::factory()->create();
        $this->pendingPayment($member);
        $method = PaymentMethod::factory()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'SECOND', 'payment_proof' => $this->receipt(),
        ])->assertSessionHasErrors('payment_proof');
        $this->assertDatabaseCount('membership_payments', 1);
        $this->assertCount(1, Storage::disk('private')->allFiles('membership-proofs'));
    }

    public function test_proof_cannot_be_reused_by_another_member(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $payment = $this->pendingPayment($first);
        $method = PaymentMethod::factory()->create();
        $proof = UploadedFile::fake()->createWithContent('receipt.png', Storage::disk('private')->get($payment->proof_path));
        $this->actingAs($second)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'OTHER', 'payment_proof' => $proof,
        ])->assertSessionHasErrors('payment_proof');
        $this->assertDatabaseCount('membership_payments', 1);
    }

    public function test_transfer_reference_cannot_be_reused_and_failed_submission_cleans_up_receipt(): void
    {
        $payment = $this->pendingPayment(User::factory()->create());
        $member = User::factory()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $payment->payment_method_id,
            'transaction_reference' => $payment->transaction_reference,
            'payment_proof' => $this->receipt(),
        ])->assertSessionHasErrors('transaction_reference');
        $this->assertDatabaseCount('membership_payments', 1);
        $this->assertCount(1, Storage::disk('private')->allFiles('membership-proofs'));
    }

    public function test_inactive_methods_and_executable_receipts_are_rejected(): void
    {
        $member = User::factory()->create();
        $method = PaymentMethod::factory()->inactive()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'BAD', 'payment_proof' => $this->receipt(),
        ])->assertSessionHasErrors('payment_method_id');
        $method->update(['is_active' => true]);
        $this->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'BAD',
            'payment_proof' => UploadedFile::fake()->createWithContent('receipt.php', '<?php echo 1;'),
        ])->assertSessionHasErrors('payment_proof');
        $this->assertDatabaseCount('membership_payments', 0);
    }

    public function test_only_admin_can_view_receipts_or_review_payments(): void
    {
        $member = User::factory()->create();
        $payment = $this->pendingPayment($member);
        $this->actingAs($member)->get(route('admin.memberships.index'))->assertForbidden();
        $this->get(route('admin.membership-payments.proof', $payment))->assertForbidden();
        $this->post(route('admin.membership-payments.approve', $payment))->assertForbidden();
        $this->post(route('admin.membership-payments.reject', $payment), ['review_notes' => 'No'])->assertForbidden();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_admin_approval_activates_six_calendar_months_and_is_idempotent(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $payment = $this->pendingPayment($member);
        $this->actingAs($admin)->get(route('admin.memberships.index'))->assertOk()->assertSee($member->email);
        $this->get(route('admin.membership-payments.proof', $payment))->assertDownload();
        $this->post(route('admin.membership-payments.approve', $payment), ['review_notes' => 'Bank transfer checked'])->assertRedirect();
        $this->assertSame('2027-02-28 10:00:00', $member->fresh()->membership_expires_at->toDateTimeString());
        $this->assertSame('approved', $payment->fresh()->status);
        $this->assertSame($admin->id, $payment->fresh()->reviewed_by);
        $firstExpiry = $member->fresh()->membership_expires_at->toDateTimeString();
        $this->travel(2)->days();
        $this->post(route('admin.membership-payments.approve', $payment))->assertRedirect();
        $this->assertSame($firstExpiry, $member->fresh()->membership_expires_at->toDateTimeString());
    }

    public function test_early_renewal_extends_existing_expiry_and_expired_renewal_starts_now(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create(['membership_expires_at' => '2026-12-31 10:00:00']);
        $payment = $this->pendingPayment($member);
        app(MembershipService::class)->approve($payment, $admin);
        $this->assertSame('2027-06-30 10:00:00', $member->fresh()->membership_expires_at->toDateTimeString());

        $expired = User::factory()->create(['membership_expires_at' => now()->subYear()]);
        app(MembershipService::class)->approve($this->pendingPayment($expired), $admin);
        $this->assertSame('2027-02-28 10:00:00', $expired->fresh()->membership_expires_at->toDateTimeString());
    }

    public function test_rejection_requires_reason_and_never_activates_or_later_approves_payment(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $payment = $this->pendingPayment($member);
        $this->actingAs($admin)->post(route('admin.membership-payments.reject', $payment))->assertSessionHasErrors('review_notes');
        $this->post(route('admin.membership-payments.reject', $payment), ['review_notes' => 'Transfer not received'])->assertRedirect();
        $this->assertSame('rejected', $payment->fresh()->status);
        $this->assertNull($member->fresh()->membership_expires_at);
        $this->post(route('admin.membership-payments.approve', $payment))->assertSessionHasErrors('payment');
        $this->actingAs($member)->get(route('membership.show'))->assertSee('Transfer not received')->assertSee('Submit 5,000 MMK');
    }

    public function test_admin_can_suspend_and_reactivate_member_without_altering_expiry(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->activeMember()->create();
        $expiry = $member->membership_expires_at->toDateTimeString();
        $this->actingAs($admin)->patch(route('admin.memberships.update', $member), ['is_active' => false])->assertRedirect();
        $this->assertFalse($member->fresh()->hasActiveMembership());
        $this->actingAs($member->fresh())->get('/cart')->assertRedirect(route('membership.show'));
        $this->get(route('membership.show'))->assertOk()->assertSee('account is suspended');
        $this->actingAs($admin)->patch(route('admin.memberships.update', $member), ['is_active' => true])->assertRedirect();
        $this->assertTrue($member->fresh()->hasActiveMembership());
        $this->assertSame($expiry, $member->fresh()->membership_expires_at->toDateTimeString());
        $this->patch(route('admin.memberships.update', $admin), ['is_active' => false])->assertForbidden();
    }

    public function test_disabled_accounts_cannot_submit_or_receive_membership_approval(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $payment = $this->pendingPayment($member);
        $member->update(['is_active' => false]);
        $this->actingAs($admin)->post(route('admin.membership-payments.approve', $payment))->assertForbidden();
        $method = PaymentMethod::factory()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'SUSPENDED', 'payment_proof' => $this->receipt(),
        ])->assertForbidden();
        $this->assertNull($member->fresh()->membership_expires_at);
    }

    public function test_catalog_permissions_require_active_account_and_current_membership_except_for_admin(): void
    {
        $member = User::factory()->activeMember()->create();
        $this->assertTrue($member->canViewCatalogDetails());
        $member->is_active = false;
        $this->assertFalse($member->canViewCatalogDetails());
        $admin = User::factory()->admin()->create();
        $this->assertTrue($admin->canViewCatalogDetails());
        $this->assertFalse($admin->hasActiveMembership());
        $admin->is_active = false;
        $this->assertFalse($admin->canViewCatalogDetails());
        $this->assertFalse(User::factory()->create()->canViewCatalogDetails());
    }

    public function test_order_receipt_cannot_be_reused_for_membership(): void
    {
        $proof = $this->receipt();
        Payment::factory()->create(['proof_hash' => hash_file('sha256', $proof->getRealPath())]);
        $member = User::factory()->create();
        $method = PaymentMethod::factory()->create();
        $this->actingAs($member)->post(route('membership.payments.store'), [
            'payment_method_id' => $method->id, 'transaction_reference' => 'ORDER-REUSE', 'payment_proof' => $proof,
        ])->assertSessionHasErrors('payment_proof');
        $this->assertDatabaseCount('membership_payments', 0);
    }

    public function test_membership_receipt_cannot_be_reused_for_order_payment(): void
    {
        $membershipPayment = $this->pendingPayment(User::factory()->create());
        $orderPayment = Payment::factory()->create();
        $proof = UploadedFile::fake()->createWithContent('receipt.png', Storage::disk('private')->get($membershipPayment->proof_path));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already been submitted for another payment');
        app(PaymentService::class)->uploadProof($orderPayment, $proof);
    }
}
