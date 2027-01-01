<?php

namespace App\Actions\CourierTasks;

use App\Actions\Orders\RecordPayment;
use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\PaymentMethod;
use App\Models\CourierTask;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Cashier confirmation of a courier COD deposit (UAT-055).
 *
 * The deposited cash becomes a normal cash payment through RecordPayment, so
 * the journal (Dr Kas / Cr Piutang Usaha), order paid amount/payment status
 * and activity log stay consistent with counter payments. The payment is
 * capped at the order's current available balance: if the customer already
 * paid through another channel after collection, the excess stays visible in
 * the task's COD audit fields instead of overpaying the order. When nothing
 * is left to pay, the deposit is still confirmable and simply creates no
 * payment.
 */
class ConfirmCourierCodDeposit
{
    public function handle(CourierTask $task, User $user, string|int|float|null $depositedAmount = null): CourierTask
    {
        if (Auth::hasUser() && (int) Auth::id() !== (int) $user->getKey()) {
            throw new DomainException('Anda tidak memiliki akses ke setoran COD ini.');
        }

        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->is_active || (int) $actor->tenant_id !== (int) $task->tenant_id) {
            throw new DomainException('Anda tidak memiliki akses ke setoran COD ini.');
        }

        if (! in_array($actor->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            || ! $actor->hasPermissionTo('courier_tasks.manage')
            || ! $actor->hasPermissionTo('orders.payment')) {
            throw new DomainException('Anda tidak memiliki izin mengonfirmasi setoran COD.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);

        if ($tenant === null) {
            throw new DomainException('Tenant tugas kurir tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return DB::transaction(function () use ($task, $actor, $depositedAmount): CourierTask {
            $locked = CourierTask::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new DomainException('Anda tidak memiliki akses ke setoran COD ini.');
            }

            if ($locked->cod_deposit_status === CodDepositStatus::Confirmed) {
                throw new DomainException('Setoran COD tugas ini sudah dikonfirmasi sebelumnya.');
            }

            if ($locked->status !== CourierTaskStatus::Completed
                || $locked->cod_deposit_status !== CodDepositStatus::Pending
                || $locked->cod_amount === null) {
                throw new DomainException('Tugas ini tidak memiliki setoran COD yang menunggu konfirmasi.');
            }

            $order = Order::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->whereKey($locked->order_id)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new DomainException('Order tugas kurir tidak ditemukan.');
            }

            if ($actor->role !== 'tenant_owner') {
                $hasBranchAccess = $actor->branches()
                    ->whereKey($order->branch_id)
                    ->where('branches.tenant_id', $locked->tenant_id)
                    ->where('branches.is_active', true)
                    ->exists();

                if (! $hasBranchAccess) {
                    throw new DomainException('Anda tidak memiliki akses ke cabang tugas ini.');
                }
            }

            $collected = BigDecimal::of($locked->cod_amount)->toScale(2);
            $expected = BigDecimal::of($locked->codExpectedDeposit() ?? '0.00')->toScale(2);

            if ($depositedAmount === null || $depositedAmount === '') {
                $deposited = $expected;
            } else {
                try {
                    $deposited = BigDecimal::of((string) $depositedAmount)->toScale(2);
                } catch (RoundingNecessaryException|NumberFormatException) {
                    throw new DomainException('Nominal setoran COD tidak valid. Gunakan angka dengan maksimal 2 desimal.');
                }
            }

            if ($deposited->isLessThan(0)) {
                throw new DomainException('Nominal setoran COD tidak boleh negatif.');
            }

            if ($deposited->isGreaterThan($collected)) {
                throw new DomainException('Nominal setoran COD tidak boleh melebihi nominal yang diterima kurir dari pelanggan.');
            }

            $pendingTransferAmount = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $order->getKey())
                ->where('status', TransferPaymentSubmission::STATUS_PENDING)
                ->sum('amount');
            $pendingTransfer = BigDecimal::of(number_format((float) $pendingTransferAmount, 2, '.', ''))->toScale(2);
            $balanceDue = BigDecimal::max($order->balanceDue(), '0.00')->toScale(2);
            $availableBalance = BigDecimal::max($balanceDue->minus($pendingTransfer), '0.00')->toScale(2);
            $paymentAmount = BigDecimal::min($deposited, $availableBalance)->toScale(2);

            // A pending transfer is only a provisional reservation: if it is
            // what caps this deposit below the real balance due, wait for the
            // transfer decision instead of terminally confirming a short/no
            // payment that can never be re-confirmed after a rejection.
            if ($pendingTransfer->isGreaterThan(0)
                && $paymentAmount->isLessThan(BigDecimal::min($deposited, $balanceDue))) {
                throw new DomainException('Masih ada pengajuan transfer yang menunggu verifikasi. Selesaikan verifikasi transfer sebelum mengonfirmasi setoran COD.');
            }

            $payment = null;

            if ($paymentAmount->isGreaterThan(0)) {
                $payment = app(RecordPayment::class)->handle(
                    order: $order,
                    amount: (string) $paymentAmount,
                    method: PaymentMethod::Cash,
                    user: $actor,
                    reference: 'COD-'.$locked->getKey(),
                    notes: 'Setoran COD kurir untuk tugas #'.$locked->getKey(),
                    idempotencyKey: 'courier-cod-deposit-'.$locked->getKey(),
                    // Cash already collected by the courier must be recorded
                    // even when it is short; the partial-payment setting
                    // governs counter payments, not deposit confirmation.
                    partOfFullSettlement: true,
                    // Likewise, deactivating the cash method after collection
                    // must not strand cash the courier already received.
                    allowInactiveMethod: true,
                );
            }

            $locked->forceFill([
                'cod_deposit_status' => CodDepositStatus::Confirmed,
                'cod_deposited_amount' => (string) $deposited,
                'cod_deposited_at' => now(),
                'cod_deposited_by' => $actor->getKey(),
                'cod_payment_id' => $payment?->getKey(),
            ])->save();

            app(ActivityLogger::class)->recordForAuthorizedActor($actor, 'courier_task.cod_deposit_confirmed', $locked, [
                'order_id' => $locked->order_id,
                'invoice_no' => $order->invoice_no,
                'branch_id' => $order->branch_id,
                'courier_id' => $locked->courier_id,
                'cod_amount' => $locked->cod_amount,
                'cod_balance_due' => $locked->cod_balance_due,
                'cod_difference' => $locked->codDifference(),
                'cod_deposited_amount' => (string) $deposited,
                'payment_id' => $payment?->getKey(),
                'payment_amount' => $payment === null ? '0.00' : (string) $paymentAmount,
            ]);

            return $locked->refresh();
        }, 3); // retry on deadlock: task->order lock order vs order->task elsewhere
    }
}
