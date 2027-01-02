<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\GenerateFinancialReports;
use App\Actions\Accounting\ReverseOrderRevenue;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Actions\Analytics\GetBusinessPerformanceAnalytics;
use App\Actions\Dashboard\GetDashboardFinancialSummary;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\Journal;
use App\Models\MemberTier;
use App\Models\Order;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderDiscountAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_discount_posts_gross_revenue_and_contra_revenue_and_reconciles_reports(): void
    {
        [$tenant, $branch, $cashier, $customer, $service] = $this->makeOrderSetup();
        $service->update(['price' => '10000.00']);

        $tier = MemberTier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Silver',
            'price' => '0.00',
            'duration_days' => 30,
            'discount_percent' => '4.00',
            'is_active' => true,
        ]);

        CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 3]],
        );

        $this->assertSame('30000.00', $order->subtotal);
        $this->assertSame('1200.00', $order->discount);
        $this->assertSame('1200.00', $order->membership_discount);
        $this->assertSame('28800.00', $order->total);

        $revenueJournal = $this->journalFor($tenant->id, 'order', $order->id);

        $this->assertSame([
            '1100' => ['debit' => '28800.00', 'credit' => '0.00'],
            '4000' => ['debit' => '0.00', 'credit' => '30000.00'],
            '4050' => ['debit' => '1200.00', 'credit' => '0.00'],
        ], $this->journalEntriesByCode($revenueJournal));

        $payment = app(RecordPayment::class)->handle(
            order: $order,
            amount: '28800.00',
            method: PaymentMethod::Cash,
            user: $cashier,
        );

        $cashAccount = $branch->cashAccount()->firstOrFail();
        $paymentJournal = $this->journalFor($tenant->id, 'payment', $payment->id);

        $expectedPaymentEntries = [
            $cashAccount->code => ['debit' => '28800.00', 'credit' => '0.00'],
            '1100' => ['debit' => '0.00', 'credit' => '28800.00'],
        ];
        ksort($expectedPaymentEntries);

        $this->assertSame($expectedPaymentEntries, $this->journalEntriesByCode($paymentJournal));
        $this->assertSame('0.00', $order->fresh()->balanceDue());

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        $from = CarbonImmutable::today()->startOfDay();
        $to = CarbonImmutable::today()->endOfDay();

        $income = app(GenerateFinancialReports::class)->incomeStatement(
            $tenant->id,
            $from,
            $to,
            $branch->id,
        );

        $this->assertSame('30000.00', $income['gross_revenue']);
        $this->assertSame('1200.00', $income['sales_discount_total']);
        $this->assertSame('28800.00', $income['total_revenue']);

        $analytics = app(GetBusinessPerformanceAnalytics::class)->handle(
            $tenant->id,
            $from,
            $to,
            $branch->id,
        );

        $this->assertSame('30000.00', $analytics['summary']['gross_turnover']);
        $this->assertSame('1200.00', $analytics['summary']['discount_total']);
        $this->assertSame('28800.00', $analytics['summary']['turnover']);
        $this->assertSame('1200.00', $analytics['summary']['membership_discount_total']);

        $dashboard = app(GetDashboardFinancialSummary::class)->handle($owner);

        $this->assertSame('30000.00', $dashboard['monthly_gross_turnover']);
        $this->assertSame('1200.00', $dashboard['monthly_discount_total']);
        $this->assertSame('28800.00', $dashboard['monthly_turnover']);
    }

    public function test_cancelling_discounted_order_reverses_gross_revenue_discount_and_receivable(): void
    {
        [$tenant, $branch, $cashier, $customer, $service] = $this->makeOrderSetup();
        $service->update(['price' => '10000.00']);

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 3]],
            discount: '1200.00',
        );

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Cancelled,
            user: $owner,
            note: 'Pelanggan membatalkan pesanan.',
        );

        $reversal = $this->journalFor($tenant->id, 'order_cancellation', $order->id);

        $this->assertSame([
            '1100' => ['debit' => '0.00', 'credit' => '28800.00'],
            '4000' => ['debit' => '30000.00', 'credit' => '0.00'],
            '4050' => ['debit' => '0.00', 'credit' => '1200.00'],
        ], $this->journalEntriesByCode($reversal));
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }


    public function test_cancelling_legacy_discounted_order_reverses_the_original_posted_journal_exactly(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'subtotal' => '30000.00',
            'discount' => '1200.00',
            'total' => '28800.00',
        ]);

        $this->actingAs($owner);

        // Simulate the legacy journal posted before sales discounts received
        // their own contra-revenue line.
        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'order',
            referenceId: $order->id,
            description: 'Legacy revenue journal',
            entries: [
                ['account_code' => '1100', 'debit' => '28800.00', 'credit' => '0.00'],
                ['account_code' => '4000', 'debit' => '0.00', 'credit' => '28800.00'],
            ],
        );

        app(ReverseOrderRevenue::class)->handle($order, CarbonImmutable::now(), $owner->id);

        $reversal = $this->journalFor($tenant->id, 'order_cancellation', $order->id);

        $this->assertSame([
            '1100' => ['debit' => '0.00', 'credit' => '28800.00'],
            '4000' => ['debit' => '28800.00', 'credit' => '0.00'],
        ], $this->journalEntriesByCode($reversal));
    }

    private function makeOrderSetup(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => '7000.00']);

        $this->actingAs($cashier);

        return [$tenant, $branch, $cashier, $customer, $service];
    }

    private function journalFor(int $tenantId, string $referenceType, int $referenceId): Journal
    {
        return Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->with('entries.account')
            ->sole();
    }

    private function journalEntriesByCode(Journal $journal): array
    {
        return $journal->entries->mapWithKeys(fn ($entry): array => [
            $entry->account->code => [
                'debit' => $entry->debit,
                'credit' => $entry->credit,
            ],
        ])->sortKeys()->all();
    }
}
