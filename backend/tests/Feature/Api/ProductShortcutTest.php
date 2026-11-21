<?php

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Hotel;
use App\Models\KitchenStation;
use App\Models\Outlet;
use App\Models\OutletProductShortcut;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductShortcutTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_replace_list_and_clear_outlet_shortcuts_atomically(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $glass = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Glass', 'selling_price' => 5]);
        $water = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Water Bottle', 'serving_size' => '1 litre', 'selling_price' => 20]);

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}/product-shortcuts", ['bindings' => [
            ['key' => 1, 'product_id' => $glass->id],
            ['key' => 0, 'product_id' => $water->id],
        ]])->assertOk()
            ->assertJsonPath('data.0.key', 1)
            ->assertJsonPath('data.0.product.name', 'Glass')
            ->assertJsonPath('data.1.key', 0)
            ->assertJsonPath('data.1.product.serving_size', '1 litre');

        $this->actingAs($owner, 'web')->getJson("/api/v1/outlets/{$outlet->id}/product-shortcuts")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_available', true);
        $this->assertDatabaseHas('activity_logs', [
            'subject_type' => Outlet::class,
            'subject_id' => $outlet->id,
            'action' => 'catalog.product_shortcuts_updated',
        ]);

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}/product-shortcuts", ['bindings' => []])
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertSame(0, OutletProductShortcut::query()->count());
        $this->assertSame(2, ActivityLog::query()->where('action', 'catalog.product_shortcuts_updated')->count());
    }

    public function test_shortcut_validation_rejects_duplicates_inactive_products_and_wrong_outlet_kitchen_routes(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $other = Outlet::query()->create(['hotel_id' => $hotel->id, 'name' => 'Bar', 'code' => 'BAR', 'invoice_prefix' => 'BAR']);
        $active = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Glass', 'selling_price' => 5]);
        $inactive = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Old item', 'selling_price' => 10, 'is_active' => false]);
        $station = KitchenStation::query()->create(['outlet_id' => $other->id, 'name' => 'Bar Kitchen', 'code' => 'BAR-K']);
        $kitchen = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Fry', 'selling_price' => 100, 'fulfillment_mode' => 'kitchen', 'kitchen_station_id' => $station->id]);

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}/product-shortcuts", ['bindings' => [
            ['key' => 1, 'product_id' => $active->id],
            ['key' => 1, 'product_id' => $inactive->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('bindings.1.key');

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}/product-shortcuts", ['bindings' => [
            ['key' => 1, 'product_id' => $inactive->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('bindings.0.product_id');

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}/product-shortcuts", ['bindings' => [
            ['key' => 2, 'product_id' => $kitchen->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('bindings.0.product_id');
        $this->assertSame(0, OutletProductShortcut::query()->count());
    }

    public function test_the_same_key_can_be_configured_independently_for_each_outlet(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $main = $hotel->outlets()->sole();
        $bar = Outlet::query()->create(['hotel_id' => $hotel->id, 'name' => 'Bar', 'code' => 'BAR', 'invoice_prefix' => 'BAR']);
        $glass = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Glass', 'selling_price' => 5]);
        $soda = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Soda', 'selling_price' => 30]);

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$main->id}/product-shortcuts", ['bindings' => [['key' => 1, 'product_id' => $glass->id]]])->assertOk();
        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$bar->id}/product-shortcuts", ['bindings' => [['key' => 1, 'product_id' => $soda->id]]])->assertOk();

        $this->assertDatabaseHas('outlet_product_shortcuts', ['outlet_id' => $main->id, 'shortcut_key' => 1, 'product_id' => $glass->id]);
        $this->assertDatabaseHas('outlet_product_shortcuts', ['outlet_id' => $bar->id, 'shortcut_key' => 1, 'product_id' => $soda->id]);
    }

    /** @return array{User, Hotel} */
    private function ownerContext(): array
    {
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/onboarding', [
            'hotel_name' => 'Lakeview Hotel', 'outlet_name' => 'Main Restaurant', 'outlet_code' => 'MAIN',
            'owner_name' => 'Asha Owner', 'owner_email' => 'asha@example.test',
            'password' => 'StrongPassword1', 'password_confirmation' => 'StrongPassword1',
        ])->assertCreated();

        return [User::query()->where('email', 'asha@example.test')->sole(), Hotel::query()->sole()];
    }
}
