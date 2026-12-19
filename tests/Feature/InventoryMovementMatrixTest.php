<?php

namespace Tests\Feature;

use App\Actions\Inventory\ManageStockTransfer;
use App\Actions\Inventory\RecordStockMovement;
use App\Enums\StockMovementType;
use App\Filament\App\Resources\StockMovements\Pages\CreateStockMovement;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\LocationStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InventoryMovementMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_return_transfer_moves_stock_from_receiving_branch_back_to_origin_and_audits_both_steps(): void
    {
        [$tenant, $returningBranch, $originBranch, $owner, $item] = $this->inventoryContext();

        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $returningBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '6.0000',
        ]);
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $originBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '1.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request(
            user: $owner,
            source: $returningBranch,
            destination: $originBranch,
            items: [['inventory_item_id' => $item->id, 'quantity' => '2', 'unit_cost' => '12500']],
            notes: 'Return ke lokasi asal',
            type: 'return',
        );

        $service->ship($owner, $transfer);

        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $returningBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '4.0000',
        ]);
        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $originBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '1.0000',
        ]);

        $service->receive($owner, $transfer->fresh());

        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $originBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '3.0000',
        ]);
        $this->assertDatabaseHas('stock_transfers', [
            'id' => $transfer->id,
            'transfer_type' => 'return',
            'status' => 'received',
            'requested_by' => $owner->id,
            'shipped_by' => $owner->id,
            'received_by' => $owner->id,
        ]);

        $movements = StockMovement::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('inventory_item_id', $item->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $movements);
        $this->assertSame(StockMovementType::Out, $movements[0]->movement_type);
        $this->assertSame($returningBranch->id, $movements[0]->branch_id);
        $this->assertSame('-2.0000', $movements[0]->quantity);
        $this->assertSame('6.0000', $movements[0]->stock_before);
        $this->assertSame('4.0000', $movements[0]->stock_after);
        $this->assertSame(StockMovementType::In, $movements[1]->movement_type);
        $this->assertSame($originBranch->id, $movements[1]->branch_id);
        $this->assertSame('2.0000', $movements[1]->quantity);
        $this->assertSame('1.0000', $movements[1]->stock_before);
        $this->assertSame('3.0000', $movements[1]->stock_after);

        foreach ($movements as $movement) {
            $this->assertSame($owner->id, $movement->created_by);
            $this->assertNotNull($movement->created_at);
        }
    }

    public function test_multi_item_shipment_rolls_back_all_prior_deductions_when_a_later_item_has_insufficient_stock(): void
    {
        [$tenant, $source, $destination, $owner, $firstItem] = $this->inventoryContext();
        $secondItem = $this->createInventoryItem($tenant, 'ITEM-002', 'Pewangi');

        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $firstItem->id,
            'quantity' => '10.0000',
        ]);
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $secondItem->id,
            'quantity' => '1.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $firstItem->id, 'quantity' => '4', 'unit_cost' => '1000'],
            ['inventory_item_id' => $secondItem->id, 'quantity' => '3', 'unit_cost' => '2000'],
        ]);

        try {
            $service->ship($owner, $transfer);
            $this->fail('A multi-item shipment with insufficient stock must fail atomically.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
        }

        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $firstItem->id,
            'quantity' => '10.0000',
        ]);
        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $secondItem->id,
            'quantity' => '1.0000',
        ]);
        $this->assertDatabaseHas('stock_transfers', [
            'id' => $transfer->id,
            'status' => 'requested',
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $firstItem->id,
        ]);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $secondItem->id,
        ]);
    }

    public function test_zero_or_negative_non_adjustment_quantities_and_zero_adjustment_are_rejected_without_mutation(): void
    {
        [, $branch, , $owner, $item] = $this->inventoryContext();
        $service = app(RecordStockMovement::class);

        foreach ([
            [StockMovementType::In, '0'],
            [StockMovementType::Out, '-1'],
            [StockMovementType::Usage, '0'],
            [StockMovementType::Adjustment, '0'],
        ] as [$type, $quantity]) {
            try {
                $service->handle($branch, $owner, $item->id, $type, $quantity);
                $this->fail("Invalid quantity {$quantity} for {$type->value} must be rejected.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('quantity', $exception->errors());
            }
        }

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
        ]);
    }

    public function test_filament_5_stock_usage_form_persists_the_actor_and_before_after_balance_audit(): void
    {
        [$tenant, $branch, $owner, $item] = $this->inventoryContext();

        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '5.0000',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(CreateStockMovement::class)
            ->fillForm([
                'inventory_item_id' => $item->id,
                'movement_type' => StockMovementType::Usage->value,
                'quantity' => '2.5',
                'unit_cost' => '0',
                'notes' => 'ALT-INV-001 usage audit',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $movement = StockMovement::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->where('inventory_item_id', $item->id)
            ->sole();

        $this->assertSame(StockMovementType::Usage, $movement->movement_type);
        $this->assertSame('-2.5000', $movement->quantity);
        $this->assertSame('5.0000', $movement->stock_before);
        $this->assertSame('2.5000', $movement->stock_after);
        $this->assertSame($owner->id, $movement->created_by);
        $this->assertSame('ALT-INV-001 usage audit', $movement->notes);
        $this->assertNotNull($movement->created_at);
        $this->assertDatabaseHas('location_stocks', [
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'inventory_item_id' => $item->id,
            'quantity' => '2.5000',
        ]);
    }

    private function inventoryContext(): array
    {
        $tenant = Tenant::factory()->create();
        $source = Branch::factory()->for($tenant)->create();
        $destination = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $item = $this->createInventoryItem($tenant, 'ITEM-001', 'Detergen');

        return [$tenant, $source, $destination, $owner, $item];
    }

    private function createInventoryItem(Tenant $tenant, string $sku, string $name): InventoryItem
    {
        $unit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'kg-'.$sku,
            'name' => 'Kilogram '.$sku,
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        return InventoryItem::query()->create([
            'tenant_id' => $tenant->id,
            'sku' => $sku,
            'name' => $name,
            'unit' => $unit->name,
            'base_unit_id' => $unit->id,
            'purchase_unit_id' => $unit->id,
            'purchase_unit_conversion_factor' => 1,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);
    }
}
