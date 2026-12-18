<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\StoreCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PrivatizeProductImages extends Command
{
    protected $signature = 'products:privatize-images {--source-disk=public : Legacy disk holding public images} {--dry-run : List work without changing files}';

    protected $description = 'Move legacy product photos to private storage, verifying bytes before removing public copies';

    public function handle(): int
    {
        $sourceName = (string) $this->option('source-disk');
        if ($sourceName === 'private' || ! config("filesystems.disks.{$sourceName}")) {
            $this->error('Choose a configured legacy source disk other than private.');

            return self::FAILURE;
        }

        $source = Storage::disk($sourceName);
        $target = Storage::disk('private');
        $paths = collect($source->allFiles('products'));
        Product::withTrashed()->select('id', 'images')->chunkById(200, function ($products) use (&$paths) {
            foreach ($products as $product) {
                $paths = $paths->merge($product->images ?? []);
            }
        });

        $failed = false;
        foreach ($paths->unique() as $path) {
            try {
                if (! is_string($path) || ! str_starts_with($path, 'products/') || str_contains($path, '..') || str_contains($path, '\\')) {
                    throw new RuntimeException('Nonstandard image path requires manual private import.');
                }
                if (! $source->exists($path)) {
                    if (! $target->exists($path)) {
                        throw new RuntimeException("Missing image: {$path}");
                    }

                    continue;
                }
                if ($this->option('dry-run')) {
                    $this->line("Would privatize {$path}");

                    continue;
                }

                $sourceHash = $this->streamHash($source->readStream($path));
                if (! $target->exists($path)) {
                    $stream = $source->readStream($path);
                    try {
                        if (! is_resource($stream) || ! $target->put($path, $stream)) {
                            throw new RuntimeException("Could not copy {$path}");
                        }
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                }
                if ($this->streamHash($target->readStream($path)) !== $sourceHash) {
                    throw new RuntimeException("Private copy differs; original retained: {$path}");
                }
                if (! $source->delete($path)) {
                    throw new RuntimeException("Copied but could not remove public original: {$path}");
                }
                $this->line("Privatized {$path}");
            } catch (\Throwable $e) {
                $failed = true;
                $this->error($e->getMessage());
            }
        }

        StoreCache::forgetProducts();
        $this->info($this->option('dry-run') ? 'Dry run complete; no files changed.' : 'Image privatization complete. Keep legacy public product URLs blocked at the web server/CDN.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function streamHash(mixed $stream): string
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('Could not open image stream.');
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
