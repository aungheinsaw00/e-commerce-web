<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Services\CartService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CartController extends Controller
{
    public function __construct(private readonly CartService $cartService) {}

    public function index(Request $request)
    {
        $cart = $this->cartService->getOrCreateCart($request->user());
        $summary = $this->cartService->getCartSummary($cart);

        return view('order_summary', $summary);
    }

    public function add(Request $request)
    {
        $request->validate([
            'variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        $variant = ProductVariant::with('product', 'inventory')->findOrFail($request->integer('variant_id'));
        abort_unless($variant->is_active && $variant->product?->is_active, 404);
        $cart = $this->cartService->getOrCreateCart($request->user());
        $currentQuantity = (int) ($cart->items()->where('variant_id', $variant->id)->value('quantity') ?? 0);
        $this->assertOrderable($variant, $currentQuantity + $request->integer('quantity'));
        $this->cartService->addItem($cart, $request->integer('variant_id'), $request->integer('quantity'));

        return redirect()->route('cart.index')->with('success', 'Item added to cart.');
    }

    public function update(Request $request)
    {
        $request->validate([
            'variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        $cart = $this->cartService->getOrCreateCart($request->user());
        $variant = ProductVariant::with('product', 'inventory')->findOrFail($request->integer('variant_id'));
        $this->assertOrderable($variant, $request->integer('quantity'));
        $this->cartService->updateQuantity($cart, $request->integer('variant_id'), $request->integer('quantity'));

        return redirect()->route('cart.index');
    }

    private function assertOrderable(ProductVariant $variant, int $quantity): void
    {
        if (! $variant->product?->canOrderVariant($variant, $quantity)) {
            throw ValidationException::withMessages(['quantity' => 'This item cannot be ordered in the requested quantity. Check availability or remove it from your cart.']);
        }
    }

    public function remove(Request $request)
    {
        $request->validate([
            'variant_id' => ['required', 'integer', 'exists:product_variants,id'],
        ]);

        $cart = $this->cartService->getOrCreateCart($request->user());
        $this->cartService->removeItem($cart, $request->integer('variant_id'));

        return redirect()->route('cart.index');
    }
}
