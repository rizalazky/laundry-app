<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\StockMovements\Pages\CreateStockPurchase;
use App\Filament\Owner\Resources\StockMovements\StockMovementResource;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerStockPurchaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_record_a_supplier_purchase_for_a_selected_branch_with_unit_conversion(): void
    {
        [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit] = $this->context();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $this->assertTrue(StockMovementResource::canCreate());

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '2',
                'unit_cost' => '100000',
                'notes' => 'Pembelian stok awal',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertDatabaseHas('stock_movements', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'supplier_id' => $supplier->id,
            'supplier_name_snapshot' => $supplier->name,
            'movement_type' => 'purchase',
            'purchase_quantity' => '2.0000',
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit_name_snapshot' => 'Dus',
            'purchase_conversion_factor' => '5.000000',
            'quantity' => '10.0000',
            'unit_cost' => '20000.00',
            'notes' => 'Pembelian stok awal',
        ]);

        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);
    }

    public function test_purchase_quantity_precision_errors_are_attached_to_the_quantity_field(): void
    {
        [$tenant, $branch, $owner, $item, $supplier] = $this->context();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1.5',
                'unit_cost' => '1000',
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_purchase_quantity_precision_is_capped_at_four_decimal_places(): void
    {
        [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit] = $this->context();
        $purchaseUnit->update(['decimal_places' => 6]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1.23456',
                'unit_cost' => '1000',
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_owner_purchase_form_rejects_a_branch_from_another_tenant(): void
    {
        [$tenant, , $owner, $item, $supplier] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($otherTenant)->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $foreignBranch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $supplier->id,
                'quantity' => '1',
                'unit_cost' => '1000',
            ])
            ->call('create')
            ->assertHasFormErrors(['branch_id'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_owner_purchase_form_rejects_a_foreign_tenant_supplier(): void
    {
        [$tenant, $branch, $owner, $item] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $foreignSupplier = Supplier::query()->create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Supplier Tenant Lain',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateStockPurchase::class)
            ->fillForm([
                'branch_id' => $branch->id,
                'inventory_item_id' => $item->id,
                'supplier_id' => $foreignSupplier->id,
                'quantity' => '1',
                'unit_cost' => '1000',
            ])
            ->call('create')
            ->assertHasFormErrors(['supplier_id'])
            ->assertNotNotified()
            ->assertNoRedirect();

        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_inactive_owner_cannot_access_the_stock_purchase_page(): void
    {
        [$tenant, , $owner] = $this->context();
        $owner->update(['is_active' => false]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $this->assertFalse(StockMovementResource::canAccess());
        $this->assertFalse(StockMovementResource::canCreate());

        $this->get('/owner/'.$tenant->slug.'/stock-movements/create')
            ->assertForbidden();
    }

    private function context(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $baseUnit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'kg',
            'name' => 'Kilogram',
            'decimal_places' => 2,
            'is_active' => true,
        ]);
        $purchaseUnit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'box',
            'name' => 'Dus',
            'decimal_places' => 0,
            'is_active' => true,
        ]);
        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'DET-001',
            'name' => 'Detergen',
            'unit' => 'Kilogram',
            'base_unit_id' => $baseUnit->id,
            'purchase_unit_id' => $purchaseUnit->id,
            'purchase_unit_conversion_factor' => 5,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);
        $supplier = Supplier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Supplier Lokal',
        ]);

        return [$tenant, $branch, $owner, $item, $supplier, $purchaseUnit];
    }
}
