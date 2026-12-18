<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\{Account, Currency, SavingsGoal, Transaction};
use Modules\Finance\Services\SavingsGoalService;
use Tests\TestCase;

/**
 * A savings goal must only ever be funded from, or linked to, its owner's accounts.
 */
class SavingsGoalAccountOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $victim;

    protected Account $account;

    protected Account $victimAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
            'is_default' => true,
        ]);

        $this->user = User::factory()->create();
        $this->victim = User::factory()->create();

        $this->account = $this->createAccount($this->user, 'Own Account', 10000);
        $this->victimAccount = $this->createAccount($this->victim, 'Victim Account', 5000);
    }

    protected function createAccount(User $owner, string $name, float $balance): Account
    {
        return Account::create([
            'user_id' => $owner->id,
            'name' => $name,
            'account_type' => 'bank',
            'currency_code' => 'USD',
            'initial_balance' => $balance,
            'current_balance' => $balance,
            'is_active' => true,
        ]);
    }

    protected function createGoal(array $attributes = []): SavingsGoal
    {
        return SavingsGoal::create(array_merge([
            'user_id' => $this->user->id,
            'name' => 'Emergency Fund',
            'target_amount' => 10000,
            'current_amount' => 0,
            'currency_code' => 'USD',
            'target_date' => now()->addYear(),
            'status' => 'active',
        ], $attributes));
    }

    protected function assertVictimUntouched(): void
    {
        $this->assertEquals(5000, (float) $this->victimAccount->fresh()->current_balance);
        $this->assertSame(0, Transaction::where('account_id', $this->victimAccount->id)->count());
    }

    public function test_cannot_transfer_into_a_goal_from_another_users_account(): void
    {
        $goal = $this->createGoal();

        $this->actingAs($this->user)
            ->post(route('dashboard.finance.savings-goals.transfer', $goal), [
                'from_account_id' => $this->victimAccount->id,
                'amount' => 1000,
                'transfer_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('from_account_id');

        $this->assertEquals(0, (float) $goal->fresh()->current_amount);
        $this->assertVictimUntouched();
    }

    public function test_can_still_transfer_into_a_goal_from_an_own_account(): void
    {
        $goal = $this->createGoal();

        $this->actingAs($this->user)
            ->post(route('dashboard.finance.savings-goals.transfer', $goal), [
                'from_account_id' => $this->account->id,
                'amount' => 1000,
                'transfer_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(9000, (float) $this->account->fresh()->current_balance);
        $this->assertVictimUntouched();
    }

    public function test_cannot_create_a_goal_linked_to_another_users_account(): void
    {
        $this->actingAs($this->user)
            ->post(route('dashboard.finance.savings-goals.store'), [
                'name' => 'Spy goal',
                'target_amount' => 1000,
                'currency_code' => 'USD',
                'target_account_id' => $this->victimAccount->id,
                'is_active' => true,
            ])
            ->assertSessionHasErrors('target_account_id');

        $this->assertDatabaseMissing('finance_savings_goals', ['name' => 'Spy goal']);
    }

    public function test_cannot_link_an_existing_goal_to_another_users_account(): void
    {
        $goal = $this->createGoal();

        $this->actingAs($this->user)
            ->put(route('dashboard.finance.savings-goals.update', $goal), [
                'target_account_id' => $this->victimAccount->id,
            ])
            ->assertSessionHasErrors('target_account_id');

        $this->assertNull($goal->fresh()->target_account_id);
        $this->assertEquals(0, (float) $goal->fresh()->current_amount);
    }

    public function test_service_refuses_to_fund_a_goal_from_another_users_account(): void
    {
        $goal = $this->createGoal();

        $this->expectException(ModelNotFoundException::class);

        try {
            app(SavingsGoalService::class)->transferToGoal($goal, [
                'from_account_id' => $this->victimAccount->id,
                'amount' => 1000,
                'transfer_date' => now()->toDateString(),
            ]);
        } finally {
            $this->assertVictimUntouched();
        }
    }

    public function test_service_does_not_copy_another_users_balance_into_a_goal(): void
    {
        // Simulates a goal linked to a foreign account before validation was fixed.
        $goal = $this->createGoal(['target_account_id' => $this->victimAccount->id]);

        app(SavingsGoalService::class)->syncWithLinkedAccount($goal);

        $this->assertEquals(0, (float) $goal->fresh()->current_amount);
    }
}
