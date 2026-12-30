<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Enums\OrderStatus;
use App\Filament\App\Pages\WorkshopOperator;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkshopOperatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_workshop_queue_only_contains_orders_from_mapped_outlets(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();

        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-01', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-01', 'is_workshop' => true]);
        $secondWorkshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-02', 'is_workshop' => true]);
        $unmappedOutlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-02', 'is_workshop' => false]);
        $foreignOutlet = Branch::factory()->for($otherTenant)->create(['code' => 'OUT-03', 'is_workshop' => false]);

        $outlet->syncWorkshops([$workshop->id, $secondWorkshop->id]);

        $mappedOrder = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-01-0001',
            'workshop_id' => $workshop->id,
        ]);
        $secondWorkshopOrder = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-01-0002',
            'workshop_id' => $secondWorkshop->id,
        ]);
        $unmappedOrder = Order::factory()->for($unmappedOutlet)->create(['invoice_no' => 'OUT-02-0001']);
        $foreignOrder = Order::factory()->for($foreignOutlet)->create(['invoice_no' => 'OUT-03-0001']);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach([$workshop->id, $secondWorkshop->id]);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        Livewire::test(WorkshopOperator::class)
            ->assertSee($mappedOrder->invoice_no)
            ->assertDontSee($secondWorkshopOrder->invoice_no)
            ->assertDontSee($unmappedOrder->invoice_no)
            ->assertDontSee($foreignOrder->invoice_no);

        Filament::setTenant($secondWorkshop);

        Livewire::test(WorkshopOperator::class)
            ->assertSee($secondWorkshopOrder->invoice_no)
            ->assertDontSee($mappedOrder->invoice_no);
    }

    public function test_workshop_queue_access_is_rechecked_after_workshop_view_permission_is_revoked(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($branch);
        $this->grantWorkshopPermissions($tenant);

        $permission = Permission::query()->where('slug', 'workshop.queue.view')->firstOrFail();

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $component = Livewire::test(WorkshopOperator::class);

        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'operator')
            ->where('permission_id', $permission->id)
            ->delete();

        $component->call('queueOrders')->assertForbidden();
    }

    public function test_workshop_queue_is_denied_after_authenticated_operator_is_deactivated(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($branch);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $component = Livewire::test(WorkshopOperator::class);

        // Keep Auth's in-memory operator active while persisting deactivation.
        User::query()->whereKey($operator->getKey())->update(['is_active' => false]);

        $component->call('queueOrders')->assertForbidden();
    }

    public function test_barcode_scan_selects_an_order_and_starts_a_production_stage_with_a_workshop_worker(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-10', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-10', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);

        $order = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-10-0001',
            'workshop_id' => $workshop->id,
        ]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create(['name' => 'Operator Workshop']);
        $operator->branches()->attach($workshop);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        $component = Livewire::test(WorkshopOperator::class)
            ->set('barcode', $order->invoice_no)
            ->call('scanOrder')
            ->assertSet('selectedOrderId', $order->id)
            ->assertSee('Tambahkan catatan tahap produksi...')
            ->set('workerId', $operator->id)
            ->set('machineCode', 'WASH-01')
            ->call('changeStage', OrderStatus::Washing->value)
            ->assertHasNoErrors();

        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);

        $productionLog = $order->fresh()->productionLogs()->whereNull('finished_at')->sole();

        $component
            ->assertSee('data-started-at="'.$productionLog->started_at->timestamp.'"', false)
            ->assertSee('window.setInterval', false)
            ->assertSee('1000', false);

        $this->assertDatabaseHas('production_logs', [
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'stage' => 'washer',
            'worker_id' => $operator->id,
            'machine_code' => 'WASH-01',
            'finished_at' => null,
        ]);
    }

    public function test_operator_from_another_mapped_workshop_cannot_progress_the_order(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-30', 'is_workshop' => false]);
        $assignedWorkshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-30', 'is_workshop' => true]);
        $otherWorkshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-31', 'is_workshop' => true]);
        $outlet->syncWorkshops([$assignedWorkshop->id, $otherWorkshop->id]);

        $order = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-30-0001',
            'workshop_id' => $assignedWorkshop->id,
        ]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($otherWorkshop);

        $this->actingAs($operator);

        try {
            app(ChangeOrderStatus::class)->handle(
                order: $order,
                to: OrderStatus::Washing,
                user: $operator,
                workerId: $operator->id,
            );
            $this->fail('An operator assigned to another mapped workshop must not progress this order.');
        } catch (\DomainException) {
            $this->assertSame(OrderStatus::Received, $order->fresh()->status);
            $this->assertDatabaseCount('production_logs', 0);
        }
    }

    public function test_operator_assigned_to_mapped_workshop_can_update_an_outlet_order(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-20', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-20', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);

        $order = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-20-0001',
            'workshop_id' => $workshop->id,
        ]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);

        $this->actingAs($operator);

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $operator,
            workerId: $operator->id,
        );

        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);
        $this->assertDatabaseHas('production_logs', [
            'order_id' => $order->id,
            'worker_id' => $operator->id,
            'stage' => 'washer',
        ]);
    }

    public function test_cashier_can_access_workshop_queue_when_view_permission_is_granted(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantWorkshopPermissions($tenant, 'cashier');

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $this->assertTrue(WorkshopOperator::canAccess());
        $this->assertTrue(WorkshopOperator::canUpdateQueue());

        Livewire::test(WorkshopOperator::class)
            ->assertSee('Scan nota masuk')
            ->assertSee('Antrean pengerjaan');
    }

    public function test_cashier_with_view_permission_only_can_view_but_cannot_update_workshop_queue(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        $viewPermission = Permission::query()->firstOrCreate(
            ['slug' => 'workshop.queue.view'],
            ['name' => 'Lihat Antrean Workshop', 'group' => 'Workshop'],
        );

        RolePermission::query()->create([
            'tenant_id' => $tenant->id,
            'role' => 'cashier',
            'permission_id' => $viewPermission->id,
        ]);

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $this->assertTrue(WorkshopOperator::canAccess());
        $this->assertFalse(WorkshopOperator::canUpdateQueue());

        Livewire::test(WorkshopOperator::class)
            ->call('changeStage', OrderStatus::Washing->value)
            ->assertForbidden();

        Livewire::test(WorkshopOperator::class)
            ->call('assignItemWorker', 1)
            ->assertForbidden();
    }

    public function test_cashier_and_branch_manager_without_workshop_permission_cannot_access_workshop_order(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => true]);

        foreach (['cashier', 'branch_manager'] as $role) {
            $staff = User::factory()->for($tenant)->withRole($role)->create();
            $staff->branches()->attach($branch);
            $this->actingAs($staff);

            $this->assertFalse(WorkshopOperator::canAccess());
        }
    }

    public function test_workshop_order_page_rejects_a_branch_outside_the_users_tenant_access(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $assignedWorkshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $foreignWorkshop = Branch::factory()->for($otherTenant)->create(['is_workshop' => true]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($assignedWorkshop);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($foreignWorkshop);

        Livewire::test(WorkshopOperator::class)->assertNotFound();
    }

    public function test_operator_advances_outlet_order_with_items_from_workshop_context(): void
    {
        // Regression (UAT-001): a real POS order belongs to the outlet branch
        // and is assigned to the workshop. In the workshop Filament tenant
        // context the queue showed the order with "0 layanan" and advancing
        // the stage failed with "Order tidak ditemukan".
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-40', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-40', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);

        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($outlet);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['name' => 'Cuci Kiloan', 'price' => 7000]);

        $this->actingAs($cashier);
        $order = app(CreateOrder::class)->handle(
            branch: $outlet,
            user: $cashier,
            customerId: $customer->getKey(),
            items: [['service_id' => $service->getKey(), 'quantity' => '3.5', 'notes' => null]],
        );
        $this->assertSame($workshop->id, $order->workshop_id);
        $this->assertSame(1, $order->items()->count());

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        Livewire::test(WorkshopOperator::class)
            ->assertSee($order->invoice_no)
            ->assertSee('1 layanan')
            ->call('selectOrder', $order->id)
            ->assertSee('Cuci Kiloan')
            ->call('changeStage', OrderStatus::Washing->value)
            ->assertHasNoErrors();

        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);
        $this->assertDatabaseHas('production_logs', [
            'order_id' => $order->id,
            'stage' => 'washer',
            'worker_id' => $operator->id,
            'finished_at' => null,
        ]);
    }

    public function test_operator_cannot_progress_order_of_a_soft_deleted_outlet(): void
    {
        // Regression (Codex review on PR #399): bypassing global scopes for
        // the workshop context must not resurrect a soft-deleted branch that
        // still has is_active = true.
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-50', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-50', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);

        $order = Order::factory()->for($outlet)->create([
            'invoice_no' => 'OUT-50-0001',
            'workshop_id' => $workshop->id,
        ]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);

        Branch::query()->whereKey($outlet->getKey())->update(['deleted_at' => now()]);

        $this->actingAs($operator);

        try {
            app(ChangeOrderStatus::class)->handle(
                order: $order,
                to: OrderStatus::Washing,
                user: $operator,
                workerId: $operator->id,
            );
            $this->fail('An order of a soft-deleted outlet must not progress.');
        } catch (\DomainException) {
            $this->assertSame(OrderStatus::Received, $order->fresh()->status);
            $this->assertDatabaseCount('production_logs', 0);
        }
    }

    public function test_operator_advances_order_when_filament_tenancy_scope_is_registered(): void
    {
        // Regression (UAT session 2): in a real Filament request the panel
        // registers its tenancy global scope on Order (branch_id = current
        // branch). Livewire::test + Filament::setTenant() alone does not
        // register that scope, which is why the earlier regression test
        // passed while staging still failed with Livewire's generic
        // "Error while loading the page" and the status never moved.
        // Register an equivalent scope here, gated to this test's workshop
        // code so it cannot leak into other tests in the same process.
        Order::addGlobalScope('app_tenancy', function ($query): void {
            $tenant = Filament::getTenant();

            if ($tenant instanceof Branch && $tenant->code === 'WSH-60') {
                $query->where('branch_id', $tenant->getKey());
            }
        });

        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-60', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-60', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);

        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($outlet);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['name' => 'Cuci Kiloan', 'price' => 7000]);

        $this->actingAs($cashier);
        $order = app(CreateOrder::class)->handle(
            branch: $outlet,
            user: $cashier,
            customerId: $customer->getKey(),
            items: [['service_id' => $service->getKey(), 'quantity' => '3.5', 'notes' => null]],
        );
        $this->assertSame($workshop->id, $order->workshop_id);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);
        $this->grantWorkshopPermissions($tenant);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        Livewire::test(WorkshopOperator::class)
            ->assertSee($order->invoice_no)
            ->assertSee('1 layanan')
            ->call('selectOrder', $order->id)
            ->call('changeStage', OrderStatus::Washing->value)
            ->assertHasNoErrors();

        $persisted = Order::query()->withoutGlobalScopes()->findOrFail($order->id);
        $this->assertSame(OrderStatus::Washing, $persisted->status);
        $this->assertDatabaseHas('production_logs', [
            'order_id' => $order->id,
            'stage' => 'washer',
            'worker_id' => $operator->id,
            'finished_at' => null,
        ]);
    }

    private function grantWorkshopPermissions(Tenant $tenant, string $role = 'operator'): void
    {
        foreach (['workshop.queue.view', 'workshop.queue.update'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Workshop'],
            );

            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => $role,
                'permission_id' => $permission->id,
            ]);
        }
    }
}
