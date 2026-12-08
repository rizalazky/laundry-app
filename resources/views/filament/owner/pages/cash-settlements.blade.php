<x-filament-panels::page>
    <div
        x-data="{ activeTab: 'pending' }"
        class="space-y-6"
    >
        <x-filament::tabs label="Data setoran">
            <x-filament::tabs.item
                alpine-active="activeTab === 'pending'"
                x-on:click="activeTab = 'pending'"
                icon="heroicon-m-clock"
            >
                Pengajuan Menunggu Verifikasi
            </x-filament::tabs.item>

            <x-filament::tabs.item
                alpine-active="activeTab === 'history'"
                x-on:click="activeTab = 'history'"
                icon="heroicon-m-check-circle"
            >
                Riwayat Setoran
            </x-filament::tabs.item>
        </x-filament::tabs>

        <div x-cloak x-show="activeTab === 'pending'">
            @livewire(\\App\\Filament\\Owner\\Widgets\\PendingCashDepositRequests::class, key('owner-pending-cash-deposits'))
        </div>

        <div x-cloak x-show="activeTab === 'history'">
            {{ $this->table }}
        </div>
    </div>
</x-filament-panels::page>
