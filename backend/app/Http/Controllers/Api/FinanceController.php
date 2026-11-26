<?php

namespace App\Http\Controllers\Api;

use App\Models\DailyMoneyRegister;
use App\Models\Hotel;
use App\Models\LedgerEntry;
use App\Models\MoneyTransfer;
use App\Models\Outlet;
use App\Models\StandingCost;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DailyMoneyRegisterService;
use App\Services\FinanceService;
use App\Services\ReportService;
use App\Support\HotelDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FinanceController extends ApiController
{
    public function summary(Request $request, FinanceService $finance): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $options = $request->validate(['include_entries' => ['nullable', 'boolean']]);

        [$from, $to] = array_values($this->range($request, $hotel));

        return $this->success($finance->summary(
            $hotel,
            $from,
            $to,
            $request->attributes->get('currentOutletId'),
            (bool) ($options['include_entries'] ?? true)
        ));
    }

    public function entries(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        [$from, $to] = array_values($this->range($request, $hotel));
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'created_by' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['nullable', Rule::in(['upi', 'cash', 'unspecified'])],
            'category' => ['nullable', 'string', 'max:80'],
            'paginate' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = $this->applyEntryFilters(
            $this->entryQuery($request, $hotel, $from, $to),
            $filters
        )
            ->with('creator:id,name')
            ->orderByDesc('occurred_on')
            ->orderByDesc('id');

        if ((bool) ($filters['paginate'] ?? false)) {
            $paginator = $query->paginate((int) ($filters['per_page'] ?? 5));
            $paginator->through(fn (LedgerEntry $entry) => $this->presentEntry($entry));

            return $this->paginated($paginator);
        }

        return $this->success($query->get());
    }

    public function entryFilterOptions(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        [$from, $to] = array_values($this->range($request, $hotel));
        $scope = $this->entryQuery($request, $hotel, $from, $to);
        $categories = (clone $scope)
            ->whereNotNull('category')
            ->select('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();
        $creatorIds = (clone $scope)
            ->whereNotNull('created_by')
            ->distinct()
            ->pluck('created_by');
        $creators = User::query()
            ->whereIn('id', $creatorIds)
            ->orderBy('name')
            ->get(['id', 'name']);

        return $this->success([
            'categories' => $categories,
            'creators' => $creators,
        ]);
    }

    public function storeEntry(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $entry = LedgerEntry::query()->create([
            ...$this->entryData($request),
            'hotel_id' => $hotel->id,
            'outlet_id' => $this->outletId($request),
            'created_by' => $request->user()->id,
        ]);
        ReportService::invalidateDashboard($hotel->id);

        return $this->success($entry->load('creator:id,name'), 'Entry saved.', 201);
    }

    public function updateEntry(Request $request, int $entry): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $entry = LedgerEntry::query()
            ->where('hotel_id', $hotel->id)
            ->when($request->attributes->get('currentOutletId'), fn ($query, $id) => $query->where('outlet_id', $id))
            ->findOrFail($entry);
        $entry->update($this->entryData($request, $entry));
        ReportService::invalidateDashboard($hotel->id);

        return $this->success($entry->fresh()->load('creator:id,name'), 'Entry updated.');
    }

    public function destroyEntry(Request $request, int $entry): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $entry = LedgerEntry::query()
            ->where('hotel_id', $hotel->id)
            ->when($request->attributes->get('currentOutletId'), fn ($query, $id) => $query->where('outlet_id', $id))
            ->findOrFail($entry);
        $entry->delete();
        ReportService::invalidateDashboard($hotel->id);

        return $this->success(['id' => $entry->id], 'Entry deleted.');
    }

    public function standingCosts(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');

        return $this->success(StandingCost::query()->where('hotel_id', $hotel->id)->orderBy('name')->get());
    }

    public function storeStandingCost(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $cost = StandingCost::query()->create([
            ...$this->standingData($request),
            'hotel_id' => $hotel->id,
        ]);
        ReportService::invalidateDashboard($hotel->id);

        return $this->success($cost, 'Fixed bill saved.', 201);
    }

    public function updateStandingCost(Request $request, int $cost): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $cost = StandingCost::query()->where('hotel_id', $hotel->id)->findOrFail($cost);
        $cost->update($this->standingData($request, $cost));
        ReportService::invalidateDashboard($hotel->id);

        return $this->success($cost->fresh(), 'Fixed bill updated.');
    }

    public function dailyRegister(Request $request, DailyMoneyRegisterService $registers): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        [$from, $to] = array_values($this->range($request, $hotel));

        return $this->success($registers->overview($hotel, $this->outletId($request), $from, $to));
    }

    public function storeDailyRegister(Request $request, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletId = $this->outletId($request);
        $data = $this->dailyRegisterData($request);
        if (DailyMoneyRegister::query()->where('outlet_id', $outletId)->whereDate('business_date', $data['business_date'])->exists()) {
            throw ValidationException::withMessages(['business_date' => ['A daily entry already exists for this date. Edit the existing entry instead.']]);
        }
        $register = DailyMoneyRegister::query()->create([
            ...$data,
            'hotel_id' => $hotel->id,
            'outlet_id' => $outletId,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $audit->record($register, 'finance.daily_register.created', $request->user(), $hotel->id, $outletId, $data);

        return $this->success($register->load(['creator:id,name', 'updater:id,name']), 'Daily balance saved.', 201);
    }

    public function updateDailyRegister(Request $request, int $register, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletId = $this->outletId($request);
        $register = DailyMoneyRegister::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->findOrFail($register);
        $before = $register->only(['business_date', 'actual_online', 'actual_cash', 'notes']);
        $data = $this->dailyRegisterData($request, $register);
        if (isset($data['business_date'])) {
            $duplicate = DailyMoneyRegister::query()
                ->where('outlet_id', $outletId)
                ->whereDate('business_date', $data['business_date'])
                ->whereKeyNot($register->id)
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['business_date' => ['A daily entry already exists for this date.']]);
            }
        }
        $register->update([...$data, 'updated_by' => $request->user()->id]);
        $audit->record($register, 'finance.daily_register.updated', $request->user(), $hotel->id, $outletId, [
            'before' => $before,
            'after' => $register->fresh()->only(['business_date', 'actual_online', 'actual_cash', 'notes']),
        ]);

        return $this->success($register->fresh()->load(['creator:id,name', 'updater:id,name']), 'Daily balance updated.');
    }

    public function transfers(Request $request): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        [$from, $to] = array_values($this->range($request, $hotel));

        return $this->success(MoneyTransfer::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $this->outletId($request))
            ->whereBetween('business_date', [$from, $to.' 23:59:59'])
            ->with(['creator:id,name', 'updater:id,name'])
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->get());
    }

    public function storeTransfer(Request $request, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletId = $this->outletId($request);
        $data = $this->transferData($request, $hotel);
        $transfer = MoneyTransfer::query()->create([
            ...$data,
            'hotel_id' => $hotel->id,
            'outlet_id' => $outletId,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);
        $audit->record($transfer, 'finance.transfer.created', $request->user(), $hotel->id, $outletId, $data);

        return $this->success($transfer->load(['creator:id,name', 'updater:id,name']), 'Transfer saved.', 201);
    }

    public function updateTransfer(Request $request, int $transfer, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletId = $this->outletId($request);
        $transfer = MoneyTransfer::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->findOrFail($transfer);
        $before = $transfer->only(['business_date', 'direction', 'amount', 'note']);
        $data = $this->transferData($request, $hotel, true);
        $transfer->update([...$data, 'updated_by' => $request->user()->id]);
        $audit->record($transfer, 'finance.transfer.updated', $request->user(), $hotel->id, $outletId, [
            'before' => $before,
            'after' => $transfer->fresh()->only(['business_date', 'direction', 'amount', 'note']),
        ]);

        return $this->success($transfer->fresh()->load(['creator:id,name', 'updater:id,name']), 'Transfer updated.');
    }

    public function destroyTransfer(Request $request, int $transfer, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outletId = $this->outletId($request);
        $transfer = MoneyTransfer::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->findOrFail($transfer);
        $audit->record($transfer, 'finance.transfer.deleted', $request->user(), $hotel->id, $outletId, $transfer->only(['business_date', 'direction', 'amount', 'note']));
        $id = $transfer->id;
        $transfer->delete();

        return $this->success(['id' => $id], 'Transfer deleted.');
    }

    /** @return array{from: string, to: string} */
    private function range(Request $request, Hotel $hotel): array
    {
        $data = $request->validate([
            'period' => ['nullable', 'in:today,week,month,year'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        if (empty($data['from'])) {
            [$data['from'], $data['to']] = HotelDate::rangeForPeriod($hotel, $data['period'] ?? 'month');
        }
        $data['to'] ??= $data['from'];

        return ['from' => $data['from'], 'to' => $data['to']];
    }

    private function entryQuery(Request $request, Hotel $hotel, string $from, string $to): Builder
    {
        return LedgerEntry::query()
            ->where('hotel_id', $hotel->id)
            ->when($request->attributes->get('currentOutletId'), fn (Builder $query, $id) => $query->where('outlet_id', $id))
            ->whereBetween('occurred_on', [$from, $to.' 23:59:59']);
    }

    /** @param array<string, mixed> $filters */
    private function applyEntryFilters(Builder $query, array $filters): Builder
    {
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $query) use ($like) {
                $query
                    ->whereRaw('LOWER(category) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(comment, ?)) LIKE ?', ['', $like])
                    ->orWhereHas('creator', fn (Builder $creator) => $creator->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }
        if (! empty($filters['created_by'])) {
            $query->where('created_by', (int) $filters['created_by']);
        }
        if (! empty($filters['category'])) {
            $query->whereRaw('LOWER(category) = ?', [mb_strtolower(trim((string) $filters['category']))]);
        }
        if (($filters['payment_method'] ?? null) === 'unspecified') {
            $query->whereNull('payment_method');
        } elseif (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function presentEntry(LedgerEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'type' => $entry->type,
            'payment_method' => $entry->payment_method,
            'category' => $entry->category,
            'amount' => $entry->amount,
            'comment' => $entry->comment,
            'occurred_on' => $entry->occurred_on?->toDateString(),
            'creator' => $entry->creator ? ['id' => $entry->creator->id, 'name' => $entry->creator->name] : null,
            'source' => 'ledger',
            'editable' => true,
        ];
    }

    /** @return array{type?: string, payment_method?: ?string, category?: string, amount?: float, comment?: ?string, occurred_on?: string} */
    private function entryData(Request $request, ?LedgerEntry $entry = null): array
    {
        $data = $request->validate([
            'type' => [$entry ? 'sometimes' : 'required', Rule::in(['expense', 'income'])],
            'payment_method' => ['nullable', Rule::in(['upi', 'cash'])],
            'category' => [$entry ? 'sometimes' : 'required', 'string', 'max:80'],
            'amount' => [$entry ? 'sometimes' : 'required', 'numeric', 'gt:0'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'occurred_on' => [$entry ? 'sometimes' : 'required', 'date'],
        ]);
        if (isset($data['comment'])) {
            $data['comment'] = filled($data['comment']) ? trim((string) $data['comment']) : null;
        }
        $type = $data['type'] ?? $entry?->type;
        if ($type === 'income' && ! $entry && empty($data['payment_method'])) {
            throw ValidationException::withMessages([
                'payment_method' => ['Choose Cash or UPI / Online for other income.'],
            ]);
        }
        if ($type === 'expense' && ! $entry && ! isset($data['payment_method'])) {
            $data['payment_method'] = 'upi';
        } elseif ($entry?->type === 'income' && $type === 'expense' && ! isset($data['payment_method'])) {
            $data['payment_method'] = 'upi';
        }

        return $data;
    }

    /** @return array{name?: string, amount?: float, pay_cycle?: string, due_on?: ?string, is_active?: bool} */
    private function standingData(Request $request, ?StandingCost $cost = null): array
    {
        return $request->validate([
            'name' => [$cost ? 'sometimes' : 'required', 'string', 'max:120'],
            'amount' => [$cost ? 'sometimes' : 'required', 'numeric', 'gt:0'],
            'pay_cycle' => [$cost ? 'sometimes' : 'required', Rule::in(['daily', 'weekly', 'monthly'])],
            'due_on' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array{business_date?: string, actual_online?: float, actual_cash?: float, notes?: ?string} */
    private function dailyRegisterData(Request $request, ?DailyMoneyRegister $register = null): array
    {
        $hotel = $request->attributes->get('currentHotel');
        $updating = $register !== null;
        $data = $request->validate([
            'business_date' => [$updating ? 'sometimes' : 'required', 'date', 'before_or_equal:'.HotelDate::businessDate($hotel)],
            'actual_online' => [$updating ? 'sometimes' : 'required_without:actual_cash', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'actual_cash' => [$updating ? 'sometimes' : 'required_without:actual_online', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $actualOnline = array_key_exists('actual_online', $data) ? $data['actual_online'] : $register?->actual_online;
        $actualCash = array_key_exists('actual_cash', $data) ? $data['actual_cash'] : $register?->actual_cash;
        if ($actualOnline === null && $actualCash === null) {
            throw ValidationException::withMessages([
                'actual_online' => ['Enter either the online balance or the cash balance.'],
            ]);
        }
        if (array_key_exists('notes', $data)) {
            $data['notes'] = filled($data['notes']) ? trim((string) $data['notes']) : null;
        }

        return $data;
    }

    /** @return array{business_date?: string, direction?: string, amount?: float, note?: ?string} */
    private function transferData(Request $request, Hotel $hotel, bool $updating = false): array
    {
        $data = $request->validate([
            'business_date' => [$updating ? 'sometimes' : 'required', 'date', 'before_or_equal:'.HotelDate::businessDate($hotel)],
            'direction' => [$updating ? 'sometimes' : 'required', Rule::in(['cash_to_online', 'online_to_cash'])],
            'amount' => [$updating ? 'sometimes' : 'required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if (array_key_exists('note', $data)) {
            $data['note'] = filled($data['note']) ? trim((string) $data['note']) : null;
        }

        return $data;
    }

    private function outletId(Request $request): int
    {
        $outletId = $request->attributes->get('currentOutletId')
            ?? collect($request->attributes->get('accessibleOutletIds', []))->first();
        abort_if($outletId === null, 422, 'Select an outlet before using the daily register.');
        Outlet::query()
            ->where('hotel_id', $request->attributes->get('currentHotel')->id)
            ->whereIn('id', $request->attributes->get('accessibleOutletIds', []))
            ->findOrFail($outletId);

        return (int) $outletId;
    }
}
