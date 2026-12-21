@php $availabilityProduct = $product ?? null; @endphp
<x-admin.card title="Availability and delivery estimate">
    <div class="space-y-4">
        <div>
            <label for="availability_status" class="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Availability</label>
            <select id="availability_status" name="availability_status" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm">
                <option value="" @selected(old('availability_status', $availabilityProduct?->availability_status) === null || old('availability_status', $availabilityProduct?->availability_status) === '')>Automatic from inventory</option>
                @foreach(\App\Models\Product::AVAILABILITY_STATUSES as $status => $label)
                    <option value="{{ $status }}" @selected(old('availability_status', $availabilityProduct?->availability_status) === $status)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="mt-2 text-xs leading-relaxed text-slate-500">Preorder and Special Order accept advance orders from active members. Coming Soon and Out of Stock cannot be ordered. In Stock still requires available inventory.</p>
            @error('availability_status')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="delivery_min_days" class="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Minimum delivery days</label>
                <input type="number" id="delivery_min_days" name="delivery_min_days" min="1" max="3650" value="{{ old('delivery_min_days', $availabilityProduct?->delivery_min_days) }}" class="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm">
                @error('delivery_min_days')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="delivery_max_days" class="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Maximum delivery days</label>
                <input type="number" id="delivery_max_days" name="delivery_max_days" min="1" max="3650" value="{{ old('delivery_max_days', $availabilityProduct?->delivery_max_days) }}" class="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm">
                @error('delivery_max_days')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>
        </div>
        <div>
            <label for="expected_arrival_date" class="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Expected arrival date</label>
            <input type="date" id="expected_arrival_date" name="expected_arrival_date" value="{{ old('expected_arrival_date', $availabilityProduct?->expected_arrival_date?->format('Y-m-d')) }}" class="w-full rounded-xl border border-slate-200 px-4 py-3 text-sm">
            <p class="mt-2 text-xs leading-relaxed text-slate-500">Set a delivery-day range or an expected arrival date. A date takes display priority when both are supplied. These are estimates, not guaranteed delivery dates.</p>
            @error('expected_arrival_date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
    </div>
</x-admin.card>
