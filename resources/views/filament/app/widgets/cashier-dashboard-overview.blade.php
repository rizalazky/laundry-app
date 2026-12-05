<div class="space-y-5 pb-24 md:pb-0">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm text-gray-500 dark:text-gray-400">Selamat datang kembali,</p>
            <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $cashier->name }}</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $branch->name }} · Dashboard Kasir</p>
        </div>
        <x-filament::button tag="a" :href="\App\Filament\App\Pages\PointOfSale::getUrl()" icon="heroicon-m-plus" size="lg">
            Buat Transaksi
        </x-filament::button>
    </div>

    <x-filament::section>
        <x-slot name="heading">Pengingat Transaksi</x-slot>
        <x-slot name="description">Pantau order yang membutuhkan tindak lanjut hari ini.</x-slot>

        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <a href="{{ \App\Filament\App\Resources\Orders\OrderResource::getUrl('index') }}" class="rounded-xl border border-danger-200 bg-danger-50 p-4 transition hover:bg-danger-100 dark:border-danger-900 dark:bg-danger-950/30 dark:hover:bg-danger-950/50">
                <p class="text-sm font-medium text-danger-700 dark:text-danger-300">Terlambat</p>
                <p class="mt-2 text-3xl font-bold tabular-nums text-danger-800 dark:text-danger-200">{{ number_format($metrics['overdue']) }}</p>
                <p class="mt-1 text-xs text-danger-700/80 dark:text-danger-300/80">Melewati estimasi selesai</p>
            </a>
            <a href="{{ \App\Filament\App\Resources\Orders\OrderResource::getUrl('index') }}" class="rounded-xl border border-warning-200 bg-warning-50 p-4 transition hover:bg-warning-100 dark:border-warning-900 dark:bg-warning-950/30 dark:hover:bg-warning-950/50">
                <p class="text-sm font-medium text-warning-700 dark:text-warning-300">Harus Selesai Hari Ini</p>
                <p class="mt-2 text-3xl font-bold tabular-nums text-warning-800 dark:text-warning-200">{{ number_format($metrics['dueToday']) }}</p>
                <p class="mt-1 text-xs text-warning-700/80 dark:text-warning-300/80">Jatuh tempo hari ini</p>
            </a>
            <a href="{{ \App\Filament\App\Resources\Orders\OrderResource::getUrl('index') }}" class="rounded-xl border border-primary-200 bg-primary-50 p-4 transition hover:bg-primary-100 dark:border-primary-900 dark:bg-primary-950/30 dark:hover:bg-primary-950/50">
                <p class="text-sm font-medium text-primary-700 dark:text-primary-300">Order Baru</p>
                <p class="mt-2 text-3xl font-bold tabular-nums text-primary-800 dark:text-primary-200">{{ number_format($metrics['newToday']) }}</p>
                <p class="mt-1 text-xs text-primary-700/80 dark:text-primary-300/80">Diterima hari ini</p>
            </a>
            <a href="{{ \App\Filament\App\Resources\Orders\OrderResource::getUrl('index', ['activeTab' => 'ready']) }}" class="rounded-xl border border-success-200 bg-success-50 p-4 transition hover:bg-success-100 dark:border-success-900 dark:bg-success-950/30 dark:hover:bg-success-950/50">
                <p class="text-sm font-medium text-success-700 dark:text-success-300">Siap Diambil</p>
                <p class="mt-2 text-3xl font-bold tabular-nums text-success-800 dark:text-success-200">{{ number_format($metrics['ready']) }}</p>
                <p class="mt-1 text-xs text-success-700/80 dark:text-success-300/80">Menunggu pelanggan</p>
            </a>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Menu Pintasan</x-slot>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
            @foreach ($shortcuts as $shortcut)
                <a href="{{ $shortcut['url'] }}" @class([
                    'group flex min-h-28 flex-col justify-between rounded-xl border p-4 transition',
                    'border-primary-300 bg-primary-50 hover:bg-primary-100 dark:border-primary-800 dark:bg-primary-950/40 dark:hover:bg-primary-950/70' => $shortcut['primary'],
                    'border-gray-200 bg-white hover:bg-gray-50 dark:border-gray-800 dark:bg-gray-900 dark:hover:bg-gray-800' => ! $shortcut['primary'],
                ])>
                    <span @class([
                        'flex size-10 items-center justify-center rounded-lg',
                        'bg-primary-600 text-white' => $shortcut['primary'],
                        'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200' => ! $shortcut['primary'],
                    ])>
                        <x-filament::icon :icon="$shortcut['icon']" class="size-6" />
                    </span>
                    <span class="mt-3 block">
                        <span class="block text-sm font-semibold text-gray-950 dark:text-white">{{ $shortcut['label'] }}</span>
                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $shortcut['description'] }}</span>
                    </span>
                </a>
            @endforeach
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Absensi Hari Ini</x-slot>
        @if ($attendance)
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-semibold text-success-700 dark:text-success-300">Sudah absen masuk</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Jam masuk {{ $attendance->clock_in?->format('H:i') ?? '—' }}</p>
                </div>
                <x-filament::badge :color="$attendance->clock_out ? 'gray' : 'success'">
                    {{ $attendance->clock_out ? 'Sudah clock out' : 'Sedang bertugas' }}
                </x-filament::badge>
            </div>
        @else
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-semibold text-warning-700 dark:text-warning-300">Belum ada absensi hari ini</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Pastikan kehadiran dicatat sesuai prosedur outlet.</p>
                </div>
                <x-filament::badge color="warning">Belum absen</x-filament::badge>
            </div>
        @endif
        <div class="mt-4">
            <x-filament::button tag="a" color="gray" outlined :href="\App\Filament\App\Resources\Attendances\AttendanceResource::getUrl('index')" icon="heroicon-m-clock">
                Buka Presensi
            </x-filament::button>
        </div>
    </x-filament::section>

    <nav aria-label="Navigasi kasir" class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white/95 px-2 pt-2 pb-[env(safe-area-inset-bottom)] shadow-lg backdrop-blur dark:border-gray-800 dark:bg-gray-950/95 md:hidden">
        <div class="mx-auto grid max-w-lg grid-cols-5 items-end gap-1">
            @foreach ($navigation as $item)
                <a href="{{ $item['url'] }}" @class([
                    'flex min-h-14 flex-col items-center justify-center gap-1 rounded-xl px-1 text-[11px] font-medium transition',
                    'text-primary-600 dark:text-primary-400' => $item['active'] && empty($item['primary']),
                    'text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-900' => ! $item['active'] && empty($item['primary']),
                    'text-white' => ! empty($item['primary']),
                ])>
                    @if (! empty($item['primary']))
                        <span class="-mt-6 flex size-12 items-center justify-center rounded-full bg-primary-600 shadow-lg ring-4 ring-white dark:ring-gray-950">
                            <x-filament::icon :icon="$item['icon']" class="size-6" />
                        </span>
                    @else
                        <x-filament::icon :icon="$item['icon']" class="size-5" />
                    @endif
                    <span>{{ $item['label'] }}</span>
                </a>
            @endforeach
        </div>
    </nav>
</div>
