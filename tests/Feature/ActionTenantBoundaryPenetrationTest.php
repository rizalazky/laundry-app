<?php

namespace Tests\Feature;

use App\Actions\Inventory\ManageStockOpname;
use App\Actions\Inventory\ManageStockTransfer;
use App\Actions\Inventory\RecordStockMovement;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\StockMovementType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\LocationStock;
use App\Models\Service;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ActionTenantBoundaryPenetrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_payment_and_status_actions_reject_a_foreign_tenant_order_id(): void
    {
        [, , $localOwner] = $this->inventoryContext();
        [$foreignTenant, $foreignBranch, $foreignOwner] = $this->inventoryContext();

        $customer = Customer::factory()->for($foreignTenant)->create();
        $service = Service::factory()->for($foreignTenant)->create(['price' => 10000]);
        $order = app(CreateOrder::class)->handle(
            branch: $foreignBranch,
            user: $foreignOwner,
            customerId: $customer->getKey(),
            items: [['service_id' => $service->getKey(), 'quantity' => 1]],
        );

        $this->actingAs($localOwner);

        $this->assertExpectedException(\DomainException::class, fn () => app(RecordPayment::class)->handle(
            $order,
            1000,
            PaymentMethod::Cash,
            $localOwner,
        ));

        $this->assertExpectedException(\DomainException::class, fn () => app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Washing,
            $localOwner,
        ));

        $this->assertSame('0.00', $order->fresh()->paid_amount);
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
        $this->assertDatabaseMissing('payments', ['order_id' => $order->getKey()]);
        $this->assertDatabaseMissing('production_logs', ['order_id' => $order->getKey()]);
    }

    public function test_stock_opname_count_and_finalize_reject_foreign_tenant_opname_ids(): void
    {
        [, , $localOwner] = $this->inventoryContext();
        [, $foreignBranch, $foreignOwner] = $this->inventoryContext();

        $service = app(ManageStockOpname::class);
        $opname = $service->create($foreignOwner, $foreignBranch);
        $line = $opname->items->sole();

        $this->actingAs($localOwner);

        $this->assertExpectedException(ModelNotFoundException::class, fn () => $service->recordCounts(
            $localOwner,
            $opname,
            [$line->getKey() => ['physical_qty' => '5']],
        ));

        $this->assertExpectedException(ModelNotFoundException::class, fn () => $service->finalize($localOwner, $opname));

        $this->assertDatabaseHas('stock_opnames', [
            'id' => $opname->getKey(),
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('stock_opname_items', [
            'id' => $line->getKey(),
            'physical_qty' => null,
            'counted_at' => null,
        ]);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_stock_transfer_ship_and_receive_reject_foreign_tenant_transfer_ids(): void
    {
        [, , $localOwner] = $this->inventoryContext();
        [$foreignTenant, $source, $foreignOwner, $item] = $this->inventoryContext();
        $destination = Branch::factory()->for($foreignTenant)->create();

        LocationStock::query()->create([
            'tenant_id' => $foreignTenant->getKey(),
            'branch_id' => $source->getKey(),
            'inventory_item_id' => $item->getKey(),
            'quantity' => '5.0000',
        ]);

        $service = app(ManageStockTransfer::class);
        $transfer = $service->request($foreignOwner, $source, $destination, [
            ['inventory_item_id' => $item->getKey(), 'quantity' => '1'],
        ]);
        $service->ship($foreignOwner, $transfer);

        $this->actingAs($localOwner);

        $this->assertExpectedException(\DomainException::class, fn () => $service->ship($localOwner, $transfer));
        $this->assertExpectedException(\DomainException::class, fn () => $service->receive($localOwner, $transfer));

        $this->assertDatabaseHas('stock_transfers', [
            'id' => $transfer->getKey(),
            'status' => 'shipped',
        ]);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $destination->getKey(),
            'inventory_item_id' => $item->getKey(),
        ]);
        $this->assertSame(1, StockMovement::query()->withoutGlobalScope('tenant')->count());
    }

    public function test_stock_movement_rejects_a_foreign_tenant_inventory_item_id(): void
    {
        [, $localBranch, $localOwner] = $this->inventoryContext();
        [, , , $foreignItem] = $this->inventoryContext();

        $this->actingAs($localOwner);

        $this->assertExpectedException(ValidationException::class, fn () => app(RecordStockMovement::class)->handle(
            $localBranch,
            $localOwner,
            $foreignItem->getKey(),
            StockMovementType::In,
            '1',
        ));

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseMissing('location_stocks', [
            'branch_id' => $localBranch->getKey(),
            'inventory_item_id' => $foreignItem->getKey(),
        ]);
    }

    private function assertExpectedException(string $exceptionClass, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('A foreign-tenant identifier must be rejected before any mutation.');
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($exceptionClass, $exception);
        }
    }

    /**
     * @return array{Tenant, Branch, User, InventoryItem}
     */
    private function inventoryContext(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $unit = InventoryUnit::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => 'kg',
            'name' => 'Kilogram',
            'decimal_places' => 2,
            'is_active' => true,
        ]);

        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->getKey(),
            'sku' => 'ITEM-'.str()->upper(str()->random(8)),
            'name' => 'Detergen',
            'unit' => 'Kilogram',
            'base_unit_id' => $unit->getKey(),
            'purchase_unit_id' => $unit->getKey(),
            'purchase_unit_conversion_factor' => 1,
            'item_category' => 'raw_material',
            'min_stock' => 0,
        ]);

        return [$tenant, $branch, $owner, $item];
    }
}
