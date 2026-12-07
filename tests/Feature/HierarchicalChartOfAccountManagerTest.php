<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\ChartOfAccounts\ChartOfAccountResource;
use App\Filament\Owner\Resources\ChartOfAccounts\Pages\CreateChartOfAccount;
use App\Filament\Owner\Resources\ChartOfAccounts\Pages\ListChartOfAccounts;
use App\Filament\Owner\Pages\ManualJournal;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HierarchicalChartOfAccountManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_a_group_and_a_detail_account_under_that_group(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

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

    public function test_owner_chart_of_accounts_page_renders_a_tenant_scoped_expandable_tree(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $root = $this->createAccount($tenant, 'G901', 'Kategori Lokal', 'asset', true);
        $childGroup = $this->createAccount($tenant, 'G901-1', 'Subkategori Lokal', 'asset', true, $root);
        $detail = $this->createAccount($tenant, '9011', 'Kas Kecil Lokal', 'asset', false, $childGroup);
        $this->createAccount($foreignTenant, 'G901', 'Kategori Tenant Lain', 'asset', true);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $component = Livewire::test(ListChartOfAccounts::class)
            ->set('tableRecordsPerPage', '100')
            ->assertSuccessful()
            ->assertSee('Kategori Lokal')
            ->assertDontSee('Subkategori Lokal')
            ->assertDontSee('Kas Kecil Lokal');

        $this->assertInstanceOf(
            \Kisame76\FilamentTreeTable\Contracts\HasExpandableRows::class,
            $component->instance(),
        );

        $component
            ->call('toggleRowExpansion', $root->id)
            ->assertSee('Subkategori Lokal')
            ->assertDontSee('Kas Kecil Lokal')
            ->call('toggleRowExpansion', $childGroup->id)
            ->assertSee('Kas Kecil Lokal');

        $component
            ->searchTable('Kas Kecil Lokal')
            ->assertSee('Kategori Lokal')
            ->assertSee('Subkategori Lokal')
            ->assertSee('Kas Kecil Lokal')
            ->assertDontSee('Kategori Tenant Lain');

        $visibleAccountIds = ChartOfAccountResource::getEloquentQuery()
            ->pluck('id')
            ->all();

        $this->assertContains($root->id, $visibleAccountIds);
        $this->assertContains($childGroup->id, $visibleAccountIds);
        $this->assertContains($detail->id, $visibleAccountIds);

        $foreignGroup = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $foreignTenant->id)
            ->where('code', 'G901')
            ->sole();

        $this->assertNotContains($foreignGroup->id, $visibleAccountIds);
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

    public function test_detail_account_parent_must_be_a_group_in_the_same_tenant_and_account_type(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $localAssetGroup = $this->createAccount($tenant, 'G903', 'Kategori Aset', 'asset', true);
        $localExpenseGroup = $this->createAccount($tenant, 'G904', 'Kategori Beban', 'expense', true);
        $foreignAssetGroup = $this->createAccount($foreignTenant, 'G903', 'Kategori Aset Asing', 'asset', true);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateChartOfAccount::class)
            ->fillForm([
                'is_group' => false,
                'parent_id' => $localExpenseGroup->id,
                'code' => '9031',
                'name' => 'Akun dengan parent salah tipe',
                'account_type' => 'asset',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['parent_id']);

        Livewire::test(CreateChartOfAccount::class)
            ->fillForm([
                'is_group' => false,
                'parent_id' => $foreignAssetGroup->id,
                'code' => '9032',
                'name' => 'Akun dengan parent tenant lain',
                'account_type' => 'asset',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['parent_id']);

        $this->assertDatabaseMissing('chart_of_accounts', [
            'tenant_id' => $tenant->id,
            'code' => '9031',
        ]);
        $this->assertDatabaseMissing('chart_of_accounts', [
            'tenant_id' => $tenant->id,
            'code' => '9032',
        ]);
        $this->assertSame('asset', $localAssetGroup->account_type);
    }

    public function test_group_accounts_are_not_offered_for_manual_journal_posting(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $group = $this->createAccount($tenant, 'G905', 'Kategori Manual', 'asset', true);
        $detail = $this->createAccount($tenant, '9051', 'Kas Manual', 'asset', false, $group);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $component = Livewire::test(ManualJournal::class);
        $options = $component->instance()->getAccountOptions();

        $this->assertArrayNotHasKey($group->code, $options);
        $this->assertArrayHasKey($detail->code, $options);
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
