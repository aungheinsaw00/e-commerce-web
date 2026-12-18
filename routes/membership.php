<?php

use App\Http\Controllers\Admin\MembershipController as AdminMembershipController;
use App\Http\Controllers\MembershipController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'redirect_admin'])->group(function () {
    Route::get('/membership', [MembershipController::class, 'show'])->name('membership.show');
    Route::post('/membership/payments', [MembershipController::class, 'store'])->middleware('throttle:6,1')->name('membership.payments.store');
});

Route::prefix('admin')->middleware(['auth', 'is_admin'])->name('admin.')->group(function () {
    Route::get('/memberships', [AdminMembershipController::class, 'index'])->name('memberships.index');
    Route::get('/membership-payments/{membershipPayment}/proof', [AdminMembershipController::class, 'proof'])->name('membership-payments.proof');
    Route::post('/membership-payments/{membershipPayment}/approve', [AdminMembershipController::class, 'approve'])->name('membership-payments.approve');
    Route::post('/membership-payments/{membershipPayment}/reject', [AdminMembershipController::class, 'reject'])->name('membership-payments.reject');
    Route::patch('/memberships/{user}', [AdminMembershipController::class, 'updateMember'])->name('memberships.update');
});
