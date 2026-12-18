@extends('layouts.admin')
@section('title', 'Members & membership payments')

@section('content')
<div class="space-y-8">
    <div><h1 class="text-2xl font-bold text-slate-900">Members &amp; membership payments</h1><p class="mt-2 text-sm text-slate-600">Verify the actual transfer before approving a receipt. Each approval activates 5,000 MMK / six months. Early renewals extend the member's current expiry.</p></div>
    @if($errors->any())
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form method="GET" class="flex flex-wrap gap-3 items-end rounded-xl border border-blue-100 bg-white p-5">
        <div><label for="search" class="block text-sm font-semibold">Find a member</label><input id="search" name="search" value="{{ request('search') }}" placeholder="Name or email" class="mt-2 border border-slate-300 rounded-lg p-2"></div>
        <div><label for="status" class="block text-sm font-semibold">Payment status</label><select id="status" name="status" class="mt-2 border border-slate-300 rounded-lg p-2"><option value="">All statuses</option>@foreach(['pending', 'approved', 'rejected'] as $status)<option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>@endforeach</select></div>
        <button class="rounded-lg bg-blue-700 px-4 py-2 text-white font-semibold" type="submit">Filter</button>
    </form>
    <section class="rounded-xl border border-blue-100 bg-white p-5">
        <h2 class="text-lg font-bold">Membership payments</h2>
        <div class="mt-4 overflow-x-auto"><table class="w-full text-left text-sm">
            <thead class="border-b border-blue-100 text-slate-500"><tr><th class="py-3 pr-4">Member</th><th class="py-3 pr-4">Transfer</th><th class="py-3 pr-4">Status</th><th class="py-3 pr-4">Receipt</th><th class="py-3">Verification</th></tr></thead>
            <tbody>
                @forelse($payments as $payment)
                <tr class="border-b border-slate-100 align-top">
                    <td class="py-4 pr-4"><span class="font-semibold">{{ $payment->user->name }}</span><p class="text-xs text-slate-500">{{ $payment->user->email }}</p><p class="text-xs text-slate-500">{{ $payment->created_at->format('d M Y H:i') }}</p></td>
                    <td class="py-4 pr-4"><span class="whitespace-nowrap">{{ number_format($payment->amount_mmk) }} MMK / {{ $payment->duration_months }} months</span><p>{{ $payment->payment_method_name }}</p><p class="text-xs text-slate-500 break-all">{{ $payment->transaction_reference }}</p></td>
                    <td class="py-4 pr-4 font-semibold">{{ ucfirst($payment->status) }}</td>
                    <td class="py-4 pr-4"><a class="font-semibold text-blue-700 underline" href="{{ route('admin.membership-payments.proof', $payment) }}">Download receipt #{{ $payment->id }}</a></td>
                    <td class="py-4 min-w-64">
                        @if($payment->status === 'pending')
                        <form method="POST" action="{{ route('admin.membership-payments.approve', $payment) }}" class="space-y-2">
                            @csrf
                            <label class="block text-xs font-semibold" for="approve_notes_{{ $payment->id }}">Approval note (optional)</label>
                            <input class="w-full border border-slate-300 rounded-lg p-2" id="approve_notes_{{ $payment->id }}" name="review_notes" maxlength="2000">
                            <button class="rounded-lg bg-blue-700 px-3 py-2 text-white font-semibold" type="submit">Verify transfer &amp; activate</button>
                        </form>
                        <form method="POST" action="{{ route('admin.membership-payments.reject', $payment) }}" class="mt-4 space-y-2">
                            @csrf
                            <label class="block text-xs font-semibold" for="reject_notes_{{ $payment->id }}">Rejection reason</label>
                            <input required class="w-full border border-slate-300 rounded-lg p-2" id="reject_notes_{{ $payment->id }}" name="review_notes" maxlength="2000">
                            <button class="rounded-lg border border-red-300 px-3 py-2 text-red-700 font-semibold" type="submit">Reject payment</button>
                        </form>
                        @else
                            <p>{{ $payment->review_notes }}</p><p class="mt-1 text-xs text-slate-500">Reviewed by {{ $payment->reviewer?->name ?? 'Administrator' }} on {{ $payment->reviewed_at?->format('d M Y H:i') }}.</p>
                            @if($payment->expires_at)<p class="mt-1 text-xs text-slate-500">Membership term: {{ $payment->starts_at->format('d M Y') }} &ndash; {{ $payment->expires_at->format('d M Y') }}.</p>@endif
                        @endif
                    </td>
                </tr>
                @empty<tr><td colspan="5" class="py-5 text-slate-500">No membership payments match this filter.</td></tr>@endforelse
            </tbody>
        </table></div>
        <div class="mt-5">{{ $payments->links() }}</div>
    </section>
    <section class="rounded-xl border border-blue-100 bg-white p-5">
        <h2 class="text-lg font-bold">Member accounts</h2>
        <div class="mt-4 overflow-x-auto"><table class="w-full text-left text-sm">
            <thead class="border-b border-blue-100 text-slate-500"><tr><th class="py-3 pr-4">Member</th><th class="py-3 pr-4">Membership</th><th class="py-3 pr-4">Expiry</th><th class="py-3">Account access</th></tr></thead>
            <tbody>
                @forelse($members as $member)
                <tr class="border-b border-slate-100">
                    <td class="py-4 pr-4"><a href="{{ route('admin.users.show', $member->id) }}" class="font-semibold text-blue-700 underline">{{ $member->name }}</a><p class="text-xs text-slate-500">{{ $member->email }}</p></td>
                    <td class="py-4 pr-4">{{ ! $member->is_active ? 'Suspended' : ($member->hasActiveMembership() ? 'Active' : ($member->membership_expires_at ? 'Expired' : 'Not activated')) }}</td>
                    <td class="py-4 pr-4">{{ $member->membership_expires_at?->format('d M Y, H:i') ?? 'None' }}</td>
                    <td class="py-4"><form method="POST" action="{{ route('admin.memberships.update', $member) }}">@csrf @method('PATCH')<input type="hidden" name="is_active" value="{{ $member->is_active ? '0' : '1' }}"><button type="submit" class="rounded-lg border border-blue-200 px-3 py-2 font-semibold text-blue-700">{{ $member->is_active ? 'Suspend account' : 'Reactivate account' }}</button></form></td>
                </tr>
                @empty<tr><td colspan="4" class="py-5 text-slate-500">No member accounts found.</td></tr>@endforelse
            </tbody>
        </table></div>
        <div class="mt-5">{{ $members->links() }}</div>
    </section>
</div>
@endsection
