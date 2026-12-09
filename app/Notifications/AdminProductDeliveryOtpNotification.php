<?php

namespace App\Notifications;

use App\Models\AdminProductOrderFulfillment;
use App\Models\Order;
use App\Notifications\Concerns\SendsFcmPush;
use App\Support\NotificationAudiencePayload;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AdminProductDeliveryOtpNotification extends Notification
{
    use Queueable;
    use SendsFcmPush;

    public function __construct(
        public Order $order,
        public AdminProductOrderFulfillment $fulfillment,
        public string $otp,
        public bool $isResend = false
    ) {}

    public function via(object $notifiable): array
    {
        return $this->channelsWithPush(['database']);
    }

    public function toArray(object $notifiable): array
    {
        $orderNumber = $this->order->publicOrderNumber();
        $trackPath = '/orders/'.$this->order->id.'/track';
        $title = $this->isResend ? 'New delivery confirmation code' : 'Delivery confirmation code';
        $message = $this->isResend
            ? "A new OTP for order {$orderNumber} is {$this->otp}. Share it with the delivery team to confirm delivery."
            : "Your order {$orderNumber} is out for delivery. Your OTP is {$this->otp}. Share it with the team on arrival.";

        return NotificationAudiencePayload::merge($notifiable, [
            'title' => $title,
            'message' => $message,
            'type' => 'delivery_otp',
            'delivery_channel' => 'in_app',
            'action_url' => $trackPath,
            'order_id' => $this->order->id,
            'otp' => $this->otp,
            'fulfillment_type' => 'admin_product',
        ]);
    }
}