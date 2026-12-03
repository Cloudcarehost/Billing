<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\DiningSession;
use App\Models\DiningSessionEvent;
use App\Models\DiningTable;
use App\Models\Hotel;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\HotelMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MinimumBillConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_outlet_minimum_bill_is_snapshotted_for_new_dine_in_sessions_and_excludes_parcels(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}", [
            'minimum_bill_enabled' => true,
            'minimum_bill_amount' => 300,
            'minimum_bill_tax_rate' => 5,
        ])->assertOk()
            ->assertJsonPath('data.minimum_bill_enabled', true)
            ->assertJsonPath('data.minimum_bill_amount', '300.00')
            ->assertJsonPath('data.minimum_bill_tax_rate', '5.0000');

        $table = DiningTable::query()->create(['outlet_id' => $outlet->id, 'name' => 'Table 1', 'code' => 'T1', 'capacity' => 4]);
        $sessionId = $this->actingAs($owner, 'web')->postJson("/api/v1/tables/{$table->id}/sessions")
            ->assertCreated()->json('data.id');
        $session = DiningSession::query()->findOrFail($sessionId);
        $this->assertTrue($session->minimum_bill_enabled_snapshot);
        $this->assertTrue($session->minimum_bill_applied);
        $this->assertSame('300.00', $session->minimum_bill_amount_snapshot);
        $this->assertSame('5.0000', $session->minimum_bill_tax_rate_snapshot);
        $this->assertSame('285.71', $session->minimum_bill_charge);
        $this->assertSame('14.29', $session->minimum_bill_tax_amount);
        $this->assertSame('300.00', $session->total_amount);

        $this->actingAs($owner, 'web')->patchJson("/api/v1/dining-sessions/{$session->id}/minimum-bill", ['applied' => false])
            ->assertOk()
            ->assertJsonPath('data.minimum_bill_applied', false)
            ->assertJsonPath('data.minimum_bill_charge', '0.00')
            ->assertJsonPath('data.total_amount', '0.00');
        $this->actingAs($owner, 'web')->patchJson("/api/v1/dining-sessions/{$session->id}/minimum-bill", ['applied' => true])
            ->assertOk()
            ->assertJsonPath('data.minimum_bill_applied', true)
            ->assertJsonPath('data.minimum_bill_charge', '285.71')
            ->assertJsonPath('data.minimum_bill_tax_amount', '14.29')
            ->assertJsonPath('data.total_amount', '300.00');

        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$session->id}/request-bill")->assertOk();
        $invoiceResponse = $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$session->id}/invoice")
            ->assertCreated()
            ->assertJsonPath('data.minimum_bill_target', '300.00')
            ->assertJsonPath('data.minimum_bill_tax_rate', '5.0000')
            ->assertJsonPath('data.minimum_bill_applied', true)
            ->assertJsonPath('data.minimum_bill_charge', '285.71')
            ->assertJsonPath('data.minimum_bill_tax_amount', '14.29')
            ->assertJsonPath('data.tax_amount', '14.29')
            ->assertJsonPath('data.total_amount', '300.00');
        $this->assertNotNull($invoiceResponse->json('data.id'));

        $parcel = DiningTable::query()->create([
            'outlet_id' => $outlet->id, 'name' => 'Parcel 1', 'code' => 'PARCEL-1',
            'capacity' => 1, 'service_type' => 'parcel',
        ]);
        $parcelSessionId = $this->actingAs($owner, 'web')->postJson("/api/v1/tables/{$parcel->id}/sessions")
            ->assertCreated()->json('data.id');
        $parcelSession = DiningSession::query()->findOrFail($parcelSessionId);
        $this->assertFalse($parcelSession->minimum_bill_enabled_snapshot);
        $this->assertFalse($parcelSession->minimum_bill_applied);
        $this->assertSame('0.00', $parcelSession->minimum_bill_amount_snapshot);

        $this->actingAs($owner, 'web')->putJson("/api/v1/outlets/{$outlet->id}", [
            'minimum_bill_enabled' => true,
            'minimum_bill_amount' => 500,
            'minimum_bill_tax_rate' => 0,
        ])->assertOk();
        $this->assertSame('300.00', $session->fresh()->minimum_bill_amount_snapshot);
    }

    public function test_minimum_bill_recalculates_across_items_discounts_corrections_and_reports(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $outlet->update(['minimum_bill_enabled' => true, 'minimum_bill_amount' => 300, 'minimum_bill_tax_rate' => 5]);
        $internal = Category::query()->create([
            'hotel_id' => $hotel->id, 'name' => 'Internal', 'slug' => 'internal', 'print_on_bill' => false,
        ]);
        $tea = Product::query()->create([
            'hotel_id' => $hotel->id, 'name' => 'Tea', 'selling_price' => 100, 'cost_price' => 40, 'track_inventory' => false,
        ]);
        $cover = Product::query()->create([
            'hotel_id' => $hotel->id, 'category_id' => $internal->id, 'name' => 'Internal item',
            'selling_price' => 50, 'cost_price' => 10, 'track_inventory' => false,
        ]);
        $table = DiningTable::query()->create(['outlet_id' => $outlet->id, 'name' => 'Table 2', 'code' => 'T2', 'capacity' => 4]);
        $sessionId = $this->actingAs($owner, 'web')->postJson("/api/v1/tables/{$table->id}/sessions")->assertCreated()->json('data.id');

        $this->actingAs($owner, 'web')->withHeader('Idempotency-Key', 'minimum-below')->postJson("/api/v1/dining-sessions/{$sessionId}/orders", [
            'items' => [['product_id' => $tea->id, 'quantity' => 1], ['product_id' => $cover->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '150.00')
            ->assertJsonPath('data.minimum_bill_charge', '142.86')
            ->assertJsonPath('data.minimum_bill_tax_amount', '7.14')
            ->assertJsonPath('data.total_amount', '300.00');
        $this->actingAs($owner, 'web')->withHeader('Idempotency-Key', 'minimum-exact')->postJson("/api/v1/dining-sessions/{$sessionId}/orders", [
            'items' => [['product_id' => $tea->id, 'quantity' => 1], ['product_id' => $cover->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '300.00')
            ->assertJsonPath('data.minimum_bill_charge', '0.00')
            ->assertJsonPath('data.total_amount', '300.00');
        $this->actingAs($owner, 'web')->withHeader('Idempotency-Key', 'minimum-above')->postJson("/api/v1/dining-sessions/{$sessionId}/orders", [
            'items' => [['product_id' => $tea->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '400.00')
            ->assertJsonPath('data.minimum_bill_charge', '0.00')
            ->assertJsonPath('data.total_amount', '400.00');

        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/discount", ['discount_amount' => 200])
            ->assertOk()
            ->assertJsonPath('data.minimum_bill_charge', '95.24')
            ->assertJsonPath('data.minimum_bill_tax_amount', '4.76')
            ->assertJsonPath('data.total_amount', '300.00');
        $this->actingAs($owner, 'web')->patchJson("/api/v1/dining-sessions/{$sessionId}/minimum-bill", ['applied' => false])
            ->assertOk()->assertJsonPath('data.total_amount', '200.00');
        $this->actingAs($owner, 'web')->patchJson("/api/v1/dining-sessions/{$sessionId}/minimum-bill", ['applied' => true])
            ->assertOk()->assertJsonPath('data.total_amount', '300.00');
        // Retrying an already-applied state must not duplicate the timeline or audit record.
        $this->actingAs($owner, 'web')->patchJson("/api/v1/dining-sessions/{$sessionId}/minimum-bill", ['applied' => true])
            ->assertOk()->assertJsonPath('data.total_amount', '300.00');
        $this->assertSame(1, DiningSessionEvent::query()->where('dining_session_id', $sessionId)->where('event_type', 'bill.minimum_applied')->count());
        $this->assertDatabaseHas('activity_logs', ['subject_id' => $sessionId, 'action' => 'billing.minimum_bill_waived']);
        $this->assertDatabaseHas('activity_logs', ['subject_id' => $sessionId, 'action' => 'billing.minimum_bill_applied']);

        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/request-bill")->assertOk();
        $invoice = $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/invoice")
            ->assertCreated()
            ->assertJsonPath('data.minimum_bill_charge', '95.24')
            ->assertJsonPath('data.minimum_bill_tax_amount', '4.76')
            ->assertJsonPath('data.total_amount', '300.00');

        $dashboard = $this->actingAs($owner, 'web')->getJson('/api/v1/dashboard?period=today')->assertOk();
        $dashboard->assertJsonPath('data.sales.bills', 1)
            ->assertJsonPath('data.sales.amount', fn ($amount) => (float) $amount === 300.0)
            ->assertJsonPath('data.sales.tax_collected', fn ($amount) => (float) $amount === 4.76)
            ->assertJsonPath('data.sales.minimum_bill_charges', fn ($amount) => (float) $amount === 95.24)
            ->assertJsonPath('data.sales.minimum_bill_count', 1);

        $this->actingAs($owner, 'web')->postJson('/api/v1/invoices/'.$invoice->json('data.id').'/reopen', ['reason' => 'Correct the bill'])
            ->assertOk()
            ->assertJsonPath('data.minimum_bill_amount_snapshot', '300.00')
            ->assertJsonPath('data.minimum_bill_tax_rate_snapshot', '5.0000');
        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/request-bill")->assertOk();
        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/invoice")->assertCreated();
        $this->actingAs($owner, 'web')->getJson('/api/v1/dashboard?period=today')
            ->assertOk()
            ->assertJsonPath('data.sales.bills', 1)
            ->assertJsonPath('data.sales.amount', fn ($amount) => (float) $amount === 300.0)
            ->assertJsonPath('data.voided_bills', 1);
    }

    public function test_staff_without_discount_permission_cannot_waive_the_minimum_bill(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $outlet->update(['minimum_bill_enabled' => true, 'minimum_bill_amount' => 300]);
        $table = DiningTable::query()->create(['outlet_id' => $outlet->id, 'name' => 'Table 3', 'code' => 'T3', 'capacity' => 4]);
        $sessionId = $this->actingAs($owner, 'web')->postJson("/api/v1/tables/{$table->id}/sessions")->assertCreated()->json('data.id');
        $waiter = $this->member($hotel, 'waiter', 'minimum-waiter@example.test');

        $this->asUser($waiter)->patchJson("/api/v1/dining-sessions/{$sessionId}/minimum-bill", ['applied' => false])->assertForbidden();
        $this->assertTrue(DiningSession::query()->findOrFail($sessionId)->minimum_bill_applied);
    }

    private function member(Hotel $hotel, string $slug, string $email): User
    {
        $role = Role::query()->where('hotel_id', $hotel->id)->where('slug', $slug)->sole();

        return app(HotelMembershipService::class)->create($hotel, [
            'name' => ucfirst($slug).' User', 'email' => $email, 'password' => 'StrongPassword1',
            'role_id' => $role->id, 'is_active' => true, 'outlet_ids' => $hotel->outlets()->pluck('id')->all(),
        ]);
    }

    private function asUser(User $user): static
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);

        return $this->withHeader('Origin', 'http://localhost:5173');
    }

    /** @return array{User, Hotel} */
    private function ownerContext(): array
    {
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/onboarding', [
            'hotel_name' => 'Lakeview Hotel', 'outlet_name' => 'Main Restaurant', 'outlet_code' => 'MAIN',
            'owner_name' => 'Asha Owner', 'owner_email' => 'asha-minimum@example.test',
            'password' => 'StrongPassword1', 'password_confirmation' => 'StrongPassword1',
        ])->assertCreated();

        return [User::query()->where('email', 'asha-minimum@example.test')->sole(), Hotel::query()->sole()];
    }
}
