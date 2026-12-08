<?php

namespace App\Console\Commands;

use App\Services\InventoryService;
use Illuminate\Console\Command;

class ReconcileStock extends Command
{
    protected $signature = 'inventory:reconcile {--fix : Correct cached stock and post ledger corrections}';

    protected $description = 'Compare cached stock, batch quantities and the movement ledger for every item';

    public function handle(InventoryService $inventory): int
    {
        $rows = $inventory->reconcile((bool) $this->option('fix'));

        if (! $rows) {
            $this->info('Stock is fully reconciled.');

            return self::SUCCESS;
        }

        $this->table(['Item ID', 'Code', 'Name', 'Cached', 'Batches', 'Ledger'], array_map(fn ($r) => array_values($r), $rows));
        $this->warn(count($rows).' discrepancy(ies) '.($this->option('fix') ? 'corrected.' : 'found. Re-run with --fix to correct.'));

        return self::SUCCESS;
    }
}
