<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Report;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Hides and optionally purges supervisor QA seed visits/orders (not real shop jobs).
 */
final class SupervisorDemoVisitExclusion
{
    /** @var list<string> */
    public const VISIT_NOTE_PREFIXES = [
        '[DUMMY-SUP-ASSIGN]',
        '[SEED-10-JOBS]',
    ];

    public const ORDER_SEED_MARKER = '[SEED-';

    public static function apply(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $demo) => self::whereDemoVisit($demo));
    }

    /**
     * Visits that should never appear on supervisor assignment lists.
     */
    public static function whereDemoVisit(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            foreach (self::VISIT_NOTE_PREFIXES as $prefix) {
                $q->orWhere('notes', 'like', $prefix.'%');
            }
            $q->orWhere('notes', 'like', '%[DUMMY-SUP-ASSIGN]%');
            $q->orWhere('notes', 'like', '%[SEED-SAFE-ORDER%');
            $q->orWhereRaw('TRIM(COALESCE(notes, "")) LIKE ?', ['[DUMMY-SUP-ASSIGN]%']);
            $q->orWhereHas('order', fn (Builder $o) => self::whereDemoOrder($o));
        });
    }

    /**
     * Seed / QA shop orders (SafeAppend, marked seeders, etc.).
     */
    public static function whereDemoOrder(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('special_instructions', 'like', '%'.self::ORDER_SEED_MARKER.'%')
                ->orWhere('payment_reference', 'like', 'seed_safe_%')
                ->orWhere('guest_street_address', 'Seeded address');
        });
    }

    /**
     * Delete demo seed visits and their seed orders (does not touch normal shop jobs).
     *
     * @return array{visits_deleted: int, orders_deleted: int}
     */
    public static function purgeFromDatabase(): array
    {
        $visitIds = Visit::query()
            ->where(fn (Builder $q) => self::whereDemoVisit($q))
            ->pluck('id')
            ->all();

        if ($visitIds !== []) {
            Report::query()->whereIn('visit_id', $visitIds)->delete();
        }

        $seedOrderIds = Order::query()
            ->where(fn (Builder $q) => self::whereDemoOrder($q))
            ->pluck('id')
            ->all();

        if ($seedOrderIds !== []) {
            $moreVisitIds = Visit::query()
                ->whereIn('order_id', $seedOrderIds)
                ->pluck('id')
                ->all();
            $visitIds = array_values(array_unique([...$visitIds, ...$moreVisitIds]));
            if ($moreVisitIds !== []) {
                Report::query()->whereIn('visit_id', $moreVisitIds)->delete();
            }
        }

        $visitsDeleted = $visitIds === [] ? 0 : Visit::query()->whereIn('id', $visitIds)->delete();

        $ordersDeleted = 0;
        if ($seedOrderIds !== []) {
            $ordersDeleted = Order::query()->whereIn('id', $seedOrderIds)->delete();
        }

        return [
            'visits_deleted' => $visitsDeleted,
            'orders_deleted' => $ordersDeleted,
        ];
    }
}