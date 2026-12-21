@php
    $photoProduct = $product ?? null;
    $photoMetadata = $photoProduct?->import_metadata ?? [];
    $candidates = $photoMetadata['photo_candidates'] ?? [];
    $candidatePaths = collect($candidates)->pluck('path')->all();
    $chosen = old('review_photo_hashes', $photoMetadata['selected_photo_hashes'] ?? []);
    if (! is_array($chosen)) $chosen = [];
@endphp
<x-admin.card title="Private product photos">
    <div class="space-y-4 text-sm">
        <p class="text-slate-500">All photos are stored privately. Product deletion or removing a gallery photo does not delete shared source files used by another product.</p>
        @if($photoProduct)
            <div class="grid grid-cols-2 gap-3">
                @foreach($photoProduct->images ?? [] as $index => $path)
                    @unless(in_array($path, $candidatePaths, true))
                        <div class="rounded-xl border border-slate-200 p-2"><img src="{{ $photoProduct->imageUrl($index) }}" alt="Current product photo {{ $index + 1 }}" class="h-32 w-full object-contain"><label class="mt-2 flex gap-2 text-xs"><input type="checkbox" name="remove_existing_images[]" value="{{ $index }}">Remove from this gallery</label></div>
                    @endunless
                @endforeach
            </div>
        @endif
        @if($candidates)
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-amber-950"><p class="font-semibold">Photo matches require admin review</p><p class="mt-1">A group may contain several different parts or shop branding. Select only photos that actually belong to this product. Unselected photos stay private and are never shown to members.</p></div>
            <input type="hidden" name="review_photos_submitted" value="1">
            <div class="grid grid-cols-2 gap-3">
                @foreach($candidates as $candidate)
                    <label class="rounded-xl border border-slate-200 p-2">
                        <img src="{{ route('admin.products.import-photo', ['product' => $photoProduct->id, 'hash' => $candidate['sha256']]) }}" alt="Unverified source photo {{ $loop->iteration }}" loading="lazy" class="h-32 w-full object-contain">
                        <span class="mt-2 flex items-start gap-2 text-xs"><input type="checkbox" name="review_photo_hashes[]" value="{{ $candidate['sha256'] }}" @checked(in_array($candidate['sha256'], $chosen, true))><span>This photo matches this product</span></span>
                        <span class="mt-1 block break-all text-xs text-slate-500">{{ basename($candidate['original_file'] ?? $candidate['path']) }}</span>
                    </label>
                @endforeach
            </div>
            <input type="hidden" name="confirm_import_photos" value="0">
            <label class="flex items-start gap-3"><input type="checkbox" name="confirm_import_photos" value="1" @checked(old('confirm_import_photos', $photoMetadata['photos_confirmed'] ?? false)) class="mt-1 rounded border-slate-300 text-blue-600"><span>I inspected the selected and uploaded photos and confirmed they belong to this product.</span></label>
            @error('confirm_import_photos')<p class="text-red-700">{{ $message }}</p>@enderror
        @endif
        <div><label for="images" class="mb-2 block font-semibold">Upload additional verified photos</label><input type="file" name="images[]" id="images" accept="image/jpeg,image/png,image/gif,image/webp" multiple class="w-full text-sm"><p class="mt-2 text-xs text-slate-500">Up to 20 images per save, 5 MB each. JPEG, PNG, GIF or WebP. Existing photos remain unless removed above.</p></div>
        @error('images')<p class="text-red-700">{{ $message }}</p>@enderror
        @error('review_photo_hashes')<p class="text-red-700">{{ $message }}</p>@enderror
    </div>
</x-admin.card>
