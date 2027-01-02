<?php

namespace App\Filament\Owner\Resources\Orders\Pages;

use App\Filament\App\Resources\Orders\Pages\ViewOrder as AppViewOrder;
use App\Filament\Owner\Resources\Orders\OrderResource;
use Filament\Actions\ActionGroup;

class ViewOrder extends AppViewOrder
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                $this->assignCourierTaskAction(),
            ])
                ->label('Produksi & Kurir')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->button(),

            ActionGroup::make([
                $this->approveCancellationAction(),
                $this->rejectCancellationAction(),
                $this->cancelOrderAction(),
                $this->approveAdjustmentAction(),
                $this->rejectAdjustmentAction(),
                $this->payAdjustmentAction(),
                $this->adjustmentHistoryAction(),
            ])
                ->label('Administrasi')
                ->icon('heroicon-o-ellipsis-horizontal')
                ->button(),
        ];
    }
}
