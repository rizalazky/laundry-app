<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">Pilih paket yang sesuai</x-slot>
            <x-slot name="description">Bandingkan fitur dan harga. Anda akan melihat ringkasan biaya serta waktu perubahan paket sebelum mengonfirmasi pembelian.</x-slot>

            <div class="mb-5 max-w-xs">
                <label for="planBillingInterval" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">Periode berlangganan</label>
                <x-filament::input.select id="planBillingInterval" wire:model.live="billingInterval">
                    <option value="monthly">Bulanan</option>
                    <option value="yearly">Tahunan</option>
                </x-filament::input.select>
            </div>

            @if ($plans->isEmpty())
                <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                    Belum ada paket yang tersedia. Silakan hubungi administrator platform.
                </p>
            @else
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($plans as $plan)
                        @php
                            $planPrice = $billingInterval === 'yearly' ? $plan->yearly_price : $plan->monthly_price;
                            $currentPrice = $subscription?->plan
                                ? ($billingInterval === 'yearly' ? $subscription->plan->yearly_price : $subscription->plan->monthly_price)
                                : null;
                            $isCurrentPlan = $subscription?->plan_id === $plan->id;
                            $isInitialPurchase = $subscription && $subscription->current_period_start === null && $subscription->current_period_end === null;
                            $isUpgrade = !$isInitialPurchase && $currentPrice !== null && $planPrice !== null && (float) $planPrice > (float) $currentPrice;
                            $isDowngrade = !$isInitialPurchase && $currentPrice !== null && $planPrice !== null && (float) $planPrice < (float) $currentPrice;
                        @endphp

                        <article class="flex h-full flex-col rounded-xl border {{ $isCurrentPlan ? 'border-primary-400 ring-1 ring-primary-400' : 'border-gray-200 dark:border-gray-700' }} p-5">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $plan->name }}</h3>
                                    @if ($plan->description)
                                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $plan->description }}</p>
                                    @endif
                                </div>
                                @if ($isCurrentPlan)
                                    <x-filament::badge color="success">Paket saat ini</x-filament::badge>
                                @endif
                            </div>

                            <div class="mt-5">
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $billingInterval === 'yearly' ? 'Tagihan tahunan' : 'Tagihan bulanan' }}</p>
                                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                                    @if ($planPrice === null)
                                        Tidak tersedia
                                    @elseif ((float) $planPrice <= 0)
                                        Gratis
                                    @else
                                        {{ $plan->currency }} {{ \App\Support\MoneyFormatter::format($planPrice) }}
                                    @endif
                                </p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $billingInterval === 'yearly' ? 'per tahun' : 'per bulan' }}
                                </p>
                            </div>

                            @if ($plan->features->isNotEmpty())
                                <div class="mt-5 flex-1">
                                    <p class="mb-2 text-sm font-medium text-gray-950 dark:text-white">Fitur dan limit</p>
                                    <ul class="space-y-2 text-sm">
                                        @foreach ($plan->features as $feature)
                                            <li class="flex items-start justify-between gap-3">
                                                <span class="text-gray-600 dark:text-gray-300">{{ match ($feature->feature_code) {
                                                    'max_outlets' => 'Maksimal Outlet',
                                                    'max_users' => 'Maksimal Pengguna',
                                                    default => str($feature->feature_code)->replace('_', ' ')->title(),
                                                } }}</span>
                                                <span class="text-right font-medium text-gray-950 dark:text-white">
                                                    @if (is_bool($feature->value))
                                                        {{ $feature->value ? 'Termasuk' : 'Tidak termasuk' }}
                                                    @elseif ($feature->value === 'unlimited')
                                                        Tanpa batas
                                                    @elseif ($feature->value === null)
                                                        —
                                                    @else
                                                        {{ $feature->value }}
                                                    @endif
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @else
                                <p class="mt-5 flex-1 text-sm text-gray-500 dark:text-gray-400">Detail fitur dan limit belum dikonfigurasi.</p>
                            @endif

                            <div class="mt-6">
                                @if ($isInitialPurchase)
                                    <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-gray-700">
                                        <x-filament::input.radio name="selectedPlanId" value="{{ $plan->id }}" wire:model="selectedPlanId" />
                                        Pilih paket ini
                                    </label>
                                @elseif ($subscription && $planPrice !== null)
                                    <x-filament::button
                                        class="w-full"
                                        color="{{ $isCurrentPlan ? 'gray' : 'primary' }}"
                                        wire:click="startCheckout({{ $plan->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="startCheckout({{ $plan->id }})"
                                    >
                                        {{ $isCurrentPlan ? 'Perpanjang paket' : ($isUpgrade ? 'Upgrade paket' : ($isDowngrade ? 'Jadwalkan downgrade' : 'Pilih paket')) }}
                                    </x-filament::button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            @if ($subscription && $subscription->current_period_start === null && $subscription->current_period_end === null)
                <div class="mt-5 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <x-filament::button
                        wire:click="startInitialCheckout"
                        wire:loading.attr="disabled"
                        wire:target="startInitialCheckout"
                        icon="heroicon-m-arrow-right"
                    >
                        Lanjutkan ke review pembelian
                    </x-filament::button>
                    @error('selectedPlanId')
                        <p class="text-sm text-danger-600">{{ $message }}</p>
                    @enderror
                </div>
            @endif
        </x-filament::section>

        @if ($checkoutSession)
            @php $quote = $checkoutSession->quote_snapshot ?? []; @endphp
            <x-filament::section>
                <x-slot name="heading">Review pembelian</x-slot>
                <x-slot name="description">Pastikan paket, periode, dan waktu perubahan sudah benar. Invoice belum dibuat sampai Anda mengonfirmasi.</x-slot>

                <div class="grid gap-4 md:grid-cols-2">
                    <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Paket yang dipilih</p>
                        <p class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $quote['plan_name'] ?? $checkoutSession->plan?->name }}</p>
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ ucfirst($quote['billing_interval'] ?? $checkoutSession->billing_interval) }}</p>
                        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Harga paket</p>
                        <p class="font-semibold text-gray-950 dark:text-white">
                            {{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['unit_price'] ?? 0) }}
                        </p>
                    </div>

                    @if (($quote['change_type'] ?? null) === 'downgrade')
                        <div class="rounded-xl border border-info-200 p-4 dark:border-info-800">
                            <x-filament::badge color="info">Downgrade terjadwal</x-filament::badge>
                            <p class="mt-3 text-sm text-gray-700 dark:text-gray-200">Tidak ada invoice atau pembayaran sekarang. Paket saat ini tetap aktif sampai periode berakhir.</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Paket baru mulai</p>
                            <p class="font-semibold text-gray-950 dark:text-white">{{ isset($quote['effective_at']) ? \Illuminate\Support\Carbon::parse($quote['effective_at'])->format('d M Y H:i') : '—' }}</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Tagihan periode berikutnya</p>
                            <p class="text-lg font-bold text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['next_period_amount'] ?? 0) }}</p>
                        </div>
                    @elseif (($quote['change_type'] ?? null) === 'upgrade')
                        <div class="rounded-xl border border-primary-200 p-4 dark:border-primary-800">
                            <x-filament::badge color="success">Upgrade prorata</x-filament::badge>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Paket saat ini</p>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $quote['current_plan_name'] ?? '—' }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Selisih harga paket</p>
                            <p class="font-medium text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['price_difference'] ?? 0) }}</p>
                            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Dibayar sekarang (prorata)</p>
                            <p class="text-2xl font-bold text-primary-700 dark:text-primary-300">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Paket baru aktif setelah pembayaran tervalidasi.</p>
                        </div>
                    @else
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Total pembayaran setelah konfirmasi</p>
                            <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Periode layanan: {{ isset($quote['period_start']) ? \Illuminate\Support\Carbon::parse($quote['period_start'])->format('d M Y') : '—' }} – {{ isset($quote['period_end']) ? \Illuminate\Support\Carbon::parse($quote['period_end'])->format('d M Y') : '—' }}</p>
                        </div>
                    @endif
                </div>

                @if ($checkoutSession->status === 'quote_changed')
                    <div class="mt-4 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                        Harga atau periode berubah sejak checkout dimulai. Tinjau ringkasan terbaru sebelum mengonfirmasi.
                    </div>
                @endif

                <div class="mt-5 flex flex-wrap gap-3">
                    <x-filament::button wire:click="confirmCheckout" wire:loading.attr="disabled" wire:target="confirmCheckout">
                        Konfirmasi {{ ($quote['change_type'] ?? null) === 'downgrade' ? 'jadwal downgrade' : 'pembelian' }}
                    </x-filament::button>
                    <x-filament::button color="gray" outlined wire:click="cancelCheckout" wire:loading.attr="disabled" wire:target="cancelCheckout">
                        Batalkan
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif

        @if ($scheduledPlanChange)
            <x-filament::section>
                <x-slot name="heading">Perubahan paket terjadwal</x-slot>
                <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <x-filament::badge color="{{ $scheduledPlanChange->status === 'scheduled' ? 'info' : 'warning' }}">{{ $scheduledPlanChange->status === 'scheduled' ? 'Scheduled' : 'Invoice diterbitkan' }}</x-filament::badge>
                        <p class="mt-2 font-semibold text-gray-950 dark:text-white">{{ $scheduledPlanChange->fromPlan?->name }} → {{ $scheduledPlanChange->toPlan?->name }}</p>
                        @if ($scheduledPlanChange->status === 'scheduled')
                            <p class="text-sm text-gray-600 dark:text-gray-300">Berlaku {{ $scheduledPlanChange->effective_at->format('d M Y H:i') }}. Invoice akan dibuat saat periode saat ini berakhir.</p>
                        @else
                            <p class="text-sm text-gray-600 dark:text-gray-300">Invoice sudah diterbitkan. Paket berubah setelah pembayaran tervalidasi.</p>
                        @endif
                    </div>
                    @if ($scheduledPlanChange->status === 'scheduled')
                        <x-filament::button color="gray" outlined wire:click="cancelScheduledDowngrade" wire:confirm="Batalkan jadwal downgrade ini?">
                            Batalkan jadwal
                        </x-filament::button>
                    @endif
                </div>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">Status langganan</x-slot>
            <x-slot name="description">Ringkasan paket dan periode layanan bisnis Anda.</x-slot>

            @if ($subscription)
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Paket saat ini</p>
                        <p class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ $subscription->plan?->name ?? '—' }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Status</p>
                        <p class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ str($subscription->status)->replace('_', ' ')->title() }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Trial berakhir</p>
                        <p class="mt-1 font-medium text-gray-950 dark:text-white">{{ $subscription->trial_ends_at?->format('d M Y H:i') ?? '—' }}</p>
                    </div>
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Periode layanan berakhir</p>
                        <p class="mt-1 font-medium text-gray-950 dark:text-white">{{ $subscription->current_period_end?->format('d M Y H:i') ?? 'Belum ada' }}</p>
                    </div>
                </div>
            @else
                <p class="text-sm text-danger-600">Data subscription belum tersedia. Hubungi administrator platform.</p>
            @endif
        </x-filament::section>

        @if ($upgradeBreakdown)
            <x-filament::section>
                <x-slot name="heading">Rincian upgrade yang menunggu pembayaran</x-slot>
                <p class="text-sm text-gray-600 dark:text-gray-300">Total invoice prorata tersimpan: {{ $upgradeBreakdown['invoice']->currency }} {{ \App\Support\MoneyFormatter::format($upgradeBreakdown['invoice']->total_amount) }}.</p>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">Riwayat invoice</x-slot>
            <x-slot name="description">Invoice menampilkan periode layanan, bukan hanya tanggal penerbitan atau pembayaran.</x-slot>

            {{ $this->table }}

            @unless ($gatewayConfigured)
                <p class="mt-4 text-sm text-warning-600">Payment gateway belum dikonfigurasi. Hubungi administrator platform.</p>
            @endunless
        </x-filament::section>
    </div>
</x-filament-panels::page>
