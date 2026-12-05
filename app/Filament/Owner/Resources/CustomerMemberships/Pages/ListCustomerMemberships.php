<?php

namespace App\Filament\Owner\Resources\CustomerMemberships\Pages;

use App\Filament\Owner\Resources\CustomerMemberships\CustomerMembershipResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomerMemberships extends ListRecords
{
    protected static string $resource = CustomerMembershipResource::class;
}
