<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Models\Branch;
use App\Models\TenantPaymentMethod;
use App\Services\OrderItemPhotoService;
use Carbon\Carbon;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $branch = Filament::getTenant();

        abort_unless($branch instanceof Branch, 404);

        $initialPayment = null;

        if (filled($data['down_payment'] ?? null) && (float) $data['down_payment'] > 0) {
            $initialPayment = [
                'amount' => $data['down_payment'],
                'method' => TenantPaymentMethod::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('is_active', true)
                    ->where('processing_type', 'manual')
                    ->findOrFail((int) $data['payment_method']),
                'reference' => $data['payment_reference'] ?? null,
            ];
        }

        $items = array_values($data['items']);
        $photoUploads = array_map(fn (array $item): array => $item['photos'] ?? [], $items);

        foreach ($items as &$item) {
            unset($item['photos']);
        }
        unset($item);

        $storedPhotoPaths = [];

        try {
            return DB::transaction(function () use ($branch, $data, $initialPayment, $items, $photoUploads, &$storedPhotoPaths): Model {
                $order = app(CreateOrderAction::class)->handle(
                    branch: $branch,
                    user: Auth::user(),
                    customerId: (int) $data['customer_id'],
                    items: $items,
                    discount: $data['discount'] ?? 0,
                    notes: $data['notes'] ?? null,
                    dueAt: filled($data['due_at'] ?? null) ? Carbon::parse($data['due_at']) : null,
                    initialPayment: $initialPayment,
                    voucherCode: $data['voucher_code'] ?? null,
                    workshopId: filled($data['workshop_id'] ?? null) ? (int) $data['workshop_id'] : null,
                );

                $orderItems = $order->items()->orderBy('id')->get();

                foreach ($orderItems as $index => $orderItem) {
                    $uploads = $photoUploads[$index] ?? [];

                    if ($uploads === []) {
                        continue;
                    }

                    $storedPhotoPaths = array_merge(
                        $storedPhotoPaths,
                        app(OrderItemPhotoService::class)->storeForItem($orderItem, Auth::user(), $uploads),
                    );
                }

                return $order;
            });
        } catch (Throwable $exception) {
            if ($storedPhotoPaths !== []) {
                Storage::disk('local')->delete($storedPhotoPaths);
            }

            if ($exception instanceof DomainException) {
                Notification::make()
                    ->danger()
                    ->title('Order gagal dibuat')
                    ->body($exception->getMessage())
                    ->send();

                $this->halt();
            }

            throw $exception;
        }
    }
}
