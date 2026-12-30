<?php

namespace App\Actions\CourierTasks;

use App\Enums\CourierTaskStatus;
use App\Models\CourierTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\OrderItemPhotoProcessor;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class UpdateCourierTaskStatus
{
    public function handle(CourierTask $task, CourierTaskStatus $to, User $user, ?string $recipientName = null, ?UploadedFile $proofPhoto = null): CourierTask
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

        return DB::transaction(function () use ($task, $to, $actor, $recipientName, $proofPhoto): CourierTask {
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
                'status' => $to,
                'started_at' => $to === CourierTaskStatus::InProgress ? $now : $locked->started_at,
                'completed_at' => $to === CourierTaskStatus::Completed ? $now : null,
                'recipient_name' => $to === CourierTaskStatus::Completed ? $recipient : $locked->recipient_name,
                'proof_photo_path' => $proofPhotoPath,
                'proof_thumbnail_path' => $proofThumbnailPath,
            ])->save();

            return $locked->refresh();
        });
    }
}
