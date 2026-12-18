<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Finance\Models\{Currency, ExchangeRate};
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Exchange rates are global (no user_id): every user's conversions, transfers and
 * reports read them. Only users with "exchange-rates.manage" may change them.
 */
class ExchangeRateAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected User $admin;

    protected ExchangeRate $rate;

    protected function setUp(): void
    {
        parent::setUp();

        Currency::insert([
            ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_default' => true],
            ['code' => 'VND', 'name' => 'Vietnamese Dong', 'symbol' => '₫', 'decimal_places' => 0, 'is_default' => false],
        ]);

        Permission::findOrCreate('exchange-rates.manage', 'web');

        $this->user = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->givePermissionTo('exchange-rates.manage');

        $this->rate = ExchangeRate::create([
            'base_currency' => 'USD',
            'target_currency' => 'VND',
            'rate' => 24500,
            'source' => 'manual',
            'rate_date' => now(),
        ]);
    }

    public function test_regular_user_cannot_change_rates_on_the_web(): void
    {
        $this->actingAs($this->user);

        $this->get(route('dashboard.finance.exchange-rates.create'))->assertForbidden();
        $this->post(route('dashboard.finance.exchange-rates.store'), [
            'base_currency' => 'USD',
            'target_currency' => 'VND',
            'rate' => 1,
            'rate_date' => now()->toDateString(),
        ])->assertForbidden();
        $this->get(route('dashboard.finance.exchange-rates.edit', $this->rate))->assertForbidden();
        $this->put(route('dashboard.finance.exchange-rates.update', $this->rate), ['rate' => 1])->assertForbidden();
        $this->delete(route('dashboard.finance.exchange-rates.destroy', $this->rate))->assertForbidden();
        $this->post(route('dashboard.finance.exchange-rates.fetch'), ['provider' => 'all'])->assertForbidden();

        $this->assertEquals(24500, (float) $this->rate->fresh()->rate);
        $this->assertSame(1, ExchangeRate::count());
    }

    public function test_regular_user_cannot_change_rates_through_the_api(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/v1/finance/exchange-rates', [
            'base_currency' => 'USD',
            'target_currency' => 'VND',
            'rate' => 1,
        ])->assertForbidden();
        $this->patchJson("/api/v1/finance/exchange-rates/{$this->rate->id}", ['rate' => 1])->assertForbidden();
        $this->deleteJson("/api/v1/finance/exchange-rates/{$this->rate->id}")->assertForbidden();
        $this->postJson('/api/v1/finance/exchange-rates/fetch', ['provider' => 'all'])->assertForbidden();

        $this->assertEquals(24500, (float) $this->rate->fresh()->rate);
        $this->assertSame(1, ExchangeRate::count());
    }

    public function test_regular_user_can_still_read_and_convert(): void
    {
        $this->actingAs($this->user)
            ->get(route('dashboard.finance.exchange-rates.index'))
            ->assertOk();

        Sanctum::actingAs($this->user);

        $this->getJson('/api/v1/finance/exchange-rates')->assertOk();
        $this->postJson('/api/v1/finance/exchange-rates/convert', [
            'amount' => 10,
            'from' => 'USD',
            'to' => 'VND',
        ])->assertOk();
    }

    public function test_user_with_permission_can_manage_rates(): void
    {
        $this->actingAs($this->admin)
            ->put(route('dashboard.finance.exchange-rates.update', $this->rate), ['rate' => 25000])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertEquals(25000, (float) $this->rate->fresh()->rate);

        $this->actingAs($this->admin)
            ->delete(route('dashboard.finance.exchange-rates.destroy', $this->rate))
            ->assertRedirect();

        $this->assertSame(0, ExchangeRate::count());
    }
}
