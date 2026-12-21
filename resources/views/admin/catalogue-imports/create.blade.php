@extends('layouts.admin')
@section('title', 'Import Facebook catalogue')
@section('content')
<div class="mx-auto max-w-6xl space-y-6">
    <div class="rounded-2xl border border-blue-100 bg-white p-6 shadow-sm">
        <h1 class="text-2xl font-bold text-slate-800">Import Facebook catalogue</h1>
        <p class="mt-2 text-sm text-slate-600">Upload the supplied catalogue ZIP to validate products and local photos. Preview makes no product changes. Apply saves inactive drafts and private photo candidates for review.</p>
        <p class="mt-2 text-sm text-slate-600">Existing products, prices, inventory and selected photos are preserved. Published or archived products are skipped. Confirm photo matches, verified identity, THB prices and stock before publishing.</p>
        <a class="mt-3 inline-block font-semibold text-blue-700" href="{{ route('admin.products.index', ['import_source' => 'facebook_333', 'status' => 'draft']) }}">Review Facebook drafts &rarr;</a>
    </div>
    @if($errors->any())
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    <form action="{{ route('admin.catalogue-imports.store') }}" method="POST" enctype="multipart/form-data" class="space-y-4 rounded-2xl border border-slate-200 bg-white p-6">
        @csrf
        <input type="hidden" name="action" value="preview">
        <label for="archive" class="block text-sm font-semibold text-slate-700">Catalogue ZIP (maximum 50 MB)</label>
        <input id="archive" name="archive" type="file" accept=".zip,application/zip" required class="block w-full rounded-lg border border-slate-200 p-3 text-sm">
        <button class="rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800">Validate and preview</button>
    </form>
    @isset($result)
        <section class="space-y-4 rounded-2xl border border-blue-100 bg-white p-6">
            <h2 class="text-lg font-bold text-slate-800">{{ !empty($applied) ? 'Import applied: drafts require review' : 'Preview: no products changed' }}</h2>
            <p class="text-sm text-slate-700">New drafts: {{ $result['created'] }} | Existing drafts enriched: {{ $result['updated'] }} | Skipped: {{ $result['skipped'] }} | Source photos: {{ $result['source_photos'] }} | Unique photos: {{ $result['unique_photos'] }} | New private files saved: {{ $result['stored_photos'] }}</p>
            <div class="overflow-x-auto"><table class="w-full text-left text-sm">
                <thead><tr class="border-b text-slate-500"><th class="p-2">SKU</th><th class="p-2">Product</th><th class="p-2">Action</th><th class="p-2">Review / reason</th></tr></thead>
                <tbody>@foreach($result['items'] as $item)<tr class="border-b border-slate-100"><td class="p-2">{{ $item['sku'] }}</td><td class="p-2">{{ $item['name'] }}</td><td class="p-2">{{ $item['action'] }}</td><td class="p-2">{{ $item['reason'] ?? (($item['candidate_photos'] ?? 0).' candidate photos; manual match required') }}</td></tr>@endforeach</tbody>
            </table></div>
            @isset($token)
                <form action="{{ route('admin.catalogue-imports.store') }}" method="POST">
                    @csrf<input type="hidden" name="action" value="apply"><input type="hidden" name="ticket" value="{{ $token }}">
                    <button class="rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800">Apply import as inactive drafts</button>
                    <p class="mt-2 text-xs text-slate-500">Preview expires in one hour. All photos remain private and unconfirmed.</p>
                </form>
            @endisset
        </section>
    @endisset
</div>
@endsection
