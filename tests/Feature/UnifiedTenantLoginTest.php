<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnifiedTenantLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_is_available_at_the_shared_url(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Masuk ke portal perusahaan dan operasional');
    }

    public function test_tenant_owner_is_redirected_to_the_owner_panel_after_login(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'password' => 'password',
        ]);

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(url('/owner/'.$tenant->slug));

        $this->assertAuthenticatedAs($owner);
    }

    public function test_staff_is_redirected_to_an_assigned_active_branch_after_login(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'STAFF']);
        $staff = User::factory()->for($tenant)->withRole('cashier')->create([
            'password' => 'password',
        ]);
        $staff->branches()->attach($branch, ['tenant_id' => $tenant->id]);

        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'password',
        ])->assertRedirect(url('/app/STAFF'));

        $this->assertAuthenticatedAs($staff);
    }

    public function test_staff_cannot_sign_in_when_tenant_subscription_is_read_only(): void
    {
        $tenant = Tenant::factory()->create([
            'subscription_ends_at' => now()->subDay(),
        ]);
        $branch = Branch::factory()->for($tenant)->create(['code' => 'EXPIRED']);
        $staff = User::factory()->for($tenant)->withRole('cashier')->create([
            'password' => 'password',
        ]);
        $staff->branches()->attach($branch, ['tenant_id' => $tenant->id]);

        $this->post('/login', [
            'email' => $staff->email,
            'password' => 'password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_super_admin_cannot_use_the_tenant_login_but_keeps_its_own_login_route(): void
    {
        $admin = User::factory()->superAdmin()->create([
            'password' => 'password',
        ]);

        $this->post('/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->get('/admin/login')->assertOk();
    }

    public function test_panel_specific_tenant_login_pages_redirect_to_the_shared_login(): void
    {
        $this->get('/owner/login')->assertRedirect(route('login'));
        $this->get('/app/login')->assertRedirect(route('login'));
    }

    public function test_inactive_users_cannot_sign_in(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'password' => 'password',
            'is_active' => false,
        ]);

        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }
}
