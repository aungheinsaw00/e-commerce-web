@extends('layouts.admin')
@section('title', 'Exchange rate')
@section('content')
<div class="max-w-2xl space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">THB to MMK exchange rate</h1>
        <p class="mt-2 text-slate-600">Product base prices and variant overrides are stored in THB. Active members pay the converted MMK amount.</p>
    </div>
    <form method="POST" action="{{ route('admin.exchange-rates.update') }}" class="rounded-2xl border border-sky-100 bg-white p-6 shadow-sm space-y-4">
        @csrf
        @method('PATCH')
        <label for="rate" class="block font-semibold text-slate-800">1 THB equals (MMK)</label>
        <input id="rate" name="rate" type="number" step="0.0001" min="0.0001" max="1000000" required value="{{ old('rate', $exchangeRate->rate) }}" class="w-full rounded-lg border border-slate-300 px-4 py-3 focus:border-sky-500 focus:ring-sky-500">
        @error('rate')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        <p class="text-sm text-slate-600">The new rate applies globally to catalog prices and carts. Orders retain the rate and prices recorded at checkout.</p>
        <p class="text-xs text-slate-500">Last updated: {{ $exchangeRate->updated_at->format('d M Y H:i') }}</p>
        <button type="submit" class="rounded-lg bg-sky-600 px-5 py-3 font-semibold text-white hover:bg-sky-700">Update exchange rate</button>
    </form>
</div>
@endsection
