<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MembershipPayment;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MembershipController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
        ]);
        $members = User::where('role', '!=', 'admin')
            ->when($data['search'] ?? null, function ($query, $search) {
                $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
            })->latest()->paginate(15, ['*'], 'members_page')->withQueryString();
        $payments = MembershipPayment::with(['user', 'reviewer'])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(15, ['*'], 'payments_page')->withQueryString();

        return view('admin.memberships.index', compact('members', 'payments'));
    }

    public function approve(Request $request, MembershipPayment $membershipPayment, MembershipService $memberships)
    {
        $data = $request->validate(['review_notes' => ['nullable', 'string', 'max:2000']]);
        $memberships->approve($membershipPayment, $request->user(), $data['review_notes'] ?? null);

        return back()->with('success', 'Payment verified and six-month membership activated.');
    }

    public function reject(Request $request, MembershipPayment $membershipPayment, MembershipService $memberships)
    {
        $data = $request->validate(['review_notes' => ['required', 'string', 'max:2000']]);
        $memberships->reject($membershipPayment, $request->user(), $data['review_notes']);

        return back()->with('success', 'Payment rejected. The member can submit a new transfer.');
    }

    public function proof(MembershipPayment $membershipPayment)
    {
        abort_unless(Storage::disk('private')->exists($membershipPayment->proof_path), 404);

        return Storage::disk('private')->download($membershipPayment->proof_path, 'membership-receipt-'.$membershipPayment->id.'.'.pathinfo($membershipPayment->proof_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updateMember(Request $request, User $user)
    {
        abort_if($user->isAdmin(), 403, 'Administrators cannot be changed here.');
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $user->update(['is_active' => $data['is_active']]);

        return back()->with('success', $user->is_active ? 'Member account reactivated.' : 'Member account suspended. Shopping access is restricted immediately.');
    }
}
