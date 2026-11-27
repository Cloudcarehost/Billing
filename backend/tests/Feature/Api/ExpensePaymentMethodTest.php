<?php

namespace Tests\Feature\Api;

use App\Models\Hotel;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpensePaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    public function test_expenses_default_to_upi_and_cash_online_totals_are_reported(): void
    {
        $this->travelTo('2026-11-22 12:00:00');
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $this->asUser($owner)->withHeader('X-Outlet-Id', (string) $outlet->id);

        $online = $this->postJson('/api/v1/finance/entries', [
            'type' => 'expense', 'category' => 'Groceries', 'amount' => 200, 'occurred_on' => '2026-11-22',
        ])->assertCreated()->assertJsonPath('data.payment_method', 'upi');
        $this->postJson('/api/v1/finance/entries', [
            'type' => 'expense', 'payment_method' => 'cash', 'category' => 'Rent',
            'amount' => 300, 'occurred_on' => '2026-11-22',
        ])->assertCreated()->assertJsonPath('data.payment_method', 'cash');
        $this->postJson('/api/v1/finance/entries', [
            'type' => 'income', 'payment_method' => 'cash', 'category' => 'Other',
            'amount' => 50, 'occurred_on' => '2026-11-22',
        ])->assertCreated()->assertJsonPath('data.payment_method', 'cash');
        LedgerEntry::query()->create([
            'hotel_id' => $hotel->id, 'outlet_id' => $outlet->id, 'created_by' => $owner->id,
            'type' => 'expense', 'payment_method' => null, 'category' => 'Legacy',
            'amount' => 40, 'occurred_on' => '2026-11-22',
        ]);

        $this->getJson('/api/v1/finance/daily-register?from=2026-11-22&to=2026-11-22')
            ->assertOk()
            ->assertJsonPath('data.summary.expenses', '540.00')
            ->assertJsonPath('data.summary.expense_methods.cash', '300.00')
            ->assertJsonPath('data.summary.expense_methods.online', '200.00')
            ->assertJsonPath('data.summary.expense_methods.unspecified', '40.00');

        $this->getJson('/api/v1/reports/overview?from=2026-11-22&to=2026-11-22')
            ->assertOk()
            ->assertJsonPath('data.kpis.expenses.amount', '540.00')
            ->assertJsonPath('data.expense_methods.cash', '300.00')
            ->assertJsonPath('data.expense_methods.online', '200.00')
            ->assertJsonPath('data.expense_methods.unspecified', '40.00');

        $this->putJson('/api/v1/finance/entries/'.$online->json('data.id'), [
            'type' => 'expense', 'payment_method' => 'cash', 'category' => 'Groceries',
            'amount' => 200, 'occurred_on' => '2026-11-22',
        ])->assertOk()->assertJsonPath('data.payment_method', 'cash');
        $this->assertDatabaseHas('ledger_entries', [
            'id' => $online->json('data.id'),
            'payment_method' => 'cash',
        ]);
        $this->getJson('/api/v1/finance/summary?from=2026-11-22&to=2026-11-22')
            ->assertOk()
            ->assertJsonPath('data.owner_expenses.0.user_id', $owner->id)
            ->assertJsonPath('data.owner_expenses.0.name', 'Asha Owner')
            ->assertJsonPath('data.owner_expenses.0.online', '0.00')
            ->assertJsonPath('data.owner_expenses.0.cash', '500.00')
            ->assertJsonPath('data.owner_expenses.0.unclassified', '40.00')
            ->assertJsonPath('data.owner_expenses.0.total', '540.00')
            ->assertJsonFragment([
                'id' => $online->json('data.id'),
                'payment_method' => 'cash',
            ]);

        $this->postJson('/api/v1/finance/entries', [
            'type' => 'expense', 'payment_method' => 'card', 'category' => 'Invalid',
            'amount' => 1, 'occurred_on' => '2026-11-22',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }

    public function test_entries_can_be_searched_filtered_and_paginated_without_changing_totals(): void
    {
        $this->travelTo('2026-11-23 12:00:00');
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $staff = User::factory()->create(['name' => 'Hemant Staff']);
        $this->asUser($owner)->withHeader('X-Outlet-Id', (string) $outlet->id);

        $makeEntry = fn (array $attributes) => LedgerEntry::query()->create([
            'hotel_id' => $hotel->id,
            'outlet_id' => $outlet->id,
            'created_by' => $owner->id,
            'type' => 'expense',
            'payment_method' => 'upi',
            'category' => 'Other',
            'amount' => 10,
            'occurred_on' => '2026-11-23',
            ...$attributes,
        ]);
        $groceries = $makeEntry(['category' => 'Groceries', 'comment' => 'Fresh tomatoes', 'amount' => 100]);
        $fuel = $makeEntry(['created_by' => $staff->id, 'category' => 'Fuel', 'comment' => 'Scooter petrol', 'payment_method' => 'cash', 'amount' => 200]);
        $legacy = $makeEntry(['category' => 'Other', 'comment' => 'Old expense', 'payment_method' => null, 'amount' => 50]);
        $makeEntry(['type' => 'income', 'category' => 'Bonus', 'comment' => 'Other income', 'payment_method' => null, 'amount' => 70]);
        $makeEntry(['category' => 'Rent', 'payment_method' => 'cash', 'amount' => 10]);
        $makeEntry(['category' => 'Utilities', 'amount' => 20]);

        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&per_page=5')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.last_page', 2);
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&search=tomatoes')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $groceries->id);
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&search=hemant')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $fuel->id);
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&created_by='.$staff->id.'&payment_method=cash&category=Fuel')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $fuel->id);
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&payment_method=unspecified')
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $legacy->id]);

        $this->getJson('/api/v1/finance/entry-filter-options?from=2026-11-23&to=2026-11-23')
            ->assertOk()
            ->assertJsonFragment(['id' => $staff->id, 'name' => 'Hemant Staff'])
            ->assertJsonPath('data.categories.1', 'Fuel');

        $this->getJson('/api/v1/finance/summary?from=2026-11-23&to=2026-11-23&include_entries=0')
            ->assertOk()
            ->assertJsonCount(0, 'data.entries')
            ->assertJsonPath('data.extra_expenses', '380.00')
            ->assertJsonPath('data.other_income', '70.00');
        $this->getJson('/api/v1/finance/summary?from=2026-11-23&to=2026-11-23')
            ->assertOk()->assertJsonCount(6, 'data.entries');
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23')
            ->assertOk()->assertJsonCount(6, 'data');
        $this->getJson('/api/v1/finance/entries?from=2026-11-23&to=2026-11-23&paginate=1&payment_method=card')
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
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
            'owner_name' => 'Asha Owner', 'owner_email' => 'asha@example.test',
            'password' => 'StrongPassword1', 'password_confirmation' => 'StrongPassword1',
        ])->assertCreated();

        return [User::query()->where('email', 'asha@example.test')->sole(), Hotel::query()->sole()];
    }
}
