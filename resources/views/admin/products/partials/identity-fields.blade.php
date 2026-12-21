@php
    $identityProduct = $product ?? null;
    $compatibilityInput = old('compatibility', $identityProduct?->compatibility ?? []);
    if (is_array($compatibilityInput)) $compatibilityInput = implode("\n", array_filter($compatibilityInput, 'is_string'));
    if (! is_string($compatibilityInput)) $compatibilityInput = '';
    $selectedBrand = old('brand_id', $identityProduct?->brand_id);
    if (! is_scalar($selectedBrand)) $selectedBrand = '';
    $newBrandInput = old('brand_name');
    if (! is_string($newBrandInput)) $newBrandInput = '';
    $oemInput = old('oem_number', $identityProduct?->oem_number);
    if (! is_string($oemInput)) $oemInput = '';
@endphp
<x-admin.card title="Verified product identity">
    <div class="space-y-4 text-sm">
        <p class="text-slate-500">Enter only verified values. A source post's vehicle name is not proof of the part's manufacturer or exact fitment. Leave unknown information blank.</p>
        <div><label for="brand_id" class="mb-1 block font-semibold">Brand</label><select name="brand_id" id="brand_id" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2"><option value="">Unknown / not verified</option>@foreach($brands as $brand)<option value="{{ $brand->id }}" @selected((string) $selectedBrand === (string) $brand->id)>{{ $brand->name }}</option>@endforeach</select></div>
        <div><label for="brand_name" class="mb-1 block font-semibold">New verified brand (optional)</label><input name="brand_name" id="brand_name" maxlength="255" value="{{ $newBrandInput }}" class="w-full rounded-xl border border-slate-200 px-3 py-2"><p class="mt-1 text-xs text-slate-500">Use only if the verified manufacturer is missing above. This creates or reuses that brand when saved.</p></div>
        <div><label for="oem_number" class="mb-1 block font-semibold">Verified OEM number (optional)</label><input name="oem_number" id="oem_number" maxlength="100" value="{{ $oemInput }}" class="w-full rounded-xl border border-slate-200 px-3 py-2"></div>
        <div><label for="compatibility" class="mb-1 block font-semibold">Verified vehicle compatibility (one entry per line)</label><textarea name="compatibility" id="compatibility" rows="4" class="w-full rounded-xl border border-slate-200 px-3 py-2">{{ $compatibilityInput }}</textarea></div>
        <input type="hidden" name="confirm_import_identity" value="0">
        <label class="flex items-start gap-3"><input type="checkbox" name="confirm_import_identity" value="1" @checked(old('confirm_import_identity', $identityProduct?->import_metadata['identity_confirmed'] ?? false)) class="mt-1 rounded border-slate-300 text-blue-600"><span>I reviewed these brand, OEM and vehicle details and left uncertain values blank.</span></label>
        @error('confirm_import_identity')<p class="text-red-700">{{ $message }}</p>@enderror
    </div>
</x-admin.card>
