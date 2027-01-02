<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Enums\PaymentMethod;
use App\Filament\Owner\Resources\OrderAdjustments\OrderAdjustmentResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\OrderAdjustment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerOrderAdjustmentResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_access_adjustment_approval_resource_but_staff_cannot(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();

        $this->actingAs($owner);

        $this->assertTrue(OrderAdjustmentResource::canAccess());

        $this->actingAs($staff);

        $this->assertFalse(OrderAdjustmentResource::canAccess());
    }

    public function test_owner_adjustment_queue_is_scoped_to_the_current_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignOwner = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();

        $localAdjustment = $this->makeAdjustment($tenant, $owner);
        $foreignAdjustment = $this->makeAdjustment($foreignTenant, $foreignOwner);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        $this->assertSame(
            [$localAdjustment->id],
            OrderAdjustmentResource::getEloquentQuery()->pluck('id')->all(),
        );
        $this->assertNotContains(
            $foreignAdjustment->id,
            OrderAdjustmentResource::getEloquentQuery()->pluck('id')->all(),
        );
    }

    public function test_owner_adjustment_queue_shows_who_decided_and_who_paid(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')
            ->create(['name' => 'Owner Penyetuju UAT']);
        $cashier = User::factory()->for($tenant)->withRole('cashier')
            ->create(['name' => 'Kasir Pengaju UAT']);

        $adjustment = $this->makeAdjustment($tenant, $owner);
        $adjustment->update([
            'requested_by' => $cashier->id,
            'status' => OrderAdjustment::STATUS_PAID,
            'approved_amount' => '5000.00',
            'approved_by' => $owner->id,
            'approved_at' => now()->subHour(),
            'paid_by' => $owner->id,
            'paid_at' => now(),
        ]);

        $this->withoutVite();

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/order-adjustments')
            ->assertOk()
            ->assertSee('Diputuskan Oleh')
            ->assertSee('Dibayar Oleh')
            ->assertSee('Owner Penyetuju UAT');
    }

    public function test_owner_panel_discovers_the_adjustment_approval_resource(): void
    {
        $this->assertContains(
            OrderAdjustmentResource::class,
            Filament::getPanel('owner')->getResources(),
        );
    }

    private function makeAdjustment(Tenant $tenant, User $owner): OrderAdjustment
    {
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => 10000]);

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
            initialPayment: ['amount' => 10000, 'method' => PaymentMethod::Cash],
        );

        return OrderAdjustment::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'order_id' => $order->id,
            'type' => OrderAdjustment::TYPE_COMPENSATION,
            'status' => OrderAdjustment::STATUS_PENDING,
            'requested_amount' => '5000.00',
            'reason' => 'Pakaian mengalami kerusakan',
            'requested_by' => $owner->id,
            'requested_at' => now(),
        ]);
    }
}
