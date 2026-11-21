<?php

namespace App\Http\Controllers\Api;

use App\Enums\FulfillmentMode;
use App\Events\RestaurantUpdated;
use App\Models\Outlet;
use App\Models\OutletProductShortcut;
use App\Models\Product;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductShortcutController extends ApiController
{
    public function index(Request $request, int $outlet): JsonResponse
    {
        $outlet = $this->outlet($request, $outlet);

        return $this->success($this->bindings($outlet));
    }

    public function update(Request $request, int $outlet, AuditService $audit): JsonResponse
    {
        $hotel = $request->attributes->get('currentHotel');
        $outlet = $this->outlet($request, $outlet);
        $data = $request->validate([
            'bindings' => ['present', 'array', 'max:10'],
            'bindings.*.key' => ['required', 'integer', 'between:0,9', 'distinct'],
            'bindings.*.product_id' => ['required', 'integer', 'distinct'],
        ]);
        $bindings = collect($data['bindings'])->map(fn (array $binding) => [
            'key' => (int) $binding['key'],
            'product_id' => (int) $binding['product_id'],
        ])->values();
        $products = Product::query()
            ->where('hotel_id', $hotel->id)
            ->whereIn('id', $bindings->pluck('product_id'))
            ->with('kitchenStation:id,outlet_id,is_active')
            ->get()
            ->keyBy('id');

        if ($products->count() !== $bindings->count()) {
            throw ValidationException::withMessages(['bindings' => ['One or more selected products do not belong to this hotel.']]);
        }
        foreach ($bindings as $index => $binding) {
            $product = $products->get($binding['product_id']);
            if (! $product?->is_active) {
                throw ValidationException::withMessages(["bindings.{$index}.product_id" => ['Choose an active product.']]);
            }
            if ($product->fulfillment_mode === FulfillmentMode::Kitchen->value
                && (! $product->kitchenStation?->is_active || (int) $product->kitchenStation->outlet_id !== (int) $outlet->id)) {
                throw ValidationException::withMessages(["bindings.{$index}.product_id" => ['This kitchen product is not routed to an active station in the selected outlet.']]);
            }
        }

        DB::transaction(function () use ($request, $hotel, $outlet, $bindings, $audit): void {
            Outlet::query()->whereKey($outlet->id)->lockForUpdate()->firstOrFail();
            $before = OutletProductShortcut::query()
                ->where('outlet_id', $outlet->id)
                ->orderBy('shortcut_key')
                ->pluck('product_id', 'shortcut_key')
                ->mapWithKeys(fn ($productId, $key) => [(string) $key => (int) $productId])
                ->all();

            OutletProductShortcut::query()->where('outlet_id', $outlet->id)->delete();
            $now = now();
            if ($bindings->isNotEmpty()) {
                OutletProductShortcut::query()->insert($bindings->map(fn (array $binding) => [
                    'hotel_id' => $hotel->id,
                    'outlet_id' => $outlet->id,
                    'product_id' => $binding['product_id'],
                    'shortcut_key' => $binding['key'],
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $after = $bindings->mapWithKeys(fn (array $binding) => [(string) $binding['key'] => $binding['product_id']])->all();
            $audit->record($outlet, 'catalog.product_shortcuts_updated', $request->user(), $hotel->id, $outlet->id, [
                'before' => $before,
                'after' => $after,
            ]);
            RestaurantUpdated::dispatch('billing_shortcuts_updated', $hotel->id, $outlet->id, null, null, null, null, null, null, [
                'shortcut_count' => count($after),
            ]);
        });

        return $this->success($this->bindings($outlet), 'Billing shortcuts updated.');
    }

    private function outlet(Request $request, int $outlet): Outlet
    {
        return Outlet::query()
            ->where('hotel_id', $request->attributes->get('currentHotel')->id)
            ->whereIn('id', $request->attributes->get('accessibleOutletIds', []))
            ->findOrFail($outlet);
    }

    /** @return list<array<string, mixed>> */
    private function bindings(Outlet $outlet): array
    {
        return OutletProductShortcut::query()
            ->where('hotel_id', $outlet->hotel_id)
            ->where('outlet_id', $outlet->id)
            ->with(['product:id,category_id,kitchen_station_id,fulfillment_mode,name,serving_size,selling_price,is_active', 'product.category:id,name', 'product.kitchenStation:id,name,outlet_id,is_active'])
            ->orderByRaw('CASE WHEN shortcut_key = 0 THEN 10 ELSE shortcut_key END')
            ->get()
            ->map(function (OutletProductShortcut $shortcut) use ($outlet) {
                $product = $shortcut->product;
                $stationAvailable = $product?->fulfillment_mode !== FulfillmentMode::Kitchen->value
                    || ($product->kitchenStation?->is_active && (int) $product->kitchenStation->outlet_id === (int) $outlet->id);
                $available = (bool) ($product?->is_active && $stationAvailable);

                return [
                    'id' => $shortcut->id,
                    'outlet_id' => $shortcut->outlet_id,
                    'key' => $shortcut->shortcut_key,
                    'product_id' => $shortcut->product_id,
                    'is_available' => $available,
                    'unavailable_reason' => $available ? null : (! $product?->is_active ? 'Product is inactive.' : 'Kitchen station is unavailable for this outlet.'),
                    'product' => $product,
                ];
            })
            ->values()
            ->all();
    }
}
