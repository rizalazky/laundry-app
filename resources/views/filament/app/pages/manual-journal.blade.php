<x-filament-panels::page>
    @if ($this->isReadOnly())
        <x-filament::section>
            <div class="flex items-center gap-3">
                <x-filament::badge color="warning">Read-only</x-filament::badge>
                <p class="text-sm text-gray-600 dark:text-gray-300">Jurnal dapat dilihat, tetapi jurnal baru tidak dapat dibuat sampai langganan diperpanjang.</p>
            </div>
        </x-filament::section>
    @endif

    <form wire:submit="createJournal" class="space-y-6">
        <fieldset @disabled($this->isReadOnly()) class="m-0 min-w-0 space-y-6 border-0 p-0">
            {{ $this->form }}

            <div class="flex justify-end">
                <x-filament::button
                    type="submit"
                    icon="heroicon-m-check"
                    wire:loading.attr="disabled"
                    wire:target="createJournal"
                >
                    <span wire:loading.remove wire:target="createJournal">Simpan Jurnal</span>
                    <span wire:loading wire:target="createJournal">Menyimpan...</span>
                </x-filament::button>
            </div>
        </fieldset>
    </form>
</x-filament-panels::page>
