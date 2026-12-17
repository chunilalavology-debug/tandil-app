<?php

namespace App\Services\Admin;

use App\Enums\VendorOrderStatus;
use App\Models\AdminProductOrderFulfillment;
use App\Models\AdminProductOrderStatusLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Support\OrderFulfillmentType;
use App\Support\OrderTrackingTimeline;
use App\Support\ShopBookingSlotHelper;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminProductOrderService
{
    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $perPage = max(1, min($perPage, 50));
        $q = AdminProductOrderFulfillment::query()
            ->with(['order.user', 'order.shippingAddress', 'order.items.product']);

        if (! empty($filters['status'])) {
            $q->where('status', (string) $filters['status']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $q->where(function ($query) use ($search) {
                if (ctype_digit($search)) {
                    $query->where('id', (int) $search)
                        ->orWhere('order_id', (int) $search);

                    return;
                }
                if (preg_match('/ADM-(\d+)/i', $search, $m)) {
                    $query->where('id', (int) $m[1]);

                    return;
                }
                $like = '%'.$search.'%';
                $query->where('product_title', 'like', $like)
                    ->orWhereIn('order_id', function ($sub) use ($like) {
                        $sub->select('id')->from('orders')
                            ->where('guest_email', 'like', $like)
                            ->orWhere('guest_full_name', 'like', $like);
                    });
            });
        }

        return $q->latest('admin_product_order_fulfillments.created_at')->paginate($perPage);
    }

    public function statusSummary(): array
    {
        $counts = AdminProductOrderFulfillment::query()
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $pending = (int) ($counts['pending'] ?? 0);
        $confirmed = (int) ($counts['confirmed'] ?? 0);
        $processing = (int) ($counts['processing'] ?? 0);
        $shipped = (int) ($counts['shipped'] ?? 0);
        $delivered = (int) ($counts['delivered'] ?? 0);
        $cancelled = (int) ($counts['cancelled'] ?? 0);
        $total = $pending + $confirmed + $processing + $shipped + $delivered + $cancelled;

        return [
            'total' => $total,
            'pending' => $pending,
            'confirmed' => $confirmed,
            'processing' => $processing,
            'shipped' => $shipped,
            'delivered' => $delivered,
            'done' => $delivered,
            'cancelled' => $cancelled,
        ];
    }

    public function find(int|string $id, string $mode = 'detail'): ?AdminProductOrderFulfillment
    {
        if (is_string($id) && preg_match('/^order_(\d+)$/i', $id, $m)) {
            $id = (int) $m[1];
        }

        if (is_numeric($id) && (int) $id > 0 && AdminProductOrderFulfillment::query()->where('order_id', (int) $id)->exists()) {
            return AdminProductOrderFulfillment::query()
                ->with($this->relations($mode))
                ->where('order_id', (int) $id)
                ->first();
        }

        return AdminProductOrderFulfillment::query()
            ->with($this->relations($mode))
            ->find((int) $id);
    }

    public function updateStatus(
        AdminProductOrderFulfillment $fulfillment,
        VendorOrderStatus $status,
        User $admin,
        ?string $note = null,
        ?string $trackingNumber = null
    ): AdminProductOrderFulfillment {
        if ($status === VendorOrderStatus::Delivered) {
            throw ValidationException::withMessages([
                'status' => ['Use POST /api/admin/product-orders/{id}/confirm-delivery with the customer OTP to mark delivered.'],
            ]);
        }

        return DB::transaction(function () use ($fulfillment, $status, $admin, $note, $trackingNumber) {
            $updates = ['status' => $status->value];
            if ($trackingNumber !== null && $trackingNumber !== '') {
                $updates['tracking_number'] = $trackingNumber;
            } elseif ($status === VendorOrderStatus::Shipped && empty($fulfillment->tracking_number)) {
                $updates['tracking_number'] = sprintf('TRK-%d-%04d', now()->year, $fulfillment->id);
            }

            $fulfillment->update($updates);

            AdminProductOrderStatusLog::create([
                'admin_product_order_fulfillment_id' => $fulfillment->id,
                'status' => $status->value,
                'changed_by' => $admin->id,
                'note' => $note,
            ]);

            $fulfillment = $fulfillment->fresh($this->relations('detail')) ?? $fulfillment;

            if ($status === VendorOrderStatus::Shipped) {
                $fulfillment = app(AdminProductDeliveryOtpService::class)->ensureOtpForShipped($fulfillment);
            }

            app(AdminProductDeliveryOtpService::class)->syncShopOrderStatus($fulfillment);

            return $fulfillment->fresh($this->relations('detail')) ?? $fulfillment;
        });
    }

    public function confirmDeliveryWithOtp(AdminProductOrderFulfillment $fulfillment, string $otp, User $admin): AdminProductOrderFulfillment
    {
        return app(AdminProductDeliveryOtpService::class)->confirmWithOtp($fulfillment, $otp, $admin);
    }

    public function resendDeliveryOtp(AdminProductOrderFulfillment $fulfillment, User $admin): AdminProductOrderFulfillment
    {
        return app(AdminProductDeliveryOtpService::class)->resendOtp($fulfillment, $admin);
    }

    public function formatListItem(AdminProductOrderFulfillment $fulfillment): array
    {
        $order = $fulfillment->order;
        $status = $fulfillment->statusEnum();
        $product = $this->primaryLine($fulfillment);

        return [
            'id' => $fulfillment->id,
            'order_id' => $fulfillment->order_id,
            'order_number' => $this->orderNumber($fulfillment),
            'order_date' => $order?->created_at?->format('c'),
            'order_date_label' => $order?->created_at?->format('j M Y'),
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_icon' => $status->icon(),
            'status_color' => $status->color(),
            'fulfillment_type' => OrderFulfillmentType::ADMIN_PRODUCT,
            'is_instant' => ((float) ($order?->instant_order_fee ?? 0)) > 0,
            'instant_label' => 'Instant',
            'customer' => $this->formatCustomer($order),
            'product' => $product,
            'currency' => 'AED',
            'total_amount' => (float) ($order?->total_amount ?? 0),
            'actions' => $this->resolveActions($status, $fulfillment),
            'uses_delivery_otp' => true,
            'detail_endpoint' => '/api/admin/product-orders/'.$fulfillment->id,
            'track_endpoint' => '/api/admin/product-orders/'.$fulfillment->id.'/track',
        ];
    }

    public function formatDetail(AdminProductOrderFulfillment $fulfillment): array
    {
        $order = $fulfillment->order;
        $status = $fulfillment->statusEnum();
        $otpService = app(AdminProductDeliveryOtpService::class);

        return [
            'id' => $fulfillment->id,
            'order_id' => $fulfillment->order_id,
            'order_number' => $this->orderNumber($fulfillment),
            'status' => $status->value,
            'status_label' => $status->label(),
            'fulfillment_type' => OrderFulfillmentType::ADMIN_PRODUCT,
            'is_instant' => ((float) ($order?->instant_order_fee ?? 0)) > 0,
            'notes' => 'Instant category product order — routes to Admin (not vendor).',
            'product' => $this->primaryLine($fulfillment),
            'products' => $this->orderLines($fulfillment),
            'customer' => $this->formatCustomer($order),
            'shipping_address' => $order?->getShippingAddressForApi(),
            'delivery' => $this->formatDelivery($order, $fulfillment),
            'order_info' => $this->formatOrderInfo($order, $fulfillment),
            'payment' => [
                'method' => $order?->payment_method,
                'status' => $order?->payment_status,
            ],
            'timeline' => $this->buildTimeline($fulfillment),
            'status_options' => $this->statusOptions($status),
            'delivery_otp' => $otpService->otpPayloadForCustomer($fulfillment),
            'actions' => $this->resolveActions($status, $fulfillment),
            'available_status_updates' => $this->allowedNextStatuses($status),
        ];
    }

    public function formatTrack(AdminProductOrderFulfillment $fulfillment): array
    {
        return [
            'order_number' => $this->orderNumber($fulfillment),
            'fulfillment_type' => OrderFulfillmentType::ADMIN_PRODUCT,
            'tracking_layout' => 'horizontal',
            'timeline' => $this->buildTimeline($fulfillment),
            'delivery_otp' => app(AdminProductDeliveryOtpService::class)->otpPayloadForCustomer($fulfillment),
        ];
    }

    public function orderNumber(AdminProductOrderFulfillment $fulfillment): string
    {
        return sprintf('ADM-%04d', $fulfillment->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatPdfOrder(AdminProductOrderFulfillment $fulfillment): array
    {
        $order = $fulfillment->order;
        $status = $fulfillment->statusEnum();
        $info = $this->formatOrderInfo($order, $fulfillment);
        $delivery = $this->formatDelivery($order, $fulfillment);
        $customer = $this->formatCustomer($order);
        $currency = 'AED';

        $products = array_map(function (array $line) use ($currency) {
            return [
                'name' => $line['name'],
                'qty' => (int) $line['quantity'],
                'unit_price' => (float) $line['unit_price'],
                'price' => (float) $line['line_total'],
                'currency' => $currency,
            ];
        }, $this->orderLines($fulfillment));

        return [
            'order_number' => $this->orderNumber($fulfillment),
            'status_label' => $status->label(),
            'order_date' => $info['order_date_label'] ?? '—',
            'delivery_date_label' => $delivery['delivery_date_label'] ?? $info['delivery_date_label'] ?? '—',
            'payment_method' => $order?->paymentMethodLabel() ?? '—',
            'payment_status' => $this->paymentStatusLabel($order?->payment_status),
            'tracking_number' => $fulfillment->tracking_number,
            'currency' => $currency,
            'subtotal' => (float) ($info['subtotal'] ?? 0),
            'tax_amount' => (float) ($info['tax'] ?? 0),
            'shipping_amount' => (float) ($info['shipping'] ?? 0),
            'instant_order_fee' => (float) ($info['instant_order_fee'] ?? 0),
            'total_amount' => (float) ($info['total'] ?? 0),
            'customer' => array_merge($customer, [
                'address_text' => $customer['address_text'] ?? $customer['address_display'] ?? '—',
            ]),
            'products' => $products,
            'order_notes' => $order?->special_instructions,
        ];
    }

    public function buildOrderPdfBinary(AdminProductOrderFulfillment $fulfillment, string $type = 'invoice'): string
    {
        $fulfillment->loadMissing(['order.user', 'order.shippingAddress', 'order.items.product']);

        $orderPayload = $this->formatPdfOrder($fulfillment);
        $businessName = (string) config('app.name', 'Tandil');

        return Pdf::loadView('shared.vendor-order-invoice-pdf', [
            'documentType' => $type,
            'documentTitle' => $type === 'invoice' ? 'Tax Invoice' : 'Order Summary',
            'businessName' => $businessName,
            'generatedAt' => now()->format('d M Y, H:i'),
            'order' => $orderPayload,
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('isHtml5ParserEnabled', true)
            ->output();
    }

    public function invoiceFilename(AdminProductOrderFulfillment $fulfillment): string
    {
        return strtolower($this->orderNumber($fulfillment)).'_invoice.pdf';
    }

    public function downloadFilename(AdminProductOrderFulfillment $fulfillment): string
    {
        return strtolower($this->orderNumber($fulfillment)).'_order.pdf';
    }

    /**
     * @return list<VendorOrderStatus>
     */
    public function allowedNextStatuses(VendorOrderStatus $current): array
    {
        return match ($current) {
            VendorOrderStatus::Pending => [VendorOrderStatus::Confirmed, VendorOrderStatus::Cancelled],
            VendorOrderStatus::Confirmed => [VendorOrderStatus::Processing, VendorOrderStatus::Shipped, VendorOrderStatus::Cancelled],
            VendorOrderStatus::Processing => [VendorOrderStatus::Shipped, VendorOrderStatus::Cancelled],
            VendorOrderStatus::Shipped => [VendorOrderStatus::Delivered],
            VendorOrderStatus::Delivered, VendorOrderStatus::Cancelled => [],
        };
    }

  /**
     * @return list<array{value: string, label: string, icon: string, selected: bool, enabled: bool}>
     */
    public function statusOptions(VendorOrderStatus $current): array
    {
        $allowed = array_map(fn (VendorOrderStatus $s) => $s->value, $this->allowedNextStatuses($current));
        $options = [];
        foreach (VendorOrderStatus::workflow() as $status) {
            $selected = $status === $current;
            $options[] = [
                'value' => $status->value,
                'label' => $status->label(),
                'icon' => $status->icon(),
                'selected' => $selected,
                'enabled' => $selected || in_array($status->value, $allowed, true),
            ];
        }

        return $options;
    }

    /**
     * @return list<array{step: string, label: string, description: string, completed: bool, current: bool}>
     */
    public function buildTimeline(AdminProductOrderFulfillment $fulfillment): array
    {
        $order = $fulfillment->order;
        if ($order !== null) {
            $order->setRelation('adminProductFulfillment', $fulfillment);

            return OrderTrackingTimeline::forOrder($order);
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function primaryLine(AdminProductOrderFulfillment $fulfillment): ?array
    {
        $lines = $this->orderLines($fulfillment);

        return $lines[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderLines(AdminProductOrderFulfillment $fulfillment): array
    {
        $order = $fulfillment->order;
        if ($order === null) {
            return [];
        }

        return $order->items
            ->filter(fn (OrderItem $item) => OrderFulfillmentType::isPlatformCheckoutProduct($item->product))
            ->map(function (OrderItem $item) use ($fulfillment) {
                $name = trim((string) ($fulfillment->product_title ?: $item->product_name ?: $item->product?->name ?: 'Product'));

                return [
                    'product_id' => $item->product_id,
                    'name' => $name,
                    'quantity' => (int) $item->quantity,
                    'unit_price' => (float) $item->price,
                    'line_total' => (float) $item->subtotal,
                    'currency' => 'AED',
                    'image_url' => $item->product?->image_url,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCustomer(?Order $order): array
    {
        if ($order === null) {
            return [];
        }

        $addressText = trim($order->payerAddressForDisplay());
        $address = $order->getShippingAddressForApi();

        return [
            'name' => $order->payerDisplayName(),
            'phone' => $order->payerPhone(),
            'email' => $order->payerEmail(),
            'address' => $address,
            'address_text' => $addressText !== '' ? $addressText : null,
            'address_display' => $addressText !== '' ? $addressText : null,
        ];
    }

    /**
     * Scheduled slot + address context for admin fulfillment screens.
     *
     * @return array<string, mixed>
     */
    private function formatDelivery(?Order $order, AdminProductOrderFulfillment $fulfillment): array
    {
        if ($order === null) {
            return [];
        }

        $booking = $this->resolveOrderBooking($order);
        $deliveredAt = $fulfillment->delivery_otp_confirmed_at;
        $addressText = trim($order->payerAddressForDisplay());

        return [
            'address' => $order->getShippingAddressForApi(),
            'address_text' => $addressText !== '' ? $addressText : null,
            'address_display' => $addressText !== '' ? $addressText : null,
            'booking_date' => $booking['booking_date'],
            'booking_date_label' => $this->formatDisplayDate($booking['booking_date']),
            'booking_slot' => $booking['booking_slot'],
            'delivery_time' => $booking['booking_slot'],
            'delivery_time_label' => $booking['booking_slot'],
            'slot_start_time' => $booking['slot_start_time'],
            'slot_end_time' => $booking['slot_end_time'],
            'estimated_arrival' => $this->formatEstimatedArrival($order->estimated_arrival),
            'delivered_at' => $deliveredAt?->format('c'),
            'delivered_at_label' => $this->formatDisplayDateTime($deliveredAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderInfo(?Order $order, AdminProductOrderFulfillment $fulfillment): array
    {
        $booking = $order !== null ? $this->resolveOrderBooking($order) : [
            'booking_date' => null,
            'booking_slot' => null,
            'slot_start_time' => null,
            'slot_end_time' => null,
        ];

        return [
            'order_date' => $order?->created_at?->format('c'),
            'order_date_label' => $order?->created_at?->format('j M Y \a\t g:i A'),
            'booking_date' => $booking['booking_date'],
            'booking_slot' => $booking['booking_slot'],
            'delivery_date' => $booking['booking_date'],
            'delivery_date_label' => $this->formatDisplayDate($booking['booking_date']),
            'delivery_time' => $booking['booking_slot'],
            'delivery_time_label' => $booking['booking_slot'],
            'slot_start_time' => $booking['slot_start_time'],
            'slot_end_time' => $booking['slot_end_time'],
            'delivered_at' => $fulfillment->delivery_otp_confirmed_at?->format('c'),
            'delivered_at_label' => $this->formatDisplayDateTime($fulfillment->delivery_otp_confirmed_at),
            'estimated_arrival' => $this->formatEstimatedArrival($order?->estimated_arrival),
            'tracking_number' => $fulfillment->tracking_number,
            'subtotal' => (float) ($order?->subtotal_amount ?? 0),
            'tax' => (float) ($order?->tax_amount ?? 0),
            'shipping' => (float) ($order?->shipping_amount ?? 0),
            'instant_order_fee' => (float) ($order?->instant_order_fee ?? 0),
            'total' => (float) ($order?->total_amount ?? 0),
            'currency' => 'AED',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveActions(VendorOrderStatus $status, AdminProductOrderFulfillment $fulfillment): array
    {
        $next = $this->allowedNextStatuses($status);

        $fid = $fulfillment->id;

        return [
            'can_confirm' => $status === VendorOrderStatus::Pending,
            'can_update_status' => $next !== [],
            'can_confirm_delivery' => $status === VendorOrderStatus::Shipped,
            'can_resend_delivery_otp' => $status === VendorOrderStatus::Shipped,
            'can_print_invoice' => true,
            'can_download_order' => true,
            'confirm_delivery_endpoint' => '/api/admin/product-orders/'.$fid.'/confirm-delivery',
            'resend_delivery_otp_endpoint' => '/api/admin/product-orders/'.$fid.'/resend-delivery-otp',
            'invoice_endpoint' => '/api/admin/product-orders/'.$fid.'/invoice',
            'download_endpoint' => '/api/admin/product-orders/'.$fid.'/download',
        ];
    }

    private function paymentStatusLabel(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'paid' => 'Paid',
            'pending' => 'Pending',
            'failed' => 'Failed',
            'refunded' => 'Refunded',
            default => $status !== null && $status !== '' ? ucfirst($status) : '—',
        };
    }

    /**
     * @return list<string>
     */
    private function relations(string $mode): array
    {
        return match ($mode) {
            'list' => ['order.user', 'order.shippingAddress'],
            'pdf', 'detail', 'track' => ['order.user', 'order.shippingAddress', 'order.items.product', 'statusLogs'],
            default => ['order.user', 'order.shippingAddress', 'order.items.product', 'statusLogs'],
        };
    }

    /**
     * @return array{
     *     booking_date: ?string,
     *     booking_slot: ?string,
     *     slot_start_time: ?string,
     *     slot_end_time: ?string
     * }
     */
    private function resolveOrderBooking(Order $order): array
    {
        $bookingDate = $order->booking_date
            ? Carbon::parse($order->booking_date)->format('Y-m-d')
            : null;

        $bookingSlot = ShopBookingSlotHelper::normalizedSlot($order->booking_slot);

        if ($bookingDate === null || $bookingSlot === null) {
            $order->loadMissing('items');
            $itemDates = $order->items
                ->map(fn (OrderItem $item) => $item->booking_date?->toDateString())
                ->filter()
                ->values();
            $itemSlots = $order->items
                ->map(fn (OrderItem $item) => ShopBookingSlotHelper::normalizedSlot($item->booking_slot))
                ->filter()
                ->values();

            if ($bookingDate === null && $itemDates->isNotEmpty()) {
                $uniqueDates = $itemDates->unique()->values();
                $bookingDate = $uniqueDates->count() === 1
                    ? $uniqueDates->first()
                    : $itemDates->first();
            }

            if ($bookingSlot === null && $itemSlots->isNotEmpty()) {
                $uniqueSlots = $itemSlots->unique()->values();
                $bookingSlot = $uniqueSlots->count() === 1
                    ? $uniqueSlots->first()
                    : $itemSlots->first();
            }
        }

        $bounds = ShopBookingSlotHelper::resolveDisplayBounds($bookingSlot);

        return [
            'booking_date' => $bookingDate,
            'booking_slot' => $bookingSlot,
            'slot_start_time' => $bounds['start'],
            'slot_end_time' => $bounds['end'],
        ];
    }

    private function formatEstimatedArrival(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->format('j M Y');
        } catch (\Throwable) {
            return $raw;
        }
    }

    private function formatDisplayDate(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            return Carbon::parse($date)->format('j M Y');
        } catch (\Throwable) {
            return $date;
        }
    }

    private function formatDisplayDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('j M Y \a\t g:i A');
        } catch (\Throwable) {
            return null;
        }
    }
}