<?php

namespace Tests\Feature;

use App\Actions\Commissions\AwardOrderCommissions;
use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\CommissionLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductionLog;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixed_commission_is_snapshotted_per_service_unit(): void
    {
        [$tenant, $branch, $customer, $owner] = $this->business();
        $service = Service::factory()->for($tenant)->create([
            'price' => 10000,
            'commission_method' => 'fixed',
            'commission_value' => 1250,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 4]],
        );

        $this->assertSame('5000.00', $order->items()->sole()->commission_snapshot);
    }

    public function test_percentage_commission_uses_the_discounted_service_price(): void
    {
        [$tenant, $branch, $customer, $owner] = $this->business();
        $service = Service::factory()->for($tenant)->create([
            'price' => 10000,
            'commission_method' => 'percentage',
            'commission_value' => 10,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 2]],
            discount: 5000,
        );

        $this->assertSame('1500.00', $order->items()->sole()->commission_snapshot);
    }

    public function test_commission_is_split_equally_across_completed_production_workers_once_order_is_ready(): void
    {
        [$tenant, $branch, $customer, $owner] = $this->business();
        $service = Service::factory()->for($tenant)->create([
            'price' => 10000,
            'commission_method' => 'fixed',
            'commission_value' => 1000,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 5]],
        );

        $workers = collect(range(1, 3))->map(fn () => User::factory()
            ->for($tenant)->withRole('operator')->create());

        foreach (['washer', 'dryer', 'packing'] as $index => $stage) {
            ProductionLog::factory()->forOrder($order)->forWorker($workers[$index])->create([
                'stage' => $stage,
                'finished_at' => now(),
            ]);
        }

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $owner,
        );

        $commissions = CommissionLog::query()->where('order_id', $order->id)->get();

        $this->assertCount(3, $commissions);
        $this->assertSame('5000.00', number_format((float) $commissions->sum('amount'), 2, '.', ''));
        $this->assertSame(
            ['1666.66', '1666.66', '1666.68'],
            $commissions->sortBy('production_log_id')->pluck('amount')->values()->all(),
        );

        app(AwardOrderCommissions::class)->handle($order->fresh(), now());

        $this->assertDatabaseCount('commission_logs', 3);
    }

    public function test_commission_is_not_created_for_stages_without_an_assigned_worker(): void
    {
        [$tenant, $branch, $customer, $owner] = $this->business();
        $service = Service::factory()->for($tenant)->create([
            'price' => 10000,
            'commission_method' => 'fixed',
            'commission_value' => 1000,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 2]],
        );

        ProductionLog::factory()->forOrder($order)->create([
            'stage' => 'washer',
            'worker_id' => null,
            'finished_at' => now(),
        ]);

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $owner,
        );

        $this->assertDatabaseCount('commission_logs', 0);
    }

    public function test_commission_is_awarded_for_outlet_order_produced_in_workshop_context(): void
    {
        // Regression (UAT-050): in a real Filament request the panel
        // registers its tenancy global scope on Order (branch_id = current
        // branch). When a workshop operator advances an outlet order, that
        // scope hides the order inside OrderItem's tenant scope, so the
        // commission award saw no items and recorded nothing. Register an
        // equivalent scope here, gated to this test's workshop code so it
        // cannot leak into other tests in the same process.
        Order::addGlobalScope('app_tenancy', function ($query): void {
            $tenant = Filament::getTenant();

            if ($tenant instanceof Branch && $tenant->code === 'WSH-50') {
                $query->where('branch_id', $tenant->getKey());
            }
        });

        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-50', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-50', 'is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id]);
        $customer = Customer::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($outlet);
        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);
        $service = Service::factory()->for($tenant)->create([
            'price' => 15000,
            'commission_method' => 'fixed',
            'commission_value' => 1000,
        ]);

        $this->actingAs($cashier);
        $order = app(CreateOrderAction::class)->handle(
            branch: $outlet,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 2]],
        );
        $this->assertSame($workshop->id, $order->workshop_id);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        foreach ([OrderStatus::Washing, OrderStatus::Drying, OrderStatus::Ironing, OrderStatus::Packing, OrderStatus::Ready] as $stage) {
            app(ChangeOrderItemsStatus::class)->handle(
                order: Order::query()->withoutGlobalScopes()->findOrFail($order->id),
                to: $stage,
                user: $operator,
                workerId: (int) $operator->getKey(),
            );
        }

        $commissions = CommissionLog::query()->withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->get();

        $this->assertNotEmpty($commissions);
        $this->assertSame('2000.00', number_format((float) $commissions->sum('amount'), 2, '.', ''));
        $this->assertTrue($commissions->every(
            fn (CommissionLog $log): bool => (int) $log->user_id === (int) $operator->getKey()
        ));
    }

    /**
     * @return array{Tenant, Branch, Customer, User}
     */
    private function business(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $owner->branches()->attach($branch);

        return [$tenant, $branch, $customer, $owner];
    }
}
