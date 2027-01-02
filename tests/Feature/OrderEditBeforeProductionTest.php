<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Enums\OrderStatus;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\OrderPolicy;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Order editing was removed by product decision (2027-01-02): correcting
 * an order means cancelling it and creating a new one. These tests pin
 * that removal down and keep covering the accounting behaviour that
 * historical edited orders still rely on.
 */
class OrderEditBeforeProductionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $cashier;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 7000,
            'estimated_hours' => 48,
        ]);

        foreach (['orders.view', 'orders.create', 'orders.update', 'orders.payment', 'orders.handover'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'role' => 'cashier',
                'permission_id' => $permission->id,
            ]);
        }
    }

    private function createOrder(string|int $quantity = 2): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => $quantity]],
        );
    }

    private function journalNetForAccount(string $code): string
    {
        $net = 0.0;

        Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $this->tenant->id)
            ->with(['entries' => fn ($query) => $query->withoutGlobalScope('tenant')
                ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')])])
            ->get()
            ->flatMap(fn (Journal $journal) => $journal->entries)
            ->filter(fn ($entry): bool => $entry->account?->code === $code)
            ->each(function ($entry) use (&$net): void {
                $net += (float) $entry->debit - (float) $entry->credit;
            });

        return number_format($net, 2, '.', '');
    }

    public function test_cashier_has_no_edit_action_on_the_order_page(): void
    {
        $order = $this->createOrder(quantity: 2);
        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionDoesNotExist('editOrderItems');
    }

    public function test_edit_items_ability_and_action_class_no_longer_exist(): void
    {
        $order = $this->createOrder(quantity: 2);

        $this->assertFalse(method_exists(OrderPolicy::class, 'editItems'));
        $this->assertFalse($this->cashier->can('editItems', $order));
        $this->assertFalse(class_exists('App\\Actions\\Orders\\UpdateOrderItems'));
    }

    public function test_new_tenants_provision_cashiers_with_order_update_permission(): void
    {
        // orders.update still guards status changes, so provisioning
        // cashiers with it stays.
        Permission::query()->firstOrCreate(
            ['slug' => 'orders.update'],
            ['name' => 'Ubah Status Pesanan', 'group' => 'Pesanan'],
        );

        $newTenant = Tenant::factory()->create();

        $this->assertTrue(
            RolePermission::query()
                ->where('tenant_id', $newTenant->id)
                ->where('role', 'cashier')
                ->whereHas('permission', fn ($query) => $query->where('slug', 'orders.update'))
                ->exists()
        );
    }

    public function test_cancelling_a_historically_edited_order_reverses_the_delta_journal_too(): void
    {
        // Orders edited before the feature was removed carry an
        // order_edit delta journal keyed by their order.updated
        // activity log; cancelling one must still reverse that delta.
        $order = $this->createOrder(quantity: 2);

        $activityLog = ActivityLog::query()->create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->cashier->id,
            'action' => 'order.updated',
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'properties' => ['old_total' => '14000.00', 'new_total' => '21000.00'],
        ]);

        app(CreateJournal::class)->handle(
            tenantId: (int) $this->tenant->id,
            branchId: (int) $this->branch->id,
            journalDate: now(),
            referenceType: 'order_edit',
            referenceId: (int) $activityLog->getKey(),
            description: 'Penyesuaian pendapatan order '.$order->invoice_no.' (edit sebelum produksi)',
            entries: [
                ['account_code' => '1100', 'debit' => '7000.00', 'credit' => '0.00'],
                ['account_code' => '4000', 'debit' => '0.00', 'credit' => '7000.00'],
            ],
            createdBy: (int) $this->cashier->id,
        );

        DB::table('orders')->where('id', $order->id)->update([
            'subtotal' => '21000.00',
            'total' => '21000.00',
        ]);

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $cancelPermission = Permission::query()->firstOrCreate(
            ['slug' => 'orders.cancel'],
            ['name' => 'orders.cancel', 'group' => 'Pesanan'],
        );
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => 'branch_manager',
            'permission_id' => $cancelPermission->id,
        ]);
        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Cancelled, $manager, note: 'Pelanggan membatalkan pesanan.');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('0.00', $this->journalNetForAccount('4000'));
    }

    public function test_snapshot_trigger_rejects_combined_status_and_total_update(): void
    {
        $order = $this->createOrder(quantity: 2);

        $this->expectException(QueryException::class);

        DB::table('orders')
            ->where('id', $order->id)
            ->update(['status' => 'washing', 'total' => '1.00']);
    }
}
