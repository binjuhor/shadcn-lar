<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\{Borrowing, BorrowingRepayment, Currency, Loan, LoanRepayment, SavingsContribution, SavingsGoal};
use Tests\TestCase;

/**
 * Nested web routes bind the child (repayment / contribution) by id alone.
 * Authorizing the parent must not let a user delete another user's child record.
 */
class NestedResourceOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $victim;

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
    }

    protected function createGoal(User $owner): SavingsGoal
    {
        return SavingsGoal::create([
            'user_id' => $owner->id,
            'name' => 'Emergency Fund',
            'target_amount' => 10000,
            'current_amount' => 0,
            'currency_code' => 'USD',
            'target_date' => now()->addYear(),
            'status' => 'active',
        ]);
    }

    public function test_cannot_delete_another_users_loan_repayment_through_own_loan(): void
    {
        $ownLoan = Loan::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'USD']);
        $victimLoan = Loan::factory()->create(['user_id' => $this->victim->id, 'currency_code' => 'USD']);
        $victimRepayment = LoanRepayment::create(['loan_id' => $victimLoan->id, 'amount' => 10, 'repaid_at' => '2026-08-10']);

        $this->actingAs($this->user)
            ->delete(route('dashboard.finance.loans.repayments.destroy', [$ownLoan, $victimRepayment]))
            ->assertNotFound();

        $this->assertNotNull(LoanRepayment::find($victimRepayment->id));
    }

    public function test_can_still_delete_own_loan_repayment(): void
    {
        $loan = Loan::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'USD']);
        $repayment = LoanRepayment::create(['loan_id' => $loan->id, 'amount' => 10, 'repaid_at' => '2026-08-10']);

        $this->actingAs($this->user)
            ->delete(route('dashboard.finance.loans.repayments.destroy', [$loan, $repayment]))
            ->assertRedirect();

        $this->assertNull(LoanRepayment::find($repayment->id));
    }

    public function test_cannot_delete_another_users_borrowing_repayment_through_own_borrowing(): void
    {
        $ownBorrowing = Borrowing::factory()->create(['user_id' => $this->user->id, 'currency_code' => 'USD']);
        $victimBorrowing = Borrowing::factory()->create(['user_id' => $this->victim->id, 'currency_code' => 'USD']);
        $victimRepayment = BorrowingRepayment::create(['borrowing_id' => $victimBorrowing->id, 'amount' => 10, 'repaid_at' => '2026-08-10']);

        $this->actingAs($this->user)
            ->delete(route('dashboard.finance.borrowings.repayments.destroy', [$ownBorrowing, $victimRepayment]))
            ->assertNotFound();

        $this->assertNotNull(BorrowingRepayment::find($victimRepayment->id));
    }

    public function test_cannot_unlink_another_users_contribution_through_own_goal(): void
    {
        $ownGoal = $this->createGoal($this->user);
        $victimGoal = $this->createGoal($this->victim);
        $victimContribution = SavingsContribution::create([
            'savings_goal_id' => $victimGoal->id,
            'amount' => 100,
            'currency_code' => 'USD',
            'contribution_date' => now(),
            'type' => 'manual',
        ]);

        $this->actingAs($this->user)
            ->delete(route('dashboard.finance.savings-goals.unlink-contribution', [$ownGoal, $victimContribution]))
            ->assertNotFound();

        $this->assertNotNull(SavingsContribution::find($victimContribution->id));
    }
}
