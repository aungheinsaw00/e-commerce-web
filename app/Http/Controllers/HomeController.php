<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Category;
use App\Support\CatalogQuery;
use App\Support\StoreCache;
use Illuminate\Support\Facades\Cache;

class HomeController extends Controller
{
    public function index()
    {
        $categories = Cache::remember(StoreCache::CATEGORIES_ACTIVE, 3600, fn () => Category::where('is_active', true)->get());
        $discountedProducts = CatalogQuery::products()
            ->whereHas('discounts', fn ($q) => $q->active())
            ->take(4)->get();

        $announcements = Announcement::visibleTo(auth()->user())->get();

        return view('home', compact('categories', 'discountedProducts', 'announcements'));
    }
}
