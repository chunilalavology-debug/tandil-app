<?php

namespace App\Console\Commands;

use App\Support\SupervisorDemoVisitExclusion;
use Illuminate\Console\Command;

class PurgeSupervisorDemoAssignmentsCommand extends Command
{
    protected $signature = 'supervisor:purge-demo-assignments
                            {--dry-run : Count matches only; do not delete}';

    protected $description = 'Remove DUMMY-SUP-ASSIGN / seed orders and visits from supervisor assignment lists';

    public function handle(): int
    {
        if ($this->option('dry-run')) {
            $visitCount = \App\Models\Visit::query()
                ->where(fn ($q) => SupervisorDemoVisitExclusion::whereDemoVisit($q))
                ->count();
            $orderCount = \App\Models\Order::query()
                ->where(fn ($q) => SupervisorDemoVisitExclusion::whereDemoOrder($q))
                ->count();
            $this->info("Demo visits: {$visitCount}, demo seed orders: {$orderCount}");

            return self::SUCCESS;
        }

        $result = SupervisorDemoVisitExclusion::purgeFromDatabase();
        $this->info('Deleted '.$result['visits_deleted'].' visit(s) and '.$result['orders_deleted'].' seed order(s).');

        return self::SUCCESS;
    }
}