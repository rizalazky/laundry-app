<?php

namespace App\Filament\App\Pages\Tenancy;

use App\Models\Branch;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Facades\Filament;
use Filament\Pages\Tenancy\EditTenantProfile;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditBranchProfile extends EditTenantProfile
{
    public static function getLabel(): string
    {
        return 'Pengaturan Cabang';
    }

    public static function canView(Model $tenant): bool
    {
        $user = Auth::user();

        return $user !== null && Gate::forUser($user)->allows('view', $tenant);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Nama Cabang')
                ->required()
                ->maxLength(255),

            TextInput::make('code')
                ->label('Kode Cabang')
                ->disabled()
                ->dehydrated(false),

            TextInput::make('phone')
                ->label('No. WhatsApp Cabang')
                ->tel()
                ->maxLength(25),

            Textarea::make('address')
                ->label('Alamat Lengkap')
                ->rows(2),

            Select::make('package_grouping_mode')
                ->label('Pengelompokan Paket Produksi')
                ->options([
                    'operator' => 'Operator Produksi',
                    'cashier' => 'Kasir',
                ])
                ->default('operator')
                ->native(false)
                ->required()
                ->helperText('Operator Produksi: paket dikelompokkan setelah order diterima. Kasir: kasir dapat mengelompokkan item saat membuat order, tetapi boleh melewati langkah ini.')
                ->visible(fn (Get $get): bool => ! (bool) $get('is_workshop')
                    && (Auth::user()?->role === 'tenant_owner'
                        || (Auth::user()?->role === 'branch_manager' && Auth::user()?->hasPermissionTo('branches.manage')))),

            Textarea::make('receipt_footer')
                ->label('Catatan Bawah Struk')
                ->placeholder('Contoh: Komplain maksimal 1x24 jam dengan menyertakan nota.')
                ->rows(2),

            Toggle::make('is_workshop')
                ->label('Central Workshop (Pusat Produksi)')
                ->live()
                ->visible(fn () => Auth::user()?->role === 'tenant_owner'),

            Select::make('workshop_ids')
                ->label('Workshop Pengerjaan')
                ->helperText('Pilih workshop yang menerima pekerjaan dari outlet ini. Mapping hanya tersedia untuk workshop aktif dalam tenant yang sama.')
                ->multiple()
                ->live()
                ->searchable()
                ->preload()
                ->options(fn (): array => Branch::query()
                    ->where('tenant_id', Auth::user()?->tenant_id)
                    ->where('is_workshop', true)
                    ->where('is_active', true)
                    ->when(Filament::getTenant(), fn ($query, $branch) => $query->where('id', '!=', $branch->getKey()))
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->visible(fn (Get $get): bool => Auth::user()?->role === 'tenant_owner' && ! (bool) $get('is_workshop')),

            Select::make('default_workshop_id')
                ->label('Workshop Default')
                ->helperText('Semua order baru dari outlet ini otomatis dikirim ke workshop default. Ubah pengaturan ini jika tujuan produksi berubah.')
                ->options(fn (Get $get): array => Branch::query()
                    ->where('tenant_id', Auth::user()?->tenant_id)
                    ->where('is_workshop', true)
                    ->where('is_active', true)
                    ->whereIn('id', array_map('intval', (array) $get('workshop_ids')))
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->required(fn (Get $get): bool => count((array) $get('workshop_ids')) > 0)
                ->visible(fn (Get $get): bool => Auth::user()?->role === 'tenant_owner' && ! (bool) $get('is_workshop') && count((array) $get('workshop_ids')) > 0),
        ]);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        Gate::authorize('update', $record);

        $workshopIds = $data['workshop_ids'] ?? [];
        unset($data['workshop_ids']);

        $isTenantOwner = Auth::user()?->role === 'tenant_owner';

        if ($record->is_workshop || (bool) ($data['is_workshop'] ?? false)) {
            unset($data['package_grouping_mode']);
        } elseif (array_key_exists('package_grouping_mode', $data)
            && ! in_array($data['package_grouping_mode'], ['operator', 'cashier'], true)) {
            throw ValidationException::withMessages([
                'data.package_grouping_mode' => 'Pilih mode pengelompokan paket yang valid.',
            ]);
        }

        if (! $isTenantOwner) {
            unset($data['is_workshop'], $data['default_workshop_id']);
            $workshopIds = [];
        }

        $wasWorkshop = (bool) $record->is_workshop;
        $willBeWorkshop = (bool) ($data['is_workshop'] ?? $wasWorkshop);
        $defaultWorkshopId = $isTenantOwner
            ? (filled($data['default_workshop_id'] ?? null) ? (int) $data['default_workshop_id'] : null)
            : ($record->default_workshop_id === null ? null : (int) $record->default_workshop_id);

        if ($isTenantOwner && ($willBeWorkshop || $workshopIds === [])) {
            $defaultWorkshopId = null;
        } elseif ($isTenantOwner) {
            $workshopIds = array_values(array_unique(array_map('intval', $workshopIds)));

            if ($defaultWorkshopId === null && count($workshopIds) === 1) {
                $defaultWorkshopId = $workshopIds[0];
            }

            if ($defaultWorkshopId === null || ! in_array($defaultWorkshopId, $workshopIds, true)) {
                throw ValidationException::withMessages([
                    'data.default_workshop_id' => 'Pilih satu workshop default dari daftar workshop yang ditugaskan ke outlet ini.',
                ]);
            }
        }

        if ($isTenantOwner) {
            $data['default_workshop_id'] = $defaultWorkshopId;
        }

        if ($wasWorkshop !== $willBeWorkshop) {
            $hasMappings = DB::table('outlet_workshops')
                ->where('tenant_id', $record->tenant_id)
                ->where(fn ($query) => $query
                    ->where('outlet_id', $record->getKey())
                    ->orWhere('workshop_id', $record->getKey()))
                ->exists();

            if ($hasMappings) {
                throw ValidationException::withMessages([
                    'data.is_workshop' => 'Hapus mapping outlet dan workshop terlebih dahulu sebelum mengubah tipe lokasi.',
                ]);
            }
        }

        return DB::transaction(function () use ($record, $data, $workshopIds, $willBeWorkshop): Model {
            $record->update($data);

            if (Auth::user()?->role === 'tenant_owner') {
                $record->syncWorkshops($willBeWorkshop ? [] : $workshopIds);
            }

            return $record;
        });
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['default_workshop_id'] = Filament::getTenant()?->default_workshop_id;
        $data['package_grouping_mode'] = Filament::getTenant()?->package_grouping_mode ?? 'operator';
        $data['workshop_ids'] = Filament::getTenant()?->workshops()
            ->pluck('branches.id')
            ->map(fn ($id): int => (int) $id)
            ->all() ?? [];

        return $data;
    }
}
