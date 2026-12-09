<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminProductOrderStatusLog extends Model
{
    protected $fillable = [
        'admin_product_order_fulfillment_id',
        'status',
        'changed_by',
        'note',
    ];

    public function fulfillment(): BelongsTo
    {
        return $this->belongsTo(AdminProductOrderFulfillment::class, 'admin_product_order_fulfillment_id');
    }

    public function changedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}