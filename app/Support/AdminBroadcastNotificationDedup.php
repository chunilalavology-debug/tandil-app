<?php

namespace App\Support;

use App\Notifications\AdminNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Admin dashboard "notification statistics" lists one row per admin broadcast send,
 * not one row per recipient inbox entry in the notifications table.
 */
final class AdminBroadcastNotificationDedup
{
    public static function broadcastIdSqlExpression(): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "nullif((data::json->'meta'->>'broadcast_id'), '')",
            'sqlite' => "nullif(json_extract(data, '$.meta.broadcast_id'), '')",
            default => "nullif(json_unquote(json_extract(data, '$.meta.broadcast_id')), '')",
        };
    }

    /**
     * @param  Builder<\Illuminate\Notifications\DatabaseNotification>  $query
     * @return Builder<\Illuminate\Notifications\DatabaseNotification>
     */
    public static function apply(Builder $query): Builder
    {
        $type = AdminNotification::class;
        $broadcastId = self::broadcastIdSqlExpression();

        return $query->where(function ($group) use ($type, $broadcastId) {
            $group->where('type', '!=', $type)
                ->orWhereNull(DB::raw($broadcastId))
                ->orWhereIn('id', function ($sub) use ($type, $broadcastId) {
                    $sub->selectRaw('MIN(id)')
                        ->from('notifications')
                        ->where('type', $type)
                        ->whereNotNull(DB::raw($broadcastId))
                        ->groupBy(DB::raw($broadcastId));
                });
        });
    }
}