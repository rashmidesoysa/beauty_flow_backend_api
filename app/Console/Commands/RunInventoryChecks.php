<?php

namespace App\Console\Commands;

use App\Services\AlertService;
use App\Services\InventoryService;
use Illuminate\Console\Command;

class RunInventoryChecks extends Command
{
    protected $signature = 'inventory:check';

    protected $description = 'Write off expired batches and raise low-stock / near-expiry alerts (scheduled daily)';

    public function handle(InventoryService $inventory, AlertService $alerts): int
    {
        $expired = $inventory->writeOffExpired();
        $alerts->recordExpired($expired);
        $result = $alerts->scanAll();

        $this->info("Expired batches written off: {$expired->count()}");
        $this->info("New stock alerts: {$result['stock_alerts']}, new expiry alerts: {$result['expiry_alerts']}");

        return self::SUCCESS;
    }
}
