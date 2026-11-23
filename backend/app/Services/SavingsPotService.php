<?php

namespace App\Services;

use App\Models\Hotel;
use App\Models\Outlet;
use App\Models\SavingsPot;
use App\Models\SavingsPotMovement;
use App\Models\User;
use App\Support\HotelDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SavingsPotService
{
    public function __construct(private readonly AuditService $audit) {}

    public function overview(Hotel $hotel, int $outletId, bool $includeArchived = false): array
    {
        $businessDate = HotelDate::businessDate($hotel);
        $pots = SavingsPot::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->when(! $includeArchived, fn ($query) => $query->where('status', '!=', 'archived'))
            ->with(['creator:id,name', 'updater:id,name'])
            ->withCount('movements')
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get();

        $visible = $pots->where('status', '!=', 'archived');
        $savedCents = $visible->sum(fn (SavingsPot $pot) => $this->cents($pot->current_balance));
        $goalCents = $visible->sum(fn (SavingsPot $pot) => $this->cents($pot->target_amount));
        $remainingCents = $visible->sum(fn (SavingsPot $pot) => max($this->cents($pot->target_amount) - $this->cents($pot->current_balance), 0));

        $presented = $pots
            ->map(fn (SavingsPot $pot) => $this->present($pot, $businessDate))
            ->sortBy(function (array $pot) {
                $statusRank = match ($pot['status']) {
                    'active' => 0,
                    'completed' => 1,
                    default => 2,
                };

                return sprintf('%d|%s|%s', $statusRank, $pot['next_target_date'] ?? '9999-12-31', mb_strtolower($pot['name']));
            })
            ->values();

        return [
            'summary' => [
                'total_saved' => $this->money($savedCents),
                'total_goal' => $this->money($goalCents),
                'total_remaining' => $this->money($remainingCents),
                'progress_percent' => $this->percentage($savedCents, $goalCents),
                'active_count' => $visible->count(),
            ],
            'gullaks' => $presented,
        ];
    }

    public function create(Hotel $hotel, int $outletId, User $actor, array $data): SavingsPot
    {
        return DB::transaction(function () use ($hotel, $outletId, $actor, $data) {
            Outlet::query()->where('hotel_id', $hotel->id)->lockForUpdate()->findOrFail($outletId);
            $this->ensureUniqueName($hotel->id, $outletId, $data['name']);
            $data = $this->normalizeSchedule($data);
            $pot = SavingsPot::query()->create([
                ...$data,
                'name' => trim($data['name']),
                'notes' => $this->nullableTrim($data['notes'] ?? null),
                'hotel_id' => $hotel->id,
                'outlet_id' => $outletId,
                'current_balance' => 0,
                'status' => 'active',
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $this->audit->record($pot, 'finance.gullak.created', $actor, $hotel->id, $outletId, [
                'name' => $pot->name,
                'purpose' => $pot->purpose,
                'target_amount' => $pot->target_amount,
                'target_schedule' => $pot->target_schedule,
                'target_date' => $pot->target_date?->toDateString(),
                'target_day' => $pot->target_day,
            ]);

            return $this->load($pot);
        });
    }

    public function update(SavingsPot $pot, Hotel $hotel, User $actor, array $data): SavingsPot
    {
        return DB::transaction(function () use ($pot, $hotel, $actor, $data) {
            $pot = SavingsPot::query()->where('hotel_id', $hotel->id)->lockForUpdate()->findOrFail($pot->id);
            if ($pot->status === 'archived') {
                throw ValidationException::withMessages(['gullak' => ['Archived Gullaks cannot be edited.']]);
            }
            if (isset($data['name'])) {
                $this->ensureUniqueName($hotel->id, $pot->outlet_id, $data['name'], $pot->id);
                $data['name'] = trim($data['name']);
            }
            if (array_key_exists('notes', $data)) {
                $data['notes'] = $this->nullableTrim($data['notes']);
            }
            $data = $this->normalizeSchedule($data, $pot);
            $before = $pot->only(['name', 'purpose', 'target_amount', 'target_schedule', 'target_date', 'target_day', 'notes', 'status']);
            $targetCents = $this->cents($data['target_amount'] ?? $pot->target_amount);
            $data['status'] = $this->cents($pot->current_balance) >= $targetCents ? 'completed' : 'active';
            $pot->update([...$data, 'updated_by' => $actor->id]);
            $this->audit->record($pot, 'finance.gullak.updated', $actor, $hotel->id, $pot->outlet_id, [
                'before' => $before,
                'after' => $pot->fresh()->only(['name', 'purpose', 'target_amount', 'target_schedule', 'target_date', 'target_day', 'notes', 'status']),
            ]);

            return $this->load($pot);
        });
    }

    public function delete(SavingsPot $pot, Hotel $hotel, User $actor): array
    {
        return DB::transaction(function () use ($pot, $hotel, $actor) {
            $pot = SavingsPot::query()->where('hotel_id', $hotel->id)->lockForUpdate()->findOrFail($pot->id);
            if ($pot->status === 'archived') {
                return ['id' => $pot->id, 'action' => 'archived'];
            }
            if ($this->cents($pot->current_balance) > 0) {
                throw ValidationException::withMessages([
                    'gullak' => ['Take out the remaining balance before deleting this Gullak.'],
                ]);
            }
            if ($pot->movements()->exists()) {
                $pot->update(['status' => 'archived', 'archived_at' => now(), 'updated_by' => $actor->id]);
                $this->audit->record($pot, 'finance.gullak.archived', $actor, $hotel->id, $pot->outlet_id, [
                    'name' => $pot->name,
                    'current_balance' => $pot->current_balance,
                ]);

                return ['id' => $pot->id, 'action' => 'archived'];
            }

            $this->audit->record($pot, 'finance.gullak.deleted', $actor, $hotel->id, $pot->outlet_id, ['name' => $pot->name]);
            $id = $pot->id;
            $pot->delete();

            return ['id' => $id, 'action' => 'deleted'];
        });
    }

    public function addMovement(SavingsPot $pot, Hotel $hotel, User $actor, array $data): SavingsPotMovement
    {
        return DB::transaction(function () use ($pot, $hotel, $actor, $data) {
            $pot = SavingsPot::query()->where('hotel_id', $hotel->id)->lockForUpdate()->findOrFail($pot->id);
            if ($pot->status === 'archived') {
                throw ValidationException::withMessages(['gullak' => ['Money cannot be moved in an archived Gullak.']]);
            }

            $beforeCents = $this->cents($pot->current_balance);
            $amountCents = $this->cents($data['amount']);
            if ($data['type'] === 'withdrawal' && $amountCents > $beforeCents) {
                throw ValidationException::withMessages(['amount' => ['The amount cannot exceed the Gullak balance.']]);
            }
            $afterCents = $data['type'] === 'deposit'
                ? $beforeCents + $amountCents
                : $beforeCents - $amountCents;
            if ($afterCents > 99999999999999) {
                throw ValidationException::withMessages(['amount' => ['The resulting Gullak balance is too large.']]);
            }

            $movement = SavingsPotMovement::query()->create([
                ...$data,
                'note' => $this->nullableTrim($data['note'] ?? null),
                'savings_pot_id' => $pot->id,
                'hotel_id' => $hotel->id,
                'outlet_id' => $pot->outlet_id,
                'balance_before' => $this->money($beforeCents),
                'balance_after' => $this->money($afterCents),
                'created_by' => $actor->id,
            ]);
            $pot->update([
                'current_balance' => $this->money($afterCents),
                'status' => $afterCents >= $this->cents($pot->target_amount) ? 'completed' : 'active',
                'updated_by' => $actor->id,
            ]);
            $this->audit->record($movement, 'finance.gullak.'.$data['type'], $actor, $hotel->id, $pot->outlet_id, [
                'gullak_id' => $pot->id,
                'gullak_name' => $pot->name,
                'amount' => $movement->amount,
                'balance_before' => $movement->balance_before,
                'balance_after' => $movement->balance_after,
                'business_date' => $movement->business_date?->toDateString(),
            ]);

            return $movement->fresh()->load('creator:id,name');
        });
    }

    public function present(SavingsPot $pot, ?string $businessDate = null): array
    {
        $savedCents = $this->cents($pot->current_balance);
        $goalCents = $this->cents($pot->target_amount);
        $businessDate ??= HotelDate::businessDate($pot->hotel()->firstOrFail());
        $nextTargetDate = $this->nextTargetDate($pot, $businessDate);

        return [
            ...$pot->only(['id', 'hotel_id', 'outlet_id', 'name', 'purpose', 'target_amount', 'current_balance', 'target_schedule', 'target_date', 'target_day', 'notes', 'status', 'archived_at', 'created_at', 'updated_at']),
            'next_target_date' => $nextTargetDate,
            'target_schedule_label' => $pot->target_schedule === 'monthly'
                ? 'Due on the '.$this->ordinal((int) $pot->target_day).' of every month'
                : ($nextTargetDate ? 'Due by '.$nextTargetDate : 'No target date'),
            'remaining_amount' => $this->money(max($goalCents - $savedCents, 0)),
            'progress_percent' => $this->percentage($savedCents, $goalCents),
            'movements_count' => (int) ($pot->movements_count ?? $pot->movements()->count()),
            'creator' => $pot->creator,
            'updater' => $pot->updater,
        ];
    }

    private function load(SavingsPot $pot): SavingsPot
    {
        return $pot->fresh()->load(['creator:id,name', 'updater:id,name'])->loadCount('movements');
    }

    private function ensureUniqueName(int $hotelId, int $outletId, string $name, ?int $exceptId = null): void
    {
        $exists = SavingsPot::query()
            ->where('hotel_id', $hotelId)
            ->where('outlet_id', $outletId)
            ->where('status', '!=', 'archived')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
        if ($exists) {
            throw ValidationException::withMessages(['name' => ['An active Gullak with this name already exists.']]);
        }
    }

    private function cents(string|float|int $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function percentage(int $savedCents, int $goalCents): float
    {
        return $goalCents > 0 ? round(($savedCents / $goalCents) * 100, 2) : 0.0;
    }

    private function nullableTrim(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return filled($value) ? $value : null;
    }

    /** @param array<string, mixed> $data */
    private function normalizeSchedule(array $data, ?SavingsPot $pot = null): array
    {
        $schedule = (string) ($data['target_schedule'] ?? $pot?->target_schedule ?? 'one_time');
        if ($schedule === 'monthly') {
            $day = array_key_exists('target_day', $data) ? $data['target_day'] : $pot?->target_day;
            if (! is_numeric($day) || (int) $day < 1 || (int) $day > 31) {
                throw ValidationException::withMessages([
                    'target_day' => ['Choose a day from 1 to 31 for a monthly Gullak.'],
                ]);
            }
            $data['target_schedule'] = 'monthly';
            $data['target_day'] = (int) $day;
            $data['target_date'] = null;

            return $data;
        }

        $data['target_schedule'] = 'one_time';
        $data['target_day'] = null;

        return $data;
    }

    private function nextTargetDate(SavingsPot $pot, string $businessDate): ?string
    {
        if ($pot->target_schedule !== 'monthly') {
            return $pot->target_date?->toDateString();
        }

        $today = CarbonImmutable::parse($businessDate)->startOfDay();
        $day = min((int) $pot->target_day, $today->daysInMonth);
        $candidate = $today->startOfMonth()->day($day);
        if ($candidate->lt($today)) {
            $nextMonth = $today->addMonthNoOverflow()->startOfMonth();
            $candidate = $nextMonth->day(min((int) $pot->target_day, $nextMonth->daysInMonth));
        }

        return $candidate->toDateString();
    }

    private function ordinal(int $day): string
    {
        $suffix = match (true) {
            $day % 100 >= 11 && $day % 100 <= 13 => 'th',
            $day % 10 === 1 => 'st',
            $day % 10 === 2 => 'nd',
            $day % 10 === 3 => 'rd',
            default => 'th',
        };

        return $day.$suffix;
    }
}
