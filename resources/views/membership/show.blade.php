@extends('layouts.app')
@section('title', 'Membership')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 py-10 space-y-8">
    @php $accessExpiry = $member->membershipAccessExpiresAt(); @endphp
    <div class="rounded-2xl border border-blue-100 bg-white p-6 sm:p-8 shadow-sm">
        <p class="text-sm font-semibold text-blue-700">333 Car Spare Parts &amp; Accessories</p>
        <h1 class="mt-2 text-3xl font-bold text-slate-900">Your membership</h1>
        <p class="mt-3 text-slate-600">New customers receive a one-time 30-day free membership after email verification. Paid membership is 5,000 MMK for six months. Both include product photos, current MMK prices, shopping cart, preorders and order history.</p>
        <div class="mt-5 rounded-xl bg-blue-50 p-4 text-blue-900">
            @if(! $member->is_active)
                <p class="font-semibold">Your account is suspended.</p>
                <p class="mt-1 text-sm">Please contact the shop for assistance.</p>
            @elseif($member->hasActiveMembership())
                <p class="font-semibold">{{ $member->isOnTrial() ? 'Free trial active' : 'Active' }} until {{ $accessExpiry->format('d M Y, H:i') }} ({{ config('app.timezone') }}).</p>
                <p class="mt-1 text-sm">Renewing adds six months to your current access expiry date after admin approval. Your remaining trial days are preserved if you renew early.</p>
                <a class="inline-block mt-3 font-semibold underline" href="{{ route('products.index') }}">Browse member products</a>
            @elseif($member->trial_eligible && !$member->hasVerifiedEmail())
                <p class="font-semibold">Verify your email to start your 30-day free membership.</p>
                <p class="mt-1 text-sm">Your free access starts when you verify, not when you register. No payment proof is required for the trial.</p>
                <a class="inline-block mt-3 font-semibold underline" href="{{ route('verification.notice') }}">Verify email</a>
            @elseif($member->trial_started_at && !$member->hasVerifiedEmail())
                <p class="font-semibold">Verify your updated email to use the remaining trial period.</p>
                <p class="mt-1 text-sm">Changing your email does not restart or extend your trial.</p>
                <a class="inline-block mt-3 font-semibold underline" href="{{ route('verification.notice') }}">Verify email</a>
            @elseif($accessExpiry)
                <p class="font-semibold">Your {{ $member->trial_started_at && !$member->membership_expires_at ? 'trial ' : '' }}membership expired on {{ $accessExpiry->format('d M Y, H:i') }}.</p>
                <p class="mt-1 text-sm">Renew below for 5,000 MMK for six months to restore access. Your existing cart and orders are preserved.</p>
            @else
                <p class="font-semibold">Membership has not been activated.</p>
                <p class="mt-1 text-sm">Transfer the membership fee and submit your receipt below. An administrator must verify the payment before access begins.</p>
            @endif
        </div>
    </div>

    @if($errors->any())
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-red-800">
            <p class="font-semibold">Please check your submission.</p>
            <ul class="mt-2 list-disc pl-5 text-sm">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if($member->is_active)
    <section class="rounded-2xl border border-blue-100 bg-white p-6 sm:p-8 shadow-sm">
        <h2 class="text-xl font-bold">Activate or renew</h2>
        @if($hasPendingPayment)
            <p class="mt-4 rounded-xl bg-blue-50 p-4 text-blue-900">Your receipt is awaiting manual verification. Please wait for the administrator to review it before submitting another payment.</p>
        @elseif($paymentMethods->isEmpty())
            <p class="mt-4 text-slate-600">Payment instructions are being prepared. Please contact the shop before sending your membership fee.</p>
        @else
            <p class="mt-3 text-slate-600">Pay exactly <strong>5,000 MMK</strong> using one of these transfer methods. Each approved payment provides six calendar months from approval, or from your current expiry if you renew early.</p>
            <div class="grid sm:grid-cols-2 gap-4 mt-5">
                @foreach($paymentMethods as $method)
                <div class="rounded-xl border border-blue-100 p-4">
                    <h3 class="font-semibold text-blue-800">{{ $method->name }}</h3>
                    <p class="mt-2 whitespace-pre-line text-sm text-slate-600">{{ $method->instructions }}</p>
                    @if($method->qrImageUrl())<img class="mt-3 w-40 h-40 object-contain" src="{{ $method->qrImageUrl() }}" alt="{{ $method->name }} payment QR code">@endif
                </div>
                @endforeach
            </div>
            <form method="POST" action="{{ route('membership.payments.store') }}" enctype="multipart/form-data" class="mt-6 space-y-5 max-w-xl">
                @csrf
                <div>
                    <label for="payment_method_id" class="block text-sm font-semibold">Transfer method</label>
                    <select required name="payment_method_id" id="payment_method_id" class="mt-2 w-full rounded-lg border border-slate-300 p-3">
                        <option value="">Choose your payment method</option>
                        @foreach($paymentMethods as $method)<option value="{{ $method->id }}" @selected(old('payment_method_id') == $method->id)>{{ $method->name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="transaction_reference" class="block text-sm font-semibold">Bank or wallet transaction reference</label>
                    <input required type="text" name="transaction_reference" id="transaction_reference" maxlength="120" value="{{ old('transaction_reference') }}" class="mt-2 w-full rounded-lg border border-slate-300 p-3">
                </div>
                <div>
                    <label for="payment_proof" class="block text-sm font-semibold">Payment receipt</label>
                    <input required type="file" name="payment_proof" id="payment_proof" accept="image/jpeg,image/png,image/webp" aria-describedby="proof_help" class="mt-2 block w-full text-sm">
                    <p id="proof_help" class="mt-2 text-sm text-slate-500">JPG, PNG or WebP, up to 5 MB. Receipts are stored privately for admin review.</p>
                </div>
                <button class="rounded-lg bg-blue-700 hover:bg-blue-800 px-5 py-3 font-semibold text-white" type="submit">Submit 5,000 MMK payment for verification</button>
            </form>
        @endif
    </section>
    @endif

    <section class="rounded-2xl border border-blue-100 bg-white p-6 sm:p-8 shadow-sm">
        <h2 class="text-xl font-bold">Membership payment history</h2>
        <div class="mt-5 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-blue-100 text-slate-500"><tr><th class="py-3 pr-4">Submitted</th><th class="py-3 pr-4">Amount</th><th class="py-3 pr-4">Reference</th><th class="py-3 pr-4">Status</th><th class="py-3">Review</th></tr></thead>
                <tbody>
                    @forelse($payments as $payment)
                    <tr class="border-b border-slate-100 align-top">
                        <td class="py-4 pr-4 whitespace-nowrap">{{ $payment->created_at->format('d M Y') }}</td>
                        <td class="py-4 pr-4 whitespace-nowrap">{{ number_format($payment->amount_mmk) }} MMK</td>
                        <td class="py-4 pr-4 break-all">{{ $payment->transaction_reference }}</td>
                        <td class="py-4 pr-4 font-semibold">{{ ucfirst($payment->status) }}</td>
                        <td class="py-4">{{ $payment->review_notes ?? ($payment->status === 'pending' ? 'Awaiting admin review' : 'Transfer verified') }}@if($payment->expires_at)<p class="mt-1 text-slate-500">Term ends {{ $payment->expires_at->format('d M Y') }}.</p>@endif</td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="py-5 text-slate-500">No membership payments yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-5">{{ $payments->links() }}</div>
    </section>
</div>
@endsection
