<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Finance\Models\{Account, Currency, Transaction};
use Tests\TestCase;

/**
 * Editing a transaction must never move it (or its balance impact) into an
 * account that belongs to another user.
 */
class TransactionAccountOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $victim;

    protected Account $account;

    protected Account $otherOwnAccount;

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
        $this->otherOwnAccount = $this->createAccount($this->user, 'Own Savings', 5000);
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

    protected function createTransaction(array $attributes = []): Transaction
    {
        return Transaction::create(array_merge([
            'account_id' => $this->account->id,
            'user_id' => $this->user->id,
            'transaction_type' => 'expense',
            'amount' => 100,
            'currency_code' => 'USD',
            'transaction_date' => now(),
            'description' => 'Groceries',
        ], $attributes));
    }

    protected function assertVictimUntouched(): void
    {
        $this->assertEquals(5000, (float) $this->victimAccount->fresh()->current_balance);
        $this->assertSame(0, Transaction::where('account_id', $this->victimAccount->id)->count());
    }

    public function test_web_update_cannot_move_transaction_into_another_users_account(): void
    {
        $transaction = $this->createTransaction(['transaction_type' => 'income', 'amount' => 1000]);

        $this->actingAs($this->user)
            ->put(route('dashboard.finance.transactions.update', $transaction), [
                'account_id' => $this->victimAccount->id,
            ])
            ->assertSessionHasErrors('account_id');

        $this->assertSame($this->account->id, $transaction->fresh()->account_id);
        $this->assertVictimUntouched();
    }

    public function test_web_update_cannot_redirect_a_transfer_into_another_users_account(): void
    {
        $debitTx = $this->createTransaction([
            'transfer_account_id' => $this->otherOwnAccount->id,
        ]);
        $creditTx = $this->createTransaction([
            'account_id' => $this->otherOwnAccount->id,
            'transaction_type' => 'income',
            'transfer_account_id' => $this->account->id,
        ]);
        $debitTx->update(['transfer_transaction_id' => $creditTx->id]);
        $creditTx->update(['transfer_transaction_id' => $debitTx->id]);

        $this->actingAs($this->user)
            ->put(route('dashboard.finance.transactions.update', $debitTx), [
                'transfer_account_id' => $this->victimAccount->id,
                'amount' => 2500,
            ])
            ->assertSessionHasErrors('transfer_account_id');

        $this->assertSame($this->otherOwnAccount->id, $creditTx->fresh()->account_id);
        $this->assertVictimUntouched();
    }

    public function test_web_bulk_update_cannot_move_transactions_into_another_users_account(): void
    {
        $transaction = $this->createTransaction();

        $this->actingAs($this->user)
            ->post(route('dashboard.finance.transactions.bulk-update'), [
                'transaction_ids' => [$transaction->id],
                'account_id' => $this->victimAccount->id,
            ])
            ->assertSessionHasErrors('account_id');

        $this->assertSame($this->account->id, $transaction->fresh()->account_id);
        $this->assertVictimUntouched();
    }

    public function test_api_update_cannot_move_transaction_into_another_users_account(): void
    {
        Sanctum::actingAs($this->user);

        $transaction = $this->createTransaction(['transaction_type' => 'income', 'amount' => 1000]);

        $this->putJson("/api/v1/finance/transactions/{$transaction->id}", [
            'account_id' => $this->victimAccount->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');

        $this->assertSame($this->account->id, $transaction->fresh()->account_id);
        $this->assertVictimUntouched();
    }

    public function test_web_update_can_still_move_transaction_between_own_accounts(): void
    {
        $transaction = $this->createTransaction(['amount' => 100]);

        $this->actingAs($this->user)
            ->put(route('dashboard.finance.transactions.update', $transaction), [
                'account_id' => $this->otherOwnAccount->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->otherOwnAccount->id, $transaction->fresh()->account_id);
        $this->assertEquals(4900, (float) $this->otherOwnAccount->fresh()->current_balance);
        $this->assertVictimUntouched();
    }
}
