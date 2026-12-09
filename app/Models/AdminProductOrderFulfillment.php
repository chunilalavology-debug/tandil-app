<?php

namespace App\Models;

use App\Enums\VendorOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdminProductOrderFulfillment extends Model
{
    protected $fillable = [
        'order_id',
        'status',
        'product_title',
        'tracking_number',
        'delivery_otp',
        'delivery_otp_expires_at',
        'delivery_otp_confirmed_at',
        'delivery_otp_sent_at',
        'delivery_otp_sent_to',
        'delivery_otp_attempts',
        'delivery_otp_locked_until',
        'admin_notes',
        'cancellation_reason',
        'cancelled_at',
        'cancelled_by',
    ];

    protected $casts = [
        'delivery_otp_expires_at' => 'datetime',
        'delivery_otp_confirmed_at' => 'datetime',
        'delivery_otp_sent_at' => 'datetime',
        'delivery_otp_locked_until' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(AdminProductOrderStatusLog::class)->orderBy('created_at');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function statusEnum(): VendorOrderStatus
    {
        return VendorOrderStatus::tryFrom($this->status) ?? VendorOrderStatus::Pending;
    }
}