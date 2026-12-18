<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id', 'product_id', 'variant_id',
        'product_name_snapshot', 'sku_snapshot',
        'unit_price', 'discount_amount', 'final_price', 'quantity', 'unit_price_thb_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'unit_price_thb_snapshot' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'final_price' => 'decimal:2',
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function getLineTotalAttribute(): float
    {
        return (float) $this->final_price * $this->quantity;
    }
}
