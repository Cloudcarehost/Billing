<?php

namespace App\Http\Controllers\Api;

use App\Enums\FulfillmentMode;
use App\Enums\OrderItemStatus;
use App\Enums\OutletOrderFlow;
use App\Models\KitchenStation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Services\AuditService;
use App\Services\DiningSessionTimelineService;
use App\Services\InventoryService;
use App\Services\KitchenService;
use App\Services\KitchenQueueSummary;
use App\Services\OrderService;
use App\Support\RestaurantRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class KitchenController extends ApiController
{
    public function queue(Request $request, int $station): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $station = KitchenStation::query()->whereHas('outlet', fn ($q) => $q->where('hotel_id', $hotel->id))->whereIn('outlet_id', $request->attributes->get('accessibleOutletIds', []))->findOrFail($station);
        $status = $request->validate(['status' => ['nullable', 'in:pending,preparing,ready']])['status'] ?? null;
        $limit = min(max($request->integer('per_status', 50), 1), 100);
        $base = OrderItem::query()
            ->where('order_items.fulfillment_mode', 'kitchen')
            ->where('order_items.kitchen_station_id', $station->id)
            ->whereHas('order.diningSession', fn ($query) => $query
                ->whereIn('status', ['occupied', 'pending_bill'])
                ->whereDoesntHave('invoices', fn ($invoices) => $invoices->where('status', 'issued')))
            ->with('order.diningSession.diningTable', 'order.creator:id,name');

        $queries = collect($status ? [$status] : ['pending', 'preparing', 'ready'])->mapWithKeys(function (string $itemStatus) use ($base, $limit) {
            $query = (clone $base)->where('status', $itemStatus);
            if ($itemStatus === 'ready') {
                $query->where('ready_at', '>=', now()->subDay())->orderByDesc('ready_at')->orderByDesc('id');
            } elseif ($itemStatus === 'preparing') {
                $query->orderBy('preparing_at')->orderBy('created_at')->orderBy('id');
            } else {
                $query->orderBy('created_at')->orderBy('id');
            }

            return [$itemStatus => $query->limit($limit)->get()];
        });
        $items = $queries->values()->flatten(1)->values();

        return $this->success([
            'station' => $station,
            'items' => $items,
            'summary' => KitchenQueueSummary::items((clone $base)->whereIn('order_items.status', ['pending', 'preparing'])),
            'meta' => ['per_status' => $limit, 'ready_since' => now()->subDay()->toIso8601String()],
        ]);
    }

    public function transition(Request $request, int $item, KitchenService $kitchen, InventoryService $inventory, AuditService $audit): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in([OrderItemStatus::Preparing->value, OrderItemStatus::Ready->value])]]);
        $item = $this->item($request, $item);

        return $this->success($kitchen->transition($item, $data['status'], $request->user(), $inventory, $audit), 'Kitchen status updated.');
    }

    public function serve(Request $request, int $item, KitchenService $kitchen, InventoryService $inventory, AuditService $audit): JsonResponse
    {
        $item = $this->item($request, $item);

        return $this->success($kitchen->transition($item, 'served', $request->user(), $inventory, $audit), 'Item served.');
    }

    public function cancel(Request $request, int $item, OrderService $orders, InventoryService $inventory): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000'], 'quantity' => ['nullable', 'numeric', 'gt:0', 'max:9999']]);
        $item = $this->item($request, $item);
        $permissions = $request->attributes->get('currentPermissions', []);
        $owner = (bool) $request->attributes->get('currentRole')?->is_owner;
        $cancelQty = array_key_exists('quantity', $data) && $data['quantity'] !== null ? (float) $data['quantity'] : (float) $item->quantity;
        abort_unless($cancelQty <= (float) $item->quantity, 422, 'Enter a quantity that is still on this line.');

        $preparedKitchenItem = $item->fulfillment_mode === 'kitchen' && in_array($item->status, ['preparing', 'ready'], true);
        if ($preparedKitchenItem) {
            abort_unless($owner || in_array('orders.cancel_prepared', $permissions, true), 403, 'Cancelling a prepared item requires additional permission.');
        }
        if ($item->status === 'served') {
            abort_unless($owner || in_array('orders.cancel_served', $permissions, true), 403, 'Cancelling a served item requires additional permission.');
        }
        $cancelShare = (float) $item->quantity > 0 ? ((float) $item->line_total / (float) $item->quantity) * $cancelQty : (float) $item->line_total;
        if ($cancelShare >= (float) config('restaurant.high_value_cancellation_threshold', 1000)) {
            abort_unless($owner || in_array('orders.cancel_high_value', $permissions, true), 403, 'This high-value cancellation requires approval.');
        }

        return $this->success($orders->cancelItem($item, $data['reason'], $request->user(), $inventory, array_key_exists('quantity', $data) ? (float) $data['quantity'] : null), 'Item cancelled.');
    }

    public function liveBoard(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletIds = $request->attributes->get('accessibleOutletIds', []);
        $outletId = $request->integer('outlet_id') ?: (int) ($outletIds[0] ?? 0);
        $outlet = Outlet::query()->where('hotel_id', $hotel->id)->whereIn('id', $outletIds)->findOrFail($outletId);
        if ($outlet->order_flow !== OutletOrderFlow::DirectBill->value) {
            return $this->success(['queue' => [], 'done' => []]);
        }

        $cutoff = now()->subHours(3);
        $base = Order::query()
            ->whereHas('diningSession', fn ($query) => $query->where('hotel_id', $hotel->id)->where('outlet_id', $outlet->id)->whereIn('status', ['occupied', 'pending_bill']))
            ->whereHas('items', fn ($query) => $query->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', 'cancelled'));

        $pendingOrders = (clone $base)->whereDoesntHave('diningSession.invoices', fn ($invoices) => $invoices->where('status', 'issued'))->whereNull('tracked_done_at')
            ->whereHas('items', fn ($query) => $query->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', 'cancelled')->whereNull('tracked_done_at'));
        $queue = (clone $pendingOrders)
            ->with(['items' => fn ($query) => $query->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', 'cancelled')->whereNull('tracked_done_at'), 'diningSession.diningTable:id,name,code', 'diningSession.joinedTables:id,name', 'creator:id,name'])
            ->orderBy('sent_at')->orderBy('id')->limit(100)->get();
        $done = (clone $base)->whereNotNull('tracked_done_at')->where('tracked_done_at', '>=', $cutoff)
            ->with(['items' => fn ($query) => $query->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', 'cancelled'), 'diningSession.diningTable:id,name,code', 'diningSession.joinedTables:id,name', 'creator:id,name'])
            ->orderByDesc('tracked_done_at')->orderByDesc('id')->limit(100)->get();

        return $this->success([
            'queue' => $queue->map(fn (Order $order) => RestaurantRealtime::liveTicket($order))->values(),
            'done' => $done->map(fn (Order $order) => RestaurantRealtime::liveTicket($order))->values(),
            'summary' => KitchenQueueSummary::items(OrderItem::query()
                ->whereIn('order_items.order_id', (clone $pendingOrders)->select('orders.id'))
                ->where('order_items.service_route', FulfillmentMode::Kitchen->value)
                ->where('order_items.status', '!=', OrderItemStatus::Cancelled->value)
                ->whereNull('order_items.tracked_done_at')),
        ]);
    }

    public function trackDone(Request $request, int $order, DiningSessionTimelineService $timeline): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $order = Order::query()
            ->whereHas('diningSession', fn ($query) => $query
                ->where('hotel_id', $hotel->id)
                ->whereIn('outlet_id', $request->attributes->get('accessibleOutletIds', []))
                ->whereIn('status', ['occupied', 'pending_bill']))
            ->with(['items', 'diningSession.outlet', 'diningSession.diningTable', 'diningSession.joinedTables:id,name', 'creator:id,name'])
            ->findOrFail($order);
        abort_unless($order->diningSession?->outlet?->order_flow === OutletOrderFlow::DirectBill->value, 422, 'Live tracking is only for direct to bill outlets.');
        abort_unless($order->items->contains(fn (OrderItem $item) => $item->service_route === FulfillmentMode::Kitchen->value && $item->status !== OrderItemStatus::Cancelled->value), 422, 'This order has no kitchen-preparation items to track.');
        if (! $order->tracked_done_at) {
            $completedAt = now();
            $order->items()->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', OrderItemStatus::Cancelled->value)->whereNull('tracked_done_at')->update(['tracked_done_at' => $completedAt]);
            $order->update(['tracked_done_at' => $completedAt]);
            $timeline->recordAfterCommit($order->diningSession, 'item.completed', $request->user(), [
                'items' => $order->items->where('service_route', FulfillmentMode::Kitchen->value)->where('status', '!=', OrderItemStatus::Cancelled->value)->map(fn (OrderItem $item) => [
                    'id' => $item->id,
                    'name' => $item->item_name,
                    'quantity' => $item->quantity,
                ])->values()->all(),
            ], ['order_id' => $order->id], $completedAt, "ticket-completed:{$order->id}");
        }
        $ticket = RestaurantRealtime::liveTicket($order->fresh(['items', 'diningSession.diningTable', 'diningSession.joinedTables:id,name', 'creator:id,name']));
        RestaurantRealtime::dispatchToMembers('live_ticket_done', $order->diningSession, ['live_ticket' => $ticket], $order->id);

        return $this->success($ticket, 'Ticket marked done.');
    }

    public function trackItemDone(Request $request, int $item, KitchenService $kitchen): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');

        $item = OrderItem::query()
            ->whereHas('order.diningSession', fn ($query) => $query->where('hotel_id', $hotel->id)->whereIn('outlet_id', $request->attributes->get('accessibleOutletIds', []))->whereIn('status', ['occupied', 'pending_bill']))
            ->with('order.diningSession')
            ->findOrFail($item);
        $result = $kitchen->trackItemsDone($item->order->diningSession, [$item->id], $request->user());

        return $this->success($result['tickets'][0], 'Kitchen item marked done.');
    }

    private function item(Request $request, int $id): OrderItem
    {
        $hotel = $request->attributes->get('currentHotel');

        return OrderItem::query()->whereHas('order.diningSession', fn ($q) => $q->where('hotel_id', $hotel->id)->whereIn('outlet_id', $request->attributes->get('accessibleOutletIds', [])))->findOrFail($id);
    }
}
