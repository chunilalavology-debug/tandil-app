<?php

namespace App\Support;

use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Report;
use App\Models\Review;
use App\Models\VendorOrderMapping;
use App\Models\VendorOrderStatusLog;
use App\Models\Visit;
use App\Models\VisitOffer;
use App\Models\VisitPhoto;
use App\Models\VisitSupervisorDecline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permanently delete shop orders and all supervisor/vendor job cards tied to them.
 */
final class ShopOrderDeletionService
{
    /**
     * @param  list<int>  $orderIds
     * @return array{orders_deleted: int, visit_ids: list<int>}
     */
    public function deleteOrders(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), fn ($id) => $id > 0)));
        if ($orderIds === []) {
            return ['orders_deleted' => 0, 'visit_ids' => []];
        }

        $allVisitIds = [];

        DB::transaction(function () use ($orderIds, &$allVisitIds) {
            foreach ($orderIds as $orderId) {
                $visitIds = $this->visitIdsForOrder($orderId);
                $allVisitIds = [...$allVisitIds, ...$visitIds];
                $this->deleteVisits($visitIds);
                $this->deleteVendorMappingsForOrder($orderId);
                $this->deleteMiscOrderRows($orderId);

                if (Schema::hasTable('order_items')) {
                    OrderItem::query()->where('order_id', $orderId)->delete();
                }

                Order::query()->whereKey($orderId)->delete();
            }
        });

        return [
            'orders_deleted' => count($orderIds),
            'visit_ids' => array_values(array_unique($allVisitIds)),
        ];
    }

    /**
     * Visits whose order row was deleted but the visit/job card remained.
     *
     * @return int Number of visits removed
     */
    public function purgeOrphanShopVisits(): int
    {
        $ids = Visit::query()
            ->where(function ($q) {
                $q->where(function ($missing) {
                    $missing->whereNotNull('order_id')->whereDoesntHave('order');
                })->orWhere(function ($ghost) {
                    $ghost->where('notes', 'like', '%[SHOP-ORDER:%')
                        ->where(function ($noOrder) {
                            $noOrder->whereNull('order_id')->orWhereDoesntHave('order');
                        });
                });
            })
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        $this->deleteVisits($ids);

        return count($ids);
    }

    /**
     * @return list<int>
     */
    public function visitIdsForOrder(int $orderId): array
    {
        $itemIds = OrderItem::query()->where('order_id', $orderId)->pluck('id')->all();

        return Visit::query()
            ->where(function ($q) use ($orderId, $itemIds) {
                $q->where('order_id', $orderId);
                $q->orWhere('notes', 'like', '%[SHOP-ORDER:'.$orderId.']%');
                if ($itemIds !== []) {
                    $q->orWhereIn('order_item_id', $itemIds);
                }
            })
            ->pluck('id')
            ->all();
    }

    /**
     * @param  list<int>  $visitIds
     */
    private function deleteVisits(array $visitIds): void
    {
        if ($visitIds === []) {
            return;
        }

        if (Schema::hasTable('visit_supervisor_declines')) {
            VisitSupervisorDecline::query()->whereIn('visit_id', $visitIds)->delete();
        }
        if (Schema::hasTable('visit_photos')) {
            VisitPhoto::query()->whereIn('visit_id', $visitIds)->delete();
        }
        if (Schema::hasTable('visit_offers')) {
            VisitOffer::query()->whereIn('visit_id', $visitIds)->delete();
        }
        if (Schema::hasTable('reports')) {
            Report::query()->whereIn('visit_id', $visitIds)->delete();
        }
        if (Schema::hasTable('complaints')) {
            Complaint::query()->whereIn('visit_id', $visitIds)->delete();
        }

        Visit::query()->whereIn('id', $visitIds)->delete();
    }

    private function deleteVendorMappingsForOrder(int $orderId): void
    {
        $mappingIds = VendorOrderMapping::query()
            ->where('order_id', $orderId)
            ->pluck('id')
            ->all();

        if ($mappingIds === []) {
            return;
        }

        if (Schema::hasTable('vendor_order_status_logs')) {
            VendorOrderStatusLog::query()
                ->whereIn('vendor_order_mapping_id', $mappingIds)
                ->delete();
        }

        VendorOrderMapping::query()->whereIn('id', $mappingIds)->delete();
    }

    private function deleteMiscOrderRows(int $orderId): void
    {
        if (Schema::hasTable('reviews') && Schema::hasColumn('reviews', 'order_id')) {
            Review::query()->where('order_id', $orderId)->delete();
        }

        if (Schema::hasTable('wallet_credits') && Schema::hasColumn('wallet_credits', 'order_id')) {
            DB::table('wallet_credits')->where('order_id', $orderId)->update(['order_id' => null]);
        }

        if (Schema::hasTable('notifications')) {
            DB::table('notifications')
                ->where(function ($q) use ($orderId) {
                    $q->where('data', 'like', '%"order_id":'.$orderId.'%')
                        ->orWhere('data', 'like', '%"order_id": '.$orderId.'%');
                })
                ->delete();
        }
    }
}