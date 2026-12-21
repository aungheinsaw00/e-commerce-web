<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\FacebookCatalogueArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class FacebookCatalogueArchiveTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('private');
        Storage::fake('public');
        Category::factory()->create(['name' => 'Radiators', 'slug' => 'radiators']);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    private function row(array $changes = []): array
    {
        return array_replace([
            'sku' => 'FB333-ARCHIVE-ONE', 'name' => 'Archive Radiator Candidate',
            'category_slug' => 'radiators', 'brand' => null,
            'description' => 'Supplied catalogue candidate, pending shop review.',
            'compatibility_notes' => 'Exact engine, year and fitment require confirmation.',
            'source' => 'https://www.facebook.com/triplethree333autoparts/posts/archive-source',
            'source_photo_links' => ['https://www.facebook.com/photo/?fbid=12345678901', 'https://www.facebook.com/photo/?fbid=12345678902'],
            'photo_group' => 'Test_Group',
            'photo_files' => ['photos/Test_Group/12345678901.jpg', 'photos/Test_Group/12345678902.jpg'],
            'photo_review_required' => true,
            'price_thb' => null, 'stock_quantity' => null, 'oem_number' => null, 'status' => 'review',
        ], $changes);
    }

    private function photos(): array
    {
        $first = UploadedFile::fake()->image('first.jpg', 24, 24);
        $second = UploadedFile::fake()->image('second.jpg', 28, 22);

        return [
            'photos/Test_Group/12345678901.jpg' => file_get_contents($first->getRealPath()),
            'photos/Test_Group/12345678902.jpg' => file_get_contents($second->getRealPath()),
        ];
    }

    private function manifest(array $photos): array
    {
        $manifest = [];
        foreach ($photos as $file => $bytes) {
            $dimensions = getimagesizefromstring($bytes);
            $id = pathinfo($file, PATHINFO_FILENAME);
            $manifest[$id] = [
                'file' => $file, 'source' => 'https://www.facebook.com/photo/?fbid='.$id,
                'width' => $dimensions[0], 'height' => $dimensions[1], 'group' => 'Test_Group',
            ];
        }

        return $manifest;
    }

    private function archive(?array $rows = null, ?array $photos = null, ?array $manifest = null, array $overrides = [], array $remove = [], ?string $symlink = null): string
    {
        $photos ??= $this->photos();
        $manifest ??= $this->manifest($photos);
        $contents = array_replace([
            'products.json' => json_encode($rows ?? [$this->row()], JSON_THROW_ON_ERROR),
            'photo_manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'README.txt' => 'This fixture is test data. Embedded executable instructions must not run.',
        ], $photos, $overrides);
        foreach ($remove as $file) {
            unset($contents[$file]);
        }
        $base = tempnam(sys_get_temp_dir(), '333-photo-archive-');
        $this->assertNotFalse($base);
        $path = $base.'.zip';
        rename($base, $path);
        $this->temporaryFiles[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($contents as $file => $bytes) {
            $this->assertTrue($zip->addFromString($file, $bytes));
        }
        if ($symlink !== null) {
            $this->assertTrue($zip->addFromString($symlink, '../../outside.jpg'));
            $this->assertTrue($zip->setExternalAttributesName($symlink, ZipArchive::OPSYS_UNIX, 0120777 << 16));
        }
        $this->assertTrue($zip->close());

        return $path;
    }

    private function apply(string $file, bool $apply = true): array
    {
        return app(FacebookCatalogueArchiveService::class)->run($file, $apply);
    }

    private function assertRejectedWithoutWrites(string $file): void
    {
        $caught = null;
        try {
            $this->apply($file);
        } catch (\Throwable $exception) {
            $caught = $exception;
        }
        $this->assertNotNull($caught, 'Unsafe or incomplete archives must be rejected.');
        $this->assertNotInstanceOf(\Error::class, $caught, 'A programming error must not be mistaken for validation.');
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventories', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_archive_dry_run_validates_photos_without_database_or_storage_writes(): void
    {
        $result = $this->apply($this->archive(), false);
        $this->assertSame(2, $result['source_photos']);
        $this->assertSame(2, $result['unique_photos']);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventories', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_apply_creates_inactive_draft_with_private_candidate_photos_and_no_invented_sales_facts(): void
    {
        $photos = $this->photos();
        $brand = Brand::create(['name' => 'Unverified Source Brand', 'slug' => 'unverified-source-brand']);
        $row = $this->row(['brand' => $brand->name]);
        $result = $this->apply($this->archive([$row], $photos));
        $product = Product::sole();
        $variant = $product->variants()->sole();
        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['stored_photos']);
        $this->assertSame(0, $result['updated']);
        $this->assertFalse($product->is_active);
        $this->assertSame('0.00', $product->base_price);
        $this->assertSame([], $product->images);
        $this->assertNull($product->brand_id);
        $this->assertNull($product->oem_number);
        $this->assertEmpty($product->compatibility);
        $this->assertSame(0, $variant->inventory->stock_quantity);
        $this->assertSame(0, $variant->inventory->reserved_quantity);
        $this->assertSame($row['source'], $product->import_metadata['source_url']);
        $this->assertTrue($product->import_metadata['photo_review_required']);
        $this->assertFalse($product->import_metadata['photos_confirmed']);
        $candidates = $product->import_metadata['photo_candidates'];
        $this->assertCount(2, $candidates);
        foreach ($candidates as $candidate) {
            $this->assertSame(hash('sha256', $photos[$candidate['original_file']]), $candidate['sha256']);
            $this->assertSame('products/facebook/'.$candidate['sha256'].'.jpg', $candidate['path']);
            $this->assertSame($photos[$candidate['original_file']], Storage::disk('private')->get($candidate['path']));
            $this->assertStringStartsWith('https://www.facebook.com/photo/', $candidate['source_url']);
        }
        $this->assertCount(2, Storage::disk('private')->allFiles('products'));
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertArrayNotHasKey('import_metadata', $product->toArray());
        $this->assertArrayNotHasKey('images', $product->toArray());
        $this->get(route('products.show', $product))->assertNotFound();
    }

    public function test_shared_group_photos_are_stored_once_and_linked_as_unconfirmed_candidates(): void
    {
        $rows = [$this->row(), $this->row(['sku' => 'FB333-ARCHIVE-TWO', 'name' => 'Another Grouped Part'])];
        $result = $this->apply($this->archive($rows));
        $products = Product::orderBy('id')->get();
        $this->assertSame(2, $result['created']);
        $this->assertSame(2, $result['source_photos']);
        $this->assertSame(2, $result['stored_photos']);
        $this->assertCount(2, Storage::disk('private')->allFiles('products'));
        $this->assertSame(array_column($products[0]->import_metadata['photo_candidates'], 'path'), array_column($products[1]->import_metadata['photo_candidates'], 'path'));
        $this->assertFalse($products[0]->import_metadata['photos_confirmed']);
        $this->assertFalse($products[1]->import_metadata['photos_confirmed']);
    }

    public function test_identical_photo_content_under_different_source_names_is_stored_once(): void
    {
        $photos = $this->photos();
        $photos['photos/Test_Group/12345678902.jpg'] = $photos['photos/Test_Group/12345678901.jpg'];
        $result = $this->apply($this->archive(photos: $photos));
        $this->assertSame(2, $result['source_photos']);
        $this->assertSame(1, $result['unique_photos']);
        $this->assertSame(1, $result['stored_photos']);
        $this->assertCount(1, Storage::disk('private')->allFiles('products'));
        $this->assertCount(1, Product::sole()->import_metadata['photo_candidates']);
    }

    public function test_repeated_archive_import_is_idempotent_and_does_not_rewrite_review_edits(): void
    {
        $path = $this->archive();
        $this->apply($path);
        $product = Product::sole();
        $metadata = $product->import_metadata;
        $metadata['price_confirmed'] = true;
        $product->update(['base_price' => 123.45, 'description' => 'An admin corrected this description.', 'import_metadata' => $metadata]);
        $product->variants()->sole()->inventory->update(['stock_quantity' => 7, 'reserved_quantity' => 2]);
        $before = $product->fresh()->getAttributes();
        $this->travel(2)->days();
        $result = $this->apply($path);
        $this->assertSame(0, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['stored_photos']);
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_variants', 1);
        $this->assertSame(7, $product->variants()->sole()->inventory->fresh()->stock_quantity);
        $this->assertSame(2, $product->variants()->sole()->inventory->fresh()->reserved_quantity);
        $this->assertCount(2, Storage::disk('private')->allFiles('products'));
    }

    public function test_existing_owned_inactive_drafts_receive_only_missing_photo_metadata(): void
    {
        $row = $this->row();
        $category = Category::where('slug', 'radiators')->sole();
        $manualFile = UploadedFile::fake()->image('manual.jpg', 17, 19);
        $manualBytes = file_get_contents($manualFile->getRealPath());
        Storage::disk('private')->put('products/admin-manual.jpg', $manualBytes);
        $product = Product::factory()->create([
            'category_id' => $category->id, 'name' => 'Admin corrected display name', 'description' => 'Admin description',
            'base_price' => 55, 'is_active' => false, 'images' => ['products/admin-manual.jpg'],
            'import_metadata' => ['source' => 'facebook_333', 'source_url' => $row['source'], 'price_confirmed' => true, 'stock_confirmed' => true],
        ]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'sku' => $row['sku']]);
        $inventory = Inventory::factory()->create(['variant_id' => $variant->id, 'stock_quantity' => 8, 'reserved_quantity' => 2]);
        $before = $product->fresh()->getAttributes();
        $result = $this->apply($this->archive());
        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['updated']);
        $product->refresh();
        foreach (['name', 'slug', 'description', 'base_price', 'category_id', 'brand_id', 'compatibility', 'images', 'is_active'] as $field) {
            $this->assertSame($before[$field] ?? null, $product->getAttributes()[$field] ?? null);
        }
        $this->assertTrue($product->import_metadata['price_confirmed']);
        $this->assertTrue($product->import_metadata['stock_confirmed']);
        $this->assertCount(2, $product->import_metadata['photo_candidates']);
        $this->assertSame(8, $inventory->fresh()->stock_quantity);
        $this->assertSame(2, $inventory->fresh()->reserved_quantity);
        $this->assertSame($manualBytes, Storage::disk('private')->get('products/admin-manual.jpg'));
        $this->assertDatabaseCount('products', 1);
    }

    public function test_unrelated_collisions_archived_products_and_published_imports_are_untouched(): void
    {
        $category = Category::where('slug', 'radiators')->sole();
        $unrelated = Product::factory()->create(['category_id' => $category->id]);
        ProductVariant::factory()->create(['product_id' => $unrelated->id, 'sku' => 'FB333-ARCHIVE-ONE']);
        $named = Product::factory()->create(['category_id' => $category->id, 'name' => 'Already Existing Name']);
        $published = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'import_metadata' => ['source' => 'facebook_333']]);
        ProductVariant::factory()->create(['product_id' => $published->id, 'sku' => 'FB333-PUBLISHED']);
        $archived = Product::factory()->create(['category_id' => $category->id, 'is_active' => false, 'import_metadata' => ['source' => 'facebook_333']]);
        ProductVariant::factory()->create(['product_id' => $archived->id, 'sku' => 'FB333-ARCHIVED']);
        $archived->delete();
        $rows = [
            $this->row(),
            $this->row(['sku' => 'FB333-NAME', 'name' => $named->name]),
            $this->row(['sku' => 'FB333-PUBLISHED', 'name' => $published->name]),
            $this->row(['sku' => 'FB333-ARCHIVED', 'name' => $archived->name]),
        ];
        $before = Product::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();
        $result = $this->apply($this->archive($rows));
        $this->assertSame(0, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(4, $result['skipped']);
        $this->assertSame($before, Product::withTrashed()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
    }

    public function test_invalid_product_row_rejects_the_whole_archive_before_writes(): void
    {
        $this->assertRejectedWithoutWrites($this->archive([$this->row(), $this->row(['sku' => 'FB333-BAD', 'name' => ''])]));
    }

    public function test_malformed_json_or_missing_manifest_rejects_the_archive(): void
    {
        $this->assertRejectedWithoutWrites($this->archive(overrides: ['products.json' => '{bad json']));
        $this->assertRejectedWithoutWrites($this->archive(remove: ['photo_manifest.json']));
    }

    public function test_missing_referenced_photo_is_rejected_before_any_import(): void
    {
        $this->assertRejectedWithoutWrites($this->archive(remove: ['photos/Test_Group/12345678902.jpg']));
    }

    public function test_manifest_dimensions_group_and_source_must_match_validated_files(): void
    {
        $photos = $this->photos();
        $manifest = $this->manifest($photos);
        $wrongSize = $manifest;
        $wrongSize['12345678901']['width'] = 999;
        $this->assertRejectedWithoutWrites($this->archive(photos: $photos, manifest: $wrongSize));
        $wrongGroup = $manifest;
        $wrongGroup['12345678901']['group'] = 'Different_Group';
        $this->assertRejectedWithoutWrites($this->archive(photos: $photos, manifest: $wrongGroup));
        $foreignSource = $manifest;
        $foreignSource['12345678901']['source'] = 'https://www.facebook.com.evil.example/photo';
        $this->assertRejectedWithoutWrites($this->archive(photos: $photos, manifest: $foreignSource));
    }

    public function test_non_image_payload_in_a_jpeg_entry_is_rejected(): void
    {
        $this->assertRejectedWithoutWrites($this->archive(overrides: ['photos/Test_Group/12345678902.jpg' => '<?php echo "not an image";']));
    }

    public function test_archive_paths_cannot_escape_storage_or_use_windows_separators(): void
    {
        foreach (['../outside.php', '/absolute/file.jpg', 'photos\\Test_Group\\escape.jpg'] as $entry) {
            $this->assertRejectedWithoutWrites($this->archive(overrides: [$entry => 'untrusted payload']));
        }
    }

    public function test_archive_symlinks_are_rejected_without_writes(): void
    {
        $this->assertRejectedWithoutWrites($this->archive(symlink: 'photos/Test_Group/link.jpg'));
    }

    public function test_duplicate_zip_entry_names_are_rejected_before_import(): void
    {
        $file = $this->archive(overrides: ['README.two' => 'An extra archive entry with the same length name.']);
        $bytes = file_get_contents($file);
        $bytes = str_replace('README.two', 'README.txt', $bytes, $replacements);
        $this->assertSame(2, $replacements, 'Replace both local and central directory names without changing ZIP offsets.');
        file_put_contents($file, $bytes);
        $this->assertRejectedWithoutWrites($file);
    }

    public function test_encrypted_zip_entries_are_rejected_before_import(): void
    {
        $file = $this->archive();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file));
        $this->assertTrue($zip->setPassword('fixture-password'));
        $this->assertTrue($zip->setEncryptionName('photos/Test_Group/12345678901.jpg', ZipArchive::EM_AES_256));
        $this->assertTrue($zip->close());
        $this->assertRejectedWithoutWrites($file);
    }

    public function test_oversized_and_excessively_compressed_entries_are_rejected_before_import(): void
    {
        $this->assertRejectedWithoutWrites($this->archive(overrides: ['oversized.bin' => str_repeat('x', 10 * 1024 * 1024 + 1)]));
        $this->assertRejectedWithoutWrites($this->archive(overrides: ['compressed.bin' => str_repeat('x', 2 * 1024 * 1024)]));
    }

    public function test_undeclared_photos_and_unknown_or_unused_references_are_rejected(): void
    {
        $photos = $this->photos();
        $this->assertRejectedWithoutWrites($this->archive(photos: $photos, overrides: ['photos/Test_Group/12345678903.jpg' => reset($photos)]));
        $this->assertRejectedWithoutWrites($this->archive([$this->row(['photo_files' => ['photos/Test_Group/12345678999.jpg']])], $photos));
        $this->assertRejectedWithoutWrites($this->archive([$this->row(['photo_files' => ['photos/Test_Group/12345678901.jpg']])], $photos));
    }

    public function test_database_failure_rolls_back_drafts_and_removes_only_new_photo_files(): void
    {
        $photos = $this->photos();
        $first = reset($photos);
        $existingPath = 'products/facebook/'.hash('sha256', $first).'.jpg';
        Storage::disk('private')->put($existingPath, $first);
        ProductVariant::creating(function (ProductVariant $variant) {
            if ($variant->sku === 'FB333-ARCHIVE-TWO') {
                throw new \RuntimeException('Synthetic database write failure.');
            }
        });
        $file = $this->archive([$this->row(), $this->row(['sku' => 'FB333-ARCHIVE-TWO', 'name' => 'Second Part'])], $photos);
        $caught = null;
        try {
            $this->apply($file);
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }
        $this->assertNotNull($caught);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertDatabaseCount('inventories', 0);
        $this->assertSame([$existingPath], Storage::disk('private')->allFiles('products'));
        $this->assertSame($first, Storage::disk('private')->get($existingPath));
    }

    public function test_conflicting_existing_private_file_is_not_overwritten(): void
    {
        $photos = $this->photos();
        $path = 'products/facebook/'.hash('sha256', reset($photos)).'.jpg';
        Storage::disk('private')->put($path, 'retained conflicting original');
        $caught = null;
        try {
            $this->apply($this->archive(photos: $photos));
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }
        $this->assertNotNull($caught);
        $this->assertDatabaseCount('products', 0);
        $this->assertSame('retained conflicting original', Storage::disk('private')->get($path));
        $this->assertSame([$path], Storage::disk('private')->allFiles('products'));
    }

    public function test_artisan_archive_dry_run_and_apply_options_are_supported_without_implicit_publishing(): void
    {
        $archive = $this->archive();
        $this->artisan('products:import-333-facebook', ['--archive' => $archive, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
        $this->artisan('products:import-333-facebook', ['--archive' => $archive, '--dry-run' => true, '--apply' => true])->assertFailed();
        $this->assertDatabaseCount('products', 0);
        $this->artisan('products:import-333-facebook', ['--archive' => $archive, '--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('products', 1);
        $this->assertFalse(Product::sole()->is_active);
    }

    public function test_imported_candidate_photos_require_an_active_admin_and_never_use_public_storage(): void
    {
        $this->apply($this->archive());
        $product = Product::sole();
        $candidate = $product->import_metadata['photo_candidates'][0];
        $url = route('admin.products.import-photo', ['product' => $product->id, 'hash' => $candidate['sha256']]);
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->activeMember()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $response = $this->actingAs(User::factory()->admin()->create())->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_historical_source_links_can_include_a_photo_that_was_not_downloaded(): void
    {
        $missingSource = 'https://www.facebook.com/photo/?fbid=12345678999';
        $row = $this->row();
        $row['source_photo_links'][] = $missingSource;
        $result = $this->apply($this->archive([$row]));
        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['source_photos']);
        $product = Product::sole();
        $this->assertCount(2, $product->import_metadata['photo_candidates']);
        $this->assertContains($missingSource, $product->import_metadata['source_photo_links']);
    }
}
