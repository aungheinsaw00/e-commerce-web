@props(['url' => null, 'alt' => ''])

@if(auth()->user()?->canViewCatalogDetails() && $url)
    <img src="{{ $url }}" alt="{{ $alt }}" {{ $attributes->merge(['class' => 'h-full w-full object-cover']) }} loading="lazy">
@else
    <svg {{ $attributes->merge(['class' => 'w-20 h-20 text-gray-300']) }} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
    </svg>
@endif
