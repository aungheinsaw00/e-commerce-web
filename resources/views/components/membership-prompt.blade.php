<div {{ $attributes->merge(['class' => 'rounded-2xl border border-blue-100 bg-blue-50 p-5']) }}>
    <p class="font-semibold text-blue-900">Member access</p>
    <p class="mt-1 text-sm text-blue-800">View product photos and MMK prices, use your cart, place preorders and track orders with active membership. New customers get 30 free days after email verification. Afterwards, membership is 5,000 MMK for six months, activated after admin payment verification.</p>
    <a href="{{ auth()->check() ? route('membership.show') : route('register') }}" class="mt-3 inline-flex rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
        {{ auth()->check() ? 'Manage Membership' : 'Become a Member' }}
    </a>
    @guest
        <a href="{{ route('login') }}" class="ml-3 text-sm font-semibold text-blue-700 hover:underline">Sign In</a>
    @endguest
</div>
