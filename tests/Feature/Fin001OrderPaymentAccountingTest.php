<?php

namespace Tests\Feature;

use App\Actions\Orders\RecordPayment;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\Orders\Pages\CreateOrder;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class Fin001OrderPaymentAccountingTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create([
            'code' => 'PUSAT',
            'name' => 'Outlet Pusat',
        ]);
        $this->customer = Customer::factory()->for($this->tenant)->create([
            'name' => 'FIN-001 Customer',
        ]);
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 10000,
        ]);
    }

    private function cashier(): User
    {
        $cashier = User::factory()
            ->for($this->tenant)
            ->withRole('cashier')
            ->create();

        $cashier->branches()->attach($this->branch);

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

        return $cashier;
    }

    private function actAsCashier(User $cashier): void
    {
        $this->actingAs($cashier);

        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private function journalLines(Journal $journal): array
    {
        $lines = $journal->entries()
            ->with('account')
            ->get()
            ->mapWithKeys(fn (JournalEntry $entry): array => [
                $entry->account->code => [
                    (string) $entry->debit,
                    (string) $entry->credit,
                ],
            ])
            ->all();

        ksort($lines);

        return $lines;
    }

    public function test_fin_001_creates_revenue_and_cash_payment_journals_once_and_updates_ledger(): void
    {
        $cashier = $this->cashier();
        $this->actAsCashier($cashier);

        // Step 1: create a 3 kg order at Rp10,000/kg with no discount.
        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->getKey(),
                'items' => [[
                    'service_id' => $this->service->getKey(),
                    'quantity' => '3',
                ]],
                'discount' => '0',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->sole();

        $this->assertSame('30000.00', (string) $order->subtotal);
        $this->assertSame('0.00', (string) $order->discount);
        $this->assertSame('30000.00', (string) $order->total);
        $this->assertSame('Cuci Kiloan', $order->items()->sole()->service_name);
        $this->assertSame('3.00', (string) $order->items()->sole()->quantity);
        $this->assertSame('10000.00', (string) $order->items()->sole()->unit_price);
        $this->assertSame('30000.00', (string) $order->items()->sole()->subtotal);

        // Revenue is recognized when the order is created, before payment.
        $revenueJournal = Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->sole();

        $this->assertSame([
            '1100' => ['30000.00', '0.00'],
            '4000' => ['0.00', '30000.00'],
        ], $this->journalLines($revenueJournal));

        $this->assertEquals(
            $revenueJournal->entries()->sum('debit'),
            $revenueJournal->entries()->sum('credit'),
        );

        // Step 2: record the full cash payment from the Filament 5 order page.
        $cashMethod = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'cash')
            ->where('is_active', true)
            ->sole();

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('recordPayment', [
                'amount' => '30.000',
                'method' => $cashMethod->getKey(),
                'idempotency_key' => 'fin001-cash-payment',
            ])
            ->assertNotified('Pembayaran dicatat');

        $order->refresh();
        $payment = $order->payments()->sole();

        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('30000.00', (string) $order->paid_amount);
        $this->assertSame('0.00', (string) $order->balanceDue());
        $this->assertSame('30000.00', (string) $payment->amount);
        $this->assertSame(PaymentMethod::Cash, $payment->method);

        $paymentJournal = Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->where('reference_id', $payment->getKey())
            ->sole();

        $cashCode = 'CASH-'.$this->branch->getKey();

        $this->assertSame([
            '1100' => ['0.00', '30000.00'],
            $cashCode => ['30000.00', '0.00'],
        ], $this->journalLines($paymentJournal));

        $this->assertEquals(
            $paymentJournal->entries()->sum('debit'),
            $paymentJournal->entries()->sum('credit'),
        );

        // The two journals together must produce the expected General Ledger delta.
        $ledgerEntries = JournalEntry::query()
            ->whereIn('journal_id', [$revenueJournal->getKey(), $paymentJournal->getKey()])
            ->with('account')
            ->get();

        $cashEntries = $ledgerEntries->filter(fn (JournalEntry $entry): bool => $entry->account->code === $cashCode);
        $receivableEntries = $ledgerEntries->filter(fn (JournalEntry $entry): bool => $entry->account->code === '1100');
        $revenueEntries = $ledgerEntries->filter(fn (JournalEntry $entry): bool => $entry->account->code === '4000');

        $this->assertSame('30000.00', number_format((float) $cashEntries->sum('debit'), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $cashEntries->sum('credit'), 2, '.', ''));
        $this->assertSame('30000.00', number_format((float) $receivableEntries->sum('debit'), 2, '.', ''));
        $this->assertSame('30000.00', number_format((float) $receivableEntries->sum('credit'), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $revenueEntries->sum('debit'), 2, '.', ''));
        $this->assertSame('30000.00', number_format((float) $revenueEntries->sum('credit'), 2, '.', ''));

        $this->assertSame(2, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->whereIn('reference_type', ['order', 'payment'])
            ->count());

        // Replaying the same payment request must return the original ledger row
        // and must not create another payment or duplicate either journal.
        $replayedPayment = app(RecordPayment::class)->handle(
            order: $order,
            amount: '30000',
            method: PaymentMethod::Cash,
            user: $cashier,
            idempotencyKey: 'fin001-cash-payment',
        );

        $this->assertSame($payment->getKey(), $replayedPayment->getKey());
        $this->assertSame(1, $order->payments()->count());
        $this->assertSame(2, Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->whereIn('reference_type', ['order', 'payment'])
            ->count());
    }
}
