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
        'is_preorder', 'availability_snapshot', 'delivery_min_days_snapshot', 'delivery_max_days_snapshot',
        'expected_arrival_date_snapshot', 'preorder_allocated_at', 'stock_deducted_at', 'stock_returned_at',
    ];

    protected function casts(): array
    {
        return [
            'is_preorder' => 'boolean',
            'preorder_allocated_at' => 'datetime',
            'stock_deducted_at' => 'datetime',
            'stock_returned_at' => 'datetime',
            'expected_arrival_date_snapshot' => 'date',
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

    public function etaLabel(): ?string
    {
        if ($this->expected_arrival_date_snapshot) {
            return 'Expected arrival: '.$this->expected_arrival_date_snapshot->format('d M Y');
        }
        if ($this->delivery_min_days_snapshot && $this->delivery_max_days_snapshot) {
            return 'Estimated delivery: '.$this->delivery_min_days_snapshot.' to '.$this->delivery_max_days_snapshot.' days from order';
        }

        return null;
    }

    public function getLineTotalAttribute(): float
    {
        return (float) $this->final_price * $this->quantity;
    }
}
