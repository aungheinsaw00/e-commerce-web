@props(['product', 'variant' => null])
@php
    $status = $product->availabilityFor($variant);
    $label = \App\Models\Product::AVAILABILITY_STATUSES[$status] ?? 'Out of Stock';
    $color = match ($status) {
        'in_stock' => 'border-green-200 bg-green-50 text-green-800',
        'preorder', 'special_order' => 'border-blue-200 bg-blue-50 text-blue-800',
        'coming_soon' => 'border-amber-200 bg-amber-50 text-amber-800',
        default => 'border-gray-200 bg-gray-50 text-gray-700',
    };
    $eta = $product->etaLabel();
@endphp
<div {{ $attributes->merge(['class' => 'space-y-1']) }}>
    <span class="inline-flex rounded-md border px-2 py-1 text-xs font-semibold {{ $color }}">{{ $label }}</span>
    @if($eta)
        <p class="text-xs leading-relaxed text-gray-600">{{ $eta }}</p>
    @endif
</div>
