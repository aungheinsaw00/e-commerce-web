<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExchangeRateController extends Controller
{
    public function edit()
    {
        $exchangeRate = ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->firstOrFail();

        return view('admin.exchange-rates.edit', compact('exchangeRate'));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'rate' => ['required', 'numeric', 'decimal:0,4', 'min:0.0001', 'max:1000000'],
        ]);

        DB::transaction(function () use ($data, $request) {
            $exchangeRate = ExchangeRate::where('currency_pair', ExchangeRate::PAIR)->lockForUpdate()->firstOrFail();
            $exchangeRate->update(['rate' => $data['rate'], 'updated_by' => $request->user()->id]);
        });

        return redirect()->route('admin.exchange-rates.edit')->with('success', 'Exchange rate updated. Existing order prices are preserved.');
    }
}
