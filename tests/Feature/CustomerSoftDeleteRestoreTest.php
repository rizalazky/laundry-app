<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\ManageOrderCancellationRequest;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Support\OrderWhatsAppLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * UAT-073: customer removal stays a soft delete (no active/inactive status),
 * but history must stay readable and the delete must be reversible.
 */
class CustomerSoftDeleteRestoreTest extends TestCase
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

    private function grant(string $role, string $slug, ?Tenant $tenant = null): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pelanggan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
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

    private function makeCustomerWithOrder(string $name = 'Pelanggan Riwayat', string $phone = '081234567890'): array
    {
        $customer = Customer::factory()->for($this->tenant)->create([
            'name' => $name,
            'phone' => $phone,
        ]);
        $order = Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
        ]);

        return [$customer, $order];
    }

    public function test_deleted_customer_stays_readable_on_order_history_receipt_and_whatsapp_link(): void
    {
        [$customer, $order] = $this->makeCustomerWithOrder();
        $customer->delete();

        $freshOrder = Order::query()->findOrFail($order->id);
        $this->assertSame('Pelanggan Riwayat', $freshOrder->customer?->name);
        $this->assertSame('6281234567890', $freshOrder->customer?->phone);

        $url = OrderWhatsAppLink::messageUrl($freshOrder);
        $this->assertNotNull($url);
        $this->assertStringStartsWith('https://wa.me/6281234567890', $url);

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);
        $this->grant('cashier', 'orders.view');

        $this->actingAs($cashier)
            ->get(route('orders.receipt', $order))
            ->assertOk()
            ->assertSee('Pelanggan Riwayat')
            ->assertSee('6281234567890')
            ->assertDontSee('Pelanggan Dihapus');
    }

    public function test_deleted_customer_is_not_offered_for_new_orders(): void
    {
        [$customer] = $this->makeCustomerWithOrder();
        $customer->delete();

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);
        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $this->grant('cashier', $slug);
        }

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
        Filament::bootCurrentPanel();

        $page = Livewire::test(PointOfSale::class);
        $this->assertFalse(
            $page->instance()->customerCatalog()->contains('id', $customer->id),
            'Deleted customer must not appear in the POS catalog.',
        );
    }

    public function test_manager_can_restore_deleted_customer_from_customer_list(): void
    {
        [$customer] = $this->makeCustomerWithOrder();
        $customer->delete();

        $this->actAsManager();

        Livewire::test(ListCustomers::class)
            ->filterTable('trashed', true)
            ->assertCanSeeTableRecords([$customer])
            ->callTableAction('restore', $customer)
            ->assertHasNoTableActionErrors();

        $this->assertNull(Customer::withTrashed()->findOrFail($customer->id)->deleted_at);
        $this->assertNotNull(Customer::query()->find($customer->id));
    }

    public function test_restore_is_rejected_with_a_clear_message_when_phone_was_reused(): void
    {
        [$customer] = $this->makeCustomerWithOrder();
        $customer->delete();

        Customer::factory()->for($this->tenant)->create([
            'name' => 'Pelanggan Pengganti',
            'phone' => '081234567890',
        ]);

        try {
            Customer::withTrashed()->findOrFail($customer->id)->restore();
            $this->fail('Restore with a reused phone number must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'sudah digunakan oleh pelanggan lain',
                collect($exception->errors())->flatten()->implode(' '),
            );
        }

        $this->assertNotNull(Customer::withTrashed()->findOrFail($customer->id)->deleted_at);
    }

    public function test_cashier_cannot_delete_or_restore_customers(): void
    {
        [$customer] = $this->makeCustomerWithOrder();

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->grant('cashier', 'customers.view');
        $this->grant('cashier', 'customers.manage');

        $this->assertFalse($cashier->can('delete', $customer));

        $customer->delete();
        $this->assertFalse($cashier->can('restore', $customer));
    }

    public function test_restore_policy_is_tenant_scoped(): void
    {
        $otherTenant = Tenant::factory()->create(['max_branches' => 3]);
        $foreignCustomer = Customer::factory()->for($otherTenant)->create([
            'name' => 'Pelanggan Tenant Lain',
            'phone' => '081299988877',
        ]);
        $foreignCustomer->delete();

        $manager = $this->actAsManager();

        $this->assertFalse($manager->can('restore', $foreignCustomer));
    }

    /**
     * Serasi's scenario (2026-12-31): wrong phone number checked out as an
     * unpaid order, customer deleted before that order is cancelled. The
     * order must not auto-cancel, its receivable must not vanish, and the
     * manual cancellation must still work with a balanced reversal journal.
     */
    public function test_unpaid_order_of_deleted_customer_stays_cancellable_with_balanced_journal(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create([
            'name' => 'Salah Nomor',
            'phone' => '081200001111',
        ]);
        $service = Service::factory()->for($this->tenant)->create(['price' => 7000]);

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);
        $this->grant('cashier', 'orders.cancel.request');

        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);

        // Customer deleted before the unpaid order is cancelled.
        $customer->delete();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Received, $fresh->status, 'Deleting the customer must not auto-cancel the order.');
        $this->assertSame(PaymentStatus::Unpaid, $fresh->payment_status);
        $this->assertSame('Salah Nomor', $fresh->customer?->name);

        // Receivable/revenue journal from checkout is still there.
        $entriesBefore = JournalEntry::query()
            ->whereHas('journal', fn ($query) => $query
                ->where('reference_type', 'order')
                ->where('reference_id', $order->id))
            ->get();
        $this->assertNotEmpty($entriesBefore);
        $this->assertEqualsWithDelta(
            (float) $entriesBefore->sum('debit'),
            (float) $entriesBefore->sum('credit'),
            0.01,
        );

        // Manual cancellation still works end to end.
        $request = app(ManageOrderCancellationRequest::class)->request(
            $fresh,
            'Nomor HP pelanggan salah input.',
            $cashier,
        );

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant('branch_manager', 'orders.cancel');

        app(ManageOrderCancellationRequest::class)->approve($request, $manager);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);

        // Reversal offsets revenue/receivable: per account, debit == credit.
        $entriesAfter = JournalEntry::query()
            ->whereHas('journal', fn ($query) => $query
                ->whereIn('reference_type', ['order', 'order_cancellation'])
                ->where('reference_id', $order->id))
            ->get()
            ->groupBy('coa_id');
        foreach ($entriesAfter as $accountEntries) {
            $this->assertEqualsWithDelta(
                (float) $accountEntries->sum('debit'),
                (float) $accountEntries->sum('credit'),
                0.01,
                'Cancelled unpaid order must leave no negative revenue or receivable.',
            );
        }

        // And the customer can still be restored afterwards.
        $this->assertTrue(Customer::withTrashed()->findOrFail($customer->id)->restore());
        $this->assertNull(Customer::withTrashed()->findOrFail($customer->id)->deleted_at);
    }
}
