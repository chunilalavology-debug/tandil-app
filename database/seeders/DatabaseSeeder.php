<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Default `php artisan db:seed` does NOT run destructive seeders (no user/vendor/product wipes).
     *
     * Run only what you need, for example:
     *   php artisan db:seed --class=SafeAppendServiceOrderSeeder
     *   php artisan db:seed --class=RemoveSupervisorDemoVisitsSeeder
     *   php artisan db:seed --class=AdminAbuDhabiBananaOrderSeeder
     *
     * AVOID on shared/staging DB:
     *   FixedUsersOnlySeeder, CustomUsersSeeder, ServicesCategoriesAndProductsSeeder,
     *   SampleDataSeeder, ResetVisitsAndSeedDummyJobsSeeder, VendorDemoOrdersCleanupSeeder
     */
    public function run(): void
    {
        $this->command->warn('DatabaseSeeder: no automatic seeders (data-safe default).');
        $this->command->info('To add one order without deleting anything:');
        $this->command->info('  php artisan db:seed --class=SafeAppendServiceOrderSeeder');
    }
}