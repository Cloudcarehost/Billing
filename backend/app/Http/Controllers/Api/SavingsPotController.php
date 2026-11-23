<?php

namespace App\Http\Controllers\Api;

use App\Models\Outlet;
use App\Models\SavingsPot;
use App\Services\SavingsPotService;
use App\Support\HotelDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SavingsPotController extends ApiController
{
    public function index(Request $request, SavingsPotService $service): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $data = $request->validate(['include_archived' => ['nullable', 'boolean']]);

        return $this->success($service->overview($hotel, $this->outletId($request), (bool) ($data['include_archived'] ?? false)));
    }

    public function store(Request $request, SavingsPotService $service): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $pot = $service->create($hotel, $this->outletId($request), $request->user(), $this->potData($request));

        return $this->success($service->present($pot, HotelDate::businessDate($hotel)), 'Gullak created.', 201);
    }

    public function update(Request $request, int $gullak, SavingsPotService $service): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $pot = $this->pot($request, $gullak);
        $pot = $service->update($pot, $hotel, $request->user(), $this->potData($request, true));

        return $this->success($service->present($pot, HotelDate::businessDate($hotel)), 'Gullak updated.');
    }

    public function destroy(Request $request, int $gullak, SavingsPotService $service): JsonResponse
    {
        $result = $service->delete($this->pot($request, $gullak), $request->attributes->get('currentHotel'), $request->user());
        $message = $result['action'] === 'archived' ? 'Gullak archived.' : 'Gullak deleted.';

        return $this->success($result, $message);
    }

    public function movements(Request $request, int $gullak): JsonResponse
    {
        $pot = $this->pot($request, $gullak);
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:5', 'max:50']]);
        $movements = $pot->movements()
            ->with('creator:id,name')
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 10));

        return $this->paginated($movements);
    }

    public function storeMovement(Request $request, int $gullak, SavingsPotService $service): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $data = $request->validate([
            'type' => ['required', Rule::in(['deposit', 'withdrawal'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'account_type' => ['nullable', Rule::in(['cash', 'online', 'savings_account', 'other'])],
            'business_date' => ['nullable', 'date', 'before_or_equal:'.HotelDate::businessDate($hotel)],
            'note' => ['nullable', 'required_if:type,withdrawal', 'string', 'max:1000'],
        ]);
        $data['business_date'] ??= HotelDate::businessDate($hotel);
        $pot = $this->pot($request, $gullak);
        $movement = $service->addMovement($pot, $hotel, $request->user(), $data);
        $pot = $pot->fresh()->load(['creator:id,name', 'updater:id,name'])->loadCount('movements');

        return $this->success([
            'movement' => $movement,
            'gullak' => $service->present($pot, HotelDate::businessDate($hotel)),
        ], $data['type'] === 'deposit' ? 'Money added to Gullak.' : 'Money taken out of Gullak.', 201);
    }

    private function potData(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'name' => [$updating ? 'sometimes' : 'required', 'string', 'max:120'],
            'purpose' => [$updating ? 'sometimes' : 'required', Rule::in(['salary', 'rent', 'emi', 'emergency', 'other'])],
            'target_amount' => [$updating ? 'sometimes' : 'required', 'numeric', 'gt:0', 'max:999999999999.99'],
            'target_schedule' => ['sometimes', Rule::in(['one_time', 'monthly'])],
            'target_date' => ['nullable', 'date'],
            'target_day' => ['nullable', 'integer', 'between:1,31'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function pot(Request $request, int $id): SavingsPot
    {
        $hotel = $request->attributes->get('currentHotel');

        return SavingsPot::query()
            ->where('hotel_id', $hotel->id)
            ->where('outlet_id', $this->outletId($request))
            ->findOrFail($id);
    }

    private function outletId(Request $request): int
    {
        $outletId = $request->attributes->get('currentOutletId')
            ?? collect($request->attributes->get('accessibleOutletIds', []))->first();
        abort_if($outletId === null, 422, 'Select an outlet before using Gullak.');
        Outlet::query()
            ->where('hotel_id', $request->attributes->get('currentHotel')->id)
            ->whereIn('id', $request->attributes->get('accessibleOutletIds', []))
            ->findOrFail($outletId);

        return (int) $outletId;
    }
}
