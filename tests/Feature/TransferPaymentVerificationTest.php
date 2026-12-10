<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\RejectTransferPayment;
use App\Actions\Orders\SubmitTransferPayment;
use App\Actions\Orders\VerifyTransferPayment;
use App\Enums\PaymentMethod;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferPaymentVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_is_auto_approved_and_posted_to_selected_bank_coa_by_default(): void
    {
        [$tenant, , $cashier, $order, $transferMethod, $bankAccount, $bankCoa] = $this->makeSetup(requireVerification: false);

        $this->assertFalse($tenant->requiresTransferPaymentVerification());

        $submission = app(SubmitTransferPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: $transferMethod,
            bankAccountId: (int) $bankAccount->getKey(),
            user: $cashier,
            reference: 'TRF-AUTO-001',
            idempotencyKey: 'transfer-auto-001',
        );

        $this->assertSame(TransferPaymentSubmission::STATUS_VERIFIED, $submission->status);
        $this->assertNull($submission->verified_by);
        $this->assertNotNull($submission->verified_at);
        $this->assertNotNull($submission->payment_id);
        $this->assertSame('7000.00', $order->fresh()->paid_amount);

        $this->assertDatabaseHas('payments', [
            'id' => $submission->payment_id,
            'order_id' => $order->getKey(),
            'bank_account_id' => $bankAccount->getKey(),
            'bank_coa_id' => $bankCoa->getKey(),
            'reference' => 'TRF-AUTO-001',
        ]);

        $journal = Journal::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('reference_type', 'payment')
            ->where('reference_id', $submission->payment_id)
            ->with('entries')
            ->sole();

        $this->assertSame('7000.00', $journal->entries->firstWhere('coa_id', $bankCoa->getKey())->debit);
    }

    public function test_transfer_submission_does_not_post_payment_until_owner_verifies_it(): void
    {
        [$tenant, $branch, $cashier, $order, $transferMethod, $bankAccount, $bankCoa] = $this->makeSetup();

        $submission = app(SubmitTransferPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: $transferMethod,
            bankAccountId: (int) $bankAccount->getKey(),
            user: $cashier,
            reference: 'TRF-001',
            notes: 'Transfer DP pelanggan',
            idempotencyKey: 'transfer-pending-001',
        );

        $this->assertSame(TransferPaymentSubmission::STATUS_PENDING, $submission->status);
        $this->assertSame('0.00', $order->fresh()->paid_amount);
        $this->assertDatabaseMissing('payments', ['order_id' => $order->getKey()]);
        $this->assertDatabaseMissing('journals', [
            'tenant_id' => $tenant->getKey(),
            'reference_type' => 'payment',
        ]);

        // The bank account's COA mapping may be edited after submission.
        // Verification must still post to the COA selected when the transfer was submitted.
        $replacementCoa = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => '1051',
            'name' => 'Bank BCA Baru',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);
        $bankAccount->update(['coa_id' => $replacementCoa->getKey()]);

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        $payment = app(VerifyTransferPayment::class)->handle($submission, $owner);

        $this->assertSame($bankAccount->getKey(), $payment->bank_account_id);
        $this->assertSame($bankCoa->getKey(), $payment->bank_coa_id);
        $this->assertSame($submission->bank_details_snapshot, $payment->bank_details_snapshot);
        $this->assertSame('7000.00', $order->fresh()->paid_amount);
        $this->assertSame(TransferPaymentSubmission::STATUS_VERIFIED, $submission->fresh()->status);
        $this->assertSame($payment->getKey(), $submission->fresh()->payment_id);

        $journal = Journal::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('reference_type', 'payment')
            ->where('reference_id', $payment->getKey())
            ->with('entries')
            ->sole();

        $bankEntry = $journal->entries->firstWhere('coa_id', $bankCoa->getKey());

        $this->assertNotNull($bankEntry);
        $this->assertSame('7000.00', $bankEntry->debit);
        $this->assertSame('0.00', $bankEntry->credit);
    }

    public function test_pending_transfer_reserves_order_balance_from_other_payment_methods(): void
    {
        [, , $cashier, $order, $transferMethod, $bankAccount] = $this->makeSetup();

        app(SubmitTransferPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: $transferMethod,
            bankAccountId: (int) $bankAccount->getKey(),
            user: $cashier,
            idempotencyKey: 'transfer-reserve-001',
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Nominal melebihi sisa tagihan yang belum dicadangkan');

        app(RecordPayment::class)->handle(
            order: $order,
            amount: '8000.00',
            method: PaymentMethod::Cash,
            user: $cashier,
        );
    }

    public function test_rejected_transfer_never_creates_payment_or_journal(): void
    {
        [$tenant, , $cashier, $order, $transferMethod, $bankAccount] = $this->makeSetup();

        $submission = app(SubmitTransferPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: $transferMethod,
            bankAccountId: (int) $bankAccount->getKey(),
            user: $cashier,
            idempotencyKey: 'transfer-reject-001',
        );

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        app(RejectTransferPayment::class)->handle($submission, $owner, 'Mutasi rekening tidak ditemukan.');

        $this->assertSame(TransferPaymentSubmission::STATUS_REJECTED, $submission->fresh()->status);
        $this->assertSame('0.00', $order->fresh()->paid_amount);
        $this->assertDatabaseMissing('payments', ['order_id' => $order->getKey()]);
        $this->assertDatabaseMissing('journals', [
            'tenant_id' => $tenant->getKey(),
            'reference_type' => 'payment',
        ]);
    }

    public function test_transfer_submission_rejects_bank_accounts_from_another_tenant(): void
    {
        [$tenant, , $cashier, $order, $transferMethod] = $this->makeSetup();
        $this->app['auth']->logout();
        $otherTenant = Tenant::factory()->create();
        $otherOwner = User::factory()->for($otherTenant)->withRole('tenant_owner')->create();
        $this->actingAs($otherOwner);

        $otherCoa = ChartOfAccount::query()->create([
            'tenant_id' => $otherTenant->getKey(),
            'code' => '1050',
            'name' => 'Bank Lain Tenant',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);
        $otherBank = BankAccount::query()->create([
            'tenant_id' => $otherTenant->getKey(),
            'coa_id' => $otherCoa->getKey(),
            'bank_name' => 'Bank Lain',
            'account_number' => '998877',
            'holder_name' => 'Tenant Lain',
            'is_active' => true,
        ]);
        $this->actingAs($cashier);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Rekening tujuan tidak tersedia');

        app(SubmitTransferPayment::class)->handle(
            order: $order,
            amount: '7000.00',
            method: $transferMethod,
            bankAccountId: (int) $otherBank->getKey(),
            user: $cashier,
        );
    }

    private function makeSetup(bool $requireVerification = true): array
    {
        $tenant = Tenant::factory()->create();

        if ($requireVerification) {
            $tenant->updateGeneralSettings(['require_transfer_payment_verification' => true]);
        }
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => '7000.00']);

        $this->actingAs($cashier);

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $cashier,
            customerId: $customer->getKey(),
            items: [['service_id' => $service->getKey(), 'quantity' => 2]],
        );

        $transferMethod = TenantPaymentMethod::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('category', PaymentMethod::Transfer->value)
            ->where('processing_type', 'manual')
            ->firstOrFail();

        $bankCoa = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => '1050',
            'name' => 'Bank BCA',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);

        $bankAccount = BankAccount::query()->create([
            'tenant_id' => $tenant->getKey(),
            'coa_id' => $bankCoa->getKey(),
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Tenant',
            'is_active' => true,
        ]);

        return [$tenant, $branch, $cashier, $order, $transferMethod, $bankAccount, $bankCoa];
    }
}
