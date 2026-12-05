<?php

namespace App\Filament\Owner\Resources\ProfitSharings;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ProfitSharingResource extends \App\Filament\App\Resources\ProfitSharings\ProfitSharingResource
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('investors.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['investor.branch', 'journal'])
            ->orderByDesc('period_month')
            ->orderBy('id');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListProfitSharings::route('/')];
    }
}
