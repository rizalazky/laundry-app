<div class="space-y-5 pb-24 md:pb-0">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm text-gray-500 dark:text-gray-400">Selamat datang kembali,</p>
            <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $cashier->name }}</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $branch->name }} · Dashboard Kasir</p>
        </div>
        <x-filament::button tag="a" :href="\\App\\Filament\\App\\Pages\\PointOfSale::getUrl()" icon="heroicon-m-plus" size="lg">
            Buat Transaksi
        </x-filament::button>
    </div>

    <x-filament::section>
        <x-slot name="heading">Pengingat Transaksi</x-slot>
        <x-slot name="description">Pantau order yang membutuhkan tindak lanjut hari ini.</x-slot>

        <div class="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <x-filament::button
                tag="a"
                color="danger"
                outlined
                :href="\\App\\Filament\\App\\Resources\\Orders\\OrderResource::getUrl('index', ['filters' => ['deadline' => ['value' => 'overdue']]])"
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
                :href="\\App\\Filament\\App\\Resources\\Orders\\OrderResource::getUrl('index', ['filters' => ['deadline' => ['value' => 'today']]])"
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
                :href="\\App\\Filament\\App\\Resources\\Orders\\OrderResource::getUrl('index', ['filters' => ['status' => ['values' => ['received']]]])"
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
                :href="\\App\\Filament\\App\\Resources\\Orders\\OrderResource::getUrl('index', ['filters' => ['status' => ['values' => ['ready']]]])"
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
        <x-slot name="heading">Menu Pintasan</x-slot>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
            @foreach ($shortcuts as $shortcut)
                <x-filament::button
                    tag="a"
                    :href="$shortcut['url']"
                    :icon="$shortcut['icon']"
                    :color="$shortcut['primary'] ? 'primary' : 'gray'"
                    :outlined="! $shortcut['primary']"
                    class="h-full w-full !flex-col !items-start !justify-between !whitespace-normal !py-4"
                >
                    <span class="mt-2 flex w-full flex-col items-start gap-1 text-left">
                        <span class="text-sm font-semibold">{{ $shortcut['label'] }}</span>
                        <span class="text-xs font-normal opacity-75">{{ $shortcut['description'] }}</span>
                    </span>
                </x-filament::button>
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
            <x-filament::button tag="a" color="gray" outlined :href="\\App\\Filament\\App\\Resources\\Attendances\\AttendanceResource::getUrl('index')" icon="heroicon-m-clock">
                Buka Presensi
            </x-filament::button>
        </div>
    </x-filament::section>
</div>
