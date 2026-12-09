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
                        <p class="text-xs text-gray-500 dark:text-gray-400">Rp {{ number_format((float) $line['price'], 0, ',', '.') }} / {{ $line['unit_label'] }}</p>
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
                    <span class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">Rp {{ number_format((float) $line['subtotal'], 0, ',', '.') }}</span>
                </div>
                <div class="mt-3">
                    <label for="pos-cart-notes-{{ $line['line_key'] }}" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Instruksi khusus item (opsional)</label>
                    <x-filament::input.wrapper>
                        <textarea
                            id="pos-cart-notes-{{ $line['line_key'] }}"
                            rows="2"
                            maxlength="5000"
                            wire:change="updateItemNotes('{{ $line['line_key'] }}', $event.target.value)"
                            placeholder="Contoh: pisahkan pakaian putih, jangan dilipat..."
                            class="fi-input block w-full border-none bg-transparent px-3 py-2 text-sm text-gray-950 outline-none transition duration-75 placeholder:text-gray-400 focus:ring-0 disabled:text-gray-500 disabled:[-webkit-text-fill-color:theme(colors.gray.500)] dark:text-white dark:placeholder:text-gray-500 sm:text-sm"
                        >{{ $line['notes'] }}</textarea>
                    </x-filament::input.wrapper>
                    @error('cart.'.$line['line_key'].'.notes') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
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
            <span class="text-lg font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $livewire->subtotal(), 0, ',', '.') }}</span>
        </div>
        <x-filament::button type="button" color="primary" size="xl" class="w-full" wire:click="continueToSummary" :disabled="count($livewire->cartLines()) === 0">
            Lanjut ke Ringkasan
        </x-filament::button>
    </div>
</div>