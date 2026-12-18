@extends('layouts.admin')
@section('title', 'Analytics')
@section('content')
<div class="space-y-6">
    <h1 class="text-2xl font-bold text-slate-800">Sales Analytics</h1>
    <p class="text-sm text-slate-500">Revenue reports include confirmed MMK orders. Historical orders retain their original currencies in order history.</p>
    <div class="grid gap-4 sm:grid-cols-3">
        <x-admin.stat-card title="This month (MMK)" :value="number_format($stats['monthly_earnings'], 2)" />
        <x-admin.stat-card title="Orders (all currencies)" :value="$stats['total_orders']" />
        <x-admin.stat-card title="Pending orders" :value="$stats['pending_orders']" />
    </div>
    <form method="GET" action="{{ route('admin.analytics.index') }}" class="flex items-end gap-3">
        <label class="text-sm font-medium text-slate-700">Year<input type="number" name="year" min="2000" max="2100" value="{{ $year }}" class="ml-2 w-28 rounded-lg border border-slate-200 px-3 py-2"></label>
        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white">View</button>
    </form>
    <div class="grid gap-6 lg:grid-cols-2">
        <x-admin.card title="Monthly Revenue (MMK)">
            <table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-2">Month</th><th class="py-2 text-right">MMK</th></tr></thead><tbody>
                @foreach($monthlyEarnings as $month => $earnings)
                    <tr class="border-t border-slate-100"><td class="py-2">{{ date('F', mktime(0, 0, 0, $month, 1)) }}</td><td class="py-2 text-right">{{ number_format($earnings, 2) }}</td></tr>
                @endforeach
            </tbody></table>
        </x-admin.card>
        <x-admin.card title="Member Spending (MMK)">
            <table class="w-full text-sm"><thead><tr class="text-left text-slate-500"><th class="py-2">Member</th><th class="py-2 text-right">MMK</th></tr></thead><tbody>
                @forelse($userSpending as $member)
                    <tr class="border-t border-slate-100"><td class="py-2"><a href="{{ route('admin.users.show', $member->user_id) }}" class="text-blue-700 hover:underline">{{ $member->name }}</a></td><td class="py-2 text-right">{{ number_format($member->total_spent, 2) }}</td></tr>
                @empty
                    <tr><td colspan="2" class="py-6 text-center text-slate-500">No confirmed MMK orders yet.</td></tr>
                @endforelse
            </tbody></table>
        </x-admin.card>
    </div>
</div>
@endsection
