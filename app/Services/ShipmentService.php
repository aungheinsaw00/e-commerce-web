<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShipmentService
{
    public function ship(Order $order, User $admin, array $data): Shipment
    {
        abort_unless($admin->isAdmin() && $admin->is_active, 403);

        return DB::transaction(function () use ($order, $admin, $data) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            if (! in_array($locked->status, [Order::STATUS_PAID, Order::STATUS_PROCESSING, Order::STATUS_SHIPPED], true)) {
                throw ValidationException::withMessages(['shipment' => 'Only confirmed paid orders can be shipped.']);
            }
            if ($locked->orderItems()->where('is_preorder', true)->whereNull('preorder_allocated_at')->exists()) {
                throw ValidationException::withMessages(['shipment' => 'Allocate the incoming preorder stock before shipping.']);
            }
            $shipment = Shipment::firstOrNew(['order_id' => $locked->id]);
            $shipment->fill($data);
            $shipment->shipped_at ??= now();
            $shipment->updated_by = $admin->id;
            $shipment->save();
            if ($locked->status !== Order::STATUS_SHIPPED) {
                app(OrderService::class)->updateStatus($locked, Order::STATUS_SHIPPED, 'Shipment dispatched with tracking information.');
            }

            return $shipment;
        });
    }

    public function deliver(Order $order, User $admin): void
    {
        abort_unless($admin->isAdmin() && $admin->is_active, 403);
        DB::transaction(function () use ($order, $admin) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $shipment = $locked->shipment()->firstOrFail();
            if ($locked->status === Order::STATUS_COMPLETED) {
                return;
            }
            if ($locked->status !== Order::STATUS_SHIPPED) {
                throw ValidationException::withMessages(['shipment' => 'The order must be shipped before it can be delivered.']);
            }
            app(OrderService::class)->updateStatus($locked, Order::STATUS_COMPLETED, 'Shipment delivered.');
            $shipment->update(['delivered_at' => now(), 'updated_by' => $admin->id]);
        });
    }
}
