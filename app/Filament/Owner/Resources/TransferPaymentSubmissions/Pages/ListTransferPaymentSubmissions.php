<?php

namespace App\Filament\Owner\Resources\TransferPaymentSubmissions\Pages;

use App\Filament\Owner\Resources\TransferPaymentSubmissions\TransferPaymentSubmissionResource;
use Filament\Resources\Pages\ListRecords;

class ListTransferPaymentSubmissions extends ListRecords
{
    protected static string $resource = TransferPaymentSubmissionResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
