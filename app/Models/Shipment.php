<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shipment extends Model
{
    protected $fillable = ['order_id', 'carrier', 'tracking_number', 'tracking_url', 'estimated_delivery_date', 'shipped_at', 'delivered_at', 'updated_by'];

    protected function casts(): array
    {
        return ['shipped_at' => 'datetime', 'delivered_at' => 'datetime', 'estimated_delivery_date' => 'date'];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
