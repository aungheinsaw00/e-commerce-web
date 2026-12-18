<?php

namespace App\Services;

use App\Models\ExchangeRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class PricingService
{
    public function currentRate(): string
    {
        // Read from the database so changes apply to the next request, including long-lived workers.
        return ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->firstOrFail()->rate;
    }

    public function convert(string|int|float $thb, ?string $rate = null): float
    {
        return BigDecimal::of((string) $thb)
            ->multipliedBy($rate ?? $this->currentRate())
            ->toScale(2, RoundingMode::HALF_UP)
            ->toFloat();
    }
}
