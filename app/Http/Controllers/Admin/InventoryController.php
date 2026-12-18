<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Services\InventoryService;
use App\Support\StoreCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function index()
    {
        $inventories = Inventory::with('variant.product')->orderBy('id')->paginate(30);

        return view('admin.inventory.index', compact('inventories'));
    }

    public function update(Request $request, Inventory $inventory, InventoryService $service)
    {
        $data = $request->validate([
            'adjustment' => ['required', 'integer', 'between:-1000000,1000000', 'not_in:0'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($inventory, $data, $service) {
            $locked = Inventory::lockForUpdate()->findOrFail($inventory->id);
            if ($locked->stock_quantity + (int) $data['adjustment'] < $locked->reserved_quantity) {
                throw ValidationException::withMessages(['adjustment' => 'Stock cannot fall below reserved quantities.']);
            }
            $service->adjustStock($locked->variant_id, (int) $data['adjustment'], $data['note']);
        });
        StoreCache::forgetProducts();

        return back()->with('success', 'Inventory adjusted and recorded.');
    }
}
