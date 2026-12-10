<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPackage;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class ManageOrderPackages
{
    public function __construct(private OrderActionAuthorization $authorization) {}

    /**
     * Replace the package grouping for an order while preserving IDs for
     * packages that are retained in the submitted form.
     *
     * @param  list<array{id?: int|string|null, name: string, item_ids: list<int|string>}>  $packages
     */
    public function handle(Order $order, array $packages, User $user): void
    {
        $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'operator'],
            allowMappedWorkshopAccess: true,
        );

        if ($packages === [] || count($packages) > 50) {
            throw new DomainException('Order harus memiliki 1 sampai 50 paket produksi.');
        }

        $normalized = [];
        $allItemIds = [];
        $submittedPackageIds = [];

        foreach (array_values($packages) as $index => $package) {
            if (! is_array($package)) {
                throw new DomainException('Format paket produksi tidak valid.');
            }

            $name = trim((string) ($package['name'] ?? ''));

            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('Nama setiap paket wajib diisi dan maksimal 100 karakter.');
            }

            $itemIds = $package['item_ids'] ?? [];

            if (! is_array($itemIds) || $itemIds === []) {
                throw new DomainException('Setiap paket harus memiliki minimal satu item.');
            }

            $itemIds = array_map(static function ($id): int {
                if (! is_numeric($id) || (int) $id < 1) {
                    throw new DomainException('Daftar item paket tidak valid.');
                }

                return (int) $id;
            }, $itemIds);

            if (count($itemIds) !== count(array_unique($itemIds))) {
                throw new DomainException('Item yang sama tidak boleh ditambahkan berulang dalam satu paket.');
            }

            $packageId = filled($package['id'] ?? null) ? (int) $package['id'] : null;

            if ($packageId !== null) {
                if ($packageId < 1 || in_array($packageId, $submittedPackageIds, true)) {
                    throw new DomainException('Identitas paket tidak valid atau duplikat.');
                }

                $submittedPackageIds[] = $packageId;
            }

            $normalized[] = [
                'id' => $packageId,
                'name' => $name,
                'item_ids' => $itemIds,
            ];

            array_push($allItemIds, ...$itemIds);
        }

        if (count($allItemIds) !== count(array_unique($allItemIds))) {
            throw new DomainException('Satu item hanya boleh masuk ke satu paket produksi.');
        }

        DB::transaction(function () use ($order, $user, $normalized, $allItemIds, $submittedPackageIds): void {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedOrder->status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Paket produksi tidak dapat diubah untuk order yang sudah final.');
            }

            $orderItemIds = OrderItem::query()->withoutGlobalScope('tenant')
                ->where('order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if (array_diff($allItemIds, $orderItemIds) !== []) {
                throw new DomainException('Semua item paket harus berasal dari order yang sama.');
            }

            $existing = OrderPackage::query()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($existing->contains(fn (OrderPackage $package): bool => $package->handed_over_at !== null)) {
                throw new DomainException('Paket tidak dapat diubah setelah ada paket yang diserahkan kepada pelanggan.');
            }

            if (count($allItemIds) !== count($orderItemIds) || array_diff($orderItemIds, $allItemIds) !== []) {
                throw new DomainException('Semua item order harus masuk ke salah satu paket produksi.');
            }

            foreach ($submittedPackageIds as $packageId) {
                if (! $existing->has($packageId)) {
                    throw new DomainException('Paket tidak ditemukan pada order ini.');
                }
            }

            DB::table('order_package_items')
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->delete();

            $existing->each(function (OrderPackage $package) use ($submittedPackageIds): void {
                if (! in_array((int) $package->getKey(), $submittedPackageIds, true)) {
                    $package->delete();
                }
            });

            $usedCodes = $existing
                ->filter(fn (OrderPackage $package): bool => in_array((int) $package->getKey(), $submittedPackageIds, true))
                ->pluck('code')
                ->all();
            $nextCode = 1;

            foreach ($normalized as $packageData) {
                if ($packageData['id'] !== null) {
                    /** @var OrderPackage $package */
                    $package = $existing->get($packageData['id']);
                    $package->forceFill(['name' => $packageData['name']])->save();
                } else {
                    do {
                        $code = 'PKG-'.str_pad((string) $nextCode++, 2, '0', STR_PAD_LEFT);
                    } while (in_array($code, $usedCodes, true));

                    $usedCodes[] = $code;

                    $package = OrderPackage::query()->create([
                        'tenant_id' => $lockedOrder->tenant_id,
                        'order_id' => $lockedOrder->getKey(),
                        'created_by' => $user->getKey(),
                        'code' => $code,
                        'name' => $packageData['name'],
                    ]);
                }

                $now = now();
                $rows = array_map(static fn (int $itemId): array => [
                    'tenant_id' => $lockedOrder->tenant_id,
                    'order_id' => $lockedOrder->getKey(),
                    'order_package_id' => $package->getKey(),
                    'order_item_id' => $itemId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $packageData['item_ids']);

                DB::table('order_package_items')->insert($rows);
            }
        });
    }
}
