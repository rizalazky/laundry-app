<?php

namespace Tests\Feature;

use App\Filament\App\Resources\Vouchers\Pages\CreateVoucher;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReferralVoucherFormDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_referral_voucher_cannot_be_selected_or_created_from_the_tenant_form(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'PUSAT']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(CreateVoucher::class)
            ->fillForm([
                'code' => 'REFERRALTEST',
                'voucher_type' => Voucher::TYPE_REFERRAL,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['voucher_type']);

        $this->assertDatabaseMissing('vouchers', [
            'tenant_id' => $tenant->id,
            'code' => 'REFERRALTEST',
        ]);
    }

    public function test_general_voucher_remains_the_default_type(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'PUSAT']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(CreateVoucher::class)
            ->fillForm([
                'code' => 'GENERALTEST',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('vouchers', [
            'tenant_id' => $tenant->id,
            'code' => 'GENERALTEST',
            'voucher_type' => Voucher::TYPE_GENERAL,
        ]);
    }
}
