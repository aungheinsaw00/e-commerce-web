@extends('layouts.app')
@section('title', $product->name)
@section('content')
@php $canViewDetails = (bool) auth()->user()?->canViewCatalogDetails(); @endphp

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10">

    {{-- Breadcrumb --}}
    <nav class="text-sm text-gray-500 mb-6 flex items-center gap-2">
        <a href="{{ route('home') }}" class="hover:text-gray-900 transition">Home</a>
        <span>/</span>
        <a href="{{ route('products.index') }}" class="hover:text-gray-900 transition">Products</a>
        <span>/</span>
        <span class="text-gray-700 font-medium">{{ $product->name }}</span>
    </nav>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-16 lg:gap-24">

        {{-- Protected product gallery: no image URLs are emitted for guests or expired accounts. --}}
        <div class="space-y-4">
            @if($canViewDetails && count($product->imageUrls()))
                @php $gallery = $product->imageUrls(); @endphp
                <div x-data="{ current: @js(reset($gallery)) }" class="space-y-4">
                    <div class="flex h-[30rem] items-center justify-center overflow-hidden rounded-[2rem] bg-[#f5f5f7] p-8 lg:h-[40rem]"><img :src="current" src="{{ reset($gallery) }}" alt="{{ $product->name }}" class="h-full w-full object-contain"></div>
                    @if(count($gallery) > 1)
                        <div class="grid grid-cols-4 gap-3">
                            @foreach($gallery as $url)
                                <button type="button" @click="current = @js($url)" aria-label="View product photo {{ $loop->iteration }}" class="rounded-xl border border-gray-200 bg-white p-2 focus:ring-2 focus:ring-blue-600"><img src="{{ $url }}" alt="{{ $product->name }} photo {{ $loop->iteration }}" loading="lazy" class="h-20 w-full object-contain"></button>
                            @endforeach
                        </div>
                    @endif
                </div>
            @else
                <div class="flex h-[30rem] items-center justify-center rounded-[2rem] bg-[#f5f5f7] p-12 lg:h-[40rem]"><x-product-image :url="null" :alt="$product->name" class="h-48 w-48 text-gray-300" /></div>
            @endif
        </div>

        {{-- Product Info --}}
        <div class="flex flex-col justify-center">
            @if($product->category)
                <span class="text-xs font-bold tracking-widest text-gray-400 uppercase mb-4">{{ $product->category->name }}</span>
            @endif

            <h1 class="text-4xl sm:text-5xl font-bold tracking-tight text-gray-900 mb-6">{{ $product->name }}</h1>

            <x-product-availability :product="$product" class="mb-5" />

            {{-- Price & Discount --}}
            @if($canViewDetails)
            <div class="flex items-center gap-4 mb-8">
                <span class="text-3xl font-bold text-gray-900">{{ number_format($product->effective_price, 2) }} MMK</span>
                @php $activeDiscount = $canViewDetails ? $product->discounts->first() : null; @endphp
                @if($canViewDetails && $activeDiscount)
                    <span class="bg-blue-600 text-white text-sm px-3 py-1 rounded-full font-bold tracking-wide">
                        {{ $activeDiscount->type === 'percentage' ? $activeDiscount->value.'% OFF' : number_format(app(\App\Services\PricingService::class)->convert($activeDiscount->value), 2).' MMK OFF' }}
                    </span>
                @endif
            </div>

            @endif

            <p class="text-lg text-gray-600 leading-relaxed mb-10">{{ $product->description }}</p>

            @if($product->brand)<p class="mb-3 text-sm text-gray-600">Brand: {{ $product->brand->name }}</p>@endif
            @if($product->oem_number)<p class="mb-3 text-sm text-gray-600">OEM number: {{ $product->oem_number }}</p>@endif
            @if($product->compatibility)
                <div class="mb-6 text-sm text-gray-600"><p class="font-semibold">Verified compatibility</p><ul class="mt-1 list-disc pl-5">@foreach($product->compatibility as $vehicle)<li>{{ $vehicle }}</li>@endforeach</ul></div>
            @endif

            {{-- Add to Cart Form --}}
            <div class="bg-gray-50/50 p-8 rounded-3xl border border-gray-100/80">
                @if($canViewDetails)
                    @php
                        $orderableVariants = $product->variants->filter(fn ($variant) => $product->canOrderVariant($variant));
                    @endphp
                    @if($orderableVariants->isNotEmpty())
                        <form action="{{ route('cart.add') }}" method="POST" class="space-y-6">
                            @csrf
                            @if($orderableVariants->count() > 1)
                                <div>
                                    <label for="variant_id" class="mb-2 block text-sm font-semibold text-gray-900">Variant</label>
                                    <select name="variant_id" id="variant_id" class="w-full rounded-xl border border-gray-200 bg-white px-4 py-3.5 text-base">
                                        @foreach($orderableVariants as $variant)
                                            <option value="{{ $variant->id }}">{{ $variant->name ?? 'Default' }} - {{ number_format($variant->effective_price, 2) }} MMK ({{ $product->isAdvanceOrder() ? \App\Models\Product::AVAILABILITY_STATUSES[$product->availabilityFor($variant)] : $variant->available_stock.' in stock' }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            @else
                                <input type="hidden" name="variant_id" value="{{ $orderableVariants->first()->id }}">
                                @unless($product->isAdvanceOrder())
                                    <p class="text-sm text-green-700">{{ $orderableVariants->first()->available_stock }} available in stock</p>
                                @endunless
                            @endif
                            @if($product->isAdvanceOrder())
                                <p class="text-sm leading-relaxed text-blue-800">This is an advance order. Delivery follows the displayed estimate and admin shipment updates; it does not use currently available stock.</p>
                            @endif
                            <div>
                                <label for="quantity" class="mb-2 block text-sm font-semibold text-gray-900">Quantity</label>
                                <input type="number" name="quantity" id="quantity" value="1" min="1" max="10000" class="w-32 rounded-xl border border-gray-200 bg-white px-4 py-3.5 text-base">
                                @error('quantity')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                            </div>
                            <button type="submit" class="w-full rounded-xl bg-blue-600 px-4 py-4 text-lg font-semibold text-white transition hover:bg-blue-700">
                                {{ $product->isAdvanceOrder() ? ($product->availability_status === 'special_order' ? 'Place Special Order' : 'Place Preorder') : 'Add to Cart' }}
                            </button>
                        </form>
                    @else
                        <p class="text-center font-medium text-gray-600">{{ \App\Models\Product::AVAILABILITY_STATUSES[$product->availabilityFor()] }} - ordering is currently unavailable.</p>
                    @endif
                @else
                    <x-membership-prompt />
                @endif
            </div>
        </div>
    </div>
</div>

@endsection