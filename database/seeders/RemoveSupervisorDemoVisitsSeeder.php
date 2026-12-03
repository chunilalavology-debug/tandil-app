<?php

namespace Database\Seeders;

use App\Support\SupervisorDemoVisitExclusion;
use Illuminate\Database\Seeder;

/**
 * Removes DUMMY-SUP-ASSIGN / SEED-* demo visits and orders from supervisor assignment lists.
 *
 *   php artisan db:seed --class=RemoveSupervisorDemoVisitsSeeder
 *   php artisan supervisor:purge-demo-assignments
 */
class RemoveSupervisorDemoVisitsSeeder extends Seeder
{
    public function run(): void
    {
        $result = SupervisorDemoVisitExclusion::purgeFromDatabase();
        $this->command->info('Deleted '.$result['visits_deleted'].' demo visit(s) and '.$result['orders_deleted'].' seed order(s).');
    }
}