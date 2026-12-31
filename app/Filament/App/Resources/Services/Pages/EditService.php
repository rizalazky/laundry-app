<?php

namespace App\Filament\App\Resources\Services\Pages;

use App\Filament\App\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Models\User;
use App\Services\ActivityLogger;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditService extends EditRecord
{
    protected static string $resource = ServiceResource::class;

    protected ActivityLogger $activityLogger;

    /**
     * @var array{price: string|null, branch_prices: array<int, string>}
     */
    protected array $originalPriceSnapshot = [
        'price' => null,
        'branch_prices' => [],
    ];

    public function boot(ActivityLogger $activityLogger): void
    {
        $this->activityLogger = $activityLogger;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function beforeSave(): void
    {
        $service = $this->record;

        if (! $service instanceof Service) {
            return;
        }

        $this->originalPriceSnapshot = [
            'price' => $service->price,
            'branch_prices' => $service->branchPrices()
                ->pluck('price', 'branch_id')
                ->map(fn (mixed $price): string => (string) $price)
                ->all(),
        ];
    }

    protected function afterSave(): void
    {
        $actor = Auth::user();
        $service = $this->record->fresh();

        if (! $actor instanceof User || ! $service instanceof Service) {
            return;
        }

        $changes = [];

        if ($this->originalPriceSnapshot['price'] !== $service->price) {
            $changes['price'] = [
                'from' => $this->originalPriceSnapshot['price'],
                'to' => $service->price,
            ];
        }

        $branchPriceChanges = [];
        $newBranchPrices = $service->branchPrices()
            ->pluck('price', 'branch_id')
            ->map(fn (mixed $price): string => (string) $price)
            ->all();

        foreach (array_keys($this->originalPriceSnapshot['branch_prices'] + $newBranchPrices) as $branchId) {
            $oldPrice = $this->originalPriceSnapshot['branch_prices'][$branchId] ?? null;
            $newPrice = $newBranchPrices[$branchId] ?? null;

            if ($oldPrice !== $newPrice) {
                $branchPriceChanges[$branchId] = [
                    'from' => $oldPrice,
                    'to' => $newPrice,
                ];
            }
        }

        if ($branchPriceChanges !== []) {
            $changes['branch_prices'] = $branchPriceChanges;
        }

        if ($changes !== []) {
            $this->activityLogger->record($actor, 'service.price_changed', $service, [
                'service_name' => $service->name,
                'changes' => $changes,
            ]);
        }
    }
}
