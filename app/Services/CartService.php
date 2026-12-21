<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Discount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CartService
{
    public function getOrCreateCart(?User $user, ?string $sessionId = null): Cart
    {
        if ($user) {
            return Cart::firstOrCreate(['user_id' => $user->id]);
        }

        return Cart::firstOrCreate(['session_id' => $sessionId]);
    }

    public function addItem(Cart $cart, int $variantId, int $quantity = 1): CartItem
    {
        $item = CartItem::where('cart_id', $cart->id)
            ->where('variant_id', $variantId)
            ->first();

        if ($item) {
            $item->increment('quantity', $quantity);

            return $item->fresh();
        }

        return CartItem::create([
            'cart_id' => $cart->id,
            'variant_id' => $variantId,
            'quantity' => $quantity,
        ]);
    }

    public function updateQuantity(Cart $cart, int $variantId, int $quantity): CartItem
    {
        $item = CartItem::where('cart_id', $cart->id)
            ->where('variant_id', $variantId)
            ->firstOrFail();

        $item->update(['quantity' => $quantity]);

        return $item->fresh();
    }

    public function removeItem(Cart $cart, int $variantId): void
    {
        CartItem::where('cart_id', $cart->id)
            ->where('variant_id', $variantId)
            ->delete();
    }

    public function clearCart(Cart $cart): void
    {
        $cart->items()->delete();
    }

    public function mergeGuestCart(string $sessionId, User $user): Cart
    {
        $userCart = Cart::firstOrCreate(['user_id' => $user->id]);
        $guestCart = Cart::where('session_id', $sessionId)->first();

        if (! $guestCart) {
            return $userCart;
        }

        DB::transaction(function () use ($userCart, $guestCart) {
            foreach ($guestCart->items as $guestItem) {
                $existing = $userCart->items()
                    ->where('variant_id', $guestItem->variant_id)
                    ->first();

                if ($existing) {
                    $existing->increment('quantity', $guestItem->quantity);
                } else {
                    CartItem::create([
                        'cart_id' => $userCart->id,
                        'variant_id' => $guestItem->variant_id,
                        'quantity' => $guestItem->quantity,
                    ]);
                }
            }

            $guestCart->items()->delete();
            $guestCart->delete();
        });

        return $userCart->fresh(['items.variant.product']);
    }

    public function getCartSummary(Cart $cart, ?string $exchangeRate = null): array
    {
        $cart->load(['items.variant.product' => fn ($query) => $query->withTrashed()->with('discounts'), 'items.variant.inventory']);

        $pricing = app(PricingService::class);
        $exchangeRate ??= $pricing->currentRate();

        $items = [];
        $subtotal = 0;
        $discountTotal = 0;

        foreach ($cart->items as $cartItem) {
            $variant = $cartItem->variant;
            $product = $variant?->product;
            if (! $product) {
                continue;
            }
            $priceThb = $variant->price_override ?? $product->base_price;
            $price = $pricing->convert($priceThb, $exchangeRate);
            $lineTotal = round($price * $cartItem->quantity, 2);

            $discount = $this->calculateDiscount($product, $cartItem->quantity, $price, $exchangeRate);
            $discountAmount = $discount['amount'];
            $finalLineTotal = $lineTotal - $discountAmount;

            $items[] = [
                'cart_item' => $cartItem,
                'variant' => $variant,
                'product' => $product,
                'unit_price' => $price,
                'unit_price_thb' => $priceThb,
                'quantity' => $cartItem->quantity,
                'line_total' => $lineTotal,
                'discount_amount' => $discountAmount,
                'discount_info' => $discount['info'],
                'final_line_total' => $finalLineTotal,
                'available_stock' => $variant->is_active && $product->is_active && ! $product->trashed() ? $variant->available_stock : 0,
                'catalog_available' => $variant->is_active && $product->is_active && ! $product->trashed(),
                'can_order' => $product->canOrderVariant($variant, $cartItem->quantity),
                'is_preorder' => $product->isAdvanceOrder(),
                'availability_status' => $product->availabilityFor($variant),
                'delivery_min_days' => $product->delivery_min_days,
                'delivery_max_days' => $product->delivery_max_days,
                'expected_arrival_date' => $product->expected_arrival_date?->format('Y-m-d'),
                'eta_label' => $product->etaLabel(),
            ];

            $subtotal += $lineTotal;
            $discountTotal += $discountAmount;
        }

        return [
            'can_checkout' => count($items) > 0 && collect($items)->every(fn ($item) => $item['can_order']),
            'has_preorders' => collect($items)->contains(fn ($item) => $item['is_preorder']),
            'currency' => 'MMK',
            'exchange_rate' => $exchangeRate,
            'items' => $items,
            'subtotal' => round($subtotal, 2),
            'discount_total' => round($discountTotal, 2),
            'total' => round($subtotal - $discountTotal, 2),
        ];
    }

    private function calculateDiscount($product, int $quantity, float $unitPrice, string $exchangeRate): array
    {
        $discount = $product->discounts()
            ->active()
            ->where('min_quantity', '<=', $quantity)
            ->orderByDesc('value')
            ->first();

        if (! $discount) {
            // Check category-level discounts
            $discount = Discount::active()
                ->forCategory($product->category_id)
                ->where('min_quantity', '<=', $quantity)
                ->orderByDesc('value')
                ->first();
        }

        if (! $discount) {
            return ['amount' => 0, 'info' => null];
        }

        $lineTotal = $unitPrice * $quantity;

        if ($discount->type === 'percentage') {
            $amount = round($unitPrice * ($discount->value / 100), 2) * $quantity;
        } else {
            // Fixed catalog discounts use the same THB base currency as products.
            $amount = min(app(PricingService::class)->convert($discount->value, $exchangeRate) * $quantity, $lineTotal);
        }

        return [
            'amount' => round(min($lineTotal, max(0, $amount)), 2),
            'info' => [
                'name' => $discount->name,
                'type' => $discount->type,
                'value' => $discount->value,
            ],
        ];
    }
}
