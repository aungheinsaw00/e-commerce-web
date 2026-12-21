<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\ShipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ShipmentController extends Controller
{
    public function allocate(Request $request, Order $order, OrderService $orders)
    {
        $orders->allocatePreorders($order, $request->user());

        return back()->with('success', 'Preorder stock allocated. The order is ready for shipment.');
    }

    public function store(Request $request, Order $order, ShipmentService $shipments)
    {
        $data = $request->validate([
            'carrier' => ['required', 'string', 'max:120'],
            'tracking_number' => ['required', 'string', 'max:120'],
            'tracking_url' => ['nullable', 'url:https', 'max:2048'],
            'estimated_delivery_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (! empty($data['estimated_delivery_date'])
            && $data['estimated_delivery_date'] !== $order->shipment?->estimated_delivery_date?->format('Y-m-d')
            && Carbon::parse($data['estimated_delivery_date'])->isBefore(today())) {
            throw ValidationException::withMessages(['estimated_delivery_date' => 'Choose today or a future estimated delivery date.']);
        }
        $shipments->ship($order, $request->user(), $data);

        return back()->with('success', 'Shipment tracking saved.');
    }

    public function deliver(Request $request, Order $order, ShipmentService $shipments)
    {
        $shipments->deliver($order, $request->user());

        return back()->with('success', 'Shipment marked as delivered.');
    }
}
