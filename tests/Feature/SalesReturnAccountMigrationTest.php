<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesReturnAccountMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_backfills_gross_paid_amount_for_orders_refunded_before_sales_returns(): void
    {
        // Legacy semantics: a refund reduced paid_amount (stored net) and moved
        // payment_status backward. New semantics: paid_amount is gross and a
        // refund never reopens a balance due, so the migration must rebuild
        // paid_amount/status from the non-refund payment ledger. Otherwise
        // netPaidAmount() would subtract the same refund twice.
        $partiallyRefunded = $this->legacyOrder(
            total: '30000.00',
            payments: [['payment', '30000.00'], ['refund', '5000.00']],
            legacyPaidAmount: '25000.00',
            legacyStatus: PaymentStatus::Partial,
        );
        $fullyRefunded = $this->legacyOrder(
            total: '30000.00',
            payments: [['payment', '30000.00'], ['refund', '30000.00']],
            legacyPaidAmount: '0.00',
            legacyStatus: PaymentStatus::Unpaid,
        );
        $downPaymentRefunded = $this->legacyOrder(
            total: '30000.00',
            payments: [['payment', '20000.00'], ['refund', '20000.00']],
            legacyPaidAmount: '0.00',
            legacyStatus: PaymentStatus::Unpaid,
        );
        $neverRefunded = $this->legacyOrder(
            total: '30000.00',
            payments: [['payment', '10000.00']],
            legacyPaidAmount: '10000.00',
            legacyStatus: PaymentStatus::Partial,
        );

        $migration = require database_path(
            'migrations/2026_12_31_000001_add_sales_return_account.php'
        );
        $migration->up();

        $this->assertSame('30000.00', $partiallyRefunded->fresh()->paid_amount);
        $this->assertSame(PaymentStatus::Paid, $partiallyRefunded->fresh()->payment_status);
        $this->assertSame('0.00', $partiallyRefunded->fresh()->balanceDue());
        $this->assertSame('25000.00', $partiallyRefunded->fresh()->netPaidAmount());

        $this->assertSame('30000.00', $fullyRefunded->fresh()->paid_amount);
        $this->assertSame(PaymentStatus::Paid, $fullyRefunded->fresh()->payment_status);
        $this->assertSame('0.00', $fullyRefunded->fresh()->netPaidAmount());

        $this->assertSame('20000.00', $downPaymentRefunded->fresh()->paid_amount);
        $this->assertSame(PaymentStatus::Partial, $downPaymentRefunded->fresh()->payment_status);
        $this->assertSame('0.00', $downPaymentRefunded->fresh()->netPaidAmount());

        // Orders without any refund keep their stored values untouched.
        $this->assertSame('10000.00', $neverRefunded->fresh()->paid_amount);
        $this->assertSame(PaymentStatus::Partial, $neverRefunded->fresh()->payment_status);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $payments
     */
    private function legacyOrder(
        string $total,
        array $payments,
        string $legacyPaidAmount,
        PaymentStatus $legacyStatus,
    ): Order {
        $order = Order::factory()->create(['total' => $total]);

        foreach ($payments as [$type, $amount]) {
            Payment::factory()->create([
                'order_id' => $order->id,
                'type' => PaymentType::from($type),
                'amount' => $amount,
            ]);
        }

        DB::table('orders')->where('id', $order->id)->update([
            'paid_amount' => $legacyPaidAmount,
            'payment_status' => $legacyStatus->value,
        ]);

        return $order;
    }
}
