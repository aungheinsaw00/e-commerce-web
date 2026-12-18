<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use App\Services\MembershipService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MembershipController extends Controller
{
    public function show(Request $request)
    {
        return view('membership.show', [
            'member' => $request->user(),
            'payments' => $request->user()->membershipPayments()->paginate(10),
            'hasPendingPayment' => $request->user()->membershipPayments()->where('status', 'pending')->exists(),
            'paymentMethods' => PaymentMethod::active()->get(),
        ]);
    }

    public function store(Request $request, MembershipService $memberships)
    {
        $data = $request->validate([
            'payment_method_id' => ['required', Rule::exists('payment_methods', 'id')->where('is_active', true)],
            'transaction_reference' => ['required', 'string', 'max:120'],
            'payment_proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $memberships->submit(
            $request->user(),
            PaymentMethod::findOrFail($data['payment_method_id']),
            trim($data['transaction_reference']),
            $request->file('payment_proof'),
        );

        return redirect()->route('membership.show')->with('success', 'Payment submitted. Your membership starts after an administrator verifies your transfer.');
    }
}
