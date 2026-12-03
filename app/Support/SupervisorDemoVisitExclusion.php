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
        foreach (self::VISIT_NOTE_PREFIXES as $prefix) {
            $query->where(function ($q) use ($prefix) {
                $q->whereNull('notes')
                    ->orWhere('notes', 'not like', $prefix.'%');
            });
        }

        $query->where(function ($q) {
            $q->whereNull('notes')
                ->orWhere('notes', 'not like', '%[SEED-SAFE-ORDER%');
        });

        $query->where(function ($q) {
            $q->whereNull('order_id')
                ->orWhereHas('order', function ($oq) {
                    $oq->where(function ($instr) {
                        $instr->whereNull('special_instructions')
                            ->orWhere('special_instructions', 'not like', '%'.self::ORDER_SEED_MARKER.'%');
                    });
                });
        });

        return $query;
    }

    /**
     * Delete demo seed visits and their seed orders (does not touch normal [SHOP-ORDER] jobs).
     *
     * @return array{visits_deleted: int, orders_deleted: int}
     */
    public static function purgeFromDatabase(): array
    {
        $visitIds = Visit::query()
            ->where(function ($q) {
                foreach (self::VISIT_NOTE_PREFIXES as $prefix) {
                    $q->orWhere('notes', 'like', $prefix.'%');
                }
                $q->orWhere('notes', 'like', '%[SEED-SAFE-ORDER%');
            })
            ->orWhereHas('order', fn ($o) => $o->where('special_instructions', 'like', '%'.self::ORDER_SEED_MARKER.'%'))
            ->pluck('id')
            ->all();

        if ($visitIds !== []) {
            Report::query()->whereIn('visit_id', $visitIds)->delete();
        }

        $seedOrderIds = Order::query()
            ->where('special_instructions', 'like', '%'.self::ORDER_SEED_MARKER.'%')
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