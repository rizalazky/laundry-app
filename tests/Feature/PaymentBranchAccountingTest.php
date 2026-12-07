<?php

namespace Tests\\Feature;

use App\\Actions\\Accounting\\PostPaymentToAccounting;
use App\\Actions\\Orders\\CreateOrder;
use App\\Actions\\Orders\\RecordPayment;
use App\\Enums\\PaymentMethod;
use App\\Models\\Branch;
use App\\Models\\Customer;
use App\\Models\\Service;
use App\\Models\\Tenant;
use App\\Models\\User;
use DomainException;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Tests\\TestCase;

class PaymentBranchAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_posting_rejects_a_branch_that_does_not_match_its_order(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create();
        $otherOutlet = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($outlet);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => '7000.00']);

        $this->actingAs($cashier);

        $order = app(CreateOrder::class)->handle(
            branch: $outlet,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        $payment = app(RecordPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: PaymentMethod::Cash,
            user: $cashier,
        );

        DB::table('payments')
            ->where('id', $payment->id)
            ->update(['branch_id' => $otherOutlet->id]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cabang pembayaran tidak sesuai dengan cabang order.');

        app(PostPaymentToAccounting::class)->handle($payment->fresh());
    }
}
