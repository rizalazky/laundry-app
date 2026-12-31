<?php

namespace Tests\Feature;

use App\Actions\Orders\RecordPayment;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Payment;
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

class Fin005PaymentBoundariesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    private User $cashier;

    private TenantPaymentMethod $cashMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create([
            'code' => 'PUSAT',
            'name' => 'Outlet Pusat',
        ]);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 100000,
        ]);

        $this->cashier = User::factory()
            ->for($this->tenant)
            ->withRole('cashier')
            ->create();

        $this->cashier->branches()->attach($this->branch);

        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );

            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->getKey(),
                'role' => 'cashier',
                'permission_id' => $permission->getKey(),
            ]);
        }

        $this->cashMethod = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'cash')
            ->where('is_active', true)
            ->sole();
    }

    private function actAsCashier(): void
    {
        $this->actingAs($this->cashier);

        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
    }

    private function makeOrder(): Order
    {
        return Order::factory()->for($this->tenant)->for($this->branch)->for($this->customer)->create([
            'created_by' => $this->cashier->getKey(),
            'subtotal' => 100000,
            'discount' => 0,
            'total' => 100000,
            'paid_amount' => 0,
            'payment_status' => PaymentStatus::Unpaid,
        ]);
    }

    private function record(Order $order, string $amount, ?string $key = null): Payment
    {
        return app(RecordPayment::class)->handle(
            order: $order,
            amount: $amount,
            method: $this->cashMethod,
            user: $this->cashier,
            idempotencyKey: $key,
        );
    }

    private function paymentJournal(Payment $payment): Journal
    {
        return Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->where('reference_id', $payment->getKey())
            ->sole();
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function journalLines(Journal $journal): array
    {
        $lines = $journal->entries()
            ->with('account')
            ->get()
            ->mapWithKeys(fn (JournalEntry $entry): array => [
                $entry->account->code => [
                    number_format((float) $entry->debit, 2, '.', ''),
                    number_format((float) $entry->credit, 2, '.', ''),
                ],
            ])
            ->all();

        ksort($lines);

        return $lines;
    }

    public function test_fin_005_accepts_partial_payment_then_settles_remaining_balance(): void
    {
        $order = $this->makeOrder();

        $firstPayment = $this->record($order, '40000.00', 'fin005-partial-1');

        $order->refresh();

        $this->assertSame(PaymentStatus::Partial, $order->payment_status);
        $this->assertSame('40000.00', (string) $order->paid_amount);
        $this->assertSame('60000.00', $order->balanceDue());
        $this->assertSame('40000.00', (string) $firstPayment->amount);
        $this->assertSame([
            '1100' => ['0.00', '40000.00'],
            'CASH-'.$this->branch->getKey() => ['40000.00', '0.00'],
        ], $this->journalLines($this->paymentJournal($firstPayment)));

        $secondPayment = $this->record($order, '60000.00', 'fin005-partial-2');

        $order->refresh();

        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('100000.00', (string) $order->paid_amount);
        $this->assertSame('0.00', $order->balanceDue());
        $this->assertSame(2, $order->payments()->count());
        $this->assertSame([
            '1100' => ['0.00', '60000.00'],
            'CASH-'.$this->branch->getKey() => ['60000.00', '0.00'],
        ], $this->journalLines($this->paymentJournal($secondPayment)));

        $this->assertSame(2, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->count());

        $paymentEntries = JournalEntry::query()
            ->whereIn('journal_id', [$this->paymentJournal($firstPayment)->getKey(), $this->paymentJournal($secondPayment)->getKey()])
            ->with('account')
            ->get();

        $this->assertSame('100000.00', number_format((float) $paymentEntries
            ->filter(fn (JournalEntry $entry): bool => $entry->account->code === 'CASH-'.$this->branch->getKey())
            ->sum('debit'), 2, '.', ''));

        $this->assertSame('100000.00', number_format((float) $paymentEntries
            ->filter(fn (JournalEntry $entry): bool => $entry->account->code === '1100')
            ->sum('credit'), 2, '.', ''));
    }

    public function test_fin_005_accepts_exact_payment_and_marks_order_paid(): void
    {
        $order = $this->makeOrder();

        $payment = $this->record($order, '100000.00', 'fin005-exact');

        $order->refresh();

        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('100000.00', (string) $order->paid_amount);
        $this->assertSame('0.00', $order->balanceDue());
        $this->assertSame(1, $order->payments()->count());
        $this->assertSame([
            '1100' => ['0.00', '100000.00'],
            'CASH-'.$this->branch->getKey() => ['100000.00', '0.00'],
        ], $this->journalLines($this->paymentJournal($payment)));
    }

    public function test_fin_005_filament_5_payment_action_clamps_amount_to_outstanding_when_input_exceeds_it(): void
    {
        $order = $this->makeOrder();

        $this->actAsCashier();

        // UAT-042/UAT-083: the prefilled amount must show the full
        // thousand-separated balance ("100.000"), not just the leading
        // digit group ("100") produced by re-formatting an already
        // formatted string as a float.
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('recordPayment')
            ->assertSet('mountedActions.0.data.amount', '100.000')
            ->set('mountedActions.0.data.amount', '125.000')
            ->assertSet('mountedActions.0.data.amount', '100.000')
            ->set('mountedActions.0.data.amount', '75.000')
            ->assertSet('mountedActions.0.data.amount', '75.000');
    }

    public function test_fin_005_filament_5_action_caps_overlimit_amount_to_outstanding_before_posting(): void
    {
        $order = $this->makeOrder();

        $this->actAsCashier();

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionExists('recordPayment')
            ->callAction('recordPayment', [
                'amount' => '100001',
                'method' => $this->cashMethod->getKey(),
                'idempotency_key' => 'fin005-filament-overpayment',
            ])
            ->assertHasNoFormErrors();

        $payment = Payment::query()->where('order_id', $order->getKey())->sole();
        $this->assertSame('100000.00', (string) $payment->amount);
        $this->assertSame(1, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->count());

        $order->refresh();

        $this->assertSame('100000.00', (string) $order->paid_amount);
        $this->assertSame('0.00', $order->balanceDue());
    }

    public function test_fin_005_rejects_overpayment_without_creating_payment_or_payment_journal(): void
    {
        $order = $this->makeOrder();

        try {
            $this->record($order, '100001.00', 'fin005-overpayment');
            $this->fail('Overpayment should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('melebihi sisa tagihan', $exception->getMessage());
        }

        $this->assertSame(0, Payment::query()->where('order_id', $order->getKey())->count());
        $this->assertSame(0, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->count());

        $order->refresh();

        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame('0.00', (string) $order->paid_amount);
        $this->assertSame('100000.00', $order->balanceDue());
    }

    public function test_fin_005_rejects_zero_and_negative_amounts_without_ledger_side_effects(): void
    {
        $order = $this->makeOrder();

        foreach (['0.00', '-1.00'] as $index => $amount) {
            try {
                $this->record($order, $amount, 'fin005-invalid-'.$index);
                $this->fail("Amount {$amount} should be rejected.");
            } catch (DomainException $exception) {
                $this->assertStringContainsString('Nominal harus lebih dari 0', $exception->getMessage());
            }
        }

        $this->assertSame(0, Payment::query()->where('order_id', $order->getKey())->count());
        $this->assertSame(0, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->count());
    }

    public function test_fin_005_rejects_partial_payment_when_tenant_setting_disables_it(): void
    {
        $this->tenant->updateGeneralSettings(['allow_partial_payment' => false]);
        $order = $this->makeOrder();

        try {
            $this->record($order, '40000.00', 'fin005-partial-disabled');
            $this->fail('Partial payment should be rejected when disabled.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Pembayaran sebagian dinonaktifkan', $exception->getMessage());
        }

        $this->assertSame(0, Payment::query()->where('order_id', $order->getKey())->count());
        $this->assertSame(0, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->count());

        $order->refresh();

        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame('100000.00', $order->balanceDue());
    }
}
