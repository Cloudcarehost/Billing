<?php

namespace App\Services;

use App\Models\DiningSession;
use App\Models\DiningSessionEvent;
use App\Models\Hotel;
use App\Models\User;
use App\Support\HotelDate;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiningSessionTimelineService
{
    /**
     * Queue a secondary timeline write after the restaurant operation commits.
     * Timeline failures are deliberately isolated from orders, invoices and payments.
     *
     * @param  array<string, mixed>  $data
     * @param  array{order_id?: int|null, order_item_id?: int|null, invoice_id?: int|null}  $links
     */
    public function recordAfterCommit(
        DiningSession $session,
        string $eventType,
        ?User $actor = null,
        array $data = [],
        array $links = [],
        ?CarbonInterface $occurredAt = null,
        ?string $dedupeKey = null,
    ): void {
        $attributes = $this->attributes($session, $eventType, $actor?->id, $data, $links, $occurredAt, $dedupeKey);
        $write = function () use ($attributes): void {
            try {
                $this->store($attributes);
            } catch (Throwable $exception) {
                Log::warning('Dining session timeline event could not be recorded.', [
                    'dining_session_id' => $attributes['dining_session_id'],
                    'event_type' => $attributes['event_type'],
                    'exception' => $exception->getMessage(),
                ]);
                report($exception);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($write);
        } else {
            $write();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{order_id?: int|null, order_item_id?: int|null, invoice_id?: int|null}  $links
     */
    public function recordNow(
        DiningSession $session,
        string $eventType,
        ?int $actorId = null,
        array $data = [],
        array $links = [],
        ?CarbonInterface $occurredAt = null,
        ?string $dedupeKey = null,
    ): DiningSessionEvent {
        return $this->store($this->attributes($session, $eventType, $actorId, $data, $links, $occurredAt, $dedupeKey));
    }

    public function pruneExpired(): int
    {
        $deleted = 0;
        Hotel::query()->select(['id', 'timezone', 'business_day_starts_at'])->each(function (Hotel $hotel) use (&$deleted): void {
            $oldestDate = HotelDate::businessDay($hotel)->subDays(6)->toDateString();
            [$keepFrom] = HotelDate::databaseRangeForBusinessDates($hotel, $oldestDate, $oldestDate);
            $deleted += DiningSessionEvent::query()
                ->where('hotel_id', $hotel->id)
                ->where('occurred_at', '<', $keepFrom)
                ->delete();
        });

        return $deleted;
    }

    public function backfillRecent(Hotel $hotel): int
    {
        $before = DiningSessionEvent::query()->where('hotel_id', $hotel->id)->count();
        $fromDate = HotelDate::businessDay($hotel)->subDays(6)->toDateString();
        $toDate = HotelDate::businessDate($hotel);
        [$from, $to] = HotelDate::databaseRangeForBusinessDates($hotel, $fromDate, $toDate);

        DiningSession::query()
            ->where('hotel_id', $hotel->id)
            ->where('opened_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('closed_at')->orWhere('closed_at', '>=', $from))
            ->with([
                'diningTable:id,name,code', 'waiter:id,name',
                'orders.creator:id,name', 'orders.items',
                'invoices.creator:id,name', 'invoices.payments.receiver:id,name',
                'invoices.receivable.assignee:id,name', 'invoices.receivable.opener:id,name',
            ])
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use ($from): void {
                foreach ($sessions as $session) {
                    $table = $this->tableSnapshot($session);
                    if ($session->opened_at?->greaterThanOrEqualTo($from)) {
                        $this->recordNow($session, 'session.opened', $session->waiter_id, $table + [
                            'guest_count' => $session->guest_count,
                            'actor_inferred' => true,
                        ], occurredAt: $session->opened_at, dedupeKey: "session-opened:{$session->id}");
                    }

                    foreach ($session->orders as $order) {
                        if ($order->sent_at?->greaterThanOrEqualTo($from)) {
                            $this->recordNow($session, 'order.added', $order->created_by, $table + [
                                'ticket_number' => $order->ticket_number,
                                'items' => $this->itemSnapshots($order->items),
                            ], ['order_id' => $order->id], $order->sent_at, "order-added:{$order->id}");
                        }
                        foreach ($order->items as $item) {
                            foreach ([
                                'item.preparing' => [$item->preparing_at, $item->preparing_by],
                                'item.ready' => [$item->ready_at, $item->ready_by],
                                'item.served' => [$item->served_at, $item->served_by],
                                'item.completed' => [$item->tracked_done_at, null],
                                'item.cancelled' => [$item->cancelled_at, $item->cancelled_by],
                            ] as $type => [$at, $actorId]) {
                                if (! $at?->greaterThanOrEqualTo($from)) {
                                    continue;
                                }
                                $suffix = str_replace('item.', '', $type);
                                $this->recordNow($session, $type, $actorId, $table + [
                                    'item_name' => $item->item_name,
                                    'quantity' => $item->quantity,
                                    'reason' => $type === 'item.cancelled' ? $item->cancel_reason : null,
                                    'actor_inferred' => $type === 'item.completed' && $actorId === null,
                                ], ['order_id' => $order->id, 'order_item_id' => $item->id], $at, "item-{$suffix}:{$item->id}");
                            }
                        }
                    }

                    foreach ($session->invoices as $invoice) {
                        if ($invoice->billed_at?->greaterThanOrEqualTo($from)) {
                            $this->recordNow($session, 'invoice.created', $invoice->created_by, $table + [
                                'invoice_number' => $invoice->invoice_number,
                                'total_amount' => $invoice->total_amount,
                                'minimum_bill_applied' => $invoice->minimum_bill_applied,
                                'minimum_bill_target' => $invoice->minimum_bill_target,
                                'minimum_bill_charge' => $invoice->minimum_bill_charge,
                                'minimum_bill_tax_amount' => $invoice->minimum_bill_tax_amount,
                            ], ['invoice_id' => $invoice->id], $invoice->billed_at, "invoice-created:{$invoice->id}");
                        }
                        foreach ($invoice->payments as $payment) {
                            if (! $payment->paid_at?->greaterThanOrEqualTo($from)) {
                                continue;
                            }
                            $this->recordNow($session, $payment->type === 'refund' ? 'payment.refunded' : 'payment.received', $payment->received_by, $table + [
                                'invoice_number' => $invoice->invoice_number,
                                'amount' => $payment->amount,
                                'payment_method' => $payment->method,
                                'note' => $payment->notes,
                            ], ['invoice_id' => $invoice->id], $payment->paid_at, "payment:{$payment->id}");
                        }
                        $receivable = $invoice->receivable;
                        if ($receivable?->opened_at?->greaterThanOrEqualTo($from)) {
                            $this->recordNow($session, 'invoice.kept_pending', $receivable->opened_by, $table + [
                                'invoice_number' => $invoice->invoice_number,
                                'balance_amount' => $invoice->balance_amount,
                                'assigned_to_user_id' => $receivable->assigned_to_user_id,
                                'assigned_to_name' => $receivable->assignee?->name,
                                'note' => $receivable->note,
                            ], ['invoice_id' => $invoice->id], $receivable->opened_at, "receivable-opened:{$receivable->id}");
                        }
                    }

                    if ($session->closed_at?->greaterThanOrEqualTo($from)) {
                        $this->recordNow($session, 'session.closed', $session->closed_without_sale_by, $table + [
                            'reason' => $session->closed_without_sale_reason,
                            'actor_inferred' => $session->closed_without_sale_by === null,
                        ], occurredAt: $session->closed_at, dedupeKey: "session-closed:{$session->id}");
                    }
                }
            });

        return DiningSessionEvent::query()->where('hotel_id', $hotel->id)->count() - $before;
    }

    /** @param array<string, mixed> $attributes */
    private function store(array $attributes): DiningSessionEvent
    {
        if ($attributes['dedupe_key'] !== null) {
            return DiningSessionEvent::query()->firstOrCreate(
                ['hotel_id' => $attributes['hotel_id'], 'dedupe_key' => $attributes['dedupe_key']],
                $attributes,
            );
        }

        return DiningSessionEvent::query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, int|null>  $links
     * @return array<string, mixed>
     */
    private function attributes(DiningSession $session, string $eventType, ?int $actorId, array $data, array $links, ?CarbonInterface $occurredAt, ?string $dedupeKey): array
    {
        return [
            'hotel_id' => $session->hotel_id,
            'outlet_id' => $session->outlet_id,
            'dining_session_id' => $session->id,
            'actor_id' => $actorId,
            'order_id' => $links['order_id'] ?? null,
            'order_item_id' => $links['order_item_id'] ?? null,
            'invoice_id' => $links['invoice_id'] ?? null,
            'event_type' => $eventType,
            'dedupe_key' => $dedupeKey,
            'event_data' => $data === [] ? null : $data,
            'occurred_at' => $occurredAt ?? now(),
            'created_at' => now(),
        ];
    }

    /** @return array{table_id: int, table_name: string, table_code: string|null} */
    private function tableSnapshot(DiningSession $session): array
    {
        return [
            'table_id' => (int) $session->dining_table_id,
            'table_name' => $session->diningTable?->name ?? 'Table',
            'table_code' => $session->diningTable?->code,
        ];
    }

    /** @return list<array{id: int, name: string, quantity: string, service_route: string|null}> */
    private function itemSnapshots($items): array
    {
        return $items->map(fn ($item) => [
            'id' => $item->id,
            'name' => $item->item_name,
            'quantity' => $item->quantity,
            'service_route' => $item->service_route,
        ])->values()->all();
    }
}
