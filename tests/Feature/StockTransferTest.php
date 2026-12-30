<?php

namespace Tests\Feature;

use App\Actions\Inventory\ManageStockTransfer;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\LocationStock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Filament\Owner\Resources\StockTransfers\Pages\CreateStockTransfer;
use App\Filament\Owner\Resources\StockTransfers\Pages\ListStockTransfers;
use App\Models\Permission;
use App\Models\RolePermission;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_distribution_deducts_source_on_shipment_and_adds_destination_on_receipt(): void
    {
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '12.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '4.5', 'unit_cost' => '12500'],
        ]);

        $this->assertSame('requested', $transfer->status);
        $service->ship($owner, $transfer);

        $this->assertDatabaseHas('location_stocks', [
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '7.5000',
        ]);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $item->id,
        ]);

        $service->receive($owner, $transfer->fresh());

        $this->assertDatabaseHas('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $item->id,
            'quantity' => '4.5000',
        ]);
        $this->assertDatabaseHas('stock_transfers', [
            'id' => $transfer->id,
            'status' => 'received',
        ]);
        $this->assertDatabaseCount('stock_movements', 2);

        $movements = StockMovement::query()->withoutGlobalScope('tenant')->orderBy('id')->get();
        $this->assertSame('-4.5000', $movements[0]->quantity);
        $this->assertSame('12.0000', $movements[0]->stock_before);
        $this->assertSame('7.5000', $movements[0]->stock_after);
        $this->assertSame('4.5000', $movements[1]->quantity);
        $this->assertSame('0.0000', $movements[1]->stock_before);
        $this->assertSame('4.5000', $movements[1]->stock_after);
    }

    public function test_insufficient_stock_prevents_shipment_without_partial_mutation(): void
    {
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);

        $transfer = app(ManageStockTransfer::class)->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '5'],
        ]);

        // Stock drops below the requested quantity before shipment.
        LocationStock::query()->where('branch_id', $source->id)->update(['quantity' => '2.0000']);

        try {
            app(ManageStockTransfer::class)->ship($owner, $transfer);
            $this->fail('Expected insufficient stock validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
        }

        $this->assertDatabaseHas('location_stocks', [
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '2.0000',
        ]);
        $this->assertDatabaseHas('stock_transfers', ['id' => $transfer->id, 'status' => 'requested']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_soft_deleted_item_still_returns_insufficient_stock_validation_when_shipping(): void
    {
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '5'],
        ]);

        LocationStock::query()->where('branch_id', $source->id)->update(['quantity' => '2.0000']);
        $item->delete();

        try {
            $service->ship($owner, $transfer);
            $this->fail('Expected insufficient stock validation for a soft-deleted item.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
            $this->assertStringContainsString('Barang #'.$item->id, $exception->errors()['stock'][0]);
        }

        $this->assertDatabaseHas('location_stocks', [
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '2.0000',
        ]);
        $this->assertDatabaseHas('stock_transfers', ['id' => $transfer->id, 'status' => 'requested']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_transfer_cannot_be_shipped_twice(): void
    {
        [, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $source->tenant_id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '1'],
        ]);
        $service->ship($owner, $transfer);

        $this->expectException(ValidationException::class);
        $service->ship($owner, $transfer);
    }

    public function test_transfer_cannot_be_received_twice(): void
    {
        [, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $source->tenant_id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '5.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '2'],
        ]);
        $service->ship($owner, $transfer);
        $service->receive($owner, $transfer->fresh());

        try {
            $service->receive($owner, $transfer->fresh());
            $this->fail('A received transfer must not be applied twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $this->assertDatabaseHas('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $item->id,
            'quantity' => '2.0000',
        ]);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_receiving_transfer_requires_access_to_the_destination_branch(): void
    {
        [, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $source->tenant_id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '5.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '2'],
        ]);
        $service->ship($owner, $transfer);

        $sourceOnlyManager = User::factory()->for($owner->tenant)->withRole('branch_manager')->create();
        $sourceOnlyManager->branches()->attach($source);

        try {
            $service->receive($sourceOnlyManager, $transfer->fresh());
            $this->fail('A manager without destination access must not receive the transfer.');
        } catch (\DomainException) {
            $this->assertDatabaseHas('stock_transfers', [
                'id' => $transfer->id,
                'status' => 'shipped',
            ]);
        }

        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $destination->id,
            'inventory_item_id' => $item->id,
        ]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_request_rejects_a_destination_branch_from_another_tenant(): void
    {
        [, $source, , $owner, $item] = $this->context();
        $otherTenant = Tenant::factory()->create();
        $otherBranch = Branch::factory()->for($otherTenant)->create();

        $this->expectException(\DomainException::class);

        app(ManageStockTransfer::class)->request($owner, $source, $otherBranch, [
            ['inventory_item_id' => $item->id, 'quantity' => '1'],
        ]);
    }

    public function test_request_rejects_quantity_above_available_source_stock(): void
    {
        // UAT-064: requesting 1,010 pcs from 3 pcs of stock must be rejected
        // up front with the available quantity, not accepted as "Diminta".
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '3.0000',
        ]);

        try {
            app(ManageStockTransfer::class)->request($owner, $source, $destination, [
                ['inventory_item_id' => $item->id, 'quantity' => '1010'],
            ]);
            $this->fail('Expected request above available stock to be rejected.');
        } catch (ValidationException $exception) {
            $message = collect($exception->errors())->flatten()->implode(' ');
            $this->assertStringContainsString('tidak mencukupi', $message);
            $this->assertStringContainsString('3', $message);
        }

        $this->assertDatabaseCount('stock_transfers', 0);
    }

    public function test_create_page_shows_available_stock_error_on_items_field(): void
    {
        // UAT-064: the over-stock rejection must surface on the create form's
        // items field, not fail silently with an unmapped error key.
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '3.0000',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant);

        Livewire::test(CreateStockTransfer::class)
            ->fillForm([
                'transfer_type' => 'distribution',
                'source_branch_id' => $source->id,
                'destination_branch_id' => $destination->id,
                'items' => [
                    ['inventory_item_id' => $item->id, 'quantity' => '1010', 'unit_cost' => '0'],
                ],
            ])
            ->call('create')
            ->assertHasErrors(['data.items'])
            ->assertSee('Stok Detergen di lokasi asal tidak mencukupi. Tersedia: 3.');

        $this->assertDatabaseCount('stock_transfers', 0);
    }

    public function test_shipping_with_insufficient_stock_shows_a_notification_instead_of_failing_silently(): void
    {
        [$tenant, $source, $destination, $owner, $item] = $this->context();
        foreach (['stock.view', 'stock.manage'] as $slug) {
            $permission = Permission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Inventori']);
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => 'tenant_owner',
                'permission_id' => $permission->id,
            ]);
        }
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $source->id,
            'inventory_item_id' => $item->id,
            'quantity' => '10.0000',
        ]);
        $transfer = app(ManageStockTransfer::class)->request($owner, $source, $destination, [
            ['inventory_item_id' => $item->id, 'quantity' => '5'],
        ]);
        LocationStock::query()->where('branch_id', $source->id)->update(['quantity' => '2.0000']);

        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('owner'));
        Filament::setTenant($tenant);

        Livewire::test(ListStockTransfers::class)
            ->callTableAction('ship', $transfer)
            ->assertNotified('Distribusi gagal');

        $this->assertDatabaseHas('stock_transfers', ['id' => $transfer->id, 'status' => 'requested']);
    }

    private function context(): array
    {
        $tenant = Tenant::factory()->create();
        $source = Branch::factory()->for($tenant)->create();
        $destination = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $unit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'kg',
            'name' => 'Kilogram',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'CHEM-001',
            'name' => 'Detergen',
            'unit' => 'Kilogram',
            'base_unit_id' => $unit->id,
            'purchase_unit_id' => $unit->id,
            'purchase_unit_conversion_factor' => 1,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);

        return [$tenant, $source, $destination, $owner, $item];
    }
}
