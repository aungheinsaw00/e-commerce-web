@props(['announcements'])

@if($announcements->isNotEmpty())
<section {{ $attributes->merge(['class' => 'space-y-3']) }} aria-label="Store announcements">
    @foreach($announcements as $announcement)
        <article class="rounded-2xl border border-blue-100 bg-white p-5 shadow-sm">
            <h2 class="text-lg font-bold text-blue-900">{{ $announcement->title }}</h2>
            <p class="mt-2 whitespace-pre-line text-sm leading-relaxed text-slate-700">{{ $announcement->description }}</p>
        </article>
    @endforeach
</section>
@endif
