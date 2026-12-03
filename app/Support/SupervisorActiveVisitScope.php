<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Supervisor lists must not show deleted shop orders or orphaned job cards.
 */
final class SupervisorActiveVisitScope
{
    public static function apply(Builder $query): Builder
    {
        $query = SupervisorDemoVisitExclusion::apply($query);

        // Admin deleted the order; FK may null order_id but job card + [SHOP-ORDER:n] notes remain.
        $query->where(function (Builder $q) {
            $q->where(function (Builder $shop) {
                $shop->where('notes', 'like', '%[SHOP-ORDER:%')
                    ->whereNotNull('order_id')
                    ->whereHas('order');
            })->orWhere(function (Builder $other) {
                $other->where(function (Builder $notes) {
                    $notes->whereNull('notes')
                        ->orWhere('notes', 'not like', '%[SHOP-ORDER:%');
                });
            });
        });

        $query->where(function (Builder $q) {
            $q->whereNull('order_item_id')
                ->orWhereHas('orderItem');
        });

        return $query;
    }
}