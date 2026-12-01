<?php

namespace App\Support;

use App\Models\Order;

/**
 * Resolve admin order routes by database id or public reference (order_0007, 7, 0007).
 */
final class AdminOrderRouteResolver
{
    public static function find(mixed $key): ?Order
    {
        $raw = trim((string) $key);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^order_(\d+)$/i', $raw, $matches) === 1) {
            return Order::query()->find((int) $matches[1]);
        }

        if (ctype_digit($raw)) {
            return Order::query()->find((int) $raw);
        }

        if (preg_match('/^0*(\d+)$/', $raw, $matches) === 1 && $matches[1] !== '') {
            return Order::query()->find((int) $matches[1]);
        }

        return null;
    }

    public static function notFoundMessage(): string
    {
        return 'Order not found. Use the numeric id from order-statistics/orders or public reference order_0007 (not order_id from another system).';
    }
}