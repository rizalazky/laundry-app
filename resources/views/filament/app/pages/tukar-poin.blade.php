<x-filament-panels::page>
    @if ($this->isReadOnly())
        <x-filament::section>
            <div class="flex items-center gap-3">
                <x-filament::badge color="warning">Read-only</x-filament::badge>
                <p class="text-sm text-gray-600 dark:text-gray-300">Poin dapat dilihat, tetapi penukaran baru tidak dapat dilakukan sampai langganan diperpanjang.</p>
            </div>
        </x-filament::section>
    @endif

    @if ($lastCustomerName !== null)
        <x-filament::section>
            <div class="space-y-2">
                <p class="text-base font-semibold text-success-700 dark:text-success-400">Penukaran berhasil</p>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ $lastCustomerName }} menukar {{ number_format($lastPointsSpent, 0, ',', '.') }} poin untuk
                    <span class="font-medium text-gray-900 dark:text-white">{{ $lastRewardName }}</span>.
                    Sisa saldo: {{ number_format($lastRemainingBalance, 0, ',', '.') }} poin.
                </p>
                @if ($lastVoucherCode !== null)
                    <p class="text-sm text-gray-600 dark:text-gray-300">Berikan kode voucher ini ke pelanggan. Voucher dimasukkan di POS sebagai Kode Voucher dan hanya dapat digunakan oleh pelanggan ini.</p>
                    <p class="w-fit rounded-lg bg-gray-100 px-4 py-2 font-mono text-2xl font-bold tracking-widest text-gray-950 dark:bg-gray-800 dark:text-white">{{ $lastVoucherCode }}</p>
                    @if ($lastVoucherExpiresAt !== null)
                        <p class="text-xs text-gray-500 dark:text-gray-400">Berlaku sampai {{ $lastVoucherExpiresAt }}. Poin sudah terpotong; voucher yang kedaluwarsa tidak mengembalikan poin secara otomatis.</p>
                    @endif
                @else
                    <p class="text-sm text-gray-600 dark:text-gray-300">Serahkan hadiah barang ke pelanggan.</p>
                @endif
                <div class="pt-2">
                    <x-filament::button type="button" color="gray" outlined wire:click="resetRedemption">Tukar Lagi</x-filament::button>
                </div>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section>
        <x-slot name="heading">1. Pilih Pelanggan</x-slot>

        @if ($customer = $this->selectedCustomer())
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="font-semibold text-gray-900 dark:text-white">{{ $customer->name }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $customer->phone ?: 'Nomor HP belum diisi' }} · Saldo {{ number_format((int) $customer->loyalty_points, 0, ',', '.') }} poin</p>
                </div>
                <x-filament::button type="button" color="gray" outlined wire:click="clearCustomer">Ganti Pelanggan</x-filament::button>
            </div>
        @else
            <div class="space-y-2">
                <label for="tukar-poin-customer-search" class="block text-sm text-gray-600 dark:text-gray-300">Cari nama atau nomor HP pelanggan</label>
                <x-filament::input id="tukar-poin-customer-search" type="text" placeholder="Ketik nama atau nomor HP" wire:model.live.debounce.300ms="customerSearch" class="w-full" />
                @error('customerId') <p class="text-xs text-danger-600">{{ $message }}</p> @enderror
                @foreach ($this->customerSearchResults() as $result)
                    <button type="button" wire:click="selectCustomer({{ $result['id'] }})" class="flex w-full items-center justify-between gap-3 rounded-lg border border-gray-200 px-4 py-3 text-left hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800">
                        <span>
                            <span class="block font-medium text-gray-900 dark:text-white">{{ $result['name'] }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $result['phone'] ?: 'Nomor HP belum diisi' }}</span>
                        </span>
                        <span class="text-sm font-semibold tabular-nums text-primary-700 dark:text-primary-400">{{ number_format($result['loyalty_points'], 0, ',', '.') }} poin</span>
                    </button>
                @endforeach
                @if (trim($customerSearch) !== '' && $this->customerSearchResults() === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">Pelanggan tidak ditemukan.</p>
                @endif
            </div>
        @endif
    </x-filament::section>

    @if ($this->selectedCustomer() !== null)
        <x-filament::section>
            <x-slot name="heading">2. Pilih Hadiah</x-slot>

            <div class="space-y-2">
                @error('pointRewardId') <p class="text-xs text-danger-600">{{ $message }}</p> @enderror
                @forelse ($this->rewardOptions() as $reward)
                    <label @class([
                        'flex items-center justify-between gap-3 rounded-lg border px-4 py-3',
                        'border-primary-500 bg-primary-50 dark:bg-primary-400/10' => $pointRewardId === $reward['id'],
                        'border-gray-200 dark:border-gray-700' => $pointRewardId !== $reward['id'],
                        'cursor-pointer' => $reward['affordable'],
                        'opacity-50' => ! $reward['affordable'],
                    ])>
                        <span class="flex items-center gap-3">
                            <input type="radio" wire:model.live="pointRewardId" value="{{ $reward['id'] }}" @disabled(! $reward['affordable']) class="text-primary-600 focus:ring-primary-500" />
                            <span>
                                <span class="block font-medium text-gray-900 dark:text-white">{{ $reward['reward_name'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">
                                    @if ((float) $reward['discount_amount'] > 0)
                                        Voucher diskon Rp {{ number_format((float) $reward['discount_amount'], 0, ',', '.') }}
                                    @else
                                        Hadiah barang
                                    @endif
                                    · Stok {{ $reward['stock'] === null ? 'tanpa batas' : number_format((float) $reward['stock'], 0, ',', '.') }}
                                    @unless ($reward['affordable'])
                                        · Poin tidak cukup
                                    @endunless
                                </span>
                            </span>
                        </span>
                        <span class="text-sm font-semibold tabular-nums text-primary-700 dark:text-primary-400">{{ number_format($reward['points_required'], 0, ',', '.') }} poin</span>
                    </label>
                @empty
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada hadiah poin aktif yang stoknya tersedia.</p>
                @endforelse
            </div>
        </x-filament::section>

        @if ($selectedReward = $this->selectedReward())
            <x-filament::section>
                <x-slot name="heading">3. Konfirmasi Penukaran</x-slot>

                <div class="space-y-4">
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        {{ number_format($selectedReward['points_required'], 0, ',', '.') }} poin akan langsung dipotong dari saldo pelanggan.
                        @if ((float) $selectedReward['discount_amount'] > 0)
                            Pelanggan menerima kode voucher diskon Rp {{ number_format((float) $selectedReward['discount_amount'], 0, ',', '.') }} yang hanya dapat digunakan oleh pelanggan ini di POS.
                        @else
                            Serahkan hadiah barang ke pelanggan setelah penukaran berhasil.
                        @endif
                    </p>
                    <div class="flex justify-end">
                        <x-filament::button
                            type="button"
                            icon="heroicon-m-gift"
                            wire:click="redeem"
                            wire:confirm="Tukarkan {{ number_format($selectedReward['points_required'], 0, ',', '.') }} poin untuk {{ $selectedReward['reward_name'] }}?"
                            wire:loading.attr="disabled"
                            wire:target="redeem"
                            :disabled="$this->isReadOnly()"
                        >
                            <span wire:loading.remove wire:target="redeem">Tukar Poin</span>
                            <span wire:loading wire:target="redeem">Memproses...</span>
                        </x-filament::button>
                    </div>
                </div>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
