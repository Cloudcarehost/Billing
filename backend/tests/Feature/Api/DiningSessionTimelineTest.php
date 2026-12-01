<?php

namespace Tests\Feature\Api;

use App\Models\DiningSessionEvent;
use App\Models\DiningTable;
use App\Models\Hotel;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiningSessionTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_read_a_complete_recent_table_timeline(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $table = DiningTable::query()->create(['outlet_id' => $outlet->id, 'name' => 'Table 7', 'code' => 'T7', 'capacity' => 4]);
        $product = Product::query()->create(['hotel_id' => $hotel->id, 'name' => 'Water Bottle', 'selling_price' => 40, 'track_inventory' => false]);

        $sessionId = $this->actingAs($owner, 'web')->postJson("/api/v1/tables/{$table->id}/sessions", ['guest_count' => 2])
            ->assertCreated()->json('data.id');
        $this->actingAs($owner, 'web')->withHeader('Idempotency-Key', 'timeline-order')->postJson("/api/v1/dining-sessions/{$sessionId}/orders", [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated();
        $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/request-bill")->assertOk();
        $invoiceId = $this->actingAs($owner, 'web')->postJson("/api/v1/dining-sessions/{$sessionId}/invoice")
            ->assertCreated()->json('data.id');
        $this->actingAs($owner, 'web')->withHeader('Idempotency-Key', 'timeline-payment')->postJson("/api/v1/invoices/{$invoiceId}/payments", [
            'method' => 'upi', 'amount' => 80,
        ])->assertOk();

        $this->actingAs($owner, 'web')->getJson("/api/v1/table-session-history?outlet_id={$outlet->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $sessionId)
            ->assertJsonPath('data.0.status', 'closed')
            ->assertJsonPath('data.0.invoice.total_amount', '80.00')
            ->assertJsonPath('data.0.financial_details_visible', true);

        $response = $this->actingAs($owner, 'web')->getJson("/api/v1/dining-sessions/{$sessionId}/timeline")
            ->assertOk()
            ->assertJsonPath('data.session.display_name', 'Table 7')
            ->assertJsonPath('data.invoice.total_amount', '80.00');
        $types = collect($response->json('data.events'))->pluck('event_type');
        $this->assertEqualsCanonicalizing([
            'session.opened', 'order.added', 'bill.requested', 'invoice.created', 'payment.received', 'session.closed',
        ], $types->all());
        $this->assertSame(6, DiningSessionEvent::query()->where('dining_session_id', $sessionId)->count());
    }

    /** @return array{User, Hotel} */
    private function ownerContext(): array
    {
        $this->withHeader('Origin', 'http://localhost:5173')->postJson('/api/v1/onboarding', [
            'hotel_name' => 'Lakeview Hotel', 'outlet_name' => 'Main Restaurant', 'outlet_code' => 'MAIN',
            'owner_name' => 'Asha Owner', 'owner_email' => 'asha-timeline@example.test',
            'password' => 'StrongPassword1', 'password_confirmation' => 'StrongPassword1',
        ])->assertCreated();

        return [User::query()->where('email', 'asha-timeline@example.test')->sole(), Hotel::query()->sole()];
    }
}
