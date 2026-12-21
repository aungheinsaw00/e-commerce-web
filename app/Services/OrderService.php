<?php

namespace App\Services;

use App\Events\OrderPlaced;
use App\Events\OrderStatusUpdated;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\Cart;
use App\Models\ExchangeRate;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    /**
     * Strict state machine transition map.
     * Key = current status, Value = allowed next statuses.
     */
    private const TRANSITIONS = [
        Order::STATUS_PENDING_PAYMENT => [
            Order::STATUS_PENDING,
            Order::STATUS_CANCELLED,
        ],
        Order::STATUS_PENDING => [
            Order::STATUS_PAID,        // paid ≈ confirmed
            Order::STATUS_CANCELLED,
        ],
        Order::STATUS_PAID => [         // paid ≈ confirmed
            Order::STATUS_PROCESSING,
            Order::STATUS_SHIPPED,
            Order::STATUS_CANCELLED,
        ],
        Order::STATUS_PROCESSING => [
            Order::STATUS_SHIPPED,
            Order::STATUS_CANCELLED,
        ],
        Order::STATUS_SHIPPED => [
            Order::STATUS_COMPLETED,           // delivered
            'return_requested',
        ],
        'return_requested' => [
            'returned',
        ],
        // Terminal states — no further transitions allowed
        Order::STATUS_COMPLETED => [],
        Order::STATUS_CANCELLED => [],
        Order::STATUS_REFUNDED => [],
        'returned' => [],
    ];

    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly CartService $cartService,
    ) {}

    // ----------------------------------------------------------------
    // Order Creation
    // ----------------------------------------------------------------

    public function createFromCart(
        User $user,
        Cart $cart,
        int $paymentMethodId,
        ?string $notes = null,
    ): Order {
        $order = DB::transaction(function () use ($user, $cart, $paymentMethodId, $notes) {
            $member = User::lockForUpdate()->findOrFail($user->id);
            if (! $member->hasActiveMembership()) {
                throw new AuthorizationException('An active membership is required to order.');
            }
            $lockedCart = Cart::lockForUpdate()->findOrFail($cart->id);
            if ((int) $lockedCart->user_id !== (int) $member->id) {
                throw new AuthorizationException('This cart belongs to another member.');
            }
            // One locked rate makes the totals and snapshot consistent with concurrent admin changes.
            $rate = ExchangeRate::where('currency_pair', ExchangeRate::PAIR)
                ->lockForUpdate()->firstOrFail()->rate;
            $variantIds = $lockedCart->items()->pluck('variant_id')->all();
            $productIds = ProductVariant::whereIn('id', $variantIds)->pluck('product_id')->all();
            Product::withTrashed()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
            ProductVariant::whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get();
            Inventory::whereIn('variant_id', $variantIds)->orderBy('variant_id')->lockForUpdate()->get();
            $summary = $this->cartService->getCartSummary($lockedCart, $rate);

            if (empty($summary['items'])) {
                throw new \RuntimeException('Cart is empty.');
            }

            // Validate stock availability for all items (pre-check, no lock)
            foreach ($summary['items'] as $item) {
                if (! $item['catalog_available']) {
                    throw new \RuntimeException('A cart item is no longer available. Remove it before checkout.');
                }
                if ($item['quantity'] < 1 || $item['quantity'] > 10000) {
                    throw new \RuntimeException('Order quantities must be between 1 and 10,000.');
                }
                if (! $item['can_order']) {
                    throw new \RuntimeException('A cart item cannot currently be ordered. Review its availability.');
                }
                if (! $item['is_preorder'] && ! $this->inventoryService->checkAvailability($item['variant']->id, $item['quantity'])) {
                    throw new \RuntimeException("Insufficient stock for {$item['product']->name} ({$item['variant']->sku})");
                }
            }

            $order = Order::create([
                'user_id' => $user->id,
                'payment_method_id' => $paymentMethodId,
                'status' => Order::STATUS_PENDING_PAYMENT,
                'subtotal' => $summary['subtotal'],
                'discount_total' => $summary['discount_total'],
                'total' => $summary['total'],
                'currency' => 'MMK',
                'exchange_rate_snapshot' => $rate,
                'notes' => $notes,
            ]);

            // Create initial status history record
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => $order->status,
                'note' => 'Order created.',
            ]);

            foreach ($summary['items'] as $item) {
                $order->orderItems()->create([
                    'product_id' => $item['product']->id,
                    'variant_id' => $item['variant']->id,
                    'product_name_snapshot' => $item['product']->name,
                    'sku_snapshot' => $item['variant']->sku,
                    'unit_price' => $item['unit_price'],
                    'unit_price_thb_snapshot' => $item['unit_price_thb'],
                    'discount_amount' => $item['discount_amount'] / max($item['quantity'], 1),
                    'final_price' => ($item['final_line_total']) / max($item['quantity'], 1),
                    'quantity' => $item['quantity'],
                    'is_preorder' => $item['is_preorder'],
                    'availability_snapshot' => $item['availability_status'],
                    'delivery_min_days_snapshot' => $item['delivery_min_days'],
                    'delivery_max_days_snapshot' => $item['delivery_max_days'],
                    'expected_arrival_date_snapshot' => $item['expected_arrival_date'],
                ]);

                // Reserve stock (uses lockForUpdate internally)
                if (! $item['is_preorder']) {
                    $this->inventoryService->reserveStock($item['variant']->id, $item['quantity'], $order->id);
                }
            }

            $this->cartService->clearCart($lockedCart);

            return $order->load('orderItems');
        });

        // Dispatch event AFTER transaction commits (afterCommit listener)
        event(new OrderPlaced($order));

        return $order;
    }

    // ----------------------------------------------------------------
    // Order Cancellation
    // ----------------------------------------------------------------

    public function cancelOrder(Order $order): void
    {
        if (! $order->isCancellable()) {
            throw new \RuntimeException('Order cannot be cancelled in its current state.');
        }
        $this->updateStatus($order, Order::STATUS_CANCELLED, 'Order cancelled.');
    }

    private function releaseCancelledStock(Order $order): void
    {
        foreach ($order->orderItems()->orderBy('variant_id')->get() as $item) {
            if (! $item->variant_id) {
                continue;
            }
            if ($item->stock_deducted_at && ! $item->stock_returned_at) {
                $this->inventoryService->returnStock($item->variant_id, $item->quantity, $order->id);
                $item->update(['stock_returned_at' => now()]);
            } elseif (! $item->is_preorder && in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_PENDING_PAYMENT], true)) {
                $this->inventoryService->releaseStock($item->variant_id, $item->quantity, $order->id);
            }
        }
    }

    public function allocatePreorders(Order $order, User $admin): void
    {
        abort_unless($admin->isAdmin() && $admin->is_active, 403);
        DB::transaction(function () use ($order) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            if (! in_array($locked->status, [Order::STATUS_PAID, Order::STATUS_PROCESSING], true)) {
                throw ValidationException::withMessages(['preorder' => 'Only paid orders awaiting shipment can receive preorder stock.']);
            }
            $items = $locked->orderItems()->where('is_preorder', true)->whereNull('preorder_allocated_at')->orderBy('variant_id')->lockForUpdate()->get();
            foreach ($items as $item) {
                if (! $item->variant_id || ! $this->inventoryService->checkAvailability($item->variant_id, $item->quantity)) {
                    throw ValidationException::withMessages(['preorder' => 'Receive enough available stock for every preorder item before allocation.']);
                }
                $this->inventoryService->reserveStock($item->variant_id, $item->quantity, $locked->id);
                $this->inventoryService->deductStock($item->variant_id, $item->quantity, $locked->id);
                $item->update(['preorder_allocated_at' => now(), 'stock_deducted_at' => now()]);
            }
        });
    }

    // ----------------------------------------------------------------
    // Process Payment (Single Action logic)
    // ----------------------------------------------------------------

    public function processPayment(Order $order, PaymentService $paymentService): void
    {
        $payment = $order->latestPayment;
        $hasProof = $payment && $payment->proof_path;

        if ($hasProof) {
            $paymentService->verifyPayment($payment);
        } else {
            $payment = $payment ?? $paymentService->initiatePayment($order);
            $paymentService->verifyPayment($payment);
        }
        $order->refresh();
    }

    // ----------------------------------------------------------------
    // Mark as Paid (called by PaymentService after verification)
    // ----------------------------------------------------------------

    public function markAsPaid(Order $order, Payment $payment): void
    {
        DB::transaction(function () use ($order) {
            // Idempotency guard — prevent double-confirmation
            $fresh = Order::lockForUpdate()->findOrFail($order->id);

            if ($fresh->status !== Order::STATUS_PENDING_PAYMENT) {
                return; // Already processed
            }

            $this->deductPaidStock($fresh);

            $fromStatus = $fresh->status;
            $fresh->update(['status' => Order::STATUS_PAID]);

            OrderStatusHistory::create([
                'order_id' => $fresh->id,
                'from_status' => $fromStatus,
                'to_status' => Order::STATUS_PAID,
                'note' => 'Payment verified.',
            ]);

            // Sync $order reference for event dispatch
            $order->status = $fresh->status;
        });

        event(new OrderStatusUpdated($order->fresh(), Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID));
    }

    private function deductPaidStock(Order $order): void
    {
        foreach ($order->orderItems()->orderBy('variant_id')->get() as $item) {
            if (! $item->variant_id || $item->is_preorder || $item->stock_deducted_at) {
                continue;
            }
            $inventory = Inventory::where('variant_id', $item->variant_id)->lockForUpdate()->firstOrFail();
            if ($item->quantity < 1 || $inventory->stock_quantity < $item->quantity) {
                throw ValidationException::withMessages(['inventory' => 'The order cannot be confirmed without enough physical stock.']);
            }
            $this->inventoryService->deductStock($item->variant_id, $item->quantity, $order->id);
            $item->update(['stock_deducted_at' => now()]);
        }
    }

    // ----------------------------------------------------------------
    // State Machine Status Update
    // ----------------------------------------------------------------

    /**
     * Strictly validated status transition. Enforces the transition map.
     * Wraps everything in a transaction and records history.
     *
     * @throws InvalidOrderTransitionException
     */
    public function updateStatus(Order $order, string $newStatus, ?string $note = null): void
    {
        // Capture before transaction for event dispatch
        $fromStatus = $order->status;

        DB::transaction(function () use ($order, $newStatus, $note, &$fromStatus) {
            // Re-fetch with lock to prevent concurrent mutations
            $fresh = Order::lockForUpdate()->findOrFail($order->id);

            $this->validateTransition($fresh, $newStatus);

            // Use the locked fresh status as the authoritative fromStatus
            $fromStatus = $fresh->status;
            if ($newStatus === Order::STATUS_PAID) {
                $this->deductPaidStock($fresh);
            }
            if ($newStatus === Order::STATUS_CANCELLED) {
                $this->releaseCancelledStock($fresh);
            }
            $fresh->update(['status' => $newStatus]);
            if ($newStatus === Order::STATUS_COMPLETED) {
                $fresh->shipment()->whereNull('delivered_at')->update(['delivered_at' => now()]);
            }

            OrderStatusHistory::create([
                'order_id' => $fresh->id,
                'from_status' => $fromStatus,
                'to_status' => $newStatus,
                'note' => $note,
            ]);

            // Update the passed-in reference so callers see new status
            $order->status = $newStatus;
        });

        event(new OrderStatusUpdated($order->fresh(), $fromStatus, $newStatus));
    }

    // ----------------------------------------------------------------
    // Transition Validation (private)
    // ----------------------------------------------------------------

    /**
     * @throws InvalidOrderTransitionException
     */
    private function validateTransition(Order $order, string $newStatus): void
    {
        if (in_array($newStatus, [Order::STATUS_SHIPPED, Order::STATUS_COMPLETED], true)
            && $order->orderItems()->where('is_preorder', true)->whereNull('preorder_allocated_at')->exists()) {
            throw new InvalidOrderTransitionException($order->status, $newStatus);
        }
        $allowed = self::TRANSITIONS[$order->status] ?? null;

        if ($allowed === null) {
            throw new InvalidOrderTransitionException($order->status, $newStatus);
        }

        if (! in_array($newStatus, $allowed, true)) {
            throw new InvalidOrderTransitionException($order->status, $newStatus);
        }
    }
}
