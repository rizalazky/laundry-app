<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Funnel checkout subscription</x-slot>
        <x-slot name="description">Pantau perjalanan tenant dari mulai review paket, konfirmasi, pembuatan invoice, hingga pembayaran. Sesi yang berakhir tanpa konfirmasi tercatat sebagai kedaluwarsa, bukan dianggap dibatalkan hanya karena browser ditutup.</x-slot>

        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
