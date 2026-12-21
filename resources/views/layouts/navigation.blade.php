@php $catalogAccess = (bool) auth()->user()?->canViewCatalogDetails(); @endphp
<nav x-data="{ open: false }" class="sticky top-0 z-40 border-b border-blue-100 bg-white/95 backdrop-blur-md">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex min-h-16 items-center justify-between gap-4">
            <a href="{{ auth()->user()?->isAdmin() ? route('admin.dashboard') : route('home') }}" class="flex shrink-0 items-center gap-2 py-2 text-blue-800" aria-label="333 Car Spare Parts & Accessories home">
                <img src="{{ asset('images/333-logo.png') }}" alt="Triple Three Auto Parts Stores logo" class="h-12 w-12 shrink-0 object-contain" />
                <span class="font-bold leading-tight">333 <span class="hidden text-xs font-medium lg:block">Car Spare Parts &amp; Accessories</span></span>
            </a>
            <div class="hidden items-center gap-5 text-sm font-medium md:flex">
                @if(auth()->user()?->isAdmin())
                    <a href="{{ route('admin.dashboard') }}" class="text-blue-700 hover:underline">Dashboard</a>
                    <a href="{{ route('admin.products.index') }}" class="text-blue-700 hover:underline">Products</a>
                    <a href="{{ route('admin.orders.index') }}" class="text-blue-700 hover:underline">Orders</a>
                    <a href="{{ route('admin.announcements.index') }}" class="text-blue-700 hover:underline">Announcements</a>
                    <a href="{{ route('admin.memberships.index') }}" class="text-blue-700 hover:underline">Memberships</a>
                    <a href="{{ route('admin.exchange-rates.edit') }}" class="text-blue-700 hover:underline">Exchange Rate</a>
                @else
                    <a href="{{ route('home') }}" class="text-gray-600 hover:text-blue-700">Home</a>
                    <a href="{{ route('products.index') }}" class="text-gray-600 hover:text-blue-700">Products</a>
                    @auth
                        <a href="{{ route('dashboard') }}" class="text-gray-600 hover:text-blue-700">Dashboard</a>
                        <a href="{{ route('membership.show') }}" class="text-blue-700 hover:underline">Membership</a>
                        @if($catalogAccess)
                            <a href="{{ route('cart.index') }}" class="text-gray-600 hover:text-blue-700">Cart</a>
                            <a href="{{ route('orders.index') }}" class="text-gray-600 hover:text-blue-700">Order History</a>
                        @endif
                    @endauth
                @endif
            </div>
            <div class="hidden items-center gap-4 md:flex">
                @auth
                    <a href="{{ route('notifications.index') }}" class="relative text-sm text-blue-700 hover:underline">
                        Notifications
                        <template x-if="$store.notifications && $store.notifications.unreadCount > 0">
                            <span x-text="$store.notifications.unreadCount" class="ml-1 rounded-full bg-blue-600 px-1.5 py-0.5 text-xs text-white"></span>
                        </template>
                    </a>
                    @unless(auth()->user()->isAdmin())
                        <a href="{{ route('profile.edit') }}" class="max-w-28 truncate text-sm font-medium text-gray-700">{{ auth()->user()->name }}</a>
                    @endunless
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="text-sm text-gray-600 hover:text-blue-700">Log Out</button>
                    </form>
                @else
                    <a href="{{ route('login') }}" class="text-sm font-medium text-blue-700">Sign In</a>
                    <a href="{{ route('register') }}" class="rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">Join</a>
                @endauth
            </div>
            <button @click="open = !open" :aria-expanded="open" aria-controls="mobile-navigation" aria-label="Toggle navigation" class="rounded-lg p-2 text-blue-700 hover:bg-blue-50 md:hidden">
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
            </button>
        </div>
    </div>
    <div id="mobile-navigation" x-show="open" x-cloak class="space-y-1 border-t border-blue-100 px-4 py-3 md:hidden">
        @if(auth()->user()?->isAdmin())
            <x-responsive-nav-link :href="route('admin.dashboard')">Dashboard</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.products.index')">Products &amp; Inventory</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.inventory.index')">Inventory</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.orders.index')">Orders &amp; Payments</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.categories.index')">Categories</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.announcements.index')">Announcements</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.memberships.index')">Memberships</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('admin.exchange-rates.edit')">Exchange Rate</x-responsive-nav-link>
        @else
            <x-responsive-nav-link :href="route('home')">Home</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('products.index')">Products</x-responsive-nav-link>
            @auth
                <x-responsive-nav-link :href="route('dashboard')">Dashboard</x-responsive-nav-link>
                <x-responsive-nav-link :href="route('membership.show')">Membership</x-responsive-nav-link>
                @if($catalogAccess)
                    <x-responsive-nav-link :href="route('cart.index')">Cart</x-responsive-nav-link>
                    <x-responsive-nav-link :href="route('orders.index')">Order History</x-responsive-nav-link>
                @endif
                <x-responsive-nav-link :href="route('profile.edit')">Account</x-responsive-nav-link>
            @endauth
        @endif
        @auth
            <x-responsive-nav-link :href="route('notifications.index')">Notifications</x-responsive-nav-link>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="w-full px-3 py-2 text-left text-sm text-blue-700">Log Out</button>
            </form>
        @else
            <x-responsive-nav-link :href="route('login')">Sign In</x-responsive-nav-link>
            <x-responsive-nav-link :href="route('register')">Become a Member</x-responsive-nav-link>
        @endauth
    </div>
</nav>
