<?php

namespace App\Filament\Owner\Resources\ChartOfAccounts;

use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Builder;

class ChartOfAccountResource extends \App\Filament\App\Resources\ChartOfAccounts\ChartOfAccountResource
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('finance.manage') ?? false);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListChartOfAccounts::route('/'),
            'create' => Pages\CreateChartOfAccount::route('/create'),
        ];
    }
}
