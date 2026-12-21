@extends('layouts.app')
@section('title', 'Member Dashboard')
@section('content')
<div class="mx-auto max-w-6xl space-y-8 px-4 py-10 sm:px-6 lg:px-8">
    <div><h1 class="text-3xl font-bold text-slate-900">Member dashboard</h1><p class="mt-2 text-slate-600">Membership, preorders, and shipment updates.</p></div>
    <x-free-trial-banner />
    <x-announcements :announcements="$announcements" />
    <section class="rounded-2xl border border-blue-100 bg-white p-6">
        <h2 class="text-lg font-semibold">{{ $member->isOnTrial() ? '30-day free trial' : 'Membership' }}</h2>
        @if($canShop)
            <p class="mt-2 text-blue-900">Access active until {{ $member->membershipAccessExpiresAt()->format('d M Y H:i') }}.</p>
            <a href="{{ route('products.index') }}" class="mt-3 inline-block rounded-xl bg-blue-600 px-4 py-2 font-semibold text-white">Shop products</a>
        @else
            <p class="mt-2 text-slate-600">Activate or renew membership to access private photos, prices, preorders, and order history.</p>
        @endif
        @unless($member->hasVerifiedEmail())<p class="mt-3"><a href="{{ route('verification.notice') }}" class="font-semibold text-blue-700 underline">Verify your email</a> to activate an eligible new account's free trial.</p>@endunless
        <a href="{{ route('membership.show') }}" class="mt-3 inline-block font-semibold text-blue-700 underline">Manage membership - 5,000 MMK for six months</a>
    </section>
    @if($canShop)
        <section class="space-y-4">
            <h2 class="text-2xl font-semibold">Your preorders</h2>
            @forelse($preorders as $order)
                <article class="rounded-2xl border border-slate-200 bg-white p-5">
                    <a href="{{ route('orders.show', $order) }}" class="font-bold text-blue-700">Order #{{ $order->id }}</a>
                    <p class="my-2 text-sm">{{ ucwords(str_replace('_', ' ', $order->status)) }}</p>
                    <x-order-fulfillment :order="$order" />
                </article>
            @empty<p class="text-slate-500">No preorders yet.</p>@endforelse
        </section>
        <section class="space-y-4">
            <h2 class="text-2xl font-semibold">Orders &amp; shipments</h2>
            @forelse($orders as $order)
                <article class="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3"><a href="{{ route('orders.show', $order) }}" class="font-bold text-blue-700">Order #{{ $order->id }}</a><span>{{ $order->currency }} {{ number_format($order->total, 2) }}</span></div>
                    <p class="text-sm">{{ ucwords(str_replace('_', ' ', $order->status)) }}</p>
                    <x-order-fulfillment :order="$order" />
                </article>
            @empty<p class="text-slate-500">No orders yet.</p>@endforelse
            {{ $orders->links() }}
        </section>
    @endif
</div>
@endsection
