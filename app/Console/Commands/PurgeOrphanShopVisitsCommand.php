<?php

namespace App\Console\Commands;

use App\Support\ShopOrderDeletionService;
use Illuminate\Console\Command;

class PurgeOrphanShopVisitsCommand extends Command
{
    protected $signature = 'visits:purge-orphan-shop-orders
                            {--dry-run : Count only}';

    protected $description = 'Delete job cards (visits) whose shop order was removed without cascading delete';

    public function handle(ShopOrderDeletionService $deletion): int
    {
        if ($this->option('dry-run')) {
            $count = \App\Models\Visit::query()
                ->whereNotNull('order_id')
                ->whereDoesntHave('order')
                ->count();
            $this->info("Orphan shop visits: {$count}");

            return self::SUCCESS;
        }

        $deleted = $deletion->purgeOrphanShopVisits();
        $this->info("Deleted {$deleted} orphan visit(s).");

        return self::SUCCESS;
    }
}