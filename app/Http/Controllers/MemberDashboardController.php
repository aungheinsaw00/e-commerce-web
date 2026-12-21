<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use Illuminate\Http\Request;

class MemberDashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $member = $request->user();
        $canShop = $member->hasActiveMembership();
        $orders = $canShop ? $member->orders()->with('orderItems', 'shipment')->latest()->paginate(10) : null;
        $preorders = $canShop ? $member->orders()->whereHas('orderItems', fn ($q) => $q->where('is_preorder', true))
            ->with('orderItems', 'shipment')->latest()->limit(5)->get() : collect();
        $announcements = Announcement::visibleTo($member)->get();

        return view('member.dashboard', compact('member', 'canShop', 'orders', 'preorders', 'announcements'));
    }
}
