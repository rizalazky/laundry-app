<?php

namespace App\Filament\Owner\Resources\Customers\Pages;

use App\Filament\Owner\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;
}
