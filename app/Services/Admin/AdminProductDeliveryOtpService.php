<?php

namespace App\Services\Admin;

use App\Enums\VendorOrderStatus;
use App\Models\AdminProductOrderFulfillment;
use App\Models\AdminProductOrderStatusLog;
use App\Models\Order;
use App\Models\User;
use App\Notifications\AdminProductDeliveryOtpNotification;
use App\Support\OrderFulfillmentType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminProductDeliveryOtpService
{
    public function ensureOtpForShipped(AdminProductOrderFulfillment $fulfillment): AdminProductOrderFulfillment
    {
        if ($fulfillment->statusEnum() !== VendorOrderStatus::Shipped) {
            return $fulfillment;
        }

        if (filled($fulfillment->delivery_otp)) {
            return $fulfillment;
        }

        return $this->issueOtp($fulfillment);
    }

    public function resendOtp(AdminProductOrderFulfillment $fulfillment, User $admin): AdminProductOrderFulfillment
    {
        if ($fulfillment->statusEnum() === VendorOrderStatus::Delivered) {
            throw ValidationException::withMessages([
                'otp' => ['Delivery is already confirmed for this order.'],
            ]);
        }

        if ($fulfillment->statusEnum() !== VendorOrderStatus::Shipped) {
            throw ValidationException::withMessages([
                'otp' => ['Order must be shipped before a delivery OTP can be resent.'],
            ]);
        }

        $fulfillment = $this->issueOtp($fulfillment, isResend: true);

        AdminProductOrderStatusLog::create([
            'admin_product_order_fulfillment_id' => $fulfillment->id,
            'status' => VendorOrderStatus::Shipped->value,
            'changed_by' => $admin->id,
            'note' => 'Delivery OTP resent to customer in app.',
        ]);

        return $fulfillment->fresh(['order.user', 'order.shippingAddress', 'statusLogs']) ?? $fulfillment;
    }

    public function confirmWithOtp(AdminProductOrderFulfillment $fulfillment, string $otp, User $admin): AdminProductOrderFulfillment
    {
        if ($fulfillment->statusEnum() === VendorOrderStatus::Delivered) {
            throw ValidationException::withMessages([
                'otp' => ['Delivery is already confirmed for this order.'],
            ]);
        }

        if ($fulfillment->statusEnum() !== VendorOrderStatus::Shipped) {
            throw ValidationException::withMessages([
                'otp' => ['Order must be shipped before delivery OTP can be confirmed.'],
            ]);
        }

        if (! filled($fulfillment->delivery_otp)) {
            throw ValidationException::withMessages([
                'otp' => ['No active delivery OTP. Use Resend OTP to generate a new code for the customer.'],
            ]);
        }

        $expected = trim((string) $fulfillment->delivery_otp);
        $given = trim($otp);
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            throw ValidationException::withMessages([
                'otp' => ['Invalid delivery OTP.'],
            ]);
        }

        return DB::transaction(function () use ($fulfillment, $admin) {
            $fulfillment->update([
                'status' => VendorOrderStatus::Delivered->value,
                'delivery_otp' => null,
                'delivery_otp_expires_at' => null,
                'delivery_otp_confirmed_at' => now(),
                'delivery_otp_attempts' => 0,
                'delivery_otp_locked_until' => null,
            ]);

            AdminProductOrderStatusLog::create([
                'admin_product_order_fulfillment_id' => $fulfillment->id,
                'status' => VendorOrderStatus::Delivered->value,
                'changed_by' => $admin->id,
                'note' => 'Delivery confirmed with customer OTP.',
            ]);

            $this->syncShopOrderStatus($fulfillment->fresh(['order']) ?? $fulfillment);

            return $fulfillment->fresh(['order.user', 'order.shippingAddress', 'statusLogs']) ?? $fulfillment;
        });
    }

    public function otpPayloadForCustomer(?AdminProductOrderFulfillment $fulfillment): ?array
    {
        if ($fulfillment === null || $fulfillment->statusEnum() !== VendorOrderStatus::Shipped) {
            return null;
        }

        if ($fulfillment->delivery_otp_confirmed_at !== null || ! filled($fulfillment->delivery_otp)) {
            return null;
        }

        return [
            'has_active_otp' => true,
            'otp' => (string) $fulfillment->delivery_otp,
            'code' => (string) $fulfillment->delivery_otp,
            'delivery_channel' => 'in_app',
            'single_use' => true,
            'expires' => false,
            'sent_at' => $fulfillment->delivery_otp_sent_at?->format('c'),
            'instructions' => 'Share this code with the delivery team when your order arrives.',
        ];
    }

    public function syncShopOrderStatus(AdminProductOrderFulfillment $fulfillment): void
    {
        $order = $fulfillment->order ?? Order::query()->find($fulfillment->order_id);
        if (! $order instanceof Order || ! $order->isShopOrder()) {
            return;
        }

        if (! OrderFulfillmentType::usesAdminProductWorkflow($order)) {
            return;
        }

        $shopStatus = match ($fulfillment->statusEnum()) {
            VendorOrderStatus::Pending => 'pending',
            VendorOrderStatus::Confirmed => 'confirmed',
            VendorOrderStatus::Processing => 'processing',
            VendorOrderStatus::Shipped => 'shipped',
            VendorOrderStatus::Delivered => 'delivered',
            VendorOrderStatus::Cancelled => 'cancelled',
        };

        $order->update(['order_status' => $shopStatus]);
    }

    private function issueOtp(AdminProductOrderFulfillment $fulfillment, bool $isResend = false): AdminProductOrderFulfillment
    {
        $code = (string) random_int(100000, 999999);

        $fulfillment->update([
            'delivery_otp' => $code,
            'delivery_otp_expires_at' => null,
            'delivery_otp_sent_at' => now(),
            'delivery_otp_sent_to' => 'in_app',
        ]);

        $fulfillment->loadMissing('order.user');
        $order = $fulfillment->order;
        $user = $order?->user;
        if ($user !== null && $order !== null) {
            $user->notify(new AdminProductDeliveryOtpNotification($order, $fulfillment, $code, $isResend));
        }

        return $fulfillment->fresh(['order.user', 'order.shippingAddress', 'statusLogs']) ?? $fulfillment;
    }
}