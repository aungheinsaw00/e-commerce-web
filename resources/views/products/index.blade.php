@extends('layouts.app')
@section('title', 'Products')
@section('content')
<h1>Products</h1>
@foreach($products as $product)
    <div>
        <a href="{{ route('products.show', $product) }}">{{ $product->name }}</a>
        <x-product-availability :product="$product" />
        @if(auth()->user()?->canViewCatalogDetails())<span>{{ number_format($product->effective_price, 2) }} MMK</span>@endif
        <span>{{ $product->category->name }}</span>
    </div>
@endforeach
{{ $products->links() }}
@endsection