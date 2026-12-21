@props(['order'])
<div {{ $attributes->merge(['class' => 'space-y-3 rounded-xl border border-blue-100 bg-blue-50 p-4 text-sm text-blue-950']) }}>
    @if($order->hasPreorders())
        <p class="font-semibold">Preorder tracking</p>
        <p class="text-xs">Placed {{ $order->created_at->format('d M Y') }}. Delivery estimates below were recorded with this order.</p>
        @if($order->status === 'cancelled')
            <p>This order was cancelled.</p>
        @elseif($order->awaitingPreorderStock())
            <p>Awaiting incoming stock. Shipment follows payment verification and stock allocation.</p>
        @else
            <p>Preorder stock allocated.</p>
        @endif
        @foreach($order->orderItems->where('is_preorder', true) as $item)
            <div class="border-t border-blue-100 pt-2">
                <p>{{ $item->product_name_snapshot }} &times; {{ $item->quantity }}</p>
                @if($item->etaLabel())<p class="text-xs text-blue-800">{{ $item->etaLabel() }}</p>@endif
            </div>
        @endforeach
    @endif
    @if($order->shipment)
        <div>
            <p class="font-semibold">{{ $order->shipment->delivered_at ? 'Delivered' : 'Shipment tracking' }}</p>
            <p>{{ $order->shipment->carrier }}: {{ $order->shipment->tracking_number }}</p>
            <p class="text-xs">Shipped {{ $order->shipment->shipped_at->format('d M Y') }}</p>
            @if($order->shipment->estimated_delivery_date)<p class="text-xs">Estimated delivery {{ $order->shipment->estimated_delivery_date->format('d M Y') }}</p>@endif
            @if($order->shipment->delivered_at)<p class="text-xs">Delivered {{ $order->shipment->delivered_at->format('d M Y') }}</p>@endif
            @if($order->shipment->tracking_url)<a href="{{ $order->shipment->tracking_url }}" target="_blank" rel="noopener noreferrer" class="mt-2 inline-block font-semibold underline">Track with carrier</a>@endif
        </div>
    @elseif(!$order->hasPreorders())
        <p>Shipment status: {{ ucwords(str_replace('_', ' ', $order->status)) }}. Tracking is added when dispatched.</p>
    @endif
</div>
