<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\ConfirmCourierCodDeposit;
use App\Actions\CourierTasks\UpdateCourierTaskStatus;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\ActivityLog;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class CourierCodDepositTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_deposit_confirmation_makes_order_lunas_and_posts_cash_journal_once(): void
    {
        [$tenant, $branch, $order, $cashier, $courier, $task] = $this->collectedCod('50000.00');

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame(CodDepositStatus::Confirmed, $confirmed->cod_deposit_status);
        $this->assertSame('50000.00', $confirmed->cod_deposited_amount);
        $this->assertSame($cashier->id, $confirmed->cod_deposited_by);
        $this->assertNotNull($confirmed->cod_deposited_at);
        $this->assertNotNull($confirmed->cod_payment_id);

        $payment = Payment::query()->findOrFail($confirmed->cod_payment_id);
        $this->assertSame(PaymentMethod::Cash, $payment->method);
        $this->assertSame('50000.00', $payment->amount);
        $this->assertSame($cashier->id, $payment->received_by);

        $freshOrder = $order->fresh();
        $this->assertSame('50000.00', $freshOrder->paid_amount);
        $this->assertSame(PaymentStatus::Paid, $freshOrder->payment_status);
        $this->assertSame('0.00', $freshOrder->balanceDue());

        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'payment')
            ->where('reference_id', $payment->id)
            ->with('entries.account')
            ->sole();
        $entries = $journal->entries->mapWithKeys(fn ($entry): array => [
            $entry->account->code => ['debit' => $entry->debit, 'credit' => $entry->credit],
        ])->all();
        $cashCode = $branch->cashAccount()->firstOrFail()->code;
        $this->assertSame(['debit' => '50000.00', 'credit' => '0.00'], $entries[$cashCode]);
        $this->assertSame(['debit' => '0.00', 'credit' => '50000.00'], $entries['1100']);

        $this->assertTrue(ActivityLog::query()->where('action', 'courier_task.cod_deposit_confirmed')->exists());

        // Idempotent: a second confirmation is rejected, no second payment.
        try {
            app(ConfirmCourierCodDeposit::class)->handle($confirmed, $cashier);
            $this->fail('Double deposit confirmation should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('sudah', $exception->getMessage());
        }
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_short_collection_deposit_leaves_receivable(): void
    {
        [, , $order, $cashier, , $task] = $this->collectedCod('40000.00');

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame('40000.00', $confirmed->cod_deposited_amount);
        $this->assertSame('-10000.00', $confirmed->codDifference());
        $this->assertSame('10000.00', $order->fresh()->balanceDue());
        $this->assertSame(PaymentStatus::Partial, $order->fresh()->payment_status);
    }

    public function test_over_collection_defaults_deposit_to_balance_due(): void
    {
        [, , $order, $cashier, , $task] = $this->collectedCod('55000.00');

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        // Excess Rp5.000 is change returned to the customer, never deposited.
        $this->assertSame('50000.00', $confirmed->cod_deposited_amount);
        $this->assertSame('5000.00', $confirmed->codDifference());
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame('50000.00', Payment::query()->sole()->amount);
    }

    public function test_cashier_can_confirm_less_than_collected(): void
    {
        [, , $order, $cashier, , $task] = $this->collectedCod('50000.00');

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier, '30000.00');

        $this->assertSame('30000.00', $confirmed->cod_deposited_amount);
        $this->assertSame('20000.00', $order->fresh()->balanceDue());
        $this->assertSame('30000.00', Payment::query()->sole()->amount);
    }

    public function test_deposit_above_collected_or_negative_is_rejected(): void
    {
        [, , , $cashier, , $task] = $this->collectedCod('50000.00');

        foreach (['60000.00', '-1'] as $amount) {
            try {
                app(ConfirmCourierCodDeposit::class)->handle($task, $cashier, $amount);
                $this->fail("Deposit {$amount} should be rejected.");
            } catch (DomainException) {
                $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
            }
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_deposit_is_capped_when_order_was_paid_meanwhile(): void
    {
        [, , $order, $cashier, , $task] = $this->collectedCod('50000.00');

        // Customer also paid at the counter before the courier deposited.
        app(RecordPayment::class)->handle($order, '20000.00', PaymentMethod::Cash, $cashier);

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame('50000.00', $confirmed->cod_deposited_amount);
        $codPayment = Payment::query()->findOrFail($confirmed->cod_payment_id);
        $this->assertSame('30000.00', $codPayment->amount);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame('50000.00', $order->fresh()->paid_amount);
    }

    public function test_deposit_confirmation_without_payment_when_order_already_lunas(): void
    {
        [, , $order, $cashier, , $task] = $this->collectedCod('50000.00');

        app(RecordPayment::class)->handle($order, '50000.00', PaymentMethod::Cash, $cashier);

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame(CodDepositStatus::Confirmed, $confirmed->cod_deposit_status);
        $this->assertSame('50000.00', $confirmed->cod_deposited_amount);
        $this->assertNull($confirmed->cod_payment_id);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('50000.00', $order->fresh()->paid_amount);
    }

    public function test_short_deposit_is_recorded_even_when_partial_payment_is_disabled(): void
    {
        [$tenant, , $order, $cashier, , $task] = $this->collectedCod('40000.00');
        $tenant->updateGeneralSettings(['allow_partial_payment' => false]);

        app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame('10000.00', $order->fresh()->balanceDue());
    }

    public function test_cross_tenant_and_cross_branch_cashiers_cannot_confirm(): void
    {
        [, $branch, , , , $task] = $this->collectedCod('50000.00');

        Auth::logout();
        $otherTenant = Tenant::factory()->create();
        $foreignCashier = User::factory()->for($otherTenant)->withRole('cashier')->create();
        $this->grantDepositPermissions($otherTenant, 'cashier');

        $this->actingAs($foreignCashier);
        try {
            app(ConfirmCourierCodDeposit::class)->handle($task, $foreignCashier);
            $this->fail('Cross-tenant confirmation should be rejected.');
        } catch (DomainException) {
            $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
        }

        Auth::logout();
        $tenant = Tenant::query()->findOrFail($task->tenant_id);
        $otherBranch = Branch::factory()->for($tenant)->create();
        $otherBranchCashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $otherBranchCashier->branches()->attach($otherBranch);

        $this->actingAs($otherBranchCashier);
        try {
            app(ConfirmCourierCodDeposit::class)->handle($task, $otherBranchCashier);
            $this->fail('Cross-branch confirmation should be rejected.');
        } catch (DomainException) {
            $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
        }

        $this->assertDatabaseCount('payments', 0);
        $this->assertNotSame($branch->id, $otherBranch->id);
    }

    public function test_courier_and_not_required_task_cannot_be_confirmed(): void
    {
        [, , , , $courier, $task] = $this->collectedCod('50000.00');

        $this->actingAs($courier);
        try {
            app(ConfirmCourierCodDeposit::class)->handle($task, $courier);
            $this->fail('Courier must not confirm their own deposit.');
        } catch (DomainException) {
            $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
        }

        [, , , $cashier2, , $zeroTask] = $this->collectedCod('0');
        $this->assertSame(CodDepositStatus::NotRequired, $zeroTask->cod_deposit_status);

        $this->expectException(DomainException::class);
        app(ConfirmCourierCodDeposit::class)->handle($zeroTask, $cashier2);
    }

    public function test_manager_and_owner_can_confirm_deposit(): void
    {
        [$tenant, $branch, , , , $task] = $this->collectedCod('50000.00');
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);
        $this->grantDepositPermissions($tenant, 'branch_manager');

        $this->actingAs($manager);
        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $manager);
        $this->assertSame(CodDepositStatus::Confirmed, $confirmed->cod_deposit_status);

        [, , , , , $task2] = $this->collectedCod('50000.00');
        $owner = User::factory()->for(Tenant::query()->findOrFail($task2->tenant_id))
            ->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        $confirmed2 = app(ConfirmCourierCodDeposit::class)->handle($task2, $owner);
        $this->assertSame(CodDepositStatus::Confirmed, $confirmed2->cod_deposit_status);
    }

    public function test_pending_transfer_submission_blocks_deposit_confirmation_until_decided(): void
    {
        [$tenant, $branch, $order, $cashier, , $task] = $this->collectedCod('50000.00');
        $transferMethod = TenantPaymentMethod::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)->where('code', 'transfer')->firstOrFail();
        $bankCoa = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id, 'code' => '1050', 'name' => 'Bank BCA',
            'account_type' => 'asset', 'is_group' => false, 'is_system' => false, 'is_active' => true,
        ]);
        $bankAccount = BankAccount::query()->create([
            'tenant_id' => $tenant->id, 'coa_id' => $bankCoa->id, 'bank_name' => 'BCA',
            'account_number' => '1234567890', 'holder_name' => 'Laundry Tenant', 'is_active' => true,
        ]);
        TransferPaymentSubmission::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'order_id' => $order->id,
            'payment_method_id' => $transferMethod->id,
            'bank_account_id' => $bankAccount->id,
            'bank_coa_id' => $bankCoa->id,
            'bank_details_snapshot' => ['bank_name' => 'BCA', 'account_number' => '1234567890'],
            'created_by' => $cashier->id,
            'amount' => '50000.00',
            'status' => TransferPaymentSubmission::STATUS_PENDING,
            'submitted_at' => now(),
        ]);

        try {
            app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);
            $this->fail('Deposit confirmation should wait for the transfer decision.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('transfer', $exception->getMessage());
        }

        $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_order_with_pending_cod_deposit_cannot_be_cancelled(): void
    {
        [$tenant, , $order, , , $task] = $this->collectedCod('50000.00');
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        try {
            app(ChangeOrderStatus::class)->handle($order, OrderStatus::Cancelled, $owner, note: 'Pelanggan membatalkan pesanan.');
            $this->fail('Cancelling with a pending COD deposit should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('setoran COD', $exception->getMessage());
        }

        $this->assertNotSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(CodDepositStatus::Pending, $task->fresh()->cod_deposit_status);
    }

    public function test_deposit_is_recorded_even_if_cash_method_was_deactivated_after_collection(): void
    {
        [$tenant, , $order, $cashier, , $task] = $this->collectedCod('50000.00');
        TenantPaymentMethod::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)->where('code', 'cash')
            ->update(['is_active' => false]);

        $confirmed = app(ConfirmCourierCodDeposit::class)->handle($task, $cashier);

        $this->assertSame(CodDepositStatus::Confirmed, $confirmed->cod_deposit_status);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    /**
     * Order total Rp50.000, courier completed delivery collecting $codAmount.
     *
     * @return array{Tenant, Branch, Order, User, User, CourierTask}
     */
    private function collectedCod(string $codAmount): array
    {
        Auth::logout();
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantDepositPermissions($tenant, 'cashier');
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => '50000.00']);

        $this->actingAs($cashier);
        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $cashier,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        $task = CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $cashier->id,
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::InProgress,
            'started_at' => now(),
        ]);

        $this->actingAs($courier);
        $task = app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, $codAmount,
        );
        $this->actingAs($cashier);

        return [$tenant, $branch, $order->fresh(), $cashier, $courier, $task];
    }

    private function grantDepositPermissions(Tenant $tenant, string $role): void
    {
        foreach (['courier_tasks.view', 'courier_tasks.manage', 'courier_tasks.update', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Operasional'],
            );
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => $role,
                'permission_id' => $permission->id,
            ]);
        }
    }
}
