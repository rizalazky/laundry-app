<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CoreMasterResourceForeignIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_tenant_master_records_cannot_be_opened_through_filament_edit_routes(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'LOCAL']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $foreignUnit = InventoryUnit::query()->create([
            'tenant_id' => $foreignTenant->id,
            'code' => 'foreign-kg',
            'name' => 'Foreign Kilogram',
            'decimal_places' => 3,
            'is_active' => true,
        ]);

        $foreignItem = InventoryItem::query()->create([
            'tenant_id' => $foreignTenant->id,
            'sku' => 'FOREIGN-ITEM-001',
            'name' => 'Foreign Inventory Item',
            'unit' => 'kg',
            'base_unit_id' => $foreignUnit->id,
            'purchase_unit_id' => $foreignUnit->id,
            'purchase_unit_conversion_factor' => 1,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);

        $foreignService = Service::factory()->for($foreignTenant)->create([
            'name' => 'Foreign Laundry Service',
        ]);

        $foreignSupplier = Supplier::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign Supplier',
        ]);

        $foreignCustomer = Customer::factory()->for($foreignTenant)->create([
            'name' => 'Foreign Customer',
        ]);

        $this->actingAs($owner);

        $this->get('/owner/'.$tenant->slug.'/inventory-items')
            ->assertOk()
            ->assertDontSee('Foreign Inventory Item');

        $this->get('/owner/'.$tenant->slug.'/inventory-units')
            ->assertOk()
            ->assertDontSee('Foreign Kilogram');

        $this->get('/owner/'.$tenant->slug.'/services')
            ->assertOk()
            ->assertDontSee('Foreign Laundry Service');

        $this->get('/owner/'.$tenant->slug.'/suppliers')
            ->assertOk()
            ->assertDontSee('Foreign Supplier');

        $this->get('/owner/'.$tenant->slug.'/customers')
            ->assertOk()
            ->assertDontSee('Foreign Customer');

        $this->get('/owner/'.$tenant->slug.'/inventory-items/'.$foreignItem->getKey().'/edit')
            ->assertNotFound();

        $this->get('/owner/'.$tenant->slug.'/inventory-units/'.$foreignUnit->getKey().'/edit')
            ->assertNotFound();

        $this->get('/owner/'.$tenant->slug.'/services/'.$foreignService->getKey().'/edit')
            ->assertNotFound();

        $this->get('/owner/'.$tenant->slug.'/suppliers/'.$foreignSupplier->getKey().'/edit')
            ->assertNotFound();

        $this->get('/owner/'.$tenant->slug.'/customers/'.$foreignCustomer->getKey().'/edit')
            ->assertNotFound();
    }
}
