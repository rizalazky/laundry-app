<?php

namespace App\Actions\CourierTasks;

use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Models\CourierTask;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\EntitlementService;
use App\Services\OrderItemPhotoProcessor;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class UpdateCourierTaskStatus
{
    public function handle(CourierTask $task, CourierTaskStatus $to, User $user, ?string $recipientName = null, ?UploadedFile $proofPhoto = null, string|int|float|null $codAmount = null): CourierTask
    {
        if (Auth::hasUser() && (int) Auth::id() !== (int) $user->getKey()) {
            throw new DomainException('Anda tidak memiliki akses ke tugas kurir ini.');
        }

        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->is_active || (int) $actor->tenant_id !== (int) $task->tenant_id) {
            throw new DomainException('Anda tidak memiliki akses ke tugas kurir ini.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);

        if ($tenant === null) {
            throw new DomainException('Tenant tugas kurir tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return DB::transaction(function () use ($task, $to, $actor, $recipientName, $proofPhoto, $codAmount): CourierTask {
            $locked = CourierTask::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($task->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new DomainException('Anda tidak memiliki akses ke tugas kurir ini.');
            }

            $isAssignedCourier = $actor->role === 'courier'
                && (int) $locked->courier_id === (int) $actor->getKey();
            $isManager = in_array($actor->role, ['tenant_owner', 'branch_manager'], true);
            $canManage = $isManager || $actor->role === 'cashier';

            if ($isAssignedCourier) {
                $hasCurrentBranchAccess = $locked->order()
                    ->whereIn('branch_id', $actor->branches()
                        ->where('branches.tenant_id', $actor->tenant_id)
                        ->where('branches.is_active', true)
                        ->select('branches.id'))
                    ->exists();

                if (! $hasCurrentBranchAccess) {
                    throw new DomainException('Anda tidak lagi ditugaskan ke cabang order ini.');
                }
            }

            if (! $isAssignedCourier && ! $isManager && ! ($canManage && $to === CourierTaskStatus::Cancelled)) {
                throw new DomainException('Hanya kurir yang ditugaskan atau pengelola cabang yang dapat memperbarui tugas ini.');
            }

            if ($to !== CourierTaskStatus::Cancelled && ! $isAssignedCourier) {
                throw new DomainException('Hanya kurir yang ditugaskan yang dapat memulai atau menyelesaikan tugas ini.');
            }

            if ($canManage && ! $isAssignedCourier && $actor->role !== 'tenant_owner') {
                $hasBranchAccess = $actor->branches()
                    ->whereKey($locked->order()->value('branch_id'))
                    ->where('branches.tenant_id', $locked->tenant_id)
                    ->where('branches.is_active', true)
                    ->exists();

                if (! $hasBranchAccess) {
                    throw new DomainException('Anda tidak memiliki akses ke cabang tugas ini.');
                }
            }

            if ($to !== CourierTaskStatus::Cancelled && ! $actor->hasPermissionTo('courier_tasks.update')) {
                throw new DomainException('Anda tidak memiliki izin memperbarui tugas kurir.');
            }

            if ($to === CourierTaskStatus::Cancelled && ! $actor->hasPermissionTo('courier_tasks.manage')) {
                throw new DomainException('Anda tidak memiliki izin membatalkan tugas kurir.');
            }

            // A cancelled order's task can no longer be started or
            // completed. Pending tasks are already auto-cancelled with the
            // order; this also covers a task that was already in progress
            // when the order was cancelled (its status is left untouched).
            // Cancelling the task itself stays allowed.
            if ($to !== CourierTaskStatus::Cancelled) {
                // Locked so a concurrent order cancellation cannot slip
                // between this check and the task update (the transaction
                // retries on the resulting task->order vs order->task
                // lock ordering).
                $orderStatus = Order::query()->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereKey($locked->order_id)
                    ->lockForUpdate()
                    ->first(['status'])?->status;

                if ($orderStatus === OrderStatus::Cancelled) {
                    throw new DomainException('Order sudah dibatalkan. Tugas kurir ini tidak dapat dimulai atau diselesaikan.');
                }
            }

            if ($to === CourierTaskStatus::InProgress && $locked->status !== CourierTaskStatus::Assigned) {
                throw new DomainException('Tugas hanya dapat dimulai dari status Ditugaskan.');
            }

            if ($to === CourierTaskStatus::Completed && $locked->status !== CourierTaskStatus::InProgress) {
                throw new DomainException('Tugas harus berstatus Dalam Perjalanan sebelum diselesaikan.');
            }

            if ($to === CourierTaskStatus::Cancelled) {
                if (! $canManage || in_array($locked->status, [CourierTaskStatus::Completed, CourierTaskStatus::Cancelled], true)) {
                    throw new DomainException('Tugas ini tidak dapat dibatalkan.');
                }
            }

            if (! in_array($to, [CourierTaskStatus::InProgress, CourierTaskStatus::Completed, CourierTaskStatus::Cancelled], true)) {
                throw new DomainException('Perubahan status tugas tidak valid.');
            }

            $recipient = $recipientName !== null ? trim($recipientName) : null;

            if ($to === CourierTaskStatus::Completed && ($recipient === null || $recipient === '')) {
                throw new DomainException($locked->task_type->value === 'delivery'
                    ? 'Nama penerima wajib diisi saat menyelesaikan tugas delivery.'
                    : 'Nama pemberi wajib diisi saat menyelesaikan tugas pickup.');
            }

            $codFields = [];

            if ($to === CourierTaskStatus::Completed) {
                $codFields = $this->resolveCodCollection($locked, $codAmount);
            }

            $proofPhotoPath = $locked->proof_photo_path;
            $proofThumbnailPath = $locked->proof_thumbnail_path;
            $storedPaths = [];

            if ($to === CourierTaskStatus::Completed && $proofPhoto !== null) {
                $processed = app(OrderItemPhotoProcessor::class)->process($proofPhoto);
                $directory = "courier-proofs/{$locked->tenant_id}/{$locked->getKey()}";
                $filename = Str::uuid()->toString();
                $proofPhotoPath = "{$directory}/{$filename}.webp";
                $proofThumbnailPath = "{$directory}/{$filename}.thumb.webp";
                $disk = Storage::disk('local');

                try {
                    if (! $disk->put($proofPhotoPath, $processed['image'], 'private')) {
                        throw new DomainException('Foto bukti gagal disimpan. Silakan coba kembali.');
                    }
                    $storedPaths[] = $proofPhotoPath;

                    if (! $disk->put($proofThumbnailPath, $processed['thumbnail'], 'private')) {
                        throw new DomainException('Thumbnail foto bukti gagal disimpan. Silakan coba kembali.');
                    }
                    $storedPaths[] = $proofThumbnailPath;
                } catch (\Throwable $exception) {
                    if ($storedPaths !== []) {
                        $disk->delete($storedPaths);
                    }

                    throw $exception;
                }
            }

            $now = now();
            $locked->forceFill([
                ...$codFields,
                'status' => $to,
                'started_at' => $to === CourierTaskStatus::InProgress ? $now : $locked->started_at,
                'completed_at' => $to === CourierTaskStatus::Completed ? $now : null,
                // Manual cancellation records who/when like the automatic
                // order-cancellation path; no reason is collected in the UI.
                'cancelled_at' => $to === CourierTaskStatus::Cancelled ? $now : $locked->cancelled_at,
                'cancelled_by' => $to === CourierTaskStatus::Cancelled ? $actor->getKey() : $locked->cancelled_by,
                'recipient_name' => $to === CourierTaskStatus::Completed ? $recipient : $locked->recipient_name,
                'proof_photo_path' => $proofPhotoPath,
                'proof_thumbnail_path' => $proofThumbnailPath,
            ])->save();

            if (($codFields['cod_amount'] ?? null) !== null
                && BigDecimal::of($codFields['cod_balance_due'])->isGreaterThan(0)) {
                app(ActivityLogger::class)->recordForAuthorizedActor($actor, 'courier_task.cod_collected', $locked, [
                    'order_id' => $locked->order_id,
                    'courier_id' => $locked->courier_id,
                    'cod_amount' => $codFields['cod_amount'],
                    'cod_balance_due' => $codFields['cod_balance_due'],
                    'cod_difference' => $locked->codDifference(),
                    'cod_deposit_status' => $codFields['cod_deposit_status']->value,
                ]);
            }

            return $locked->refresh();
        }, 3); // retry on deadlock: task->order lock order vs order->task elsewhere
    }

    /**
     * COD collection on delivery completion (UAT-055). The balance due is
     * snapshotted under an order row lock so the short/over difference stays
     * auditable even if the order is paid through another channel later.
     * Pickup tasks never collect COD.
     *
     * @return array{cod_amount: ?string, cod_balance_due: ?string, cod_deposit_status: CodDepositStatus}
     */
    private function resolveCodCollection(CourierTask $locked, string|int|float|null $codAmount): array
    {
        $collected = null;

        if ($codAmount !== null && $codAmount !== '') {
            try {
                $collected = BigDecimal::of((string) $codAmount)->toScale(2);
            } catch (RoundingNecessaryException|NumberFormatException) {
                throw new DomainException('Nominal COD tidak valid. Gunakan angka dengan maksimal 2 desimal.');
            }

            if ($collected->isLessThan(0)) {
                throw new DomainException('Nominal COD diterima tidak boleh negatif.');
            }

            if ($collected->isGreaterThan('9999999999999.99')) {
                throw new DomainException('Nominal COD diterima terlalu besar.');
            }
        }

        if ($locked->task_type !== CourierTaskType::Delivery) {
            if ($collected !== null && $collected->isGreaterThan(0)) {
                throw new DomainException('COD hanya dapat dicatat pada tugas delivery, bukan pickup.');
            }

            return [
                'cod_amount' => null,
                'cod_balance_due' => null,
                'cod_deposit_status' => CodDepositStatus::NotRequired,
            ];
        }

        $order = Order::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $locked->tenant_id)
            ->whereKey($locked->order_id)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new DomainException('Order tugas kurir tidak ditemukan.');
        }

        if ($order->status === OrderStatus::Cancelled && $collected !== null && $collected->isGreaterThan(0)) {
            throw new DomainException('Order sudah dibatalkan, COD tidak dapat dicatat untuk tugas ini.');
        }

        $balanceDue = BigDecimal::max($order->balanceDue(), '0.00')->toScale(2);

        if ($balanceDue->isGreaterThan(0) && $collected === null) {
            throw new DomainException('Nominal COD diterima wajib diisi karena order masih memiliki sisa tagihan.');
        }

        $collected ??= BigDecimal::zero()->toScale(2);

        if ($balanceDue->isZero() && $collected->isGreaterThan(0)) {
            throw new DomainException('Order sudah lunas, COD tidak perlu dicatat untuk tugas ini.');
        }

        return [
            'cod_amount' => (string) $collected,
            'cod_balance_due' => (string) $balanceDue,
            'cod_deposit_status' => $collected->isGreaterThan(0)
                ? CodDepositStatus::Pending
                : CodDepositStatus::NotRequired,
        ];
    }
}
