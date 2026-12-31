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

        <div class="grid grid-cols-1 min-[420px]:grid-cols-2 gap-3 xl:grid-cols-4">
            <x-filament::button
                tag="a"
                color="danger"
                outlined
                :href="\App\Filament\App\Resources\Orders\OrderResource::getUrl('index', ['filters' => ['deadline' => ['value' => 'overdue']]])"
                class="h-full w-full !items-start !justify-start !whitespace-normal !px-4 !py-3"
            >
                <span class="flex w-full flex-col items-start gap-1 text-left">
                    <span class="text-sm font-medium">Terlambat</span>
                    <span class="text-3xl font-bold tabular-nums">{{ number_format($metrics['overdue']) }}</span>
                    <span class="text-xs font-normal">Melewati estimasi selesai</span>
                </span>
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="warning"
                outlined
                :href="\App\Filament\App\Resources\Orders\OrderResource::getUrl('index', ['filters' => ['deadline' => ['value' => 'today']]])"
                class="h-full w-full !items-start !justify-start !whitespace-normal !px-4 !py-3"
            >
                <span class="flex w-full flex-col items-start gap-1 text-left">
                    <span class="text-sm font-medium">Harus Selesai Hari Ini</span>
                    <span class="text-3xl font-bold tabular-nums">{{ number_format($metrics['dueToday']) }}</span>
                    <span class="text-xs font-normal">Jatuh tempo hari ini</span>
                </span>
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="primary"
                outlined
                :href="\App\Filament\App\Resources\Orders\OrderResource::getUrl('index', ['filters' => ['status' => ['values' => ['received']]]])"
                class="h-full w-full !items-start !justify-start !whitespace-normal !px-4 !py-3"
            >
                <span class="flex w-full flex-col items-start gap-1 text-left">
                    <span class="text-sm font-medium">Order Baru</span>
                    <span class="text-3xl font-bold tabular-nums">{{ number_format($metrics['newToday']) }}</span>
                    <span class="text-xs font-normal">Diterima hari ini</span>
                </span>
            </x-filament::button>

            <x-filament::button
                tag="a"
                color="success"
                outlined
                :href="\App\Filament\App\Resources\Orders\OrderResource::getUrl('index', ['filters' => ['status' => ['values' => ['ready']]]])"
                class="h-full w-full !items-start !justify-start !whitespace-normal !px-4 !py-3"
            >
                <span class="flex w-full flex-col items-start gap-1 text-left">
                    <span class="text-sm font-medium">Siap Diambil</span>
                    <span class="text-3xl font-bold tabular-nums">{{ number_format($metrics['ready']) }}</span>
                    <span class="text-xs font-normal">Menunggu pelanggan</span>
                </span>
            </x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">
            Menu Pintasan
        </x-slot>

        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
            @foreach ($shortcuts as $shortcut)
                @php
                    $isPrimary = $shortcut['primary'] ?? false;
                @endphp

                <a
                    href="{{ $shortcut['url'] }}"
                    @class([
                        'group relative flex h-full flex-col justify-between gap-4 rounded-xl p-4 ring-1 transition duration-200 hover:-translate-y-0.5 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500',
                        'bg-primary-600 text-white ring-primary-600 hover:bg-primary-500 dark:bg-primary-500 dark:ring-primary-500 dark:hover:bg-primary-400' => $isPrimary,
                        'bg-white text-gray-950 ring-gray-950/10 hover:bg-gray-50 hover:ring-primary-500/50 dark:bg-gray-900 dark:text-white dark:ring-white/10 dark:hover:bg-white/5' => ! $isPrimary,
                    ])
                >
                    <div class="flex items-center justify-between gap-2">
                        <div @class([
                            'flex h-10 w-10 items-center justify-center rounded-lg transition duration-200 group-hover:scale-105',
                            'bg-white/20 text-white' => $isPrimary,
                            'bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400' => ! $isPrimary,
                        ])>
                            <x-filament::icon
                                :icon="$shortcut['icon']"
                                class="h-5 w-5"
                            />
                        </div>

                        <x-filament::icon
                            icon="heroicon-m-arrow-up-right"
                            @class([
                                'h-4 w-4 opacity-0 transition duration-200 group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:opacity-100',
                                'text-white/80' => $isPrimary,
                                'text-gray-400 dark:text-gray-500' => ! $isPrimary,
                            ])
                        />
                    </div>

                    <div class="flex flex-col gap-1">
                        <span class="text-sm font-semibold leading-tight">
                            {{ $shortcut['label'] }}
                        </span>

                        @if (! empty($shortcut['description']))
                            <span @class([
                                'line-clamp-2 text-xs leading-relaxed',
                                'text-primary-100' => $isPrimary,
                                'text-gray-500 dark:text-gray-400' => ! $isPrimary,
                            ])>
                                {{ $shortcut['description'] }}
                            </span>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    </x-filament::section>

    @if (\App\Filament\App\Resources\Attendances\AttendanceResource::canAccess())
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
    @endif
</div>
