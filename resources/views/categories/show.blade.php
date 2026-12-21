@extends('layouts.app')

@section('content')
<div class="container">
    <h1>{{ $category->name }}</h1>

    <div class="row">
        @foreach ($category->products as $product)
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">{{ $product->name }}</h5>
                        <x-product-availability :product="$product" />
                        @if(auth()->user()?->canViewCatalogDetails())
                            <p class="card-text">{{ number_format($product->effective_price, 2) }} MMK</p>
                        @endif
                        <a href="{{ route('products.show', $product->slug) }}" class="btn btn-primary">View Details</a>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
@endsection