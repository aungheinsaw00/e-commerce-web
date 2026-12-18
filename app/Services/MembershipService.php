<?php

namespace App\Services;

use App\Models\MembershipPayment;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class MembershipService
{
    public const FEE_MMK = 5000;

    public const DURATION_MONTHS = 6;

    public function submit(User $user, PaymentMethod $method, string $reference, UploadedFile $proof): MembershipPayment
    {
        $path = null;
        try {
            return DB::transaction(function () use ($user, $method, $reference, $proof, &$path) {
                $member = User::lockForUpdate()->findOrFail($user->id);
                abort_unless($member->is_active && ! $member->isAdmin(), 403, 'This account cannot submit membership payments.');
                $method = PaymentMethod::active()->findOrFail($method->id);

                if ($member->membershipPayments()->where('status', MembershipPayment::STATUS_PENDING)->exists()) {
                    throw ValidationException::withMessages(['payment_proof' => 'Your previous membership payment is still awaiting verification.']);
                }

                $hash = hash_file('sha256', $proof->getRealPath());
                if (MembershipPayment::where('proof_hash', $hash)->exists() || Payment::where('proof_hash', $hash)->exists()) {
                    throw ValidationException::withMessages(['payment_proof' => 'This payment proof has already been used.']);
                }

                $path = $proof->store('membership-proofs', 'private');
                if (! $path) {
                    throw new \RuntimeException('Unable to save payment proof. Please try again.');
                }

                return MembershipPayment::create([
                    'user_id' => $member->id,
                    'payment_method_id' => $method->id,
                    'payment_method_name' => $method->name,
                    'transaction_reference' => $reference,
                    'amount_mmk' => self::FEE_MMK,
                    'duration_months' => self::DURATION_MONTHS,
                    'currency' => 'MMK',
                    'proof_path' => $path,
                    'proof_hash' => $hash,
                    'status' => MembershipPayment::STATUS_PENDING,
                ]);
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('private')->delete($path);
            }
            if ($exception instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['transaction_reference' => 'This transfer reference or proof has already been submitted.']);
            }
            throw $exception;
        }
    }

    public function approve(MembershipPayment $payment, User $admin, ?string $notes = null): void
    {
        abort_unless($admin->isAdmin() && $admin->is_active, 403);

        DB::transaction(function () use ($payment, $admin, $notes) {
            $member = User::lockForUpdate()->findOrFail($payment->user_id);
            $payment = MembershipPayment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->status === MembershipPayment::STATUS_APPROVED) {
                return;
            }
            if ($payment->status !== MembershipPayment::STATUS_PENDING) {
                throw ValidationException::withMessages(['payment' => 'Only pending payments can be approved.']);
            }
            abort_unless($member->is_active && ! $member->isAdmin(), 403, 'Reactivate this account before approving its membership.');

            $startsAt = $member->membership_expires_at?->isFuture()
                ? $member->membership_expires_at->copy()
                : now();
            $expiresAt = $startsAt->copy()->addMonthsNoOverflow($payment->duration_months);

            $member->forceFill(['membership_expires_at' => $expiresAt])->save();
            $payment->update([
                'status' => MembershipPayment::STATUS_APPROVED,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_notes' => $notes,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
            ]);
        });
    }

    public function reject(MembershipPayment $payment, User $admin, string $notes): void
    {
        abort_unless($admin->isAdmin() && $admin->is_active, 403);
        DB::transaction(function () use ($payment, $admin, $notes) {
            $payment = MembershipPayment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->status === MembershipPayment::STATUS_REJECTED) {
                return;
            }
            if ($payment->status !== MembershipPayment::STATUS_PENDING) {
                throw ValidationException::withMessages(['payment' => 'Only pending payments can be rejected.']);
            }
            $payment->update([
                'status' => MembershipPayment::STATUS_REJECTED,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);
        });
    }
}
