<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantDataResetAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_ledger_cannot_be_deleted_without_a_reset_authorization(): void
    {
        [$tenant, $order] = $this->makeCompletedOrder();

        $payment = Payment::factory()->for($order)->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
        ]);

        $this->expectException(QueryException::class);

        DB::table('payments')->where('id', $payment->id)->delete();
    }

    public function test_order_snapshots_cannot_be_deleted_without_a_reset_authorization(): void
    {
        [$tenant, $order] = $this->makeCompletedOrder();

        $this->expectException(QueryException::class);

        DB::table('orders')
            ->where('tenant_id', $tenant->id)
            ->where('id', $order->id)
            ->delete();
    }

    public function test_order_items_cannot_be_deleted_without_a_reset_authorization(): void
    {
        [$tenant, $order] = $this->makeCompletedOrder();
        $service = Service::factory()->for($tenant)->create();
        $item = OrderItem::factory()->for($order)->for($service)->create([
            'order_id' => $order->id,
            'service_id' => $service->id,
        ]);

        $this->expectException(QueryException::class);

        DB::table('order_items')
            ->where('id', $item->id)
            ->delete();
    }

    public function test_authorized_reset_can_delete_only_records_from_its_own_tenant(): void
    {
        [$tenant, $order] = $this->makeCompletedOrder();
        [$foreignTenant, $foreignOrder] = $this->makeCompletedOrder();

        $service = Service::factory()->for($tenant)->create();
        $item = OrderItem::factory()->for($order)->for($service)->create([
            'order_id' => $order->id,
            'service_id' => $service->id,
        ]);
        $payment = Payment::factory()->for($order)->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        DB::transaction(function () use ($tenant, $owner, $order, $item, $payment): void {
            DB::table('tenant_reset_authorizations')->insert([
                'tenant_id' => $tenant->id,
                'executed_by' => $owner->id,
                'reset_scope' => 'transactions_only',
                'created_at' => now(),
            ]);

            DB::table('payments')->where('id', $payment->id)->delete();
            DB::table('order_items')->where('id', $item->id)->delete();
            DB::table('orders')
                ->where('tenant_id', $tenant->id)
                ->where('id', $order->id)
                ->delete();

            DB::table('tenant_reset_authorizations')
                ->where('tenant_id', $tenant->id)
                ->where('executed_by', $owner->id)
                ->delete();
        });

        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
        $this->assertDatabaseMissing('order_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('orders', ['tenant_id' => $tenant->id, 'id' => $order->id]);

        DB::table('tenant_reset_authorizations')->insert([
            'tenant_id' => $tenant->id,
            'executed_by' => $owner->id,
            'reset_scope' => 'transactions_only',
            'created_at' => now(),
        ]);

        try {
            DB::table('orders')
                ->where('tenant_id', $foreignTenant->id)
                ->where('id', $foreignOrder->id)
                ->delete();

            $this->fail('A tenant reset authorization must not authorize deletion in another tenant.');
        } catch (QueryException) {
            $this->assertDatabaseHas('orders', [
                'tenant_id' => $foreignTenant->id,
                'id' => $foreignOrder->id,
            ]);
        }
    }

    /**
     * @return array{0: Tenant, 1: Order}
     */
    private function makeCompletedOrder(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();

        $order = Order::factory()
            ->for($branch)
            ->for($customer)
            ->create([
                'tenant_id' => $tenant->id,
                'status' => 'completed',
            ]);

        return [$tenant, $order];
    }
}
