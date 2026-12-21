<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

class CatalogQuery
{
    /** Only active members and admins receive protected fields from the database. */
    public static function products(): Builder
    {
        $query = Product::query()->where('is_active', true)->with('category', 'brand');

        if (auth()->user()?->canViewCatalogDetails()) {
            return $query->with('discounts', 'defaultVariant.inventory', 'variants.inventory');
        }

        $variantFields = ['product_variants.id', 'product_variants.product_id', 'product_variants.sku', 'product_variants.name', 'product_variants.is_active'];

        return $query->select([
            'id', 'category_id', 'brand_id', 'name', 'slug', 'description',
            'made_in', 'compatibility', 'oem_number', 'is_active',
            'availability_status', 'delivery_min_days', 'delivery_max_days', 'expected_arrival_date',
        ])->with([
            'defaultVariant' => fn ($q) => $q->select($variantFields)->with('inventory'),
            'variants' => fn ($q) => $q->select($variantFields)->with('inventory'),
        ]);
    }
}
