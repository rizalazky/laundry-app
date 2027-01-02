<?php

namespace Tests\Feature;

use App\Filament\App\Resources\Promos\Pages\CreatePromo;
use App\Filament\App\Resources\Vouchers\Pages\CreateVoucher;
use App\Models\Permission;
use App\Models\Promo;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PromoVoucherTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_promo_and_voucher_from_filament_forms(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo Laundry Hemat',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_PERCENT,
                'reward_value' => 15,
                'is_active' => true,
                'minimum_order_amount' => 50000,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $promo = Promo::query()->where('name', 'Promo Laundry Hemat')->firstOrFail();

        Livewire::test(CreateVoucher::class)
            ->fillForm([
                'code' => 'HEMAT15',
                'voucher_type' => Voucher::TYPE_GENERAL,
                'promo_id' => $promo->id,
                'quota' => 100,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('promos', [
            'tenant_id' => $tenant->id,
            'name' => 'Promo Laundry Hemat',
            'reward_value' => 15,
            'minimum_order_amount' => 50000,
        ]);
        // Empty minimum means no minimum (UAT-077).
        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo Tanpa Minimum',
                'category' => Promo::CATEGORY_GENERAL,
                'reward_type' => Promo::REWARD_FIXED,
                'reward_value' => 5000,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(Promo::query()->where('name', 'Promo Tanpa Minimum')->firstOrFail()->minimum_order_amount);

        $this->assertDatabaseHas('vouchers', [
            'tenant_id' => $tenant->id,
            'promo_id' => $promo->id,
            'code' => 'HEMAT15',
            'used_count' => 0,
        ]);
    }

    public function test_promo_and_voucher_lists_are_isolated_by_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $branch = $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Promo::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Promo Lokal',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 10000,
        ]);
        Promo::query()->create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Promo Tenant Lain',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 10000,
        ]);

        Voucher::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'LOKAL10',
            'voucher_type' => Voucher::TYPE_GENERAL,
        ]);
        Voucher::query()->create([
            'tenant_id' => $otherTenant->id,
            'code' => 'RAHASIA10',
            'voucher_type' => Voucher::TYPE_GENERAL,
        ]);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/promos')
            ->assertOk()
            ->assertSee('Promo Lokal')
            ->assertDontSee('Promo Tenant Lain');

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/vouchers')
            ->assertOk()
            ->assertSee('LOKAL10')
            ->assertDontSee('RAHASIA10');
    }

    public function test_branch_manager_needs_promotion_permissions_to_access_promotion_resources(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        $this->actingAs($manager)
            ->get('/app/'.$branch->code.'/promos')
            ->assertForbidden();

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'promotions.view'],
            ['name' => 'Lihat Promo dan Voucher', 'group' => 'Promosi'],
        );
        RolePermission::query()->create([
            'tenant_id' => $tenant->id,
            'role' => 'branch_manager',
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($manager)
            ->get('/app/'.$branch->code.'/promos')
            ->assertOk();
    }

    public function test_voucher_remaining_quota_is_never_negative_and_unlimited_quota_is_null(): void
    {
        $tenant = Tenant::factory()->create();
        $limited = Voucher::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'LIMITED',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 7,
        ]);
        $unlimited = Voucher::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'UNLIMITED',
            'voucher_type' => Voucher::TYPE_REFERRAL,
        ]);

        $this->assertSame(0, $limited->remainingQuota());
        $this->assertNull($unlimited->remainingQuota());
    }

    public function test_voucher_form_rejects_a_promo_from_another_tenant_even_when_state_is_tampered(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $foreignPromo = Promo::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Promo Tenant Asing',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 10000,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateVoucher::class)
            ->fillForm([
                'code' => 'FOREIGNPROMO',
                'voucher_type' => Voucher::TYPE_GENERAL,
                'promo_id' => $foreignPromo->id,
                'quota' => 10,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['promo_id']);

        $this->assertDatabaseMissing('vouchers', [
            'tenant_id' => $tenant->id,
            'code' => 'FOREIGNPROMO',
        ]);
    }

    public function test_owner_can_create_fixed_promo_with_localized_rupiah_value(): void
    {
        $tenant = Tenant::factory()->create();
        $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Potongan Nominal Lokal',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_FIXED,
                'reward_value' => '15.000,50',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('promos', [
            'tenant_id' => $tenant->id,
            'name' => 'Potongan Nominal Lokal',
            'reward_value' => '15000.50',
        ]);
    }

    public function test_promo_form_rejects_percentage_above_100_and_zero_benefit(): void
    {
        $tenant = Tenant::factory()->create();
        $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo 150 Persen',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_PERCENT,
                'reward_value' => 150,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['reward_value'])
            ->assertSee('Persentase promo harus lebih dari 0 dan maksimal 100%.');

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo Nol Persen',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_PERCENT,
                'reward_value' => 0,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['reward_value']);

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo Nominal Nol',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_FIXED,
                'reward_value' => 0,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['reward_value'])
            ->assertSee('Nominal promo harus lebih dari 0.');

        $this->assertDatabaseCount('promos', 0);
    }

    public function test_promo_and_voucher_forms_reject_reversed_dates_with_indonesian_message(): void
    {
        $tenant = Tenant::factory()->create();
        $tenant->branches()->create(['code' => 'PUSAT', 'name' => 'Pusat', 'is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreatePromo::class)
            ->fillForm([
                'name' => 'Promo Tanggal Terbalik',
                'category' => Promo::CATEGORY_BASIC,
                'reward_type' => Promo::REWARD_PERCENT,
                'reward_value' => 10,
                'start_at' => now()->addDay()->format('Y-m-d H:i:s'),
                'end_at' => now()->subDay()->format('Y-m-d H:i:s'),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['end_at'])
            ->assertSee('Akhir Promo tidak boleh sebelum Mulai Promo.');

        Livewire::test(CreateVoucher::class)
            ->fillForm([
                'code' => 'TANGGALTERBALIK',
                'voucher_type' => Voucher::TYPE_GENERAL,
                'starts_at' => now()->addDay()->format('Y-m-d H:i:s'),
                'expires_at' => now()->subDay()->format('Y-m-d H:i:s'),
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['expires_at'])
            ->assertSee('Akhir Berlaku tidak boleh sebelum Mulai Berlaku.');

        $this->assertDatabaseCount('promos', 0);
        $this->assertDatabaseCount('vouchers', 0);
    }
}
