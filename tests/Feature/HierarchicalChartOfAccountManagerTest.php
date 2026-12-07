<?php

namespace Tests\\Feature;

use App\\Filament\\Owner\\Resources\\ChartOfAccounts\\ChartOfAccountResource;
use App\\Filament\\Owner\\Resources\\ChartOfAccounts\\Pages\\CreateChartOfAccount;
use App\\Models\\ChartOfAccount;
use App\\Models\\Tenant;
use App\\Models\\User;
use Filament\\Facades\\Filament;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Livewire\\Livewire;
use Tests\\TestCase;

class HierarchicalChartOfAccountManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_a_group_and_a_detail_account_under_that_group(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        Livewire::test(CreateChartOfAccount::class)
            ->fillForm([
                'is_group' => true,
                'parent_id' => null,
                'code' => 'G900',
                'name' => 'Aset Lancar Lainnya',
                'account_type' => 'asset',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $group = ChartOfAccount::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', 'G900')
            ->sole();

        $this->assertTrue($group->is_group);
        $this->assertNull($group->parent_id);

        Livewire::test(CreateChartOfAccount::class)
            ->fillForm([
                'is_group' => false,
                'parent_id' => $group->id,
                'code' => '9001',
                'name' => 'Kas Kecil Tambahan',
                'account_type' => 'asset',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $detail = ChartOfAccount::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', '9001')
            ->sole();

        $this->assertFalse($detail->is_group);
        $this->assertSame($group->id, $detail->parent_id);
        $this->assertTrue($detail->canReceiveJournalEntries());
    }

    public function test_owner_chart_of_accounts_page_displays_hierarchy_without_foreign_tenant_accounts(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $group = $this->createAccount($tenant, 'G901', 'Kategori Lokal', 'asset', true);
        $this->createAccount($tenant, '9011', 'Kas Kecil Lokal', 'asset', false, $group);
        $this->createAccount($foreignTenant, 'G901', 'Kategori Tenant Lain', 'asset', true);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/chart-of-accounts')
            ->assertOk()
            ->assertSee('Kategori Lokal')
            ->assertSee('Kas Kecil Lokal')
            ->assertDontSee('Kategori Tenant Lain');
    }

    public function test_owner_resource_protects_system_accounts_and_foreign_tenant_records(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $systemAccount = ChartOfAccount::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', '1000')
            ->sole();

        $customAccount = $this->createAccount($tenant, '9020', 'Kas Kustom', 'asset', false);
        $foreignAccount = $this->createAccount($foreignTenant, '9020', 'Kas Tenant Lain', 'asset', false);

        $this->actingAs($owner);

        $this->assertTrue(ChartOfAccountResource::canAccess());
        $this->assertTrue(ChartOfAccountResource::canCreate());
        $this->assertFalse(ChartOfAccountResource::canEdit($systemAccount));
        $this->assertTrue(ChartOfAccountResource::canEdit($customAccount));
        $this->assertFalse(ChartOfAccountResource::canEdit($foreignAccount));

        Filament::setCurrentPanel('owner');

        $this->assertContains(
            $customAccount->id,
            ChartOfAccountResource::getEloquentQuery()->pluck('id')->all(),
        );
        $this->assertNotContains(
            $foreignAccount->id,
            ChartOfAccountResource::getEloquentQuery()->pluck('id')->all(),
        );
    }

    public function test_group_accounts_cannot_receive_journal_entries(): void
    {
        $tenant = Tenant::factory()->create();
        $group = $this->createAccount($tenant, 'G902', 'Kategori Beban Kustom', 'expense', true);
        $detail = $this->createAccount($tenant, '9021', 'Beban Laundry Kustom', 'expense', false, $group);

        $this->assertFalse($group->canReceiveJournalEntries());
        $this->assertTrue($detail->canReceiveJournalEntries());
    }

    private function createAccount(
        Tenant $tenant,
        string $code,
        string $name,
        string $type,
        bool $isGroup,
        ?ChartOfAccount $parent = null,
    ): ChartOfAccount {
        return ChartOfAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'parent_id' => $parent?->id,
            'code' => $code,
            'name' => $name,
            'account_type' => $type,
            'is_group' => $isGroup,
            'is_system' => false,
            'is_active' => true,
        ]);
    }
}
