<?php

namespace App\Services;

use App\Models\Hotel;
use App\Models\Outlet;
use App\Models\SavingsPot;
use App\Models\SavingsPotMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SavingsPotService
{
    public function __construct(private readonly AuditService $audit) {}

    public function overview(Hotel $hotel, int $outletId, bool $includeArchived = false): array
    {
        $pots = SavingsPot::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $outletId)
            ->when(! $includeArchived, fn ($query) => $query->where('status', '!=', 'archived'))
            ->with(['creator:id,name', 'updater:id,name'])
            ->withCount('movements')
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END")
            ->orderBy('target_date')
            ->orderBy('name')
            ->get();

        $visible = $pots->where('status', '!=', 'archived');
        $savedCents = $visible->sum(fn (SavingsPot $pot) => $this->cents($pot->current_balance));
        $goalCents = $visible->sum(fn (SavingsPot $pot) => $this->cents($pot->target_amount));
        $remainingCents = $visible->sum(fn (SavingsPot $pot) => max($this->cents($pot->target_amount) - $this->cents($pot->current_balance), 0));

        return [
            'summary' => [
                'total_saved' => $this->money($savedCents),
                'total_goal' => $this->money($goalCents),
                'total_remaining' => $this->money($remainingCents),
                'progress_percent' => $this->percentage($savedCents, $goalCents),
                'active_count' => $visible->count(),
            ],
            'gullaks' => $pots->map(fn (SavingsPot $pot) => $this->present($pot))->values(),
        ];
    }

    public function create(Hotel $hotel, int $outletId, User $actor, array $data): SavingsPot
    {
        return DB::transaction(function () use ($hotel, $outletId, $actor, $data) {
            Outlet::query()->where('hotel_id', $hotel->id)->lockForUpdate()->findOrFail($outletId);
            $this->ensureUniqueName($hotel->id, $outletId, $data['name']);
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
            $before = $pot->only(['name', 'purpose', 'target_amount', 'target_date', 'notes', 'status']);
            $targetCents = $this->cents($data['target_amount'] ?? $pot->target_amount);
            $data['status'] = $this->cents($pot->current_balance) >= $targetCents ? 'completed' : 'active';
            $pot->update([...$data, 'updated_by' => $actor->id]);
            $this->audit->record($pot, 'finance.gullak.updated', $actor, $hotel->id, $pot->outlet_id, [
                'before' => $before,
                'after' => $pot->fresh()->only(['name', 'purpose', 'target_amount', 'target_date', 'notes', 'status']),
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

    public function present(SavingsPot $pot): array
    {
        $savedCents = $this->cents($pot->current_balance);
        $goalCents = $this->cents($pot->target_amount);

        return [
            ...$pot->only(['id', 'hotel_id', 'outlet_id', 'name', 'purpose', 'target_amount', 'current_balance', 'target_date', 'notes', 'status', 'archived_at', 'created_at', 'updated_at']),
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
}
