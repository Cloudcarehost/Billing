<?php

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Hotel;
use App\Models\LedgerEntry;
use App\Models\Outlet;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SavingsPot;
use App\Models\SavingsPotMovement;
use App\Models\User;
use App\Services\HotelMembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavingsPotTest extends TestCase
{
    use RefreshDatabase;

    public function test_gullak_balances_are_idempotent_audited_and_do_not_change_finance_totals(): void
    {
        $this->travelTo('2026-11-22 12:00:00');
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $this->asUser($owner)->withHeader('X-Outlet-Id', (string) $outlet->id);

        $before = $this->getJson('/api/v1/finance/summary?from=2026-11-22&to=2026-11-22')
            ->assertOk()
            ->json('data');

        $created = $this->postJson('/api/v1/finance/gullaks', [
            'name' => 'Monthly Salary',
            'purpose' => 'salary',
            'target_amount' => 1000,
            'target_date' => '2026-11-30',
            'notes' => 'Keep salary funds separate',
        ])->assertCreated()
            ->assertJsonPath('data.current_balance', '0.00')
            ->assertJsonPath('data.remaining_amount', '1000.00')
            ->assertJsonPath('data.target_schedule', 'one_time')
            ->assertJsonPath('data.next_target_date', '2026-11-30')
            ->assertJsonPath('data.status', 'active');
        $potId = $created->json('data.id');

        $this->postJson('/api/v1/finance/gullaks', [
            'name' => ' monthly salary ', 'purpose' => 'salary', 'target_amount' => 500,
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $deposit = [
            'type' => 'deposit', 'amount' => 400, 'account_type' => 'online',
            'business_date' => '2026-11-22', 'note' => 'First transfer',
        ];
        $this->withHeader('Idempotency-Key', 'gullak-deposit-1')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", $deposit)
            ->assertCreated()
            ->assertJsonPath('data.gullak.current_balance', '400.00')
            ->assertJsonPath('data.gullak.remaining_amount', '600.00');
        $this->withHeader('Idempotency-Key', 'gullak-deposit-1')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", $deposit)
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('savings_pot_movements', 1);

        $this->withHeader('Idempotency-Key', 'gullak-deposit-2')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", [
                'type' => 'deposit', 'amount' => 700, 'account_type' => 'cash', 'business_date' => '2026-11-22',
            ])->assertCreated()
            ->assertJsonPath('data.gullak.current_balance', '1100.00')
            ->assertJsonPath('data.gullak.remaining_amount', '0.00')
            ->assertJsonPath('data.gullak.progress_percent', 110)
            ->assertJsonPath('data.gullak.status', 'completed');

        $this->withHeader('Idempotency-Key', 'gullak-too-much')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", [
                'type' => 'withdrawal', 'amount' => 1200, 'business_date' => '2026-11-22', 'note' => 'Too much',
            ])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->withHeader('Idempotency-Key', 'gullak-withdraw-no-note')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", [
                'type' => 'withdrawal', 'amount' => 100, 'business_date' => '2026-11-22',
            ])->assertUnprocessable()->assertJsonValidationErrors('note');

        $this->getJson('/api/v1/finance/gullaks')->assertOk()
            ->assertJsonPath('data.summary.total_saved', '1100.00')
            ->assertJsonPath('data.summary.total_goal', '1000.00')
            ->assertJsonPath('data.summary.total_remaining', '0.00')
            ->assertJsonPath('data.summary.progress_percent', 110)
            ->assertJsonPath('data.summary.active_count', 1)
            ->assertJsonCount(1, 'data.gullaks');

        $this->deleteJson("/api/v1/finance/gullaks/{$potId}")
            ->assertUnprocessable()->assertJsonValidationErrors('gullak');
        $this->withHeader('Idempotency-Key', 'gullak-empty')
            ->postJson("/api/v1/finance/gullaks/{$potId}/movements", [
                'type' => 'withdrawal', 'amount' => 1100, 'account_type' => 'savings_account',
                'business_date' => '2026-11-22', 'note' => 'Paid commitments',
            ])->assertCreated()->assertJsonPath('data.gullak.current_balance', '0.00');
        $this->deleteJson("/api/v1/finance/gullaks/{$potId}")
            ->assertOk()->assertJsonPath('data.action', 'archived');
        $this->getJson('/api/v1/finance/gullaks')->assertOk()
            ->assertJsonPath('data.summary.total_saved', '0.00')
            ->assertJsonPath('data.summary.active_count', 0)
            ->assertJsonCount(0, 'data.gullaks');
        $this->getJson('/api/v1/finance/gullaks?include_archived=1')->assertOk()
            ->assertJsonPath('data.gullaks.0.status', 'archived');

        $after = $this->getJson('/api/v1/finance/summary?from=2026-11-22&to=2026-11-22')
            ->assertOk()
            ->json('data');
        $this->assertSame($before['billed'], $after['billed']);
        $this->assertSame($before['expenses'], $after['expenses']);
        $this->assertSame($before['other_income'], $after['other_income']);
        $this->assertSame($before['remaining'], $after['remaining']);
        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(3, SavingsPotMovement::query()->count());
        $this->assertEqualsCanonicalizing(
            ['finance.gullak.created', 'finance.gullak.deposit', 'finance.gullak.deposit', 'finance.gullak.withdrawal', 'finance.gullak.archived'],
            ActivityLog::query()->where('hotel_id', $hotel->id)->where('action', 'like', 'finance.gullak.%')->pluck('action')->all(),
        );
    }

    public function test_gullaks_are_outlet_scoped_and_respect_finance_permissions(): void
    {
        [$owner, $hotel] = $this->ownerContext();
        $main = $hotel->outlets()->sole();
        $other = Outlet::query()->create([
            'hotel_id' => $hotel->id, 'name' => 'Rooftop', 'code' => 'ROOF',
            'invoice_prefix' => 'ROOF', 'is_active' => true,
        ]);
        $this->asUser($owner)->withHeader('X-Outlet-Id', (string) $main->id);
        $potId = $this->postJson('/api/v1/finance/gullaks', [
            'name' => 'Main Rent', 'purpose' => 'rent', 'target_amount' => 5000,
        ])->assertCreated()->json('data.id');

        $this->withHeader('X-Outlet-Id', (string) $other->id)
            ->getJson('/api/v1/finance/gullaks')->assertOk()->assertJsonCount(0, 'data.gullaks');
        $this->getJson("/api/v1/finance/gullaks/{$potId}/movements")->assertNotFound();

        $waiter = $this->member($hotel, 'waiter', 'gullak-waiter@example.test', [$main->id]);
        $this->asUser($waiter)->withHeader('X-Outlet-Id', (string) $main->id)
            ->getJson('/api/v1/finance/gullaks')->assertForbidden();

        $cashier = $this->member($hotel, 'cashier', 'gullak-cashier@example.test', [$main->id]);
        $cashierRole = Role::query()->where('hotel_id', $hotel->id)->where('slug', 'cashier')->sole();
        $cashierRole->permissions()->syncWithoutDetaching(Permission::query()->where('code', 'finance.view')->value('id'));
        $this->asUser($cashier)->withHeader('X-Outlet-Id', (string) $main->id)
            ->getJson('/api/v1/finance/gullaks')->assertOk()->assertJsonCount(1, 'data.gullaks');
        $this->postJson('/api/v1/finance/gullaks', [
            'name' => 'Not allowed', 'purpose' => 'other', 'target_amount' => 100,
        ])->assertForbidden();

        $this->assertSame($main->id, SavingsPot::query()->findOrFail($potId)->outlet_id);
    }

    public function test_monthly_gullaks_calculate_due_dates_and_can_switch_schedules(): void
    {
        $this->travelTo('2028-02-27 12:00:00');
        [$owner, $hotel] = $this->ownerContext();
        $outlet = $hotel->outlets()->sole();
        $this->asUser($owner)->withHeader('X-Outlet-Id', (string) $outlet->id);

        $created = $this->postJson('/api/v1/finance/gullaks', [
            'name' => 'Monthly Rent',
            'purpose' => 'rent',
            'target_amount' => 12000,
            'target_schedule' => 'monthly',
            'target_day' => 31,
            'target_date' => '2028-12-31',
        ])->assertCreated()
            ->assertJsonPath('data.target_schedule', 'monthly')
            ->assertJsonPath('data.target_day', 31)
            ->assertJsonPath('data.target_date', null)
            ->assertJsonPath('data.next_target_date', '2028-02-29')
            ->assertJsonPath('data.target_schedule_label', 'Due on the 31st of every month');
        $potId = $created->json('data.id');

        $this->travelTo('2028-02-29 12:00:00');
        $this->getJson('/api/v1/finance/gullaks')->assertOk()
            ->assertJsonPath('data.gullaks.0.next_target_date', '2028-02-29');
        $this->travelTo('2028-03-01 12:00:00');
        $this->getJson('/api/v1/finance/gullaks')->assertOk()
            ->assertJsonPath('data.gullaks.0.next_target_date', '2028-03-31');

        $this->patchJson("/api/v1/finance/gullaks/{$potId}", [
            'target_schedule' => 'one_time',
            'target_date' => '2028-04-15',
            'target_day' => null,
        ])->assertOk()
            ->assertJsonPath('data.target_schedule', 'one_time')
            ->assertJsonPath('data.target_day', null)
            ->assertJsonPath('data.next_target_date', '2028-04-15');

        $this->patchJson("/api/v1/finance/gullaks/{$potId}", [
            'target_schedule' => 'monthly',
        ])->assertUnprocessable()->assertJsonValidationErrors('target_day');
        $this->patchJson("/api/v1/finance/gullaks/{$potId}", [
            'target_schedule' => 'monthly',
            'target_day' => 5,
        ])->assertOk()
            ->assertJsonPath('data.target_date', null)
            ->assertJsonPath('data.target_day', 5)
            ->assertJsonPath('data.next_target_date', '2028-03-05');

        $this->postJson('/api/v1/finance/gullaks', [
            'name' => 'Invalid Monthly Goal',
            'purpose' => 'emi',
            'target_amount' => 5000,
            'target_schedule' => 'monthly',
            'target_day' => 32,
        ])->assertUnprocessable()->assertJsonValidationErrors('target_day');

        $log = ActivityLog::query()
            ->where('hotel_id', $hotel->id)
            ->where('action', 'finance.gullak.updated')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('monthly', data_get($log->properties, 'after.target_schedule'));
        $this->assertSame(5, data_get($log->properties, 'after.target_day'));
    }

    private function member(Hotel $hotel, string $slug, string $email, array $outletIds): User
    {
        $role = Role::query()->where('hotel_id', $hotel->id)->where('slug', $slug)->sole();

        return app(HotelMembershipService::class)->create($hotel, [
            'name' => ucfirst($slug).' Gullak User',
            'email' => $email,
            'password' => 'StrongPassword1',
            'role_id' => $role->id,
            'is_active' => true,
            'outlet_ids' => $outletIds,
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
            'owner_name' => 'Asha Owner', 'owner_email' => 'asha@example.test',
            'password' => 'StrongPassword1', 'password_confirmation' => 'StrongPassword1',
        ])->assertCreated();

        return [User::query()->where('email', 'asha@example.test')->sole(), Hotel::query()->sole()];
    }
}
