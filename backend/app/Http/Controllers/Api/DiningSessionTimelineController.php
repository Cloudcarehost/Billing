<?php

namespace App\Http\Controllers\Api;

use App\Models\DiningSession;
use App\Models\DiningSessionEvent;
use App\Support\HotelDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiningSessionTimelineController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['occupied', 'pending_bill', 'closed'])],
            'outlet_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);
        [$fromDate, $toDate, $from, $to] = $this->retentionRange($hotel);
        $outletIds = collect($request->attributes->get('accessibleOutletIds', []))->map(fn ($id) => (int) $id);
        $outletId = isset($data['outlet_id']) ? (int) $data['outlet_id'] : ($request->attributes->get('currentOutletId') ?: null);
        abort_if($outletId && ! $outletIds->contains($outletId), 403, 'You do not have access to that outlet.');
        $financial = $this->canSeeFinancialDetails($request);
        $search = trim((string) ($data['q'] ?? ''));

        $sessions = DiningSession::query()
            ->where('hotel_id', $hotel->id)
            ->whereIn('outlet_id', $outletIds)
            ->when($outletId, fn (Builder $query) => $query->where('outlet_id', $outletId))
            ->where('opened_at', '<', $to)
            ->where(fn (Builder $query) => $query->whereNull('closed_at')->orWhere('closed_at', '>=', $from))
            ->when($data['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search, $financial): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(function (Builder $inner) use ($term, $financial): void {
                    $inner->whereHas('diningTable', fn (Builder $table) => $table->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('joinedTables', fn (Builder $table) => $table->where('name', 'like', $term)->orWhere('code', 'like', $term))
                        ->orWhereHas('waiter', fn (Builder $user) => $user->where('name', 'like', $term))
                        ->orWhereHas('orders.creator', fn (Builder $user) => $user->where('name', 'like', $term))
                        ->orWhereHas('orders.items', fn (Builder $item) => $item->where('item_name', 'like', $term))
                        ->orWhereHas('timelineEvents.actor', fn (Builder $user) => $user->where('name', 'like', $term));
                    if ($financial) {
                        $inner->orWhereHas('invoices', fn (Builder $invoice) => $invoice
                            ->where('invoice_number', 'like', $term)
                            ->orWhere('customer_name', 'like', $term)
                            ->orWhere('customer_phone', 'like', $term));
                    }
                });
            })
            ->with([
                'outlet:id,name,code', 'diningTable:id,name,code,service_type', 'joinedTables:id,name,code',
                'waiter:id,name',
            ])
            ->when($financial, fn (Builder $query) => $query->with([
                'invoices:id,dining_session_id,invoice_number,status,payment_status,total_amount,balance_amount,customer_name,customer_phone,billed_at',
            ]))
            ->withCount(['timelineEvents' => fn (Builder $events) => $events->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to)])
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        $sessions->getCollection()->transform(function (DiningSession $session) use ($financial): array {
            $invoice = $financial ? $session->invoices->sortByDesc('id')->first() : null;

            return [
                'id' => $session->id,
                'status' => $session->status,
                'display_name' => $session->displayName(),
                'service_type' => $session->diningTable?->service_type ?? 'dine_in',
                'opened_at' => $session->opened_at?->toISOString(),
                'closed_at' => $session->closed_at?->toISOString(),
                'guest_count' => $session->guest_count,
                'event_count' => (int) $session->timeline_events_count,
                'outlet' => $session->outlet?->only(['id', 'name', 'code']),
                'table' => $session->diningTable?->only(['id', 'name', 'code']),
                'joined_tables' => $session->joinedTables->map->only(['id', 'name', 'code'])->values(),
                'waiter' => $session->waiter?->only(['id', 'name']),
                'invoice' => $financial && $invoice ? [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'status' => $invoice->status,
                    'payment_status' => $invoice->payment_status,
                    'total_amount' => $invoice->total_amount,
                    'balance_amount' => $invoice->balance_amount,
                    'customer_name' => $invoice->customer_name,
                    'customer_phone' => $invoice->customer_phone,
                ] : null,
                'financial_details_visible' => $financial,
            ];
        });

        return $this->paginated($sessions, "Activity is retained from {$fromDate} to {$toDate}.");
    }

    public function show(Request $request, int $session): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        [$fromDate, $toDate, $from, $to] = $this->retentionRange($hotel);
        $outletIds = collect($request->attributes->get('accessibleOutletIds', []))->map(fn ($id) => (int) $id);
        $financial = $this->canSeeFinancialDetails($request);
        $session = DiningSession::query()
            ->where('hotel_id', $hotel->id)
            ->whereIn('outlet_id', $outletIds)
            ->where('opened_at', '<', $to)
            ->where(fn (Builder $query) => $query->whereNull('closed_at')->orWhere('closed_at', '>=', $from))
            ->with(['outlet:id,name,code', 'diningTable:id,name,code,service_type', 'joinedTables:id,name,code', 'waiter:id,name'])
            ->findOrFail($session);

        $hiddenTypes = ['bill.discount_applied', 'bill.minimum_applied', 'bill.minimum_waived'];
        $events = DiningSessionEvent::query()
            ->where('dining_session_id', $session->id)
            ->where('occurred_at', '>=', $from)
            ->where('occurred_at', '<', $to)
            ->when(! $financial, fn (Builder $query) => $query
                ->whereNotIn('event_type', $hiddenTypes)
                ->where('event_type', 'not like', 'invoice.%')
                ->where('event_type', 'not like', 'payment.%'))
            ->with('actor:id,name')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->map(fn (DiningSessionEvent $event) => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'event_data' => $financial ? $event->event_data : $this->operationalData($event->event_data ?? []),
                'occurred_at' => $event->occurred_at?->toISOString(),
                'actor' => $event->actor?->only(['id', 'name']),
            ]);
        $invoice = $financial
            ? $session->invoices()->latest('id')->first(['id', 'invoice_number', 'status', 'payment_status', 'total_amount', 'paid_amount', 'balance_amount'])
            : null;

        return $this->success([
            'retention' => ['from' => $fromDate, 'to' => $toDate],
            'financial_details_visible' => $financial,
            'session' => [
                'id' => $session->id,
                'status' => $session->status,
                'display_name' => $session->displayName(),
                'service_type' => $session->diningTable?->service_type ?? 'dine_in',
                'opened_at' => $session->opened_at?->toISOString(),
                'closed_at' => $session->closed_at?->toISOString(),
                'guest_count' => $session->guest_count,
                'outlet' => $session->outlet?->only(['id', 'name', 'code']),
                'table' => $session->diningTable?->only(['id', 'name', 'code']),
                'joined_tables' => $session->joinedTables->map->only(['id', 'name', 'code'])->values(),
                'waiter' => $session->waiter?->only(['id', 'name']),
            ],
            'invoice' => $invoice,
            'events' => $events,
        ]);
    }

    /** @return array{0: string, 1: string, 2: CarbonImmutable, 3: CarbonImmutable} */
    private function retentionRange($hotel): array
    {
        $toDate = HotelDate::businessDate($hotel);
        $fromDate = HotelDate::businessDay($hotel)->subDays(6)->toDateString();
        [$from, $to] = HotelDate::databaseRangeForBusinessDates($hotel, $fromDate, $toDate);

        return [$fromDate, $toDate, $from, $to];
    }

    private function canSeeFinancialDetails(Request $request): bool
    {
        return (bool) $request->attributes->get('currentRole')?->is_owner
            || in_array('billing.view', $request->attributes->get('currentPermissions', []), true);
    }

    /** @param array<string, mixed> $data */
    private function operationalData(array $data): array
    {
        foreach (['amount', 'total_amount', 'balance_amount', 'discount_amount', 'discount_percent', 'invoice_number', 'payment_method', 'reference_number', 'business_date', 'minimum_bill_target', 'minimum_bill_charge', 'minimum_bill_tax_amount', 'previous_total'] as $key) {
            unset($data[$key]);
        }

        return $data;
    }
}
