<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Billing;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class YearlySavingsBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_landing_hides_yearly_savings_badge_when_yearly_price_equals_twelve_monthly_payments(): void
    {
        // UAT-034 / SC-002: yearly == 12x monthly is not a saving, so the
        // "Lebih hemat" badge must not be shown on the landing page.
        $this->createPlan(monthlyPrice: '100000.00', yearlyPrice: '1200000.00');

        $this->withoutVite();

        $this->get('/')
            ->assertOk()
            ->assertSee('Tahunan')
            ->assertDontSee('Lebih hemat');
    }

    public function test_landing_shows_yearly_savings_badge_with_correct_percentage_when_yearly_is_cheaper(): void
    {
        // 1,000,000 vs 12 x 100,000 = 1,200,000 saves 16.67%, shown as 17%.
        $this->createPlan(monthlyPrice: '100000.00', yearlyPrice: '1000000.00');

        $this->withoutVite();

        $this->get('/')
            ->assertOk()
            ->assertSee('Lebih hemat 17%');
    }

    public function test_billing_hides_yearly_savings_badge_when_yearly_price_equals_twelve_monthly_payments(): void
    {
        $owner = $this->createOwnerWithPlan(monthlyPrice: '100000.00', yearlyPrice: '1200000.00');

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->assertSee('Tahunan')
            ->assertDontSee('Lebih hemat');
    }

    public function test_billing_shows_yearly_savings_badge_with_correct_percentage_when_yearly_is_cheaper(): void
    {
        $owner = $this->createOwnerWithPlan(monthlyPrice: '100000.00', yearlyPrice: '1000000.00');

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->assertSee('Lebih hemat 17%');
    }

    public function test_yearly_savings_percentage_is_null_without_a_real_saving(): void
    {
        $this->assertNull((new Plan([
            'monthly_price' => '100000.00',
            'yearly_price' => '1200000.00',
        ]))->yearlySavingsPercentage());

        $this->assertNull((new Plan([
            'monthly_price' => '100000.00',
            'yearly_price' => '1300000.00',
        ]))->yearlySavingsPercentage());

        $this->assertNull((new Plan([
            'monthly_price' => '0.00',
            'yearly_price' => '0.00',
        ]))->yearlySavingsPercentage());

        $this->assertNull((new Plan([
            'monthly_price' => '100000.00',
            'yearly_price' => null,
        ]))->yearlySavingsPercentage());

        $this->assertNull((new Plan([
            'monthly_price' => '100000.00',
            'yearly_price' => '-1000.00',
        ]))->yearlySavingsPercentage());
    }

    public function test_yearly_savings_percentage_matches_the_price_difference(): void
    {
        $percentage = (new Plan([
            'monthly_price' => '250000.50',
            'yearly_price' => '2700005.40',
        ]))->yearlySavingsPercentage();

        // 12 x 250,000.50 = 3,000,006.00; saving 300,000.60 is exactly 10%.
        $this->assertEqualsWithDelta(10.0, $percentage, 0.0001);
    }

    private function createPlan(string $monthlyPrice, ?string $yearlyPrice): Plan
    {
        return Plan::query()->create([
            'code' => 'plan-'.Str::lower(Str::random(8)),
            'name' => 'Professional',
            'monthly_price' => $monthlyPrice,
            'yearly_price' => $yearlyPrice,
            'currency' => 'IDR',
            'is_active' => true,
        ]);
    }

    private function createOwnerWithPlan(string $monthlyPrice, ?string $yearlyPrice): User
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $plan = $this->createPlan($monthlyPrice, $yearlyPrice);

        Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(30),
        ]);

        return $owner;
    }
}
