<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Support\ShopOrderDeletionService;
use Illuminate\Console\Command;

/**
 * Delete one shop order and its vendor mapping / visits / related rows.
 *
 * Example (order 58):
 *   php artisan orders:delete 58 --dry-run
 *   php artisan orders:delete 58 --force
 */
class DeleteOrderByIdCommand extends Command
{
    protected $signature = 'orders:delete
                            {id : Shop order id (e.g. 58)}
                            {--dry-run : Show what would be deleted}
                            {--force : Skip confirmation}';

    protected $description = 'Delete a single shop order (vendor mappings, visits, items, related notifications).';

    public function handle(ShopOrderDeletionService $deletion): int
    {
        $orderId = (int) $this->argument('id');
        if ($orderId <= 0) {
            $this->error('Invalid order id.');

            return self::FAILURE;
        }

        $order = Order::query()->find($orderId);
        if (! $order) {
            $this->error("Order #{$orderId} not found.");

            return self::FAILURE;
        }

        $visitIds = $deletion->visitIdsForOrder($orderId);

        $this->warn("Order #{$orderId}");
        $this->line('  payment_status: '.(string) $order->payment_status);
        $this->line('  order_status: '.(string) $order->order_status);
        $this->line('  total_amount: '.(string) $order->total_amount);
        $this->line('  visits: '.count($visitIds).(count($visitIds) ? ' ['.implode(', ', $visitIds).']' : ''));

        if ($this->option('dry-run')) {
            $this->info('Dry run only — nothing deleted.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Delete order #{$orderId} and related data now?", false)) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        $result = $deletion->deleteOrders([$orderId]);
        $this->info("Deleted order #{$orderId}; visits removed: ".count($result['visit_ids']));

        return self::SUCCESS;
    }
}