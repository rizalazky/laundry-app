<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Filament\App\Pages\PointOfSale;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use DomainException;
use Filament\Facades\Filament;
use Tests\TestCase;

class PointOfSaleTenantBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create();
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create();

        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'orders.create'],
            ['name' => 'Buat Pesanan', 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => 'cashier',
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
    }

    public function test_pos_rejects_a_customer_id_from_another_tenant(): void
    {
        auth()->logout();

        $foreignTenant = Tenant::factory()->create();
        $foreignCustomer = Customer::factory()->for($foreignTenant)->create();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->set('customerId', $foreignCustomer->id)
            ->set('cart', [(string) $this->service->id => '1'])
            ->call('createOrder')
            ->assertHasErrors(['customerId']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pos_rejects_a_service_id_from_another_tenant_in_a_forged_cart(): void
    {
        auth()->logout();

        $foreignTenant = Tenant::factory()->create();
        $foreignService = Service::factory()->for($foreignTenant)->create();

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->set('customerId', $this->customer->id)
            ->set('cart', [(string) $foreignService->id => '1'])
            ->call('createOrder')
            ->assertHasErrors(['cart']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_creation_rejects_a_foreign_tenant_workshop_assignment(): void
    {
        auth()->logout();

        $foreignTenant = Tenant::factory()->create();
        $foreignWorkshop = Branch::factory()->for($foreignTenant)->create([
            'is_workshop' => true,
        ]);

        $this->actAsCashier();

        $this->expectException(DomainException::class);

        app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            workshopId: $foreignWorkshop->id,
        );
    }

    private function actAsCashier(): void
    {
        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
    }

    public function test_order_creation_rejects_a_workshop_not_mapped_to_the_outlet(): void
    {
        $unmappedWorkshop = Branch::factory()->for($this->tenant)->create([
            'is_workshop' => true,
        ]);

        $this->expectException(DomainException::class);

        app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            workshopId: $unmappedWorkshop->id,
        );
    }
}
