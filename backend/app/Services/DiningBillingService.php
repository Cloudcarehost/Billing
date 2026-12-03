<?php

namespace App\Services;

use App\Enums\FulfillmentMode;
use App\Enums\InvoiceStatus;
use App\Enums\OutletOrderFlow;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\TaxType;
use App\Events\RestaurantUpdated;
use App\Models\Customer;
use App\Models\DiningSession;
use App\Models\DiningTable;
use App\Models\Hotel;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Support\DiningSessionGuard;
use App\Support\HotelDate;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\RestaurantRealtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DiningBillingService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly OrderService $orders,
        private readonly InvoiceSequenceService $sequences,
        private readonly DiningSessionTimelineService $timeline,
    ) {}

    public function openSession(DiningTable $table, User $user, array $data): DiningSession
    {
        return DB::transaction(function () use ($table, $user, $data) {
            $table = DiningTable::query()->with('outlet:id,hotel_id,order_flow,minimum_bill_enabled,minimum_bill_amount,minimum_bill_tax_rate')->lockForUpdate()->findOrFail($table->id);
            if (! $table->is_active) {
                $this->invalid('table', 'This dining table is inactive.');
            }
            if (DiningSession::occupying($table->id, true)) {
                $this->invalid('table', 'This dining table already has an active session.');
            }
            $initialStatus = $table->outlet->order_flow === OutletOrderFlow::DirectBill->value
                ? 'pending_bill'
                : 'occupied';
            $minimumBillEnabled = ! $table->isParcel()
                && $table->outlet->minimum_bill_enabled
                && Money::toMinor($table->outlet->minimum_bill_amount) > 0;
            $session = DiningSession::query()->create([
                'hotel_id' => $table->outlet->hotel_id,
                'outlet_id' => $table->outlet_id,
                'dining_table_id' => $table->id,
                'waiter_id' => $data['waiter_id'] ?? $user->id,
                'customer_id' => $data['customer_id'] ?? null,
                'guest_count' => $data['guest_count'] ?? 1,
                'notes' => $data['notes'] ?? null,
                'status' => $initialStatus,
                'minimum_bill_enabled_snapshot' => $minimumBillEnabled,
                'minimum_bill_amount_snapshot' => $minimumBillEnabled ? $table->outlet->minimum_bill_amount : 0,
                'minimum_bill_tax_rate_snapshot' => $minimumBillEnabled ? $table->outlet->minimum_bill_tax_rate : 0,
                'minimum_bill_applied' => $minimumBillEnabled,
                'opened_at' => now(),
            ]);
            $session->refreshTotals();
            $this->timeline->recordAfterCommit($session, 'session.opened', $user, [
                'table_id' => $table->id,
                'table_name' => $table->name,
                'table_code' => $table->code,
                'guest_count' => $session->guest_count,
            ], occurredAt: $session->opened_at, dedupeKey: "session-opened:{$session->id}");
            ReportService::invalidateDashboard($session->hotel_id);
            RestaurantUpdated::dispatch('session_opened', $session->hotel_id, $session->outlet_id, $session->dining_table_id, $session->id, null, null, $session->waiter_id, null, RestaurantRealtime::payload($session->load('diningTable', 'waiter')));
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session;
        });
    }

    public function assignWaiter(DiningSession $session, User $waiter, User $actor): DiningSession
    {
        return DB::transaction(function () use ($session, $waiter, $actor) {
            $session = DiningSession::query()->lockForUpdate()->findOrFail($session->id);
            if (! in_array($session->status, ['occupied', 'pending_bill'], true)) {
                $this->invalid('session', 'A waiter can only be assigned on an open dining session.');
            }
            $session->update(['waiter_id' => $waiter->id]);
            $this->timeline->recordAfterCommit($session, 'session.waiter_assigned', $actor, [
                'waiter_id' => $waiter->id,
                'waiter_name' => $waiter->name,
            ], dedupeKey: "waiter-assigned:{$session->id}:".now()->format('YmdHisv'));
            RestaurantRealtime::dispatchToMembers('session_assigned', $session->fresh(['diningTable', 'waiter', 'joinedTables:id,name']), [
                'waiter_id' => $waiter->id,
                'waiter_name' => $waiter->name,
            ]);

            return $session->fresh();
        });
    }

    /**
     * @param  list<int>  $tableIds
     */
    public function mergeTables(DiningSession $session, array $tableIds, ?int $primaryTableId, User $actor): DiningSession
    {
        return DB::transaction(function () use ($session, $tableIds, $primaryTableId, $actor) {
            $session = DiningSession::query()->with('joinedTables:id,name', 'diningTable')->lockForUpdate()->findOrFail($session->id);
            if (! in_array($session->status, ['occupied', 'pending_bill'], true)) {
                $this->invalid('session', 'Only an open session can merge tables.');
            }
            $wanted = collect($tableIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
            $primaryId = $primaryTableId ? (int) $primaryTableId : $session->dining_table_id;
            $group = collect($session->memberTableIds())->merge($wanted)->push($primaryId)->unique()->values();
            $tables = DiningTable::query()->whereIn('id', $group)->lockForUpdate()->get()->keyBy('id');
            $pending = $group->all();
            $seen = [];
            while ($pending !== []) {
                $tableId = (int) array_shift($pending);
                if (isset($seen[$tableId])) {
                    continue;
                }
                $seen[$tableId] = true;
                $table = $tables->get($tableId) ?? DiningTable::query()->lockForUpdate()->find($tableId);
                if (! $table) {
                    $this->invalid('table_ids', 'One or more tables were not found.');
                }
                $tables[$tableId] = $table;
                if ($table->outlet_id !== $session->outlet_id) {
                    $this->invalid('table_ids', 'Merged tables must belong to the same outlet.');
                }
                if ($table->isParcel()) {
                    $this->invalid('table_ids', 'Parcel orders cannot be merged with dine-in tables.');
                }
                if (! $table->is_active) {
                    $this->invalid('table_ids', 'An inactive table cannot be merged.');
                }
                $other = DiningSession::occupying($tableId, true);
                if ($other && $other->id !== $session->id) {
                    $absorbed = $other->memberTableIds();
                    $this->absorbSession($other, $session);
                    foreach ($absorbed as $absorbedId) {
                        if (! isset($seen[$absorbedId])) {
                            $pending[] = $absorbedId;
                        }
                    }
                    $group = $group->merge($absorbed)->unique()->values();
                }
            }
            if (! $tables->has($primaryId)) {
                $this->invalid('primary_table_id', 'The main table must be part of the merged group.');
            }
            $extras = $group->reject(fn ($id) => $id === $primaryId)->all();
            $session->joinedTables()->sync($extras);
            if ($primaryId !== $session->dining_table_id) {
                $session->update(['dining_table_id' => $primaryId]);
            }
            $this->recalculate($session);
            $session = $session->fresh()->load('diningTable', 'waiter', 'joinedTables:id,name,code', 'orders.items');
            $this->timeline->recordAfterCommit($session, 'session.tables_merged', $actor, [
                'primary_table_id' => $session->dining_table_id,
                'primary_table_name' => $session->diningTable?->name,
                'tables' => $session->joinedTables->map->only(['id', 'name', 'code'])->values()->all(),
            ], dedupeKey: "tables-merged:{$session->id}:".now()->format('YmdHisv'));
            RestaurantRealtime::dispatchToMembers('tables_merged', $session);
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session;
        });
    }

    public function unmergeTable(DiningSession $session, int $tableId, User $actor): DiningSession
    {
        return DB::transaction(function () use ($session, $tableId, $actor) {
            $session = DiningSession::query()->with('joinedTables:id,name')->lockForUpdate()->findOrFail($session->id);
            if (! in_array($session->status, ['occupied', 'pending_bill'], true)) {
                $this->invalid('session', 'Only an open session can release a merged table.');
            }
            if ($tableId === $session->dining_table_id) {
                $this->invalid('table', 'Choose a different main table before removing this one.');
            }
            if (! $session->joinedTables->contains('id', $tableId)) {
                $this->invalid('table', 'That table is not part of this merged group.');
            }
            $session->joinedTables()->detach($tableId);
            $table = DiningTable::query()->find($tableId);
            $this->timeline->recordAfterCommit($session, 'session.table_unmerged', $actor, [
                'table_id' => $tableId,
                'table_name' => $table?->name,
            ], dedupeKey: "table-unmerged:{$session->id}:{$tableId}:".now()->format('YmdHisv'));
            RestaurantUpdated::dispatch('table_closed', $session->hotel_id, $session->outlet_id, $tableId, $session->id, null, null, $session->waiter_id, null, RestaurantRealtime::payload($session->fresh(['diningTable', 'waiter', 'joinedTables:id,name']), [
                'joined_table_ids' => [$tableId],
                'reason' => 'unmerged',
                'table_name' => $table?->name,
            ]));
            $session = $session->fresh()->load('diningTable', 'waiter', 'joinedTables:id,name,code', 'orders.items');
            RestaurantRealtime::dispatchToMembers('tables_merged', $session);
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session;
        });
    }

    public function shiftTable(DiningSession $session, int $sourceTableId, int $targetTableId, User $user, AuditService $audit): DiningSession
    {
        return DB::transaction(function () use ($session, $sourceTableId, $targetTableId, $user, $audit) {
            $session = DiningSession::query()->with('joinedTables:id,name,code', 'diningTable')->lockForUpdate()->findOrFail($session->id);
            if (! in_array($session->status, ['occupied', 'pending_bill'], true)) {
                $this->invalid('session', 'Only an open dining session can be shifted.');
            }
            if ($session->invoices()->exists()) {
                $this->invalid('session', 'A table cannot be shifted after a final invoice has been created.');
            }

            $memberIds = collect($session->memberTableIds())->map(fn ($id) => (int) $id);
            if (! $memberIds->contains($sourceTableId)) {
                $this->invalid('source_table_id', 'The source table is not part of this dining session.');
            }
            if ($memberIds->contains($targetTableId)) {
                $this->invalid('target_table_id', 'Choose an available table outside the current group.');
            }

            $tables = DiningTable::query()->whereIn('id', [$sourceTableId, $targetTableId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $tables->get($sourceTableId);
            $target = $tables->get($targetTableId);
            if (! $source) {
                $this->invalid('source_table_id', 'The source table was not found.');
            }
            if (! $target) {
                $this->invalid('target_table_id', 'The destination table was not found.');
            }
            if ($source->outlet_id !== $session->outlet_id || $target->outlet_id !== $session->outlet_id) {
                $this->invalid('target_table_id', 'Tables can only be shifted within the same outlet.');
            }
            if ($source->isParcel() || $target->isParcel()) {
                $this->invalid('target_table_id', 'Parcel tables cannot be used for a table shift.');
            }
            if (! $target->is_active) {
                $this->invalid('target_table_id', 'The destination table is inactive.');
            }
            if (DiningSession::occupying($targetTableId, true)) {
                $this->invalid('target_table_id', 'The destination table is no longer available.');
            }

            if ($sourceTableId === (int) $session->dining_table_id) {
                $session->update(['dining_table_id' => $targetTableId]);
            } else {
                $session->joinedTables()->detach($sourceTableId);
                $session->joinedTables()->attach($targetTableId);
            }
            if ($source->waiter_called_at !== null) {
                $source->update(['waiter_called_at' => null]);
            }
            if ($target->waiter_called_at !== null) {
                $target->update(['waiter_called_at' => null]);
            }

            $session = $session->fresh()->load('diningTable', 'waiter', 'joinedTables:id,name,code', 'orders.items', 'invoice');
            $audit->record($session, 'dining_session.table_shifted', $user, $session->hotel_id, $session->outlet_id, [
                'source_table_id' => $sourceTableId,
                'source_table_name' => $source->name,
                'target_table_id' => $targetTableId,
                'target_table_name' => $target->name,
            ]);
            $this->timeline->recordAfterCommit($session, 'session.table_shifted', $user, [
                'source_table_id' => $sourceTableId,
                'source_table_name' => $source->name,
                'target_table_id' => $targetTableId,
                'target_table_name' => $target->name,
            ], dedupeKey: "table-shifted:{$session->id}:{$sourceTableId}:{$targetTableId}:".now()->format('YmdHisv'));
            RestaurantRealtime::dispatchTableShifted($session, $sourceTableId, $targetTableId);
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session;
        });
    }

    public function addOrder(DiningSession $session, User $user, array $items, ?string $notes = null): DiningSession
    {
        return DB::transaction(function () use ($session, $user, $items, $notes) {
            $session = DiningSession::query()->with(['hotel', 'outlet'])->lockForUpdate()->findOrFail($session->id);
            $billingOnlyCorrection = $session->status === 'closed' && $session->correction_of_invoice_id;
            if (! $billingOnlyCorrection) {
                DiningSessionGuard::assertOccupied($session);
            } elseif ($session->invoice()->exists()) {
                $this->invalid('session', 'This corrected bill has already been finalised.');
            }
            $directBill = $billingOnlyCorrection || $session->outlet?->order_flow === OutletOrderFlow::DirectBill->value;
            $round = ((int) $session->orders()->lockForUpdate()->max('round_number')) + 1;
            $order = $session->orders()->create(['created_by' => $user->id, 'ticket_number' => "ORD-{$session->id}-{$round}", 'round_number' => $round, 'sent_at' => now(), 'notes' => $notes]);
            $products = Product::query()->where('hotel_id', $session->hotel_id)->whereIn('id', collect($items)->pluck('product_id'))->where('is_active', true)->get()->keyBy('id');
            foreach ($items as $item) {
                $product = $products->get($item['product_id']);
                if (! $product) {
                    $this->invalid('items', 'One or more selected products are not available for this hotel.');
                }
                $quantity = (float) $item['quantity'];
                $isDirect = $directBill || $product->fulfillment_mode === FulfillmentMode::Direct->value;
                foreach ($this->ticketQuantities($product, $quantity, $isDirect) as $unitQty) {
                    $line = Money::taxedLine($product->selling_price, $unitQty, $product->tax_rate, (bool) $product->price_includes_tax);
                    $orderItem = $order->items()->create([
                        'product_id' => $product->id,
                        'kitchen_station_id' => $isDirect ? null : $product->kitchen_station_id,
                        'fulfillment_mode' => $isDirect ? FulfillmentMode::Direct->value : $product->fulfillment_mode,
                        'service_route' => $product->fulfillment_mode,
                        'item_name' => $product->name,
                        'sku' => $product->sku,
                        'unit' => $product->unit,
                        'quantity' => $unitQty,
                        'unit_price' => $product->selling_price,
                        'unit_cost' => $product->cost_price,
                        'tax_rate' => $product->tax_rate,
                        'tax_amount' => $line['tax'],
                        'line_subtotal' => $line['subtotal'],
                        'line_total' => $line['total'],
                        'kitchen_note' => $isDirect ? null : ($item['kitchen_note'] ?? null),
                        'status' => $isDirect ? 'ready' : 'pending',
                        'ready_at' => $isDirect ? now() : null,
                    ]);
                    $deductOnSend = $directBill || $session->hotel->inventory_deduction_rule !== 'served';
                    if ($isDirect && $deductOnSend) {
                        $this->inventory->deductForItem($orderItem->load('product', 'order.diningSession.hotel'), $user);
                        $orderItem->update(['inventory_deducted' => true]);
                    }
                }
            }
            $this->orders->synchronizeStatus($order);
            $this->recalculate($session);
            $order->load(['items', 'creator:id,name', 'diningSession.diningTable', 'diningSession.joinedTables:id,name']);
            $session->load(['diningTable', 'waiter', 'joinedTables:id,name,code', 'orders.items']);
            $timelineItems = $order->items->map(fn (OrderItem $item) => [
                'id' => $item->id,
                'name' => $item->item_name,
                'quantity' => $item->quantity,
                'service_route' => $item->service_route,
            ])->values()->all();
            $this->timeline->recordAfterCommit($session, 'order.added', $user, [
                'table_name' => $session->displayName(),
                'ticket_number' => $order->ticket_number,
                'items' => $timelineItems,
                'notes' => $notes,
            ], ['order_id' => $order->id], $order->sent_at, "order-added:{$order->id}");
            $kitchenTimelineItems = collect($timelineItems)->where('service_route', FulfillmentMode::Kitchen->value)->values()->all();
            if ($kitchenTimelineItems !== []) {
                $this->timeline->recordAfterCommit($session, 'order.sent_to_kitchen', $user, [
                    'table_name' => $session->displayName(),
                    'ticket_number' => $order->ticket_number,
                    'items' => $kitchenTimelineItems,
                ], ['order_id' => $order->id], $order->sent_at, "order-kitchen-sent:{$order->id}");
            }
            $payload = [
                'ticket_number' => $order->ticket_number,
                'kitchen_items' => $directBill ? [] : $order->items->where('fulfillment_mode', 'kitchen')->map(fn ($item) => RestaurantRealtime::kitchenItem($item))->values()->all(),
            ];
            if ($directBill) {
                $liveTicket = RestaurantRealtime::liveTicket($order);
                $payload['live_ticket'] = count($liveTicket['items']) > 0 ? $liveTicket : null;
            }
            if (! $billingOnlyCorrection) {
                RestaurantRealtime::dispatchToMembers('order_sent', $session, $payload, $order->id);
            }
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session->fresh();
        });
    }

    public function moveOpenKitchenItemsToBill(Outlet $outlet, User $user): int
    {
        return DB::transaction(function () use ($outlet, $user) {
            $sessionIds = DiningSession::query()
                ->where('outlet_id', $outlet->id)
                ->whereIn('status', ['occupied', 'pending_bill'])
                ->lockForUpdate()
                ->pluck('id');
            $items = $sessionIds->isEmpty()
                ? collect()
                : OrderItem::query()
                    ->with(['product', 'order.diningSession.hotel'])
                    ->whereHas('order', fn ($query) => $query->whereIn('dining_session_id', $sessionIds))
                    ->whereIn('status', ['pending', 'preparing', 'ready'])
                    ->lockForUpdate()
                    ->get();
            $ids = $items->pluck('id');
            if ($ids->isNotEmpty()) {
                OrderItem::query()->whereIn('id', $ids)->update([
                    'fulfillment_mode' => FulfillmentMode::Direct->value,
                    'kitchen_station_id' => null,
                    'status' => 'ready',
                    'kitchen_note' => null,
                ]);
                OrderItem::query()->whereIn('id', $ids)->whereNull('ready_at')->update(['ready_at' => now()]);
                foreach ($items->where('inventory_deducted', false) as $item) {
                    $this->inventory->deductForItem($item, $user);
                    $item->update(['inventory_deducted' => true]);
                }
                foreach (Order::query()->whereIn('dining_session_id', $sessionIds)->get() as $order) {
                    $this->orders->synchronizeStatus($order);
                }
            }
            RestaurantUpdated::dispatch('outlet_flow_changed', $outlet->hotel_id, $outlet->id, null, null, null, null, null, null, [
                'order_flow' => $outlet->order_flow,
                'moved_item_count' => $ids->count(),
            ]);

            return $ids->count();
        });
    }

    public function requestBill(DiningSession $session, ?User $actor = null): DiningSession
    {
        return DB::transaction(function () use ($session, $actor) {
            $session = DiningSession::query()->lockForUpdate()->findOrFail($session->id);
            if ($session->status !== 'occupied') {
                $this->invalid('session', 'Only an occupied session can request a bill.');
            } $this->recalculate($session);
            $session->update(['status' => 'pending_bill']);
            $this->timeline->recordAfterCommit($session, 'bill.requested', $actor, [
                'total_amount' => $session->total_amount,
            ], dedupeKey: "bill-requested:{$session->id}:".now()->format('YmdHisv'));
            ReportService::invalidateDashboard($session->hotel_id);
            RestaurantRealtime::dispatchToMembers('bill_requested', $session->load('diningTable', 'waiter', 'joinedTables:id,name', 'orders.items'));
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session->fresh();
        });
    }

    public function closeWithoutSale(DiningSession $session, User $user, string $reason, AuditService $audit): DiningSession
    {
        return DB::transaction(function () use ($session, $user, $reason, $audit) {
            $session = DiningSession::query()->with('orders.items')->lockForUpdate()->findOrFail($session->id);
            if ($session->status !== 'pending_bill' && ! $session->correction_of_invoice_id) {
                $this->invalid('session', 'Request the bill before closing a zero-value session without a sale.');
            }
            if ($session->invoice()->exists()) {
                $this->invalid('session', 'A session with an invoice cannot be closed without a sale.');
            }
            $this->recalculate($session);
            if (Money::toMinor($session->total_amount) !== 0) {
                $this->invalid('session', 'Only a zero-value session can be closed without a sale.');
            }

            $session->update([
                'status' => 'closed',
                'closed_at' => now(),
                'correction_of_invoice_id' => null,
                'closed_without_sale_by' => $user->id,
                'closed_without_sale_reason' => $reason,
            ]);
            $audit->record($session, 'dining_session.closed_without_sale', $user, $session->hotel_id, $session->outlet_id, ['reason' => $reason]);
            $this->timeline->recordAfterCommit($session, 'session.closed_without_sale', $user, [
                'reason' => $reason,
            ], occurredAt: $session->closed_at, dedupeKey: "session-closed-without-sale:{$session->id}");
            ReportService::invalidateDashboard($session->hotel_id);
            $this->closeMembers($session, ['reason' => 'closed_without_sale']);

            return $session->fresh();
        });
    }

    public function cancelParcel(DiningSession $session, User $user, AuditService $audit): DiningSession
    {
        return DB::transaction(function () use ($session, $user, $audit) {
            $session = DiningSession::query()->with(['diningTable', 'orders.items'])->lockForUpdate()->findOrFail($session->id);
            if (! $session->diningTable?->isParcel()) {
                $this->invalid('session', 'Only a parcel order can be cancelled this way.');
            }
            if (! in_array($session->status, ['occupied', 'pending_bill'], true)) {
                $this->invalid('session', 'This parcel is no longer open.');
            }
            if ($session->invoice()->exists()) {
                $this->invalid('session', 'Void the final bill before cancelling this parcel.');
            }

            $itemIds = $session->orders->flatMap->items->where('status', '!=', 'cancelled')->pluck('id');
            foreach ($itemIds as $itemId) {
                $this->orders->cancelItem(OrderItem::query()->findOrFail($itemId), 'Parcel cancelled', $user, $this->inventory);
            }

            $session = DiningSession::query()->lockForUpdate()->findOrFail($session->id);
            $session->update([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_without_sale_by' => $user->id,
                'closed_without_sale_reason' => 'Parcel cancelled',
            ]);
            $audit->record($session, 'dining_session.parcel_cancelled', $user, $session->hotel_id, $session->outlet_id, [
                'items_cancelled' => $itemIds->count(),
            ]);
            $this->timeline->recordAfterCommit($session, 'session.parcel_cancelled', $user, [
                'items_cancelled' => $itemIds->count(),
            ], occurredAt: $session->closed_at, dedupeKey: "parcel-cancelled:{$session->id}");
            ReportService::invalidateDashboard($session->hotel_id);
            $this->closeMembers($session, ['reason' => 'parcel_cancelled']);

            return $session->fresh();
        });
    }

    public function applyDiscount(DiningSession $session, ?float $amount = null, ?float $percent = null, ?User $actor = null): DiningSession
    {
        return DB::transaction(function () use ($session, $amount, $percent, $actor) {
            $session = DiningSession::query()->lockForUpdate()->findOrFail($session->id);
            if ((! in_array($session->status, ['occupied', 'pending_bill'], true) && ! $session->correction_of_invoice_id) || $session->invoice()->exists()) {
                $this->invalid('session', 'Discounts can only be changed before an invoice is created.');
            }
            $session->refreshTotals();
            $maximumMinor = Money::toMinor($session->subtotal) + Money::toMinor($session->tax_amount) + Money::toMinor($session->service_charge_amount);
            if ($percent !== null) {
                if ($percent < 0 || $percent > 100) {
                    $this->invalid('discount_percent', 'Discount percent must be between 0 and 100.');
                }
                $session->update([
                    'discount_percent' => $percent,
                    'discount_amount' => Money::fromMinor((int) round($maximumMinor * $percent / 100, 0, PHP_ROUND_HALF_UP)),
                ]);
            } else {
                $amountMinor = Money::toMinor($amount ?? 0);
                if ($amountMinor > $maximumMinor) {
                    $this->invalid('discount_amount', 'Discount cannot exceed the current bill total.');
                }
                $session->update([
                    'discount_percent' => null,
                    'discount_amount' => Money::fromMinor($amountMinor),
                ]);
            }
            $session->refreshTotals();
            $this->timeline->recordAfterCommit($session, 'bill.discount_applied', $actor, [
                'discount_amount' => $session->discount_amount,
                'discount_percent' => $session->discount_percent,
                'total_amount' => $session->total_amount,
            ], dedupeKey: "discount-applied:{$session->id}:".now()->format('YmdHisv'));
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session->fresh();
        });
    }

    public function setMinimumBillApplied(DiningSession $session, bool $applied, User $actor, AuditService $audit): DiningSession
    {
        return DB::transaction(function () use ($session, $applied, $actor, $audit) {
            $session = DiningSession::query()->with('diningTable')->lockForUpdate()->findOrFail($session->id);
            if ((! in_array($session->status, ['occupied', 'pending_bill'], true) && ! $session->correction_of_invoice_id) || $session->invoice()->exists()) {
                $this->invalid('session', 'The minimum bill can only be changed before an invoice is created.');
            }
            if (! $session->minimum_bill_enabled_snapshot || $session->diningTable?->isParcel()) {
                $this->invalid('minimum_bill_applied', 'This session does not have a minimum table bill.');
            }
            if ((bool) $session->minimum_bill_applied === $applied) {
                $session->refreshTotals();

                return $session->fresh();
            }

            $previousApplied = (bool) $session->minimum_bill_applied;
            $previousTotal = (string) $session->total_amount;
            $session->update(['minimum_bill_applied' => $applied]);
            $session->refreshTotals();
            $session->refresh();
            $audit->record(
                $session,
                $applied ? 'billing.minimum_bill_applied' : 'billing.minimum_bill_waived',
                $actor,
                $session->hotel_id,
                $session->outlet_id,
                [
                    'target' => $session->minimum_bill_amount_snapshot,
                    'charge' => $session->minimum_bill_charge,
                    'tax' => $session->minimum_bill_tax_amount,
                    'total' => $session->total_amount,
                    'previous_applied' => $previousApplied,
                    'previous_total' => $previousTotal,
                ],
            );
            $this->timeline->recordAfterCommit(
                $session,
                $applied ? 'bill.minimum_applied' : 'bill.minimum_waived',
                $actor,
                [
                    'minimum_bill_target' => $session->minimum_bill_amount_snapshot,
                    'minimum_bill_charge' => $session->minimum_bill_charge,
                    'minimum_bill_tax_amount' => $session->minimum_bill_tax_amount,
                    'total_amount' => $session->total_amount,
                    'previous_applied' => $previousApplied,
                    'previous_total' => $previousTotal,
                ],
                dedupeKey: "minimum-bill:{$session->id}:".($applied ? 'applied' : 'waived').':'.now()->format('YmdHisv'),
            );
            RestaurantRealtime::dispatchToMembers('billing_totals_updated', $session, [
                'minimum_bill_applied' => $session->minimum_bill_applied,
                'minimum_bill_charge' => $session->minimum_bill_charge,
                'minimum_bill_tax_amount' => $session->minimum_bill_tax_amount,
                'total_amount' => $session->total_amount,
            ]);
            OpenBillSnapshotService::queue($session->hotel_id);

            return $session->fresh();
        });
    }

    public function createInvoice(DiningSession $session, User $user, Hotel $hotel, array $guest = []): Invoice
    {
        return DB::transaction(function () use ($session, $user, $hotel, $guest) {
            $session = DiningSession::query()->with('orders.items.product.category', 'customer')->lockForUpdate()->findOrFail($session->id);
            $billingCorrection = $session->status === 'closed' && $session->correction_of_invoice_id;
            if ($session->status !== 'pending_bill' && ! $billingCorrection) {
                $this->invalid('session', 'Request the bill before creating an invoice.');
            }
            if ($session->invoice()->exists()) {
                $this->invalid('session', 'An invoice already exists for this dining session.');
            }
            $this->recalculate($session);
            if (Money::toMinor($session->total_amount) === 0) {
                $this->invalid('session', 'A zero-value session must be closed without a sale instead of creating an invoice.');
            }
            $businessDate = HotelDate::businessDate($hotel);
            $period = HotelDate::period($hotel);
            $outlet = Outlet::query()->lockForUpdate()->findOrFail($session->outlet_id);
            $number = $this->sequences->nextNumber($outlet->id, $period);
            $invoiceTax = Money::fromMinor(Money::toMinor($session->tax_amount) + Money::toMinor($session->minimum_bill_tax_amount));
            [$cgst, $sgst] = Money::splitHalves($invoiceTax);
            $guest = $this->guestSnapshot($session, $guest);
            if (! empty($guest['customer_id']) && ! $session->customer_id) {
                $session->update(['customer_id' => $guest['customer_id']]);
            }
            $chargedToId = $guest['charged_to_user_id'] ?? null;
            $invoice = Invoice::query()->create(['hotel_id' => $session->hotel_id, 'outlet_id' => $session->outlet_id, 'customer_id' => $guest['customer_id'], 'dining_session_id' => $session->id, 'created_by' => $user->id, 'charged_to_user_id' => $chargedToId, 'replaces_invoice_id' => $session->correction_of_invoice_id, 'invoice_number' => sprintf('%s-%s-%06d', $outlet->invoice_prefix, $period, $number), 'status' => InvoiceStatus::Issued->value, 'payment_status' => PaymentStatus::Unpaid->value, 'business_date' => $businessDate, 'billed_at' => now(), 'customer_name' => $guest['customer_name'], 'customer_phone' => $guest['customer_phone'], 'customer_email' => $guest['customer_email'], 'customer_gstin' => $guest['customer_gstin'], 'subtotal' => $session->subtotal, 'discount_amount' => $session->discount_amount, 'tax_amount' => $invoiceTax, 'cgst_amount' => $cgst, 'sgst_amount' => $sgst, 'service_charge_amount' => $session->service_charge_amount, 'minimum_bill_target' => $session->minimum_bill_amount_snapshot, 'minimum_bill_tax_rate' => $session->minimum_bill_tax_rate_snapshot, 'minimum_bill_applied' => $session->minimum_bill_applied, 'minimum_bill_charge' => $session->minimum_bill_charge, 'minimum_bill_tax_amount' => $session->minimum_bill_tax_amount, 'total_amount' => $session->total_amount, 'balance_amount' => $session->total_amount]);
            foreach ($session->orders->flatMap->items->where('status', '!=', 'cancelled') as $item) {
                [$itemCgst, $itemSgst] = Money::splitHalves($item->tax_amount);
                $invoice->items()->create([
                    'product_id' => $item->product_id,
                    'order_item_id' => $item->id,
                    'item_name' => $item->item_name,
                    'category_name' => $item->product?->category?->name,
                    'print_on_bill' => $item->product?->category?->print_on_bill ?? true,
                    'sku' => $item->sku,
                    'hsn_code' => $item->product?->hsn_code,
                    'unit' => $item->unit,
                    'serving_size' => $item->product?->serving_size,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'unit_cost' => $item->unit_cost,
                    'discount_amount' => $item->discount_amount,
                    'tax_rate' => $item->tax_rate,
                    'tax_type' => $item->product?->price_includes_tax ? TaxType::Inclusive->value : TaxType::Exclusive->value,
                    'tax_amount' => $item->tax_amount,
                    'line_subtotal' => $item->line_subtotal,
                    'line_total' => $item->line_total,
                    'cgst_amount' => $itemCgst,
                    'sgst_amount' => $itemSgst,
                    'igst_amount' => 0,
                ]);
            }

            $this->timeline->recordAfterCommit($session, 'invoice.created', $user, [
                'invoice_number' => $invoice->invoice_number,
                'total_amount' => $invoice->total_amount,
                'business_date' => $invoice->business_date?->toDateString(),
                'minimum_bill_applied' => $invoice->minimum_bill_applied,
                'minimum_bill_target' => $invoice->minimum_bill_target,
                'minimum_bill_charge' => $invoice->minimum_bill_charge,
                'minimum_bill_tax_amount' => $invoice->minimum_bill_tax_amount,
            ], ['invoice_id' => $invoice->id], $invoice->billed_at, "invoice-created:{$invoice->id}");
            ReportService::invalidateDashboard($invoice->hotel_id);
            if (! $billingCorrection) {
                RestaurantRealtime::dispatchToMembers('invoice_created', $session->load('diningTable', 'waiter', 'invoice', 'joinedTables:id,name'), [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                ]);
            }
            $session->update(['correction_of_invoice_id' => null]);

            return $invoice->load('items', 'payments', 'diningSession.diningTable', 'chargedTo:id,name', 'replaces:id,invoice_number,status');
        });
    }

    public function recordPayment(Invoice $invoice, User $user, array $data): Invoice
    {
        return DB::transaction(function () use ($invoice, $user, $data) {
            $invoice = Invoice::query()->with('diningSession')->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== 'issued' || $invoice->payment_status === 'paid') {
                $this->invalid('invoice', 'This invoice cannot accept another payment.');
            }
            $amountMinor = Money::toMinor($data['amount']);
            $balanceMinor = Money::toMinor($invoice->balance_amount);
            if ($amountMinor > $balanceMinor) {
                $this->invalid('amount', 'Payment cannot exceed the remaining balance.');
            }
            $payment = $invoice->payments()->create(['received_by' => $user->id, 'type' => PaymentType::Payment->value, 'method' => $data['method'], 'amount' => Money::fromMinor($amountMinor), 'reference_number' => $data['reference_number'] ?? null, 'notes' => $data['notes'] ?? null, 'paid_at' => now()]);
            $paidMinor = $invoice->payments()->get()->sum(fn ($payment) => Money::toMinor($payment->amount));
            $totalMinor = Money::toMinor($invoice->total_amount);
            $balanceMinor = max(0, $totalMinor - $paidMinor);
            $invoice->update(['paid_amount' => Money::fromMinor($paidMinor), 'balance_amount' => Money::fromMinor($balanceMinor), 'payment_status' => $balanceMinor === 0 ? PaymentStatus::Paid->value : PaymentStatus::Partial->value]);
            if ($invoice->diningSession) {
                $this->timeline->recordAfterCommit($invoice->diningSession, 'payment.received', $user, [
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => $payment->amount,
                    'payment_method' => $payment->method,
                    'reference_number' => $payment->reference_number,
                    'balance_amount' => Money::fromMinor($balanceMinor),
                ], ['invoice_id' => $invoice->id], $payment->paid_at, "payment:{$payment->id}");
            }
            app(InvoiceReceivableService::class)->settleIfPaid($invoice, $user);
            if ($invoice->receivable()->exists()) {
                RestaurantUpdated::dispatch('receivable_updated', $invoice->hotel_id, $invoice->outlet_id, null, $invoice->dining_session_id, null, null, null, null, [
                    'invoice_id' => $invoice->id,
                    'payment_status' => $invoice->payment_status,
                    'paid_amount' => $invoice->paid_amount,
                    'balance_amount' => $invoice->balance_amount,
                ]);
            }
            if ($balanceMinor === 0 && $invoice->diningSession && $invoice->diningSession->status !== 'closed') {
                $invoice->diningSession()->update(['status' => 'closed', 'closed_at' => now()]);
                $closed = $invoice->diningSession->fresh();
                if ($closed) {
                    $this->timeline->recordAfterCommit($closed, 'session.closed', $user, [
                        'invoice_number' => $invoice->invoice_number,
                        'reason' => 'paid_in_full',
                    ], ['invoice_id' => $invoice->id], $closed->closed_at, "session-closed:{$closed->id}:{$invoice->id}");
                    $this->closeMembers($closed, ['invoice_id' => $invoice->id]);
                }
            }
            ReportService::invalidateDashboard($invoice->hotel_id);

            return $invoice->fresh()->load('items', 'payments.receiver:id,name', 'diningSession.diningTable', 'chargedTo:id,name', 'receivable.assignee:id,name', 'replaces:id,invoice_number,status', 'replacement:id,invoice_number,status,replaces_invoice_id');
        });
    }

    public function attachGuestDetails(Invoice $invoice, array $guest): Invoice
    {
        return DB::transaction(function () use ($invoice, $guest) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === InvoiceStatus::Voided->value) {
                $this->invalid('invoice', 'Customer details cannot be added to a voided invoice.');
            }
            $snapshot = $this->guestSnapshot($invoice->diningSession, $guest, $invoice);
            $invoice->update($snapshot);
            if ($invoice->dining_session_id && ! empty($snapshot['customer_id'])) {
                $invoice->diningSession()?->update(['customer_id' => $snapshot['customer_id']]);
            }

            return $invoice->fresh()->load('customer', 'items', 'payments', 'diningSession.diningTable');
        });
    }

    /** @param array<string, mixed> $guest */
    private function guestSnapshot(?DiningSession $session, array $guest, ?Invoice $invoice = null): array
    {
        $blank = static fn (mixed $value): ?string => filled($value) ? trim((string) $value) : null;
        $customerId = $guest['customer_id'] ?? $session?->customer_id ?? $invoice?->customer_id;
        $customer = $customerId ? Customer::query()->find($customerId) : ($session?->customer ?? $invoice?->customer);

        return [
            'customer_id' => $customer?->id,
            'customer_name' => $blank($guest['customer_name'] ?? null) ?? $invoice?->customer_name ?? $customer?->name,
            'customer_phone' => $blank($guest['customer_phone'] ?? null) ?? $invoice?->customer_phone ?? $customer?->phone,
            'customer_email' => $blank($guest['customer_email'] ?? null) ?? $invoice?->customer_email ?? $customer?->email,
            'customer_gstin' => $blank($guest['customer_gstin'] ?? null) ?? $invoice?->customer_gstin ?? $customer?->gstin ?? $customer?->tax_number,
            'charged_to_user_id' => $guest['charged_to_user_id'] ?? $invoice?->charged_to_user_id,
        ];
    }

    private function recalculate(DiningSession $session): void
    {
        $session->refreshTotals();
    }

    private function absorbSession(DiningSession $other, DiningSession $into): void
    {
        $other->loadMissing('joinedTables:id', 'orders');
        $maxRound = (int) $into->orders()->lockForUpdate()->max('round_number');
        foreach ($other->orders()->orderBy('round_number')->orderBy('id')->get() as $order) {
            $maxRound++;
            $order->update(['dining_session_id' => $into->id, 'round_number' => $maxRound]);
        }
        $into->update(['guest_count' => max(1, (int) $into->guest_count + (int) $other->guest_count)]);
        $into->joinedTables()->syncWithoutDetaching($other->memberTableIds());
        $other->joinedTables()->detach();
        $other->update(['status' => 'closed', 'closed_at' => now(), 'closed_without_sale_reason' => 'Merged into another table']);
    }

    private function closeMembers(DiningSession $session, array $extra = []): void
    {
        $session->loadMissing('diningTable', 'waiter', 'joinedTables:id,name');
        $ids = $session->memberTableIds();
        $payload = RestaurantRealtime::payload($session, array_merge($extra, ['joined_table_ids' => $ids]));
        foreach ($ids as $tableId) {
            RestaurantUpdated::dispatch('table_closed', $session->hotel_id, $session->outlet_id, $tableId, $session->id, null, null, $session->waiter_id, null, $payload);
        }
        $session->joinedTables()->detach();
        OpenBillSnapshotService::queue($session->hotel_id);
    }

    /** @return array<int, float|int> */
    private function ticketQuantities(Product $product, float $quantity, bool $direct): array
    {
        if ($direct || $product->fulfillment_mode !== FulfillmentMode::Kitchen->value) {
            return [$quantity];
        }

        $milli = Quantity::toMilli($quantity);
        if ($milli <= Quantity::SCALE || $milli % Quantity::SCALE !== 0) {
            return [$quantity];
        }

        $count = min(intdiv($milli, Quantity::SCALE), 99);

        return array_fill(0, $count, 1);
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
