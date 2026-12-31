<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\BankTransfers\BankTransferResource;
use App\Filament\Owner\Resources\BankTransfers\Pages\CreateBankTransfer;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerBankTransferManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_bank_transfer_resource_is_restricted_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create(['is_active' => false]);

        $this->actingAs($owner);
        $this->assertTrue(BankTransferResource::canAccess());
        $this->assertTrue(BankTransferResource::canCreate());

        $this->actingAs($staff);
        $this->assertFalse(BankTransferResource::canAccess());
        $this->assertFalse(BankTransferResource::canCreate());

        $this->actingAs($inactiveOwner);
        $this->assertFalse(BankTransferResource::canAccess());
        $this->assertFalse(BankTransferResource::canCreate());
    }

    public function test_owner_bank_transfer_query_is_isolated_by_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $localSource = $this->bankAccount($tenant, '9201', 'Bank Lokal Sumber', 'LOCAL-SRC');
        $localDestination = $this->bankAccount($tenant, '9202', 'Bank Lokal Tujuan', 'LOCAL-DST');
        $foreignSource = $this->bankAccount($foreignTenant, '9201', 'Bank Asing Sumber', 'FOREIGN-SRC');
        $foreignDestination = $this->bankAccount($foreignTenant, '9202', 'Bank Asing Tujuan', 'FOREIGN-DST');

        $local = $this->transfer($tenant, $localSource, $localDestination, 'LOCAL-TRANSFER-001');
        $foreign = $this->transfer($foreignTenant, $foreignSource, $foreignDestination, 'FOREIGN-TRANSFER-001');

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $ids = BankTransferResource::getEloquentQuery()->pluck('id')->all();

        $this->assertSame([$local->id], $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_owner_panel_discovers_bank_transfer_resource(): void
    {
        $panel = Filament::getPanel('owner');

        $this->assertContains(BankTransferResource::class, $panel->getResources());
    }

    public function test_transfer_above_recorded_balance_warns_but_still_saves_with_explicit_negative_balance(): void
    {
        // UAT-065 + Serasi decision 2026-12-31: warn, do not hard-reject.
        // Bookkeeping may lag the real bank transfer, so the owner may proceed
        // while the negative recorded balance stays clearly visible.
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        foreach (['finance.view', 'finance.manage'] as $slug) {
            $permission = Permission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Keuangan']);
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_owner',
                'permission_id' => $permission->id,
            ]);
        }
        $source = $this->bankAccount($tenant, '9301', 'Bank Sumber UAT', 'SRC-065');
        $destination = $this->bankAccount($tenant, '9302', 'Bank Tujuan UAT', 'DST-065');

        $this->assertSame('0.00', $source->ledgerBalance());

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant);

        Livewire::test(CreateBankTransfer::class)
            ->fillForm([
                'source_bank_id' => $source->id,
                'destination_bank_id' => $destination->id,
                'amount' => '1000',
                'reference_number' => 'UAT-065-TRANSFER',
                'transferred_at' => now()->format('Y-m-d H:i:s'),
            ])
            ->assertSee('saldo tercatat akan menjadi negatif')
            ->assertSee('-Rp 1.000')
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Transfer dicatat, saldo sumber negatif');

        $this->assertDatabaseHas('bank_transfers', [
            'tenant_id' => $tenant->id,
            'source_bank_id' => $source->id,
            'amount' => '1000.00',
        ]);
        $this->assertSame('-1000.00', $source->fresh()->ledgerBalance());
        $this->assertSame('1000.00', $destination->fresh()->ledgerBalance());
    }

    public function test_negative_balance_warning_parses_thousand_separated_amount(): void
    {
        // UAT-065 staging retest 2026-12-31: the masked IdrInput state
        // "2.000" was previewed as 2, so a Rp1.000 balance showed
        // "Setelah transfer: Rp 998" instead of the negative warning.
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        foreach (['finance.view', 'finance.manage'] as $slug) {
            $permission = Permission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Keuangan']);
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_owner',
                'permission_id' => $permission->id,
            ]);
        }
        $source = $this->bankAccount($tenant, '9303', 'Bank Sumber Format', 'SRC-065-FMT');
        $destination = $this->bankAccount($tenant, '9304', 'Bank Tujuan Format', 'DST-065-FMT');

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant);

        Livewire::test(CreateBankTransfer::class)
            ->fillForm([
                'source_bank_id' => $source->id,
                'destination_bank_id' => $destination->id,
                'amount' => '2.000',
                'reference_number' => 'UAT-065-FORMATTED',
                'transferred_at' => now()->format('Y-m-d H:i:s'),
            ])
            ->assertSee('saldo tercatat akan menjadi negatif')
            ->assertSee('-Rp 2.000')
            ->assertDontSee('Setelah transfer: Rp 998');
    }

    private function bankAccount(Tenant $tenant, string $code, string $name, string $number): BankAccount
    {
        $account = ChartOfAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'code' => $code,
            'name' => $name,
            'account_type' => 'asset',
            'is_system' => false,
            'is_active' => true,
        ]);

        return BankAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $account->id,
            'bank_name' => $name,
            'account_number' => $number,
            'holder_name' => 'Owner',
            'is_active' => true,
        ]);
    }

    private function transfer(Tenant $tenant, BankAccount $source, BankAccount $destination, string $reference): BankTransfer
    {
        return BankTransfer::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'source_bank_id' => $source->id,
            'destination_bank_id' => $destination->id,
            'amount' => '250000.00',
            'reference_number' => $reference,
            'idempotency_key' => null,
            'payload_hash' => str_repeat('a', 64),
            'transferred_at' => now(),
        ]);
    }
}
