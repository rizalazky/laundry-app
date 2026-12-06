<?php

namespace App\Filament\Owner\Resources\Investors;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class InvestorResource extends \App\Filament\App\Resources\Investors\InvestorResource
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('investors.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('investors.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate()
            && (int) $record->tenant_id === (int) Auth::user()?->tenant_id
            && $record->branch !== null
            && (int) $record->branch->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with('branch')
            ->orderBy('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvestors::route('/'),
            'create' => Pages\CreateInvestor::route('/create'),
            'edit' => Pages\EditInvestor::route('/{record}/edit'),
        ];
    }
}
