<x-filament-panels::page>
    <form wire:submit="createJournal" class="space-y-6">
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
    </form>
</x-filament-panels::page>
