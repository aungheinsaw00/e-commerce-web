<div class="space-y-5">
    <p class="text-sm text-slate-600">Dates and times use {{ config('app.timezone') }}. A published message appears from its display date up to, but not including, its expiry. Leave expiry blank to keep displaying it.</p>
    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"><ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div>
        <label for="title" class="mb-2 block text-sm font-semibold text-slate-800">Title</label>
        <input id="title" name="title" value="{{ old('title', $announcement->title) }}" maxlength="180" required class="w-full rounded-xl border border-slate-200 px-4 py-3">
    </div>
    <div>
        <label for="description" class="mb-2 block text-sm font-semibold text-slate-800">Description</label>
        <textarea id="description" name="description" rows="6" maxlength="5000" required class="w-full rounded-xl border border-slate-200 px-4 py-3">{{ old('description', $announcement->description) }}</textarea>
        <p class="mt-1 text-xs text-slate-500">Plain text only. Line breaks are preserved.</p>
    </div>
    <div>
        <label for="audience" class="mb-2 block text-sm font-semibold text-slate-800">Target audience</label>
        <select id="audience" name="audience" required class="w-full rounded-xl border border-slate-200 bg-white px-4 py-3">
            @foreach(\App\Models\Announcement::AUDIENCES as $value => $label)
                <option value="{{ $value }}" @selected(old('audience', $announcement->audience) === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="grid gap-5 sm:grid-cols-2">
        <div><label for="starts_at" class="mb-2 block text-sm font-semibold text-slate-800">Display from</label><input type="datetime-local" id="starts_at" name="starts_at" value="{{ old('starts_at', $announcement->starts_at?->format('Y-m-d\TH:i')) }}" required class="w-full rounded-xl border border-slate-200 px-4 py-3"></div>
        <div><label for="expires_at" class="mb-2 block text-sm font-semibold text-slate-800">Expiry (optional)</label><input type="datetime-local" id="expires_at" name="expires_at" value="{{ old('expires_at', $announcement->expires_at?->format('Y-m-d\TH:i')) }}" class="w-full rounded-xl border border-slate-200 px-4 py-3"></div>
    </div>
    <input type="hidden" name="is_active" value="0">
    <label class="flex items-center gap-3 text-sm font-semibold text-slate-800"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $announcement->is_active)) class="rounded border-slate-300 text-blue-600">Publish according to this schedule</label>
</div>
