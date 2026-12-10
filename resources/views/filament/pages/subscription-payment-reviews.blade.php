<x-filament-panels::page>
    <x-filament::section>
        Pembayaran di bawah ini telah dikonfirmasi oleh payment gateway setelah invoice melewati batas waktu.
        Pembayaran dan invoice tidak diaktifkan otomatis. Tandai sudah ditinjau setelah tindak lanjut dilakukan di luar sistem.
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
