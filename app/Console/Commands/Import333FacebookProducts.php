<?php

namespace App\Console\Commands;

use App\Services\FacebookCatalogueArchiveService;
use App\Services\FacebookProductImportService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class Import333FacebookProducts extends Command
{
    protected $signature = 'products:import-333-facebook
        {--apply : Save inactive review drafts and private candidate photos}
        {--dry-run : Validate and preview without writing anything (the default)}
        {--file= : Local legacy JSON import file}
        {--archive= : Local catalogue ZIP containing products.json, photo_manifest.json and photos}';

    protected $description = 'Preview or import supplied 333 Facebook drafts and private photos without replacing reviewed data';

    public function handle(FacebookProductImportService $importer, FacebookCatalogueArchiveService $archives): int
    {
        if (($this->option('apply') && $this->option('dry-run')) || ($this->option('file') && $this->option('archive'))) {
            $this->error('Choose either --apply or --dry-run, and either --archive or --file.');

            return self::FAILURE;
        }
        if (! $this->option('apply')) {
            $this->info('DRY RUN: no product records or private files will be changed.');
        }
        try {
            $result = $this->option('archive')
                ? $archives->run($this->option('archive'), (bool) $this->option('apply'))
                : $importer->run($this->option('file') ?: database_path('imports/333-facebook-products.json'), (bool) $this->option('apply'));
        } catch (ValidationException $e) {
            $this->error('Import validation failed. No products were imported.');
            foreach ($e->errors() as $field => $messages) {
                $this->error($field.': '.implode(' ', $messages));
            }

            return self::FAILURE;
        } catch (\Throwable $e) {
            report($e);
            $this->error('Import failed. No products were imported. '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($result['items'] as $item) {
            $this->line(ucfirst($item['action']).': '.$item['sku'].' - '.$item['name'].(isset($item['reason']) ? ' ('.$item['reason'].')' : ''));
        }
        $this->info(($this->option('apply') ? 'Drafts created: ' : 'Draft candidates: ').$result['created'].'; skipped: '.$result['skipped']);
        if (isset($result['updated'])) {
            $this->line('Existing drafts enriched: '.$result['updated'].'; source photos: '.$result['source_photos'].'; unique photos: '.$result['unique_photos'].'; new private files: '.$result['stored_photos']);
        }
        $this->line('Products remain inactive. Review THB price, stock, identity and photo matches in Admin > Products > Facebook drafts.');

        return self::SUCCESS;
    }
}
