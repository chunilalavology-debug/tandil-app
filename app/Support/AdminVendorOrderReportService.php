<?php

namespace App\Support;

use App\Models\Order;
use App\Models\VendorOrderMapping;
use App\Services\Vendor\VendorOrderService;
use Illuminate\Support\Collection;

/**
 * Admin Reports tab for vendor simple-product orders (same payload as vendor Order Summary / invoice PDF).
 */
final class AdminVendorOrderReportService
{
    public function __construct(
        private readonly VendorOrderService $vendorOrders,
    ) {}

    /**
     * @return Collection<int, VendorOrderMapping>
     */
    public function productMappingsForOrder(Order $order): Collection
    {
        $order->loadMissing([
            'vendorMappings.vendor.profile',
            'vendorMappings.order.user',
            'vendorMappings.order.shippingAddress',
            'vendorMappings.order.items.product.services',
        ]);

        return $order->vendorMappings
            ->filter(fn (VendorOrderMapping $mapping) => $this->vendorOrders->mappingFulfillmentType($mapping) !== OrderFulfillmentType::SERVICE)
            ->values();
    }

    public function resolveMapping(Order $order, ?int $vendorOrderMappingId = null): ?VendorOrderMapping
    {
        $mappings = $this->productMappingsForOrder($order);
        if ($mappings->isEmpty()) {
            return null;
        }

        if ($vendorOrderMappingId !== null && $vendorOrderMappingId > 0) {
            return $mappings->firstWhere('id', $vendorOrderMappingId)
                ?? VendorOrderMapping::query()
                    ->where('order_id', $order->id)
                    ->whereKey($vendorOrderMappingId)
                    ->with(['vendor.profile', 'order.user', 'order.shippingAddress', 'order.items.product'])
                    ->first();
        }

        return $mappings->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function formatSummaries(Order $order): array
    {
        return $this->productMappingsForOrder($order)
            ->map(fn (VendorOrderMapping $mapping) => $this->formatSummaryBlock($order, $mapping))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function formatSummaryBlock(Order $order, VendorOrderMapping $mapping): array
    {
        $detail = $this->vendorOrders->formatDetail($mapping);
        $vendor = $mapping->vendor;
        $businessName = $vendor?->profile?->business_name
            ?? $vendor?->profile?->store_name
            ?? $vendor?->user?->name
            ?? 'Vendor';

        $orderId = (int) $order->id;
        $mappingId = (int) $mapping->id;

        return [
            'vendor_order_mapping_id' => $mappingId,
            'vendor_id' => (int) $mapping->vendor_id,
            'vendor_name' => $businessName,
            'fulfillment_type' => OrderFulfillmentType::PRODUCT,
            'document_title' => 'Order Summary',
            'summary' => $detail,
            'order_information' => [
                'order_date' => $detail['order_date_display'] ?? $detail['order_date'] ?? null,
                'delivery_date' => $detail['delivery_date_display'] ?? $detail['delivery_date_label'] ?? null,
                'payment_method' => $detail['payment_method'] ?? null,
                'payment_status' => $detail['payment_status'] ?? null,
                'tracking_number' => $detail['tracking_number'] ?? null,
            ],
            'customer' => $detail['customer'] ?? null,
            'products' => $detail['products'] ?? [],
            'totals' => [
                'currency' => $detail['currency'] ?? strtoupper((string) config('shop.currency', 'AED')),
                'subtotal' => $detail['subtotal'] ?? null,
                'tax_amount' => $detail['tax_amount'] ?? null,
                'shipping_amount' => $detail['shipping_amount'] ?? null,
                'total_amount' => $detail['total_amount'] ?? null,
                'total_amount_label' => $detail['total_amount_label'] ?? null,
            ],
            'documents' => [
                'order_summary_pdf' => '/api/admin/orders/'.$orderId.'/reports/vendor-order-summary?'
                    .http_build_query(['vendor_order_mapping_id' => $mappingId, 'type' => 'order']),
                'invoice_pdf' => '/api/admin/orders/'.$orderId.'/reports/vendor-order-summary?'
                    .http_build_query(['vendor_order_mapping_id' => $mappingId, 'type' => 'invoice']),
            ],
        ];
    }

    /**
     * Platform catalog checkout (no vendor mapping) — lightweight summary for admin Reports tab.
     *
     * @return array<string, mixed>|null
     */
    public function platformCheckoutSummary(Order $order): ?array
    {
        if (! OrderFulfillmentType::usesPlatformCheckoutWorkflow($order)) {
            return null;
        }

        $order->loadMissing(['user', 'shippingAddress', 'items.product']);
        $currency = strtoupper((string) config('shop.currency', 'AED'));
        $ship = $order->getShippingAddressForApi() ?? [];

        $products = $order->items->map(function ($item) use ($currency) {
            $line = (float) $item->subtotal;

            return [
                'name' => $item->product_name ?? $item->product?->name ?? 'Product',
                'qty' => (int) $item->quantity,
                'unit_price_label' => $currency.' '.number_format((float) $item->price, 2),
                'subtotal_label' => $currency.' '.number_format($line, 2),
            ];
        })->values()->all();

        return [
            'vendor_order_mapping_id' => null,
            'vendor_id' => null,
            'vendor_name' => 'Platform catalog',
            'fulfillment_type' => OrderFulfillmentType::PLATFORM,
            'document_title' => 'Order Summary',
            'summary' => null,
            'order_information' => [
                'order_date' => $order->created_at?->format('Y-m-d H:i'),
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
            ],
            'customer' => [
                'name' => $ship['full_name'] ?? $order->guest_full_name ?? $order->user?->name,
                'email' => $ship['email'] ?? $order->guest_email ?? $order->user?->email,
                'phone' => $ship['phone_number'] ?? $order->guest_phone ?? $order->user?->phone,
                'address_text' => implode(', ', array_filter([
                    $ship['street_address'] ?? $order->guest_street_address,
                    $ship['city'] ?? $order->guest_city,
                    $ship['country'] ?? $order->guest_country,
                ])),
            ],
            'products' => $products,
            'totals' => [
                'currency' => $currency,
                'subtotal' => (float) $order->subtotal_amount,
                'tax_amount' => (float) $order->tax_amount,
                'shipping_amount' => (float) $order->shipping_amount,
                'total_amount' => (float) $order->total_amount,
                'total_amount_label' => $currency.' '.number_format((float) $order->total_amount, 2),
            ],
            'documents' => [],
        ];
    }
}