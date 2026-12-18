@extends('layouts.admin')
@section('title', 'Inventory')
@section('content')
<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-800">Inventory</h1>
        <p class="mt-1 text-sm text-slate-500">Adjust physical stock with an audit note. Reserved stock stays allocated to existing orders.</p>
    </div>
    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $errors->first() }}</div>
    @endif
    <div class="overflow-x-auto rounded-2xl border border-slate-100 bg-white">
        <table class="w-full text-left text-sm">
            <thead class="bg-blue-50 text-blue-900"><tr>
                <th class="p-4">Product / SKU</th><th class="p-4">On hand</th><th class="p-4">Reserved</th><th class="p-4">Available</th><th class="p-4">Adjustment</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($inventories as $inventory)
                    <tr>
                        <td class="p-4"><p class="font-semibold">{{ $inventory->variant?->product?->name ?? 'Archived product' }}</p><p class="text-xs text-slate-500">{{ $inventory->variant?->sku }}</p></td>
                        <td class="p-4">{{ $inventory->stock_quantity }}</td>
                        <td class="p-4">{{ $inventory->reserved_quantity }}</td>
                        <td class="p-4 {{ $inventory->isLowStock() ? 'font-semibold text-amber-700' : '' }}">{{ $inventory->available_quantity }}</td>
                        <td class="p-4">
                            <form method="POST" action="{{ route('admin.inventory.update', $inventory) }}" class="flex min-w-72 flex-wrap gap-2">
                                @csrf @method('PATCH')
                                <label class="sr-only" for="adjustment-{{ $inventory->id }}">Stock change for {{ $inventory->variant?->sku }}</label>
                                <input id="adjustment-{{ $inventory->id }}" type="number" name="adjustment" step="1" placeholder="+10 or -2" required class="w-24 rounded-lg border border-slate-200 px-3 py-2">
                                <label class="sr-only" for="note-{{ $inventory->id }}">Adjustment reason</label>
                                <input id="note-{{ $inventory->id }}" type="text" name="note" maxlength="500" placeholder="Reason" required class="min-w-36 flex-1 rounded-lg border border-slate-200 px-3 py-2">
                                <button class="rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white hover:bg-blue-700" type="submit">Apply</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-8 text-center text-slate-500">No inventory records found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $inventories->links() }}
</div>
@endsection
