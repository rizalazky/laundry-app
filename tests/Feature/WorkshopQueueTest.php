<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkshopQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_workshop_stage_can_be_filtered_from_the_order_table(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'PUSAT']);
        $customer = Customer::factory()->for($tenant)->create();

        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'orders.view'],
            ['name' => 'Lihat Order', 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => 'branch_manager',
            'permission_id' => $permission->id,
        ]);

        $ordersByStatus = [];

        foreach (OrderStatus::cases() as $status) {
            $order = Order::factory()
                ->for($branch)
                ->for($customer)
                ->create();

            $order->forceFill(['status' => $status])->save();
            $ordersByStatus[$status->value] = $order->invoice_no;
        }

        $this->actingAs($manager);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        foreach (OrderStatus::cases() as $status) {
            $filter = http_build_query([
                'filters' => ['status' => ['values' => [$status->value]]],
            ]);

            $response = $this->get('/app/PUSAT/orders?' . $filter)
                ->assertOk()
                ->assertSee($ordersByStatus[$status->value]);

            foreach ($ordersByStatus as $otherStatus => $invoiceNo) {
                if ($otherStatus !== $status->value) {
                    $response->assertDontSee($invoiceNo);
                }
            }
        }
    }
}
