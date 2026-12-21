<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class AdminCatalogueImportTest extends TestCase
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

    private function upload(array $changes = []): UploadedFile
    {
        $image = UploadedFile::fake()->image('photo.jpg', 18, 16);
        $photo = 'photos/Test_Group/12345678901.jpg';
        $source = 'https://www.facebook.com/photo/?fbid=12345678901';
        $row = array_replace([
            'sku' => 'FB333-HTTP-IMPORT', 'name' => 'Admin Import Candidate', 'category_slug' => 'radiators',
            'brand' => null, 'description' => 'Source candidate pending review.', 'compatibility_notes' => 'Unverified fitment.',
            'source' => 'https://www.facebook.com/triplethree333autoparts/posts/test-import',
            'source_photo_links' => [$source], 'photo_group' => 'Test_Group', 'photo_files' => [$photo], 'photo_review_required' => true,
            'price_thb' => null, 'stock_quantity' => null, 'oem_number' => null, 'status' => 'review',
        ], $changes);
        $manifest = ['12345678901' => ['file' => $photo, 'source' => $source, 'width' => 18, 'height' => 16, 'group' => 'Test_Group']];
        $base = tempnam(sys_get_temp_dir(), '333-http-import-');
        $this->assertNotFalse($base);
        $path = $base.'.zip';
        rename($base, $path);
        $this->temporaryFiles[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $this->assertTrue($zip->addFromString('products.json', json_encode([$row], JSON_THROW_ON_ERROR)));
        $this->assertTrue($zip->addFromString('photo_manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $this->assertTrue($zip->addFromString($photo, file_get_contents($image->getRealPath())));
        $this->assertTrue($zip->close());

        return new UploadedFile($path, 'catalogue.zip', 'application/zip', null, true);
    }

    private function preview(?User $admin = null): array
    {
        $admin ??= User::factory()->admin()->create();
        $response = $this->actingAs($admin)->post(route('admin.catalogue-imports.store'), ['action' => 'preview', 'archive' => $this->upload()]);
        $response->assertOk()->assertViewIs('admin.catalogue-imports.create')->assertViewHas('token')->assertSessionHas('catalogue_import');
        $pending = session('catalogue_import');
        $this->assertIsArray($pending);

        return $pending;
    }

    public function test_only_active_administrators_can_view_or_submit_imports(): void
    {
        $create = route('admin.catalogue-imports.create');
        $store = route('admin.catalogue-imports.store');
        $this->get($create)->assertRedirect(route('login'));
        $this->post($store, ['action' => 'preview'])->assertRedirect(route('login'));
        foreach ([User::factory()->create(), User::factory()->activeMember()->create(), User::factory()->admin()->create(['is_active' => false])] as $user) {
            $this->actingAs($user)->get($create)->assertForbidden();
            $this->actingAs($user)->post($store, ['action' => 'preview'])->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create())->get($create)->assertOk()->assertSee('Import Facebook catalogue');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_preview_validates_and_stores_the_archive_privately_without_product_changes(): void
    {
        $this->freezeTime();
        $admin = User::factory()->admin()->create();
        $pending = $this->preview($admin);
        $this->assertSame($admin->id, $pending['user_id']);
        $this->assertTrue(Str::isUuid($pending['ticket']));
        $this->assertSame('imports/'.$pending['ticket'].'.zip', $pending['path']);
        $this->assertSame(hash('sha256', Storage::disk('private')->get($pending['path'])), $pending['sha256']);
        $this->assertSame(now()->addHour()->timestamp, $pending['expires_at']);
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
        $this->assertSame([$pending['path']], Storage::disk('private')->allFiles('imports'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_apply_consumes_the_preview_ticket_and_retains_only_private_drafts_and_audit_source(): void
    {
        $pending = $this->preview();
        $this->post(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertOk()->assertViewHas('applied', true)->assertSessionMissing('catalogue_import');
        $product = Product::sole();
        $this->assertFalse($product->is_active);
        $this->assertSame([], $product->images);
        $this->assertSame('0.00', $product->base_price);
        $this->assertCount(1, $product->import_metadata['photo_candidates']);
        $this->assertCount(1, Storage::disk('private')->allFiles('products'));
        Storage::disk('private')->assertExists($pending['path']);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $before = $product->getAttributes();
        $this->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 1);
        $this->assertSame($before, $product->fresh()->getAttributes());
        $this->assertCount(1, Storage::disk('private')->allFiles('products'));
    }

    public function test_apply_without_a_preview_is_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create())->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_expired_preview_cannot_be_applied(): void
    {
        $pending = $this->preview();
        $this->travel(61)->minutes();
        $this->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
    }

    public function test_an_archive_modified_after_preview_cannot_be_applied(): void
    {
        $pending = $this->preview();
        Storage::disk('private')->append($pending['path'], 'changed after preview');
        $this->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
    }

    public function test_tampered_ticket_or_private_path_cannot_be_used_to_apply(): void
    {
        $pending = $this->preview();
        $this->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $alternate = 'imports/another-private-file.zip';
        Storage::disk('private')->copy($pending['path'], $alternate);
        $pending['path'] = $alternate;
        $this->withSession(['catalogue_import' => $pending])->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
    }

    public function test_preview_is_bound_to_the_administrator_who_uploaded_it(): void
    {
        $pending = $this->preview();
        $otherAdmin = User::factory()->admin()->create();
        $this->actingAs($otherAdmin)->withSession(['catalogue_import' => $pending])
            ->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $pending['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles('products'));
    }

    public function test_a_new_preview_removes_the_previous_temporary_upload_and_invalidates_its_ticket(): void
    {
        $admin = User::factory()->admin()->create();
        $old = $this->preview($admin);
        $pending = $this->preview($admin);
        $this->assertNotSame($old['ticket'], $pending['ticket']);
        Storage::disk('private')->assertMissing($old['path']);
        Storage::disk('private')->assertExists($pending['path']);
        $this->assertSame([$pending['path']], Storage::disk('private')->allFiles('imports'));
        $this->postJson(route('admin.catalogue-imports.store'), ['action' => 'apply', 'ticket' => $old['ticket']])
            ->assertUnprocessable()->assertJsonValidationErrors('archive');
        $this->assertDatabaseCount('products', 0);
    }

    public function test_invalid_archive_preview_cleans_its_upload_and_creates_no_drafts(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson(route('admin.catalogue-imports.store'), ['action' => 'preview', 'archive' => $this->upload(['name' => ''])])
            ->assertUnprocessable()->assertSessionMissing('catalogue_import');
        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
