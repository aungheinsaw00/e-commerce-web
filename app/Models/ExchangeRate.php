<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    public const PAIR = 'THB_MMK';

    protected $fillable = ['currency_pair', 'rate', 'updated_by'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:4'];
    }
}
