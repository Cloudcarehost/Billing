<?php

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Models\StaffRecord;
use App\Services\StaffRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffRecordController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        /** @var Hotel $hotel */
        $hotel = $request->attributes->get('currentHotel');
        $data = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'record_type' => ['nullable', Rule::in($this->types())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $recordsQuery = StaffRecord::query()
            ->where('hotel_id', $hotel->id)
            ->with(['user:id,name,email', 'creator:id,name', 'updater:id,name'])
            ->when($data['record_type'] ?? null, fn ($query, $type) => $query->where('record_type', $type));
        $this->applyFilters($recordsQuery, $data, $search);
        $records = $recordsQuery->orderByDesc('start_date')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 30));

        $summary = in_array($data['record_type'] ?? null, [null, 'leave'], true)
            ? $this->leaveSummary($hotel, $data, $search)
            : [];

        return response()->json([
            'success' => true,
            'data' => $records->items(),
            'meta' => [
                'current_page' => $records->currentPage(),
                'last_page' => $records->lastPage(),
                'per_page' => $records->perPage(),
                'total' => $records->total(),
                'leave_summary' => $summary,
            ],
        ]);
    }

    public function store(Request $request, StaffRecordService $service): JsonResponse
    {
        /** @var Hotel $hotel */
        $hotel = $request->attributes->get('currentHotel');
        $record = $service->create($hotel, $request->user(), $request->validate($this->rules()));

        return $this->success($record, 'Staff record added.', 201);
    }

    public function update(Request $request, int $record, StaffRecordService $service): JsonResponse
    {
        /** @var Hotel $hotel */
        $hotel = $request->attributes->get('currentHotel');
        $record = StaffRecord::query()->where('hotel_id', $hotel->id)->findOrFail($record);

        return $this->success($service->update($record, $hotel, $request->user(), $request->validate($this->rules(true))), 'Staff record updated.');
    }

    public function destroy(Request $request, int $record, StaffRecordService $service): JsonResponse
    {
        /** @var Hotel $hotel */
        $hotel = $request->attributes->get('currentHotel');
        $record = StaffRecord::query()->where('hotel_id', $hotel->id)->findOrFail($record);
        $service->delete($record, $hotel, $request->user());

        return $this->success(null, 'Staff record removed.');
    }

    private function rules(bool $sometimes = false): array
    {
        $required = $sometimes ? 'sometimes' : 'required';

        return [
            'user_id' => [$required, 'integer'],
            'record_type' => [$required, Rule::in($this->types())],
            'start_date' => [$required, 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'leave_duration' => ['nullable', Rule::requiredIf(fn () => request('record_type') === 'leave'), Rule::in(['full_day', 'first_half', 'second_half'])],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.99'],
            'note' => ['nullable', 'string', 'max:5000', Rule::requiredIf(fn () => request('record_type') === 'note')],
        ];
    }

    private function types(): array
    {
        return ['leave', 'advance_paid', 'extra_paid', 'note'];
    }

    private function applyFilters(Builder $query, array $data, string $search): void
    {
        $query
            ->when($data['user_id'] ?? null, fn (Builder $builder, $id) => $builder->where('user_id', $id))
            ->when($data['from'] ?? null, function (Builder $builder, string $from): void {
                $builder->where(function (Builder $dated) use ($from): void {
                    $dated->where(function (Builder $leave) use ($from): void {
                        $leave->where('record_type', 'leave')
                            ->where(function (Builder $range) use ($from): void {
                                $range->whereDate('end_date', '>=', $from)
                                    ->orWhere(function (Builder $single) use ($from): void {
                                        $single->whereNull('end_date')->whereDate('start_date', '>=', $from);
                                    });
                            });
                    })->orWhere(function (Builder $single) use ($from): void {
                        $single->where('record_type', '!=', 'leave')->whereDate('start_date', '>=', $from);
                    });
                });
            })
            ->when($data['to'] ?? null, fn (Builder $builder, string $to) => $builder->whereDate('start_date', '<=', $to))
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $like = "%{$search}%";
                $builder->where(function (Builder $nested) use ($like): void {
                    $nested->where('staff_name_snapshot', 'like', $like)
                        ->orWhere('role_name_snapshot', 'like', $like)
                        ->orWhere('note', 'like', $like);
                });
            });
    }

    /** @return array<int, array<string, mixed>> */
    private function leaveSummary(Hotel $hotel, array $data, string $search): array
    {
        $leaveQuery = StaffRecord::query()->where('hotel_id', $hotel->id)->where('record_type', 'leave');
        $this->applyFilters($leaveQuery, $data, $search);
        $leaves = $leaveQuery->get(['user_id', 'start_date', 'end_date', 'leave_duration'])->groupBy('user_id');
        $roles = $hotel->roles()->get()->keyBy('id');
        $members = $hotel->users()
            ->select('users.id', 'users.name')
            ->wherePivot('is_active', true)
            ->when($data['user_id'] ?? null, fn ($query, $id) => $query->where('users.id', $id))
            ->orderBy('users.name')
            ->get()
            ->filter(fn ($member) => ! ($roles->get($member->pivot->role_id)?->is_owner ?? false));
        $filterFrom = isset($data['from']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['from'])->startOfDay() : null;
        $filterTo = isset($data['to']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['to'])->startOfDay() : null;

        return $members->map(function ($member) use ($leaves, $roles, $filterFrom, $filterTo): array {
            $total = 0.0;
            $fullDays = 0.0;
            $halfDays = 0.0;
            $records = $leaves->get($member->id, collect());
            foreach ($records as $record) {
                $start = CarbonImmutable::parse($record->start_date)->startOfDay();
                $end = CarbonImmutable::parse($record->end_date ?? $record->start_date)->startOfDay();
                $effectiveStart = $filterFrom && $filterFrom->greaterThan($start) ? $filterFrom : $start;
                $effectiveEnd = $filterTo && $filterTo->lessThan($end) ? $filterTo : $end;
                if ($effectiveEnd->lessThan($effectiveStart)) {
                    continue;
                }
                if ($record->leave_duration === 'full_day') {
                    $days = (float) $effectiveStart->diffInDays($effectiveEnd) + 1;
                    $fullDays += $days;
                    $total += $days;
                } else {
                    $halfDays += 0.5;
                    $total += 0.5;
                }
            }
            $role = $roles->get($member->pivot->role_id);

            return [
                'user_id' => $member->id,
                'name' => $member->name,
                'role' => $role?->name ?? 'Staff',
                'leave_days' => round($total, 1),
                'full_days' => round($fullDays, 1),
                'half_days' => round($halfDays, 1),
                'leave_records' => $records->count(),
            ];
        })->values()->all();
    }
}
