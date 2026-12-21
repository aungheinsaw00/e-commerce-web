<section class="space-y-5 rounded-2xl border border-sky-100 bg-white p-6 shadow-sm">
    <h2 class="text-lg font-bold text-slate-900">Preorders &amp; shipment</h2>
    @if($errors->any())<div class="rounded-xl bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif
    <x-order-fulfillment :order="$order" />
    @if($order->hasPreorders() && $order->awaitingPreorderStock() && in_array($order->status, ['paid', 'processing']))
        <p class="text-sm text-slate-600">Receive incoming quantities in <a href="{{ route('admin.inventory.index') }}" class="text-blue-700 underline">Inventory</a>, then allocate stock. Allocation is atomic and does not consume another order's reserved quantity.</p>
        <form action="{{ route('admin.orders.preorders.allocate', $order) }}" method="POST">@csrf<button class="rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white">Allocate preorder stock</button></form>
    @endif
    @if(in_array($order->status, ['paid', 'processing', 'shipped']))
        <form action="{{ route('admin.orders.shipment.store', $order) }}" method="POST" class="grid gap-4 sm:grid-cols-2">
            @csrf
            <label class="text-sm font-medium">Carrier<input name="carrier" required maxlength="120" value="{{ old('carrier', $order->shipment?->carrier) }}" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2"></label>
            <label class="text-sm font-medium">Tracking number<input name="tracking_number" required maxlength="120" value="{{ old('tracking_number', $order->shipment?->tracking_number) }}" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2"></label>
            <label class="text-sm font-medium">HTTPS tracking link (optional)<input type="url" name="tracking_url" value="{{ old('tracking_url', $order->shipment?->tracking_url) }}" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2"></label>
            <label class="text-sm font-medium">Estimated delivery date (optional)<input type="date" name="estimated_delivery_date" value="{{ old('estimated_delivery_date', $order->shipment?->estimated_delivery_date?->format('Y-m-d')) }}" class="mt-1 w-full rounded-xl border border-slate-200 px-3 py-2"></label>
            <button @disabled($order->awaitingPreorderStock()) class="rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{{ $order->status === 'shipped' ? 'Update tracking' : 'Dispatch shipment' }}</button>
        </form>
    @endif
    @if($order->shipment && $order->status === 'shipped')
        <form action="{{ route('admin.orders.shipment.deliver', $order) }}" method="POST">@csrf<button class="rounded-xl border border-blue-200 px-4 py-2 text-sm font-semibold text-blue-800">Mark delivered</button></form>
    @endif
</section>
