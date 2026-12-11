<x-filament-panels::page>
    <div class="mx-auto w-full max-w-3xl space-y-6">
        @if ($this->isReadOnly())
            <x-filament::section>
                <div class="flex items-center gap-3">
                    <x-filament::badge color="warning">Read-only</x-filament::badge>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Pengaturan dapat dilihat, tetapi perubahan dinonaktifkan sampai langganan diperpanjang.</p>
                </div>
            </x-filament::section>
        @endif

        <form wire:submit="save" class="space-y-6">
            <fieldset @disabled($this->isReadOnly()) class="m-0 min-w-0 space-y-6 border-0 p-0">
                {{ $this->form }}

                <div class="flex justify-end">
                    <x-filament::button type="submit" icon="heroicon-m-check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">Simpan pengaturan</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </x-filament::button>
                </div>
            </fieldset>
        </form>
    </div>
</x-filament-panels::page>
