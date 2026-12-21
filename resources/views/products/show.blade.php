@extends('layouts.app')
@section('title', $product->name)
@section('content')
<h1>{{ $product->name }}</h1>
<x-product-availability :product="$product" />
<p>{{ $product->description }}</p>
@if(auth()->user()?->canViewCatalogDetails())<p>{{ number_format($product->effective_price, 2) }} MMK</p>@else<x-membership-prompt />@endif
<p>Category: {{ $product->category->name }}</p>
@foreach($product->variants as $variant)
    <div>{{ $variant->name }} - SKU: {{ $variant->sku }}</div>
@endforeach
@endsection