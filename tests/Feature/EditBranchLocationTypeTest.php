<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\Branches\Pages\EditBranch;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EditBranchLocationTypeTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_edit_outlet_without_reselecting_its_location_type(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $outlet = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Lama',
            'is_workshop' => false,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant, $owner);

        Livewire::test(EditBranch::class, ['record' => $outlet->getKey()])
            ->assertOk()
            ->assertFormFieldExists('location_type_display')
            ->assertSchemaStateSet(['location_type_display' => 'Outlet'])
            ->fillForm(['name' => 'Outlet Baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('branches', [
            'id' => $outlet->id,
            'name' => 'Outlet Baru',
            'is_workshop' => false,
        ]);
    }

    public function test_owner_can_edit_workshop_without_reselecting_its_location_type(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $workshop = Branch::factory()->for($tenant)->create([
            'name' => 'Workshop Lama',
            'is_workshop' => true,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant, $owner);

        Livewire::test(EditBranch::class, ['record' => $workshop->getKey()])
            ->assertOk()
            ->assertFormFieldExists('location_type_display')
            ->assertSchemaStateSet(['location_type_display' => 'Workshop'])
            ->fillForm(['name' => 'Workshop Baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('branches', [
            'id' => $workshop->id,
            'name' => 'Workshop Baru',
            'is_workshop' => true,
        ]);
    }
}
