<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\Orders\Pages\ViewOrder as OwnerViewOrder;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderCancellationRequest;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerOrderAdministrationActionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        $this->grant($this->owner, 'orders.view');

        $this->actingAs($this->owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($this->tenant);
        Filament::bootCurrentPanel();
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $user->role,
            'permission_id' => $permission->id,
        ]);
    }

    public function test_owner_can_reject_a_pending_cancellation_from_the_order_detail_page(): void
    {
        $this->grant($this->owner, 'orders.cancel');

        $order = Order::factory()->for($this->branch)->create();
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();

        $request = $order->cancellationRequests()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $cashier->id,
            'status' => OrderCancellationRequest::STATUS_PENDING,
            'reason' => 'Pelanggan berubah pikiran.',
            'requested_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionVisible('approveCancellation')
            ->assertActionVisible('rejectCancellation')
            ->callAction('rejectCancellation', data: [
                'reason' => 'Order tetap harus diproses.',
            ])
            ->assertNotified();

        $this->assertDatabaseHas('order_cancellation_requests', [
            'id' => $request->id,
            'status' => OrderCancellationRequest::STATUS_REJECTED,
            'reviewed_by' => $this->owner->id,
            'review_reason' => 'Order tetap harus diproses.',
        ]);
        $this->assertSame('received', $order->fresh()->status->value);
    }

    public function test_owner_can_approve_refund_or_compensation_from_the_order_detail_page(): void
    {
        $this->assertTrue($this->owner->hasPermissionTo('finance.manage'));
        $this->assertTrue($this->owner->hasPermissionTo('finance.view'));
        $this->assertFalse(
            RolePermission::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('role', 'tenant_owner')
                ->whereHas('permission', fn ($query) => $query->where('slug', 'finance.manage'))
                ->exists(),
        );

        $order = Order::factory()->for($this->branch)->create();

        $adjustment = $order->adjustments()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '10000.00',
            'reason' => 'Kompensasi atas kerusakan pakaian.',
            'requested_by' => User::factory()->for($this->tenant)->withRole('cashier')->create()->id,
            'requested_at' => now(),
        ]);

        Livewire::test(OwnerViewOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->assertActionVisible('approveAdjustment')
            ->assertActionVisible('rejectAdjustment')
            ->assertActionVisible('adjustmentHistory')
            ->callAction('approveAdjustment', data: [
                'adjustment_id' => $adjustment->id,
                'approved_amount' => '8500',
            ])
            ->assertNotified();

        $this->assertDatabaseHas('order_adjustments', [
            'id' => $adjustment->id,
            'status' => OrderAdjustment::STATUS_APPROVED,
            'approved_amount' => '8500.00',
            'approved_by' => $this->owner->id,
        ]);
    }
}
