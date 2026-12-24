<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class KitchenQueueSummary
{
    /** Aggregate the full pending set, before ticket display limits are applied. */
    public static function items(Builder $items): array
    {
        return (clone $items)->reorder()->setEagerLoads([])
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->select('order_items.product_id', 'order_items.item_name', 'order_items.unit', 'products.serving_size')
            ->selectRaw('SUM(order_items.quantity) AS quantity')
            ->groupBy('order_items.product_id', 'order_items.item_name', 'order_items.unit', 'products.serving_size')
            ->orderBy('order_items.item_name')->orderBy('order_items.product_id')->orderBy('products.serving_size')->orderBy('order_items.unit')
            ->get()->map(fn ($row) => [
                'product_id' => $row->product_id,
                'item_name' => $row->item_name,
                'unit' => $row->unit,
                'serving_size' => $row->serving_size,
                'quantity' => (string) $row->quantity,
            ])->values()->all();
    }
}
