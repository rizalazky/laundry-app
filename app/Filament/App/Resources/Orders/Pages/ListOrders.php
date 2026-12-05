<?php

namespace App\Filament\App\Resources\Orders\Pages;

use App\Enums\OrderStatus;
use App\Filament\App\Resources\Orders\OrderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        $status = request()->query('status');

        if (is_string($status) && ($orderStatus = OrderStatus::tryFrom($status)) !== null) {
            $query->where('status', $orderStatus->value);
        }

        $activeStatuses = array_map(
            fn (OrderStatus $orderStatus): string => $orderStatus->value,
            array_filter(OrderStatus::cases(), fn (OrderStatus $orderStatus): bool => ! $orderStatus->isFinal()),
        );

        if (request()->query('overdue') === '1') {
            $query->whereIn('status', $activeStatuses)
                ->whereNotNull('due_at')
                ->where('due_at', '<', now());
        }

        if (request()->query('due') === 'today') {
            $query->whereIn('status', $activeStatuses)
                ->whereBetween('due_at', [today()->startOfDay(), today()->endOfDay()]);
        }

        return $query;
    }
}
