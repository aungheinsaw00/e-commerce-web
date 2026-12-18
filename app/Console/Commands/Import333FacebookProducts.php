<?php

namespace App\Console\Commands;

use App\Services\FacebookProductImportService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class Import333FacebookProducts extends Command
{
    protected $signature = 'products:import-333-facebook {--apply : Create inactive review drafts; otherwise preview only} {--file= : Local JSON import file}';

    protected $description = 'Preview or add supplied 333 Facebook candidates without replacing existing catalog data';

    public function handle(FacebookProductImportService $importer): int
    {
        try {
            $result = $importer->run($this->option('file') ?: database_path('imports/333-facebook-products.json'), (bool) $this->option('apply'));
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
            $this->line(ucfirst($item['action']).': '.$item['sku'].' ? '.$item['name'].(isset($item['reason']) ? ' ('.$item['reason'].')' : ''));
        }
        $this->info(($this->option('apply') ? 'Drafts created: ' : 'Draft candidates: ').$result['created'].'; skipped: '.$result['skipped']);
        $this->line('Candidates remain inactive with unconfirmed price and stock. Review them in Admin > Products > Facebook drafts.');

        return self::SUCCESS;
    }
}
