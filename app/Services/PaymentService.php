<?php

namespace App\Services;

use App\Models\MembershipPayment;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    public function initiatePayment(Order $order, ?string $provider = null): Payment
    {
        $provider ??= $order->paymentMethod?->code ?? 'transfer';

        return Payment::create([
            'order_id' => $order->id,
            'provider' => $provider,
            'status' => Payment::STATUS_PENDING,
            'amount' => $order->total,
            'currency' => $order->currency ?? 'USD',
        ]);
    }

    public function uploadProof(Payment $payment, UploadedFile $file): Payment
    {
        $hash = hash_file('sha256', $file->getRealPath());

        // Check for duplicate proof
        $duplicate = Payment::where('proof_hash', $hash)
            ->where('id', '!=', $payment->id)
            ->exists();

        if ($duplicate || MembershipPayment::where('proof_hash', $hash)->exists()) {
            throw new \RuntimeException('This payment proof has already been submitted for another payment.');
        }

        $path = $file->store('payment-proofs', 'private');

        $payment->update([
            'proof_path' => $path,
            'proof_hash' => $hash,
        ]);

        return $payment->fresh();
    }

    /**
     * Verify a payment and confirm the associated order.
     * Uses idempotency guard: only processes if order is still in pending_payment state.
     */
    public function verifyPayment(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            // Verification and cancellation serialize on the same order lock.
            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $freshPayment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($order->status !== Order::STATUS_PENDING_PAYMENT) {
                return;
            }
            $freshPayment->update(['status' => Payment::STATUS_VERIFIED, 'paid_at' => now()]);
            $this->orderService->markAsPaid($order, $freshPayment);
        });
    }

    public function rejectPayment(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $freshPayment = Payment::lockForUpdate()->findOrFail($payment->id);
            if ($order->status === Order::STATUS_CANCELLED && $freshPayment->status === Payment::STATUS_FAILED) {
                return;
            }
            if ($order->status !== Order::STATUS_PENDING_PAYMENT) {
                throw ValidationException::withMessages(['payment' => 'Only orders awaiting payment can have their payment rejected.']);
            }
            $freshPayment->update(['status' => Payment::STATUS_FAILED]);
            $this->orderService->cancelOrder($order);
        });
    }
}
