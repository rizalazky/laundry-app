<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Enums\ServiceUnit;
use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerPhoneRequiredTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
    }

    private function grant(string $role, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pelanggan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }

    private function actAsManager(): User
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant('branch_manager', 'customers.view');
        $this->grant('branch_manager', 'customers.manage');

        Filament::setCurrentPanel('app');
        $this->actingAs($manager);
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        return $manager;
    }

    private function actAsCashier(): User
    {
        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);

        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $this->grant('cashier', $slug);
        }

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        return $cashier;
    }

    public function test_customer_form_requires_a_phone_number(): void
    {
        $this->actAsManager();

        Livewire::test(CreateCustomer::class)
            ->fillForm(['name' => 'Tanpa Nomor', 'phone' => null])
            ->call('create')
            ->assertHasFormErrors(['phone' => 'required']);

        $this->assertDatabaseMissing('customers', ['name' => 'Tanpa Nomor']);
    }

    public function test_customer_form_rejects_an_invalid_phone_number(): void
    {
        $this->actAsManager();

        foreach (['12345', '0274123456', '0812', 'bukan-nomor'] as $phone) {
            Livewire::test(CreateCustomer::class)
                ->fillForm(['name' => 'Nomor Sampah', 'phone' => $phone])
                ->call('create')
                ->assertHasFormErrors(['phone']);
        }

        $this->assertDatabaseMissing('customers', ['name' => 'Nomor Sampah']);
    }

    public function test_customer_form_normalizes_local_and_international_formats(): void
    {
        $this->actAsManager();

        Livewire::test(CreateCustomer::class)
            ->fillForm(['name' => 'Format Lokal', 'phone' => '0812-3456-7890'])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::test(CreateCustomer::class)
            ->fillForm(['name' => 'Format Internasional', 'phone' => '+62 813 4567 8901'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('customers', ['name' => 'Format Lokal', 'phone' => '6281234567890']);
        $this->assertDatabaseHas('customers', ['name' => 'Format Internasional', 'phone' => '6281345678901']);
    }

    public function test_editing_a_legacy_customer_without_a_phone_requires_filling_it(): void
    {
        $legacy = Customer::factory()->for($this->tenant)->create([
            'name' => 'Pelanggan Lama',
            'phone' => null,
        ]);

        $this->actAsManager();

        Livewire::test(EditCustomer::class, ['record' => $legacy->getRouteKey()])
            ->fillForm(['name' => 'Pelanggan Lama Diubah', 'phone' => null])
            ->call('save')
            ->assertHasFormErrors(['phone']);

        $this->assertSame('Pelanggan Lama', $legacy->fresh()->name);

        Livewire::test(EditCustomer::class, ['record' => $legacy->getRouteKey()])
            ->fillForm(['name' => 'Pelanggan Lama Diubah', 'phone' => '081298765432'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('6281298765432', $legacy->fresh()->phone);
    }

    public function test_customer_list_marks_customers_without_a_phone(): void
    {
        Customer::factory()->for($this->tenant)->create([
            'name' => 'Belum Ada Nomor',
            'phone' => null,
        ]);

        $this->actAsManager();

        Livewire::test(ListCustomers::class)
            ->assertSee('Belum Ada Nomor')
            ->assertSee('Nomor HP belum diisi');
    }

    public function test_pos_quick_add_customer_requires_a_valid_phone(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('createCustomerOption', ['name' => 'Walk In Tanpa Nomor'])
            ->assertHasErrors(['phone']);

        Livewire::test(PointOfSale::class)
            ->call('createCustomerOption', ['name' => 'Walk In Nomor Sampah', 'phone' => '123'])
            ->assertHasErrors(['phone']);

        $this->assertDatabaseMissing('customers', ['name' => 'Walk In Tanpa Nomor']);
        $this->assertDatabaseMissing('customers', ['name' => 'Walk In Nomor Sampah']);
    }

    public function test_pos_order_is_blocked_until_a_legacy_customer_phone_is_completed(): void
    {
        $legacy = Customer::factory()->for($this->tenant)->create([
            'name' => 'Pelanggan Lama POS',
            'phone' => null,
        ]);
        $service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'unit' => ServiceUnit::Kilogram,
            'price' => 7000,
        ]);

        $this->actAsCashier();

        $page = Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $legacy->id)
            ->assertSee('Nomor HP belum diisi')
            ->call('addToCart', $service->id)
            ->call('createOrder')
            ->assertHasErrors(['customerPhone']);

        $this->assertDatabaseCount('orders', 0);

        $page->set('customerPhone', '0812-3456-7890')
            ->call('saveCustomerPhone')
            ->assertHasNoErrors()
            ->call('createOrder')
            ->assertHasNoErrors();

        $this->assertSame('6281234567890', $legacy->fresh()->phone);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_create_order_action_rejects_a_customer_without_a_valid_phone(): void
    {
        $service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'unit' => ServiceUnit::Kilogram,
            'price' => 7000,
        ]);
        $cashier = $this->actAsCashier();

        foreach ([null, '12345'] as $phone) {
            $legacy = Customer::factory()->for($this->tenant)->create(['phone' => $phone]);

            try {
                app(CreateOrder::class)->handle(
                    branch: $this->branch,
                    user: $cashier,
                    customerId: $legacy->getKey(),
                    items: [['service_id' => $service->getKey(), 'quantity' => 1]],
                );
                $this->fail('CreateOrder should reject a customer without a valid phone number.');
            } catch (DomainException $exception) {
                $this->assertSame(
                    'Nomor HP pelanggan wajib dilengkapi sebelum membuat pesanan, agar invoice dapat dikirim via WhatsApp.',
                    $exception->getMessage(),
                );
            }
        }

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pos_save_customer_phone_cannot_overwrite_a_valid_phone(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create([
            'name' => 'Nomor Sudah Valid',
            'phone' => '081234567890',
        ]);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $customer->id)
            ->set('customerPhone', '081398765432')
            ->call('saveCustomerPhone')
            ->assertHasErrors(['customerPhone']);

        $this->assertSame('6281234567890', $customer->fresh()->phone);
    }
}
