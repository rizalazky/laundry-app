<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Owner\Resources\InventoryUnits\InventoryUnitResource;
use App\Filament\Owner\Resources\StockMovements\StockMovementResource;
use App\Filament\Owner\Resources\StockOpnames\StockOpnameResource;
use App\Filament\Owner\Resources\StockTransfers\StockTransferResource;
use App\Filament\Owner\Resources\Suppliers\SupplierResource;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\LocationStock;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerInventoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_resources_are_restricted_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create(['is_active' => false]);

        $resources = [
            SupplierResource::class,
            InventoryUnitResource::class,
            InventoryItemResource::class,
            StockMovementResource::class,
            StockTransferResource::class,
            StockOpnameResource::class,
        ];

        $this->actingAs($owner);
        foreach ($resources as $resource) {
            $this->assertTrue($resource::canAccess());
        }

        $this->actingAs($staff);
        foreach ($resources as $resource) {
            $this->assertFalse($resource::canAccess());
        }

        $this->actingAs($inactiveOwner);
        foreach ($resources as $resource) {
            $this->assertFalse($resource::canAccess());
        }
    }

    public function test_owner_inventory_queries_are_scoped_to_the_company(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $unit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id, 'code' => 'kg', 'name' => 'Kilogram',
            'decimal_places' => 2, 'is_active' => true,
        ]);
        $otherUnit = InventoryUnit::query()->create([
            'tenant_id' => $otherTenant->id, 'code' => 'ltr', 'name' => 'Liter',
            'decimal_places' => 2, 'is_active' => true,
        ]);
        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->id, 'sku' => 'DET-001', 'name' => 'Detergen',
            'unit' => 'Kilogram', 'base_unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
            'purchase_unit_conversion_factor' => 1, 'item_category' => 'raw_material', 'min_stock' => 2,
        ]);
        $foreignItem = InventoryItem::query()->create([
            'tenant_id' => $otherTenant->id, 'sku' => 'SAB-001', 'name' => 'Sabun',
            'unit' => 'Liter', 'base_unit_id' => $otherUnit->id, 'purchase_unit_id' => $otherUnit->id,
            'purchase_unit_conversion_factor' => 1, 'item_category' => 'raw_material', 'min_stock' => 1,
        ]);
        $supplier = Supplier::query()->create(['tenant_id' => $tenant->id, 'name' => 'Supplier Lokal']);
        $foreignSupplier = Supplier::query()->create(['tenant_id' => $otherTenant->id, 'name' => 'Supplier Asing']);

        $branch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($otherTenant)->create();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
            'inventory_item_id' => $item->id, 'quantity' => 12,
        ]);
        $movement = StockMovement::query()->create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'inventory_item_id' => $item->id,
            'movement_type' => 'in', 'quantity' => 12, 'stock_before' => 0, 'stock_after' => 12,
            'unit_cost' => 0, 'created_by' => $owner->id, 'created_at' => now(),
        ]);
        $foreignMovement = StockMovement::query()->create([
            'tenant_id' => $otherTenant->id, 'branch_id' => $foreignBranch->id, 'inventory_item_id' => $foreignItem->id,
            'movement_type' => 'in', 'quantity' => 5, 'stock_before' => 0, 'stock_after' => 5,
            'unit_cost' => 0, 'created_by' => User::factory()->for($otherTenant)->withRole('tenant_owner')->create()->id,
            'created_at' => now(),
        ]);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $this->assertSame([$item->id], InventoryItemResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$unit->id], InventoryUnitResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$supplier->id], SupplierResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$movement->id], StockMovementResource::getEloquentQuery()->pluck('id')->all());

        $this->assertNotContains($foreignItem->id, InventoryItemResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignSupplier->id, SupplierResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignMovement->id, StockMovementResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_owner_panel_discovers_company_wide_inventory_resources(): void
    {
        $panel = Filament::getPanel('owner');

        foreach ([
            SupplierResource::class, InventoryUnitResource::class, InventoryItemResource::class,
            StockMovementResource::class, StockTransferResource::class, StockOpnameResource::class,
        ] as $resource) {
            $this->assertContains($resource, $panel->getResources());
        }
    }
}
