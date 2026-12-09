<?php

namespace App\Services\Admin;

use App\Enums\VendorOrderStatus;
use App\Models\AdminProductOrderFulfillment;
use App\Models\AdminProductOrderStatusLog;
use App\Models\Order;
use App\Support\OrderFulfillmentType;
use Illuminate\Support\Facades\DB;

class AdminProductOrderSyncService
{
    public function syncFromOrder(Order $order): void
    {
        if (! $order->isShopOrder()) {
            return;
        }

        $order->loadMissing('items.product.services');

        if (! OrderFulfillmentType::usesPlatformCheckoutWorkflow($order)) {
            return;
        }

        $title = $this->productTitle($order);

        DB::transaction(function () use ($order, $title) {
            $fulfillment = AdminProductOrderFulfillment::query()->firstOrNew([
                'order_id' => $order->id,
            ]);

            $isNew = ! $fulfillment->exists;

            if ($isNew) {
                $fulfillment->status = VendorOrderStatus::Pending->value;
            }

            if ($title !== null) {
                $fulfillment->product_title = $title;
            }

            $fulfillment->save();

            if ($isNew) {
                AdminProductOrderStatusLog::create([
                    'admin_product_order_fulfillment_id' => $fulfillment->id,
                    'status' => VendorOrderStatus::Pending->value,
                    'changed_by' => null,
                    'note' => 'Instant admin catalog order placed.',
                ]);
            }
        });
    }

    private function productTitle(Order $order): ?string
    {
        $titles = [];
        foreach ($order->items as $item) {
            if (! OrderFulfillmentType::isPlatformCheckoutProduct($item->product)) {
                continue;
            }
            $name = trim((string) ($item->product_name ?: $item->product?->name ?: ''));
            if ($name !== '') {
                $titles[$name] = true;
            }
        }

        if ($titles === []) {
            return null;
        }

        $label = implode(', ', array_keys($titles));

        return str_contains($label, '(Admin)') ? $label : $label.' (Admin)';
    }
}