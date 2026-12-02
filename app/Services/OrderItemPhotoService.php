<?php

namespace App\Services;

use App\Actions\Orders\OrderActionAuthorization;
use App\Enums\OrderStatus;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class OrderItemPhotoService
{
    private const MAX_PHOTOS = 5;

    public function __construct(
        private OrderActionAuthorization $authorization,
        private OrderItemPhotoProcessor $processor,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * @param  list<UploadedFile>  $uploads
     */
    public function storeForItem(OrderItem $item, User $actor, array $uploads): array
    {
        if ($uploads === []) {
            return [];
        }

        if (count($uploads) > self::MAX_PHOTOS) {
            throw new DomainException('Maksimal 5 foto untuk setiap item.');
        }

        $order = $item->order()->withoutGlobalScope('tenant')->first();

        if ($order === null) {
            throw new DomainException('Order item tidak ditemukan.');
        }

        $order = $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        if ($order->status !== OrderStatus::Received) {
            throw new DomainException('Foto kondisi awal hanya dapat ditambahkan saat order diterima.');
        }

        $storedPaths = [];
        $diskName = 'local';
        $disk = Storage::disk($diskName);

        try {
            DB::transaction(function () use ($item, $order, $actor, $uploads, $disk, $diskName, &$storedPaths): void {
                $lockedItem = OrderItem::query()
                    ->withoutGlobalScope('tenant')
                    ->where('order_id', $order->getKey())
                    ->lockForUpdate()
                    ->find($item->getKey());

                if ($lockedItem === null) {
                    throw new DomainException('Order item tidak ditemukan.');
                }

                $existingCount = OrderItemPhoto::query()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('order_item_id', $lockedItem->getKey())
                    ->count();

                if ($existingCount + count($uploads) > self::MAX_PHOTOS) {
                    throw new DomainException('Maksimal 5 foto untuk setiap item.');
                }

                foreach ($uploads as $upload) {
                    if (! $upload instanceof UploadedFile) {
                        throw new DomainException('Data foto tidak valid.');
                    }

                    $processed = $this->processor->process($upload);
                    $directory = "order-item-photos/{$order->tenant_id}/{$order->getKey()}/{$lockedItem->getKey()}";
                    $filename = Str::uuid()->toString();
                    $imagePath = "{$directory}/{$filename}.webp";
                    $thumbnailPath = "{$directory}/{$filename}.thumb.webp";

                    if (! $disk->put($imagePath, $processed['image'], 'private')) {
                        throw new DomainException('Foto gagal disimpan. Silakan coba kembali.');
                    }

                    $storedPaths[] = $imagePath;

                    if (! $disk->put($thumbnailPath, $processed['thumbnail'], 'private')) {
                        throw new DomainException('Thumbnail foto gagal disimpan. Silakan coba kembali.');
                    }

                    $storedPaths[] = $thumbnailPath;

                    $photo = OrderItemPhoto::query()->create([
                        'tenant_id' => $order->tenant_id,
                        'order_id' => $order->getKey(),
                        'order_item_id' => $lockedItem->getKey(),
                        'uploaded_by' => $actor->getKey(),
                        'disk' => $diskName,
                        'path' => $imagePath,
                        'thumbnail_path' => $thumbnailPath,
                        'original_name' => $processed['original_name'],
                        'mime_type' => $processed['mime_type'],
                        'size_bytes' => $processed['size_bytes'],
                        'width' => $processed['width'],
                        'height' => $processed['height'],
                    ]);

                    $this->activityLogger->recordForAuthorizedActor($actor, 'order_item.photo_uploaded', $photo, [
                        'order_id' => $order->getKey(),
                        'order_item_id' => $lockedItem->getKey(),
                        'photo_id' => $photo->getKey(),
                        'mime_type' => $processed['mime_type'],
                        'size_bytes' => $processed['size_bytes'],
                    ]);
                }
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                $disk->delete($storedPaths);
            }

            throw $exception;
        }

        return $storedPaths;
    }

    public function delete(OrderItemPhoto $photo, User $actor): void
    {
        $order = $photo->order()->withoutGlobalScope('tenant')->first();

        if ($order === null) {
            throw new DomainException('Foto tidak ditemukan.');
        }

        $item = $photo->item()->withoutGlobalScope('tenant')->first();

        if ($item === null || (int) $item->order_id !== (int) $order->getKey()) {
            throw new DomainException('Foto tidak ditemukan.');
        }

        $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager'],
        );

        $paths = [$photo->path, $photo->thumbnail_path];

        DB::transaction(function () use ($photo, $actor, $order): void {
            $lockedPhoto = OrderItemPhoto::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->lockForUpdate()
                ->find($photo->getKey());

            if ($lockedPhoto === null || $lockedPhoto->trashed()) {
                throw new DomainException('Foto tidak ditemukan atau sudah dihapus.');
            }

            $lockedPhoto->forceFill(['deleted_by' => $actor->getKey()])->save();
            $lockedPhoto->delete();

            $this->activityLogger->recordForAuthorizedActor($actor, 'order_item.photo_deleted', $lockedPhoto, [
                'order_id' => $order->getKey(),
                'order_item_id' => $lockedPhoto->order_item_id,
                'photo_id' => $lockedPhoto->getKey(),
                'original_name' => $lockedPhoto->original_name,
            ]);
        });

        $disk = Storage::disk($photo->disk);

        foreach ($paths as $path) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }
}
