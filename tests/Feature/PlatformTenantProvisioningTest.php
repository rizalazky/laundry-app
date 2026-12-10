<?php

namespace Tests\Feature;

use App\Filament\Resources\Tenants\Pages\CreateTenant;
use App\Models\Branch;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\PlatformSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformTenantProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_provisions_tenant_owner_branch_and_selected_trial_plan_atomically(): void
    {
        $this->travelTo(now()->startOfSecond());

        $admin = User::factory()->superAdmin()->create();
        $plan = $this->createPlan('growth', 'Growth', 4);

        PlatformSetting::query()->updateOrCreate(
            ['key' => 'trial_enabled'],
            ['value' => true],
        );
        PlatformSetting::query()->updateOrCreate(
            ['key' => 'trial_days'],
            ['value' => 14],
        );

        Livewire::actingAs($admin)
            ->test(CreateTenant::class)
            ->fillForm([
                'name' => 'Growth Laundry',
                'slug' => 'growth-laundry',
                'owner_email' => 'growth@example.test',
                'phone' => '081234567890',
                'plan_id' => $plan->id,
                'is_active' => true,
                'owner_name' => 'Growth Owner',
                'owner_password' => 'StrongPassword123',
                'initial_branch_name' => 'Outlet Utama',
                'initial_branch_code' => 'MAIN',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $tenant = Tenant::query()->where('slug', 'growth-laundry')->firstOrFail();
        $owner = User::query()->where('email', 'growth@example.test')->firstOrFail();
        $branch = Branch::query()->where('tenant_id', $tenant->id)->sole();
        $subscription = Subscription::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('plan')
            ->sole();

        $this->assertSame($tenant->id, $owner->tenant_id);
        $this->assertSame('tenant_owner', $owner->role);
        $this->assertTrue(Hash::check('StrongPassword123', $owner->password));
        $this->assertTrue($owner->branches()->whereKey($branch->id)->exists());
        $this->assertSame('Outlet Utama', $branch->name);
        $this->assertSame('MAIN', $branch->code);

        $this->assertSame($plan->id, $subscription->plan_id);
        $this->assertSame('trialing', $subscription->status);
        $this->assertTrue($subscription->trial_starts_at->equalTo(now()));
        $this->assertTrue($subscription->trial_ends_at->equalTo(now()->addDays(14)));
        $this->assertTrue($tenant->fresh()->subscription_ends_at->equalTo(now()->addDays(14)));
        $this->assertSame(4, $tenant->max_branches);
    }

    public function test_tenant_creation_rejects_a_plan_that_is_deactivated_before_submission(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $plan = $this->createPlan('soon-inactive', 'Soon Inactive', 2);

        $component = Livewire::actingAs($admin)
            ->test(CreateTenant::class)
            ->fillForm([
                'name' => 'Rejected Laundry',
                'slug' => 'rejected-laundry',
                'owner_email' => 'rejected@example.test',
                'plan_id' => $plan->id,
                'is_active' => true,
                'owner_name' => 'Rejected Owner',
                'owner_password' => 'StrongPassword123',
                'initial_branch_name' => 'Outlet Utama',
                'initial_branch_code' => 'MAIN',
            ]);

        $plan->update(['is_active' => false]);

        $component
            ->call('create')
            ->assertHasFormErrors(['plan_id']);

        $this->assertDatabaseMissing('tenants', ['slug' => 'rejected-laundry']);
        $this->assertDatabaseMissing('users', ['email' => 'rejected@example.test']);
        $this->assertSame(0, Subscription::withoutGlobalScopes()->count());
    }

    private function createPlan(string $code, string $name, int $outletLimit): Plan
    {
        $plan = Plan::query()->create([
            'code' => $code,
            'name' => $name,
            'monthly_price' => 99000,
            'currency' => 'IDR',
            'is_active' => true,
        ]);

        PlanFeature::query()->create([
            'plan_id' => $plan->id,
            'feature_code' => 'max_outlets',
            'value' => $outletLimit,
        ]);

        return $plan;
    }
}
