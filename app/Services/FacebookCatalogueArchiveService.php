<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\StoreCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class FacebookCatalogueArchiveService
{
    private const MAX_ARCHIVE_BYTES = 50 * 1024 * 1024;

    private const MAX_TOTAL_BYTES = 200 * 1024 * 1024;

    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly FacebookProductImportService $products) {}

    public function run(string $file, bool $apply = false): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Enable the PHP ZIP extension before importing a catalogue.');
        }
        if (! is_file($file) || ! is_readable($file) || filesize($file) > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Choose a readable local ZIP file smaller than 50 MB.');
        }
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('The catalogue is not a valid readable ZIP archive.');
        }
        try {
            [$rows, $photos, $rowPhotos] = $this->inspect($zip);
            $archiveDigest = hash_file('sha256', $file);
            if (! $apply) {
                return $this->process($rows, $photos, $rowPhotos, $archiveDigest, $zip, false);
            }

            return Cache::lock('333-facebook-catalogue-import', 600)->block(10, function () use ($rows, $photos, $rowPhotos, $archiveDigest, $zip) {
                $createdPaths = [];
                try {
                    return DB::transaction(function () use ($rows, $photos, $rowPhotos, $archiveDigest, $zip, &$createdPaths) {
                        return $this->process($rows, $photos, $rowPhotos, $archiveDigest, $zip, true, $createdPaths);
                    });
                } catch (\Throwable $exception) {
                    foreach ($createdPaths as $path) {
                        Storage::disk('private')->delete($path);
                    }
                    throw $exception;
                }
            });
        } finally {
            $zip->close();
        }
    }

    private function inspect(ZipArchive $zip): array
    {
        if ($zip->numFiles < 3 || $zip->numFiles > 3000) {
            throw new RuntimeException('The catalogue must have product data, a photo manifest and no more than 3,000 entries.');
        }
        $entries = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! $stat) {
                throw new RuntimeException('Unreadable ZIP directory entry.');
            }
            $name = $stat['name'];
            $this->safeEntry($name);
            if (isset($entries[$name])) {
                throw new RuntimeException('Duplicate archive entry names are not allowed.');
            }
            $zip->getExternalAttributesIndex($i, $system, $attributes);
            $mode = ($attributes >> 16) & 0xF000;
            if (! in_array($mode, [0, 0x8000, 0x4000], true) || ($stat['encryption_method'] ?? 0) !== 0) {
                throw new RuntimeException('Encrypted entries, symbolic links and special files are not allowed.');
            }
            if ($stat['size'] > self::MAX_FILE_BYTES) {
                throw new RuntimeException('An archive entry exceeds the 10 MB limit.');
            }
            $total += $stat['size'];
            if ($total > self::MAX_TOTAL_BYTES || ($stat['size'] > 1024 * 1024 && $stat['size'] > max(1, $stat['comp_size']) * 200)) {
                throw new RuntimeException('The uncompressed archive or compression ratio exceeds the import limit.');
            }
            $entries[$name] = $stat;
        }
        foreach (['products.json', 'photo_manifest.json'] as $required) {
            if (! isset($entries[$required]) || $entries[$required]['size'] > 2 * 1024 * 1024) {
                throw new RuntimeException('A catalogue requires products.json and photo_manifest.json, each at most 2 MB.');
            }
        }
        try {
            $rows = json_decode($this->bytes($zip, 'products.json'), true, 64, JSON_THROW_ON_ERROR);
            $manifest = json_decode($this->bytes($zip, 'photo_manifest.json'), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('The catalogue JSON is malformed.', 0, $exception);
        }
        if (! is_array($rows) || ! is_array($manifest) || ! $manifest || count($manifest) > 2000) {
            throw new RuntimeException('The catalogue product list or photo manifest has an invalid structure.');
        }
        $this->products->validateRows($rows);
        $photos = [];
        foreach ($manifest as $id => $entry) {
            if (! is_array($entry) || ! preg_match('/\A[0-9]+\z/', (string) $id)) {
                throw new RuntimeException('Photo manifest entries need a numeric Facebook photo reference.');
            }
            $path = $entry['file'] ?? null;
            $this->safePhotoPath($path);
            if (! isset($entries[$path]) || isset($photos[$path]) || ! $this->facebookUrl($entry['source'] ?? null)
                || ! is_string($entry['group'] ?? null) || $entry['group'] === '') {
                throw new RuntimeException('A photo manifest reference is missing, duplicated or invalid.');
            }
            $parts = explode('/', $path);
            if (count($parts) !== 3 || $parts[1] !== $entry['group']) {
                throw new RuntimeException('Photo folders must match their manifest group.');
            }
            $bytes = $this->bytes($zip, $path);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $image = @getimagesizefromstring($bytes);
            $extension = match ($mime) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', default => null,
            };
            if (! $extension || ! $image || ($image['mime'] ?? null) !== $mime
                || $image[0] < 1 || $image[1] < 1 || $image[0] > 12000 || $image[1] > 12000 || $image[0] * $image[1] > 40000000
                || ! is_int($entry['width'] ?? null) || ! is_int($entry['height'] ?? null)
                || $entry['width'] !== $image[0] || $entry['height'] !== $image[1]) {
                throw new RuntimeException('A photo has an invalid image MIME type, size or manifest dimensions.');
            }
            $digest = hash('sha256', $bytes);
            $photos[$path] = [
                'sha256' => $digest, 'path' => 'products/facebook/'.$digest.'.'.$extension,
                'source_url' => $entry['source'], 'original_file' => $path, 'group' => $entry['group'],
            ];
            unset($bytes);
        }
        foreach ($entries as $path => $stat) {
            if (str_starts_with($path, 'photos/') && ! str_ends_with($path, '/') && ! isset($photos[$path])) {
                throw new RuntimeException('Every supplied photo must be declared in the photo manifest.');
            }
        }
        $rowPhotos = [];
        $referenced = [];
        foreach ($rows as $row) {
            if (! is_array($row['photo_files'] ?? null) || ! array_is_list($row['photo_files']) || count($row['photo_files']) < 1 || count($row['photo_files']) > 50
                || ! is_string($row['photo_group'] ?? null)) {
                throw new RuntimeException('Each catalogue product needs a photo group and 1 to 50 photo references.');
            }
            $candidates = [];
            foreach ($row['photo_files'] as $path) {
                $this->safePhotoPath($path);
                if (! isset($photos[$path]) || $photos[$path]['group'] !== $row['photo_group']) {
                    throw new RuntimeException('A product photo is missing or does not match its declared group.');
                }
                $candidates[$photos[$path]['sha256']] = $photos[$path];
                $referenced[$path] = true;
            }
            $rowPhotos[$row['sku']] = array_values($candidates);
        }
        if (count($referenced) !== count($photos)) {
            throw new RuntimeException('Every photo in this import must be referenced by a product candidate.');
        }

        return [$rows, $photos, $rowPhotos];
    }

    private function process(array $rows, array $photos, array $rowPhotos, string $archiveDigest, ZipArchive $zip, bool $apply, array &$createdPaths = []): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'source_photos' => count($photos),
            'unique_photos' => count(array_unique(array_column($photos, 'sha256'))), 'stored_photos' => 0, 'items' => []];
        $seen = [];
        foreach ($rows as $row) {
            $variant = ProductVariant::where('sku', $row['sku'])->first();
            $query = $variant ? Product::withTrashed()->whereKey($variant->product_id) : null;
            $product = $query ? ($apply ? $query->lockForUpdate()->first() : $query->first()) : null;
            $slug = Str::slug($row['name']) ?: Str::lower($row['sku']);
            $reason = null;
            if ($variant && (! $product || $product->trashed() || $product->is_active || ($product->import_metadata['source'] ?? null) !== 'facebook_333')) {
                $reason = 'Existing SKU belongs to an archived, published or unrelated product.';
            } elseif (! $variant && (isset($seen[$slug]) || Product::withTrashed()->where(fn ($q) => $q->where('slug', $slug)->orWhere('name', $row['name']))->exists())) {
                $reason = 'An existing name or slug is preserved without modification.';
            }
            $category = ! $variant ? Category::where('slug', $row['category_slug'])->where('is_active', true)->first() : null;
            if (! $variant && ! $category) {
                $reason ??= 'The supplied category is missing or inactive.';
            }
            if ($reason) {
                $result['skipped']++;
                $result['items'][] = ['sku' => $row['sku'], 'name' => $row['name'], 'action' => 'skipped', 'reason' => $reason];

                continue;
            }
            $seen[$slug] = true;
            $metadata = $product?->import_metadata ?? [];
            $existing = $metadata['photo_candidates'] ?? [];
            $known = array_fill_keys(array_column($existing, 'sha256'), true);
            $incoming = $rowPhotos[$row['sku']];
            $new = array_values(array_filter($incoming, fn ($candidate) => ! isset($known[$candidate['sha256']])));
            if ($product && ! $new) {
                $result['skipped']++;
                $result['items'][] = ['sku' => $row['sku'], 'name' => $product->name, 'action' => 'skipped', 'reason' => 'All photo candidates were already imported.'];

                continue;
            }
            $action = $product ? 'updated' : 'created';
            if ($apply) {
                foreach ($incoming as $candidate) {
                    $disk = Storage::disk('private');
                    if ($disk->exists($candidate['path'])) {
                        $stream = $disk->readStream($candidate['path']);
                        if (! is_resource($stream)) {
                            throw new RuntimeException('A pre-existing private photo could not be read.');
                        }
                        try {
                            $hash = hash_init('sha256');
                            hash_update_stream($hash, $stream);
                            $storedDigest = hash_final($hash);
                        } finally {
                            fclose($stream);
                        }
                        if ($storedDigest !== $candidate['sha256']) {
                            throw new RuntimeException('A pre-existing private photo differs; it was retained unchanged.');
                        }
                    } else {
                        $bytes = $this->bytes($zip, $candidate['original_file']);
                        if (hash('sha256', $bytes) !== $candidate['sha256'] || ! $disk->put($candidate['path'], $bytes, ['visibility' => 'private'])) {
                            throw new RuntimeException('A private photo could not be saved and verified.');
                        }
                        $createdPaths[] = $candidate['path'];
                        $result['stored_photos']++;
                    }
                }
                $product ??= $this->products->createDraft($row, $category, $slug, true);
                $metadata = $product->import_metadata ?? [];
                $metadata['photo_candidates'] = array_merge($metadata['photo_candidates'] ?? [], $new);
                $metadata['photo_review_required'] = true;
                $metadata['photos_confirmed'] = false;
                $metadata['source_photo_links'] = array_values(array_unique(array_merge($metadata['source_photo_links'] ?? [], $row['source_photo_links'] ?? [], array_column($incoming, 'source_url'))));
                $metadata['catalogue_archives'] = array_values(array_unique(array_merge($metadata['catalogue_archives'] ?? [], [$archiveDigest])));
                $product->update(['import_metadata' => $metadata]);
            }
            $result[$action]++;
            $result['items'][] = ['sku' => $row['sku'], 'name' => $product?->name ?? $row['name'], 'action' => $action, 'candidate_photos' => count($incoming), 'review_required' => true];
        }
        if ($apply && ($result['created'] || $result['updated'])) {
            StoreCache::forgetProducts();
            StoreCache::forgetCategories();
        }

        return $result;
    }

    private function bytes(ZipArchive $zip, string $name): string
    {
        $stream = $zip->getStream($name);
        if (! is_resource($stream)) {
            throw new RuntimeException('An archive entry is missing or unreadable.');
        }
        try {
            $bytes = stream_get_contents($stream, self::MAX_FILE_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if (! is_string($bytes) || strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('An archive entry exceeds the import size limit.');
        }

        return $bytes;
    }

    private function safeEntry(string $name): void
    {
        $trimmed = rtrim($name, '/');
        if ($trimmed === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, ':') || str_contains($name, "\0")) {
            throw new RuntimeException('Unsafe archive entry path.');
        }
        foreach (explode('/', $trimmed) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('Unsafe archive entry path.');
            }
        }
    }

    private function safePhotoPath(mixed $path): void
    {
        if (! is_string($path)) {
            throw new RuntimeException('A photo path must be a local archive entry.');
        }
        $this->safeEntry($path);
        if (! str_starts_with($path, 'photos/') || str_ends_with($path, '/')) {
            throw new RuntimeException('Photos must be stored under the archive photos directory.');
        }
    }

    private function facebookUrl(mixed $url): bool
    {
        $parts = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;

        return $parts && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower($parts['host'] ?? ''), ['facebook.com', 'www.facebook.com', 'm.facebook.com'], true)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']);
    }
}
