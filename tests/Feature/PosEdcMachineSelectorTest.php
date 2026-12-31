<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\RecordPayment;
use App\Enums\PaymentMethod;
use App\Enums\ServiceUnit;
use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\EdcMachine;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * UAT-090 / SC-114: an active EDC machine configured for an outlet must be
 * selectable in the POS payment dialog and recorded on the payment.
 */
class PosEdcMachineSelectorTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    private static int $bankSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'POS-01']);
        $this->customer = Customer::factory()->for($this->tenant)->create(['name' => 'Budi Santoso', 'phone' => '081234567890']);
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'unit' => ServiceUnit::Kilogram,
            'price' => 7000,
        ]);
    }

    private function actAsCashier(): User
    {
        $user = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $user->branches()->attach($this->branch);

        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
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

        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        return $user;
    }

    private function bankAccount(?Tenant $tenant = null, string $code = '1050'): BankAccount
    {
        $tenant ??= $this->tenant;

        $coa = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => $code,
            'name' => 'Bank BCA',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);

        return BankAccount::query()->create([
            'tenant_id' => $tenant->getKey(),
            'coa_id' => $coa->getKey(),
            'bank_name' => 'BCA',
            'account_number' => 'ACC-'.$code,
            'holder_name' => 'Laundry Owner',
            'is_active' => true,
        ]);
    }

    private function edcMachine(string $terminalName, bool $isActive = true, ?Branch $branch = null, ?Tenant $tenant = null): EdcMachine
    {
        $tenant ??= $this->tenant;
        $branch ??= $this->branch;

        return EdcMachine::query()->create([
            'tenant_id' => $tenant->getKey(),
            'branch_id' => $branch->getKey(),
            'bank_account_id' => $this->bankAccount($tenant, 'EDC'.(++self::$bankSequence))->getKey(),
            'terminal_name' => $terminalName,
            'mdr_percent' => '1.50',
            'is_active' => $isActive,
        ]);
    }

    private function paymentMethod(string $code): TenantPaymentMethod
    {
        return TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', $code)
            ->firstOrFail();
    }

    public function test_pos_edc_payment_offers_only_active_machines_of_the_outlet_and_records_the_selected_machine(): void
    {
        $machine = $this->edcMachine('EDC Aktif Outlet');
        $this->edcMachine('EDC Nonaktif Outlet', isActive: false);

        $otherOutlet = Branch::factory()->for($this->tenant)->create(['code' => 'POS-02']);
        $this->edcMachine('EDC Outlet Lain', branch: $otherOutlet);

        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create(['code' => 'POS-99']);
        $this->edcMachine('EDC Tenant Lain', branch: $foreignBranch, tenant: $foreignTenant);

        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->call('selectManualPaymentMethod', (string) $this->paymentMethod('edc_debit')->getKey())
            ->assertSee('Mesin EDC')
            ->assertSee('EDC Aktif Outlet')
            ->assertDontSee('EDC Nonaktif Outlet')
            ->assertDontSee('EDC Outlet Lain')
            ->assertDontSee('EDC Tenant Lain')
            ->set('paymentLineEditorData.amount', '7000')
            ->set('paymentLineEditorData.edc_machine_id', (string) $machine->getKey())
            ->call('savePaymentLineEditor')
            ->assertHasNoErrors()
            ->assertSet('paymentLines.1.edc_machine_id', (string) $machine->getKey())
            ->set('paymentLines', [[
                'amount' => '7000',
                'method' => (string) $this->paymentMethod('edc_debit')->getKey(),
                'edc_machine_id' => (string) $machine->getKey(),
                'reference' => 'EDC-REF-1',
                'notes' => '',
            ]])
            ->set('paymentMode', 'full')
            ->call('createOrder')
            ->assertHasNoErrors();

        $payment = Payment::query()->sole();

        $this->assertSame(PaymentMethod::EdcDebit, $payment->method);
        $this->assertSame($machine->getKey(), $payment->edc_machine_id);
        $this->assertSame('EDC Aktif Outlet', $payment->edc_machine_snapshot['terminal_name'] ?? null);
        $this->assertSame('7000.00', Order::query()->sole()->paid_amount);
    }

    public function test_pos_edc_payment_requires_a_machine_when_the_outlet_has_an_active_one(): void
    {
        $this->edcMachine('EDC Aktif Outlet');
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->call('openPaymentModal')
            ->call('selectManualPaymentMethod', (string) $this->paymentMethod('edc_credit')->getKey())
            ->set('paymentLineEditorData.amount', '7000')
            ->call('savePaymentLineEditor')
            ->assertHasErrors('paymentLineEditorData.edc_machine_id');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_pos_edc_payment_still_works_without_a_machine_when_none_is_configured(): void
    {
        $this->actAsCashier();

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->getKey())
            ->call('addToCart', $this->service->getKey())
            ->set('paymentMode', 'full')
            ->set('paymentLines', [[
                'amount' => '7000',
                'method' => (string) $this->paymentMethod('edc_debit')->getKey(),
                'reference' => '',
                'notes' => '',
            ]])
            ->call('createOrder')
            ->assertHasNoErrors();

        $payment = Payment::query()->sole();
        $this->assertSame(PaymentMethod::EdcDebit, $payment->method);
        $this->assertNull($payment->edc_machine_id);
    }

    public function test_record_payment_rejects_inactive_foreign_and_non_edc_machines(): void
    {
        $inactive = $this->edcMachine('EDC Nonaktif Outlet', isActive: false);

        $otherOutlet = Branch::factory()->for($this->tenant)->create(['code' => 'POS-02']);
        $otherOutletMachine = $this->edcMachine('EDC Outlet Lain', branch: $otherOutlet);

        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create(['code' => 'POS-99']);
        $foreignMachine = $this->edcMachine('EDC Tenant Lain', branch: $foreignBranch, tenant: $foreignTenant);

        $active = $this->edcMachine('EDC Aktif Outlet');

        $cashier = $this->actAsCashier();

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => 1]],
        );

        foreach ([$inactive, $otherOutletMachine, $foreignMachine] as $machine) {
            try {
                app(RecordPayment::class)->handle(
                    order: $order,
                    amount: '1000',
                    method: PaymentMethod::EdcDebit,
                    user: $cashier,
                    edcMachineId: $machine->getKey(),
                );
                $this->fail('An inactive, other-outlet, or other-tenant EDC machine must be rejected.');
            } catch (DomainException) {
                $this->assertDatabaseCount('payments', 0);
            }
        }

        try {
            app(RecordPayment::class)->handle(
                order: $order,
                amount: '1000',
                method: PaymentMethod::Cash,
                user: $cashier,
                edcMachineId: $active->getKey(),
            );
            $this->fail('An EDC machine must not be attachable to a cash payment.');
        } catch (DomainException) {
            $this->assertDatabaseCount('payments', 0);
        }
    }

    public function test_order_page_balance_payment_records_the_selected_edc_machine(): void
    {
        $cashier = $this->actAsCashier();
        $machine = $this->edcMachine('EDC Aktif Outlet');

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => 1]],
        );

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('recordPayment', [
                'amount' => '7.000',
                'method' => $this->paymentMethod('edc_debit')->getKey(),
                'edc_machine_id' => $machine->getKey(),
                'idempotency_key' => 'edc-machine-1',
            ])
            ->assertNotified('Pembayaran dicatat');

        $payment = Payment::query()->sole();
        $this->assertSame($machine->getKey(), $payment->edc_machine_id);
        $this->assertSame('EDC Aktif Outlet', $payment->edc_machine_snapshot['terminal_name'] ?? null);
    }
}
