<?php

namespace Tests\\Feature;

use App\\Filament\\Owner\\Pages\\ManualJournal;
use App\\Models\\Tenant;
use App\\Models\\User;
use Filament\\Facades\\Filament;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Livewire\\Livewire;
use Tests\\TestCase;

class OwnerManualJournalPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_manual_journal_defaults_to_company_level_instead_of_tenant_id_as_branch_id(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(ManualJournal::class)
            ->assertSet('data.branchId', '');
    }
}
