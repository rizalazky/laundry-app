<?php

namespace App\Filament\Owner\Resources\Branches;

use App\Filament\Owner\Resources\Branches\Pages\CreateBranch;
use App\Filament\Owner\Resources\Branches\Pages\EditBranch;
use App\Filament\Owner\Resources\Branches\Pages\ListBranches;
use App\Filament\Owner\Resources\Branches\Schemas\BranchForm;
use App\Filament\Owner\Resources\Branches\Tables\BranchesTable;
use App\Models\Branch;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BranchResource extends Resource
{
    protected static ?string $model = Branch::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|UnitEnum|null $navigationGroup = 'Outlet & Workshop';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Outlet & Workshop';

    protected static ?string $modelLabel = 'Lokasi';

    protected static ?string $pluralModelLabel = 'Outlet & Workshop';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['workshops', 'defaultWorkshop']);
    }

    public static function form(Schema $schema): Schema
    {
        return BranchForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BranchesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBranches::route('/'),
            'create' => CreateBranch::route('/create'),
            'edit' => EditBranch::route('/{record}/edit'),
        ];
    }
}
