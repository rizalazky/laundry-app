<?php

namespace Tests\Feature;

use App\Actions\MassInvoices\CreateManualMassInvoice;
use App\Filament\App\Resources\MassInvoices\Pages\ListMassInvoices;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\MassInvoice;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ManualMassInvoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creates_manual_invoice_from_selected_orders(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $first = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'order_date' => '2027-01-02 10:00:00',
            'total' => '50000.00',
            'paid_amount' => '10000.00',
            'payment_status' => 'partial',
        ]);
        $second = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'order_date' => '2027-01-05 10:00:00',
            'total' => '30000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);
        // Not selected: must stay out of the invoice.
        Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '9000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        $this->actingAs($owner);

        $invoice = app(CreateManualMassInvoice::class)->handle($owner, $customer->id, [$first->id, $second->id]);

        $this->assertNull($invoice->mass_invoice_schedule_id);
        $this->assertSame('70000.00', (string) $invoice->total_amount);
        $this->assertSame('manual', $invoice->trigger_type);
        $this->assertSame('issued', $invoice->status);
        $this->assertSame('2027-01-02', $invoice->billing_period_start->toDateString());
        $this->assertSame('2027-01-05', $invoice->billing_period_end->toDateString());
        $this->assertDatabaseHas('mass_invoice_items', [
            'mass_invoice_id' => $invoice->id,
            'order_id' => $first->id,
            'balance_snapshot' => '40000.00',
        ]);
        $this->assertDatabaseHas('mass_invoice_items', [
            'mass_invoice_id' => $invoice->id,
            'order_id' => $second->id,
            'balance_snapshot' => '30000.00',
        ]);
        $this->assertSame(2, $invoice->items()->count());
    }

    public function test_order_already_invoiced_cannot_be_selected_again(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '12000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        $this->actingAs($owner);
        $creator = app(CreateManualMassInvoice::class);
        $creator->handle($owner, $customer->id, [$order->id]);

        try {
            $creator->handle($owner, $customer->id, [$order->id]);
            $this->fail('An already invoiced order must be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('sudah masuk faktur', $exception->getMessage());
        }

        $this->assertSame(1, MassInvoice::query()->count());
    }

    public function test_paid_cancelled_foreign_and_other_customer_orders_are_rejected(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $otherCustomer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $paid = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '10000.00',
            'paid_amount' => '10000.00',
            'payment_status' => 'paid',
        ]);
        $cancelled = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'status' => 'cancelled',
            'total' => '10000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);
        $otherCustomersOrder = Order::factory()->for($branch)->create([
            'customer_id' => $otherCustomer->id,
            'total' => '10000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $foreignCustomer = Customer::factory()->for($foreignTenant)->create();
        $foreignOrder = Order::factory()->for($foreignBranch)->create([
            'customer_id' => $foreignCustomer->id,
            'total' => '10000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        $this->actingAs($owner);
        $creator = app(CreateManualMassInvoice::class);

        foreach ([$paid->id, $cancelled->id, $otherCustomersOrder->id, $foreignOrder->id] as $orderId) {
            try {
                $creator->handle($owner, $customer->id, [$orderId]);
                $this->fail("Order {$orderId} must be rejected.");
            } catch (DomainException) {
                // expected
            }
        }

        try {
            $creator->handle($owner, $customer->id, []);
            $this->fail('Empty selection must be rejected.');
        } catch (DomainException) {
            // expected
        }

        $this->assertSame(0, MassInvoice::query()->count());
    }

    public function test_non_owner_cannot_create_manual_invoice(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $order = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '10000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        $this->actingAs($cashier);

        $this->expectException(DomainException::class);
        app(CreateManualMassInvoice::class)->handle($cashier, $customer->id, [$order->id]);
    }

    public function test_owner_creates_manual_invoice_from_history_list_header_action(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '25000.00',
            'paid_amount' => '5000.00',
            'payment_status' => 'partial',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(ListMassInvoices::class)
            ->mountAction('createManualInvoice')
            ->assertHasNoActionErrors()
            ->setActionData([
                'customer_id' => $customer->id,
                'order_ids' => [$order->id],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $invoice = MassInvoice::query()->sole();
        $this->assertSame('20000.00', (string) $invoice->total_amount);
        $this->assertNull($invoice->mass_invoice_schedule_id);

        Livewire::test(ListMassInvoices::class)
            ->assertSee($invoice->invoice_no)
            ->assertSee('Belum Lunas');
    }

    public function test_invoice_payment_status_reflects_order_payments_after_issue(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = Order::factory()->for($branch)->create([
            'customer_id' => $customer->id,
            'total' => '50000.00',
            'paid_amount' => '10000.00',
            'payment_status' => 'partial',
        ]);

        $this->actingAs($owner);
        $invoice = app(CreateManualMassInvoice::class)->handle($owner, $customer->id, [$order->id]);

        $this->assertSame('unpaid', $invoice->fresh()->paymentStatus());

        $order->forceFill(['paid_amount' => '30000.00'])->save();
        $this->assertSame('partial', $invoice->fresh()->paymentStatus());

        $order->forceFill(['paid_amount' => '50000.00', 'payment_status' => 'paid'])->save();
        $this->assertSame('paid', $invoice->fresh()->paymentStatus());
    }
}
