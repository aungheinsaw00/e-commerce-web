@if(!auth()->user()?->isAdmin())
    <aside {{ $attributes->merge(['class' => 'rounded-2xl border border-blue-200 bg-blue-50 p-5 sm:p-6 text-blue-950']) }} aria-label="30-day free membership">
        @if(auth()->user()?->isOnTrial())
            <p class="text-lg font-bold">Your 30-day free membership is active</p>
            <p class="mt-1 text-sm">Enjoy member photos, MMK prices, shopping and preorders until {{ auth()->user()->trial_expires_at->format('d M Y') }}.</p>
            <a href="{{ route('membership.show') }}" class="mt-3 inline-block font-semibold underline">Manage membership</a>
        @elseif(!auth()->check() || (auth()->user()->trial_eligible && !auth()->user()->trial_started_at))
            <p class="text-lg font-bold">30 days of free membership for new customers</p>
            <p class="mt-1 text-sm">Create your account and verify your email to unlock product photos, MMK prices and member shopping. One trial per customer. Afterwards, six months costs 5,000 MMK with admin payment verification.</p>
            <a href="{{ auth()->check() ? route('verification.notice') : route('register') }}" class="mt-3 inline-flex rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">{{ auth()->check() ? 'Verify email to start' : 'Start your free membership' }}</a>
        @else
            <p class="font-bold">Member access for 5,000 MMK every six months</p>
            <p class="mt-1 text-sm">New verified customers receive a one-time 30-day trial. Existing customers can manage or renew membership below.</p>
            <a href="{{ route('membership.show') }}" class="mt-3 inline-block font-semibold underline">Manage membership</a>
        @endif
    </aside>
@endif
