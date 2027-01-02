<div class="flex h-full min-h-0 w-full flex-col gap-4">
    <div class="flex items-center justify-between">
        <h3 class="text-base font-semibold text-gray-950 dark:text-white">Keranjang</h3>
        <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-700 dark:bg-gray-800 dark:text-gray-200">{{ count($livewire->cartLines()) }}</span>
    </div>

    <div class="min-h-0 flex-1 space-y-3 overflow-y-auto pr-1 scrollbar-none">
        @forelse ($livewire->cartLines() as $line)
            <div wire:key="pos-cart-{{ $line['line_key'] }}" class="rounded-lg border border-gray-100 p-3 dark:border-gray-800">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p class="font-semibold text-gray-900 dark:text-white">{{ $line['name'] }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Rp {{ $livewire->formatMoney((float) $line['price']) }} / {{ $line['unit_label'] }}</p>
                    </div>
                    <x-filament::button type="button" color="gray" wire:click="removeFromCart('{{ $line['line_key'] }}')" aria-label="Hapus {{ $line['name'] }}" class="rounded-md p-1">
                        <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" />
                    </x-filament::button>
                </div>
                <div class="mt-3 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <x-filament::button type="button" size="sm" color="gray" outlined icon="heroicon-m-minus" wire:click="updateQuantity('{{ $line['line_key'] }}', {{ max(0, (float) $line['quantity'] - ($line['unit'] === 'pcs' ? 1 : 0.5)) }})" class="h-9! w-9! min-w-9! p-0!" aria-label="Kurangi jumlah" />
                        <x-filament::input type="number" min="{{ $line['unit'] === 'pcs' ? 1 : 0.01 }}" step="{{ $line['unit'] === 'pcs' ? 1 : 0.01 }}" value="{{ $line['quantity'] }}" wire:change="updateQuantity('{{ $line['line_key'] }}', $event.target.value)" class="w-20 text-center text-sm" />
                        <x-filament::button type="button" size="sm" color="gray" outlined icon="heroicon-m-plus" wire:click="updateQuantity('{{ $line['line_key'] }}', {{ (float) $line['quantity'] + ($line['unit'] === 'pcs' ? 1 : 0.5) }})" class="h-9! w-9! min-w-9! p-0!" aria-label="Tambah jumlah" />
                    </div>
                    <span class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">Rp {{ $livewire->formatMoney((float) $line['subtotal']) }}</span>
                </div>
                <div class="mt-3">
                    <label for="pos-cart-notes-{{ $line['line_key'] }}" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Instruksi khusus item (opsional)</label>
                    @if (filled($line['notes']))
                        <p class="mb-2 whitespace-pre-line text-xs text-gray-600 dark:text-gray-300">{{ $line['notes'] }}</p>
                    @else
                        <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">Belum ada instruksi khusus.</p>
                    @endif
                    <x-filament::button
                        type="button"
                        size="sm"
                        color="gray"
                        outlined
                        icon="heroicon-m-pencil-square"
                        wire:click="editCartLine('{{ $line['line_key'] }}')"
                    >
                        {{ filled($line['notes']) ? 'Ubah instruksi' : 'Tambah instruksi' }}
                    </x-filament::button>
                </div>
            </div>
        @empty
            <div class="rounded-lg bg-gray-50 px-4 py-10 text-center dark:bg-gray-800">
                <x-filament::icon icon="heroicon-o-shopping-cart" class="mx-auto h-8 w-8 text-gray-400" />
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Keranjang masih kosong</p>
            </div>
        @endforelse
    </div>

    <div class="shrink-0 space-y-3 border-t border-gray-200 pt-4 dark:border-gray-700">
        <div class="flex items-center justify-between">
            <span class="font-semibold text-gray-900 dark:text-white">Subtotal</span>
            <span class="text-lg font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ $livewire->formatMoney((float) $livewire->subtotal()) }}</span>
        </div>
        <x-filament::button type="button" color="primary" size="xl" class="w-full" wire:click="continueToSummary">
            Lanjut ke Ringkasan
        </x-filament::button>
        @if (count($livewire->cartLines()) === 0)
            <p class="text-center text-sm text-gray-500 dark:text-gray-400">Tambahkan minimal satu layanan untuk melanjutkan checkout.</p>
        @endif
    </div>
</div>