<x-filament-panels::page>
    <div class="space-y-8">
    <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 sm:p-6">
        <div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-center">
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Langganan Anda</p>
                    <x-filament::badge :color="match ($subscription?->status) {
                        'active' => 'success',
                        'trialing' => 'info',
                        'past_due', 'grace_period' => 'warning',
                        'expired', 'cancelled' => 'danger',
                        default => 'gray',
                    }">
                        {{ str($subscription?->status ?? 'unknown')->replace('_', ' ')->title() }}
                    </x-filament::badge>
                </div>
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <h2 class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">{{ $subscription?->plan?->name ?? 'Belum berlangganan' }}</h2>
                    @if ($subscription?->current_period_end)
                        <span class="text-sm text-gray-500 dark:text-gray-400">Aktif sampai {{ $subscription->current_period_end->format('d M Y') }}</span>
                    @elseif ($subscription?->trial_ends_at)
                        <span class="text-sm text-gray-500 dark:text-gray-400">Trial sampai {{ $subscription->trial_ends_at->format('d M Y') }}</span>
                    @endif
                </div>
                <p class="text-sm text-gray-500 dark:text-gray-400">Kelola paket dan penagihan untuk operasional laundry Anda.</p>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:min-w-64">
                <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Mulai periode</p>
                    <p class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $subscription?->current_period_start?->format('d M Y') ?? '—' }}</p>
                </div>
                <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-gray-800">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Akhir periode</p>
                    <p class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $subscription?->current_period_end?->format('d M Y') ?? '—' }}</p>
                </div>
            </div>
        </div>
    </div>


        <section class="space-y-8">
            <div class="mx-auto max-w-2xl space-y-3 text-center">
                <p class="text-sm font-semibold uppercase tracking-wider text-primary-600 dark:text-primary-400">Paket berlangganan</p>
                <h2 class="mt-2 text-3xl font-bold tracking-tight text-gray-950 dark:text-white sm:text-4xl">Pilih paket yang tepat untuk bisnis laundry Anda</h2>
                <p class="mx-auto mt-3 max-w-2xl text-sm leading-6 text-gray-500 dark:text-gray-400">Sesuaikan paket dengan kebutuhan outlet dan tim Anda. Anda dapat mengubah paket kapan saja.</p>
            </div>

            @php
                $yearlySavingsLabel = \App\Models\Plan::yearlySavingsLabel($plans);
            @endphp

            <div class="mb-8 flex flex-col items-center gap-3">
                <p class="text-sm font-medium text-gray-600 dark:text-gray-300">Pilih periode pembayaran</p>
                <div class="inline-flex rounded-full bg-gray-100 p-1.5 shadow-inner dark:bg-gray-800" role="group" aria-label="Periode berlangganan">
                    <button
                        type="button"
                        wire:click="$set('billingInterval', 'monthly')"
                        aria-pressed="{{ $billingInterval === 'monthly' ? 'true' : 'false' }}"
                        class="rounded-full px-6 py-2.5 text-sm font-semibold transition {{ $billingInterval === 'monthly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' }}"
                    >Bulanan</button>
                    <button
                        type="button"
                        wire:click="$set('billingInterval', 'yearly')"
                        aria-pressed="{{ $billingInterval === 'yearly' ? 'true' : 'false' }}"
                        class="flex items-center gap-2 rounded-full px-6 py-2.5 text-sm font-semibold transition {{ $billingInterval === 'yearly' ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white' : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' }}"
                    >Tahunan @if ($yearlySavingsLabel) <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300">{{ $yearlySavingsLabel }}</span> @endif</button>
                </div>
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

                        <article class="relative flex h-full flex-col rounded-2xl border {{ $isCurrentPlan ? 'border-primary-400 ring-2 ring-primary-400/30' : 'border-gray-200 dark:border-gray-700' }} bg-white p-6 transition duration-200 hover:-translate-y-1 hover:shadow-lg dark:bg-gray-900">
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
                                <p class="mt-1 text-3xl font-extrabold tracking-tight text-gray-950 dark:text-white">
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
                                @if ($isCurrentPlan)
                                    <div class="flex w-full items-center justify-center gap-2 rounded-xl bg-primary-50 px-4 py-3 text-sm font-semibold text-primary-700 dark:bg-primary-950/40 dark:text-primary-300">
                                        <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5" />
                                        Paket saat ini
                                    </div>
                                @elseif ($planPrice !== null)
                                    <x-filament::button
                                        class="w-full"
                                        size="lg"
                                        wire:click="startCheckout({{ $plan->id }})"
                                        wire:loading.attr="disabled"
                                        wire:target="startCheckout({{ $plan->id }})"
                                    >
                                        {{ $currentPrice !== null && (float) $planPrice < (float) $currentPrice ? 'Downgrade plan' : ($currentPrice !== null && (float) $planPrice > (float) $currentPrice ? 'Upgrade plan' : 'Pilih paket') }}
                                        <x-slot name="icon">
                                            <x-filament::icon icon="{{ $currentPrice !== null && (float) $planPrice < (float) $currentPrice ? 'heroicon-m-arrow-down-right' : 'heroicon-m-arrow-up-right' }}" />
                                        </x-slot>
                                    </x-filament::button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif


        </section>

        @if ($checkoutSession)
            @php
                $quote = $checkoutSession->quote_snapshot ?? [];
                $changeType = $quote['change_type'] ?? 'initial';
                $currency = $quote['currency'] ?? 'IDR';
                $isDowngrade = $changeType === 'downgrade';
                $isUpgrade = $changeType === 'upgrade';
            @endphp

            <div
                class="fixed inset-0 z-[100] flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4 backdrop-blur-sm"
                role="dialog"
                aria-modal="true"
                aria-labelledby="checkout-review-title"
            >
                <div class="my-auto w-full max-w-lg overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex items-start justify-between border-b border-gray-200 px-6 py-4 dark:border-gray-800">
                        <div>
                            <h2 id="checkout-review-title" class="text-lg font-bold text-gray-950 dark:text-white">Konfirmasi Langganan</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Periksa rincian paket sebelum melanjutkan.</p>
                        </div>
                        <button
                            type="button"
                            wire:click="cancelCheckout"
                            aria-label="Tutup konfirmasi langganan"
                            class="rounded-lg p-2 text-gray-400 transition hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200"
                        >
                            <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                        </button>
                    </div>

                    <div class="max-h-[80vh] space-y-5 overflow-y-auto p-6">
                        <div class="flex items-center justify-between gap-4 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800">
                            <div class="min-w-0">
                                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Paket Dipilih</p>
                                <p class="mt-1 truncate text-base font-bold text-gray-950 dark:text-white">{{ $quote['plan_name'] ?? $checkoutSession->plan?->name }}</p>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                    {{ ($quote['billing_interval'] ?? $checkoutSession->billing_interval) === 'yearly' ? 'Tahunan' : 'Bulanan' }}
                                </p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="text-xs text-gray-500 dark:text-gray-400">Harga paket</p>
                                <p class="mt-1 text-sm font-bold text-gray-950 dark:text-white">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['unit_price'] ?? 0) }}</p>
                            </div>
                        </div>

                        @if ($isUpgrade)
                            <div class="flex gap-3 rounded-xl border border-primary-200 bg-primary-50 p-4 dark:border-primary-800 dark:bg-primary-950/30">
                                <x-filament::icon icon="heroicon-m-calculator" class="mt-0.5 h-5 w-5 shrink-0 text-primary-600 dark:text-primary-400" />
                                <div>
                                    <p class="text-sm font-semibold text-primary-900 dark:text-primary-200">Penyesuaian Prorata Otomatis</p>
                                    <p class="mt-1 text-sm leading-5 text-primary-800 dark:text-primary-300">
                                        Sisa masa aktif paket Anda saat ini akan otomatis dikreditkan ke tagihan upgrade.
                                    </p>
                                </div>
                            </div>
                        @elseif ($isDowngrade)
                            <div class="flex gap-3 rounded-xl border border-info-200 bg-info-50 p-4 dark:border-info-800 dark:bg-info-950/30">
                                <x-filament::icon icon="heroicon-m-calendar-days" class="mt-0.5 h-5 w-5 shrink-0 text-info-600 dark:text-info-400" />
                                <div>
                                    <p class="text-sm font-semibold text-info-900 dark:text-info-200">Downgrade Terjadwal</p>
                                    <p class="mt-1 text-sm leading-5 text-info-800 dark:text-info-300">
                                        Tidak ada pembayaran sekarang. Paket saat ini tetap aktif hingga periode berakhir, lalu paket baru mulai pada {{ isset($quote['effective_at']) ? \Illuminate\Support\Carbon::parse($quote['effective_at'])->format('d M Y') : 'akhir periode' }}.
                                    </p>
                                </div>
                            </div>
                        @endif

                        @if ($checkoutSession->status === 'quote_changed')
                            <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950 dark:text-warning-200">
                                Harga atau periode berubah sejak checkout dimulai. Rincian di bawah telah diperbarui. Periksa kembali sebelum mengonfirmasi.
                            </div>
                        @endif

                        <div class="space-y-3">
                            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Ringkasan Tagihan</h3>

                            @if ($isDowngrade)
                                <div class="flex items-center justify-between gap-4 text-sm">
                                    <span class="text-gray-600 dark:text-gray-300">Tagihan paket berikutnya</span>
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['next_period_amount'] ?? $quote['unit_price'] ?? 0) }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-4 border-t border-gray-200 pt-3 dark:border-gray-700">
                                    <span class="font-semibold text-gray-950 dark:text-white">Dibayar sekarang</span>
                                    <span class="text-lg font-bold text-gray-950 dark:text-white">{{ $currency }} {{ \App\Support\MoneyFormatter::format(0) }}</span>
                                </div>
                                <p class="text-xs leading-5 text-gray-500 dark:text-gray-400">Tagihan paket baru akan dibuat saat periode paket saat ini berakhir.</p>
                            @elseif ($isUpgrade)
                                <div class="flex items-center justify-between gap-4 text-sm">
                                    <span class="text-gray-600 dark:text-gray-300">Paket saat ini</span>
                                    <span class="text-right font-medium text-gray-950 dark:text-white">{{ $quote['current_plan_name'] ?? '—' }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-4 text-sm">
                                    <span class="text-gray-600 dark:text-gray-300">Harga paket baru (sisa periode)</span>
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['prorated_subtotal'] ?? 0) }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-4 text-sm">
                                    <span class="text-success-600 dark:text-success-400">Kredit Prorata (Sisa Periode)</span>
                                    <span class="font-medium text-success-600 dark:text-success-400">-{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['prorate_credit'] ?? 0) }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-4 border-t border-gray-200 pt-3 dark:border-gray-700">
                                    <span class="font-semibold text-gray-950 dark:text-white">Total prorata dibayar sekarang</span>
                                    <span class="text-lg font-bold text-primary-700 dark:text-primary-300">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</span>
                                </div>
                            @else
                                <div class="flex items-center justify-between gap-4 text-sm">
                                    <span class="text-gray-600 dark:text-gray-300">Subtotal</span>
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['unit_price'] ?? 0) }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-4 border-t border-gray-200 pt-3 dark:border-gray-700">
                                    <span class="font-semibold text-gray-950 dark:text-white">Total tagihan</span>
                                    <span class="text-lg font-bold text-primary-700 dark:text-primary-300">{{ $currency }} {{ \App\Support\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</span>
                                </div>
                                <p class="text-xs leading-5 text-gray-500 dark:text-gray-400">
                                    Periode layanan:
                                    {{ isset($quote['period_start']) ? \Illuminate\Support\Carbon::parse($quote['period_start'])->format('d M Y') : '—' }}
                                    –
                                    {{ isset($quote['period_end']) ? \Illuminate\Support\Carbon::parse($quote['period_end'])->format('d M Y') : '—' }}
                                </p>
                            @endif
                        </div>
                    </div>

                    <div class="flex flex-col-reverse gap-3 border-t border-gray-200 bg-gray-50 px-6 py-4 dark:border-gray-800 dark:bg-gray-800/60 sm:flex-row sm:justify-end">
                        <x-filament::button
                            color="gray"
                            outlined
                            wire:click="cancelCheckout"
                            wire:loading.attr="disabled"
                            wire:target="cancelCheckout"
                        >
                            Batal
                        </x-filament::button>
                        <x-filament::button
                            wire:click="confirmCheckout"
                            wire:loading.attr="disabled"
                            wire:target="confirmCheckout"
                        >
                            {{ $isDowngrade ? 'Konfirmasi jadwal downgrade' : 'Konfirmasi & lanjutkan' }}
                            <x-slot name="icon">
                                <x-filament::icon icon="heroicon-m-shield-check" />
                            </x-slot>
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        @if ($scheduledPlanChange)
            <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h2 class="mb-4 text-xl font-bold text-gray-950 dark:text-white">Perubahan paket terjadwal</h2>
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
            </section>
        @endif

        @if ($upgradeBreakdown)
            <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h2 class="mb-3 text-xl font-bold text-gray-950 dark:text-white">Rincian upgrade yang menunggu pembayaran</h2>
                <p class="text-sm text-gray-600 dark:text-gray-300">Total invoice prorata tersimpan: {{ $upgradeBreakdown['invoice']->currency }} {{ \App\Support\MoneyFormatter::format($upgradeBreakdown['invoice']->total_amount) }}.</p>
            </section>
        @endif

        <section class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="mb-5">
                <h2 class="text-xl font-bold text-gray-950 dark:text-white">Riwayat pembayaran</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Invoice menampilkan periode layanan, bukan hanya tanggal penerbitan atau pembayaran.</p>
            </div>

            {{ $this->table }}

            @unless ($gatewayConfigured)
                <p class="mt-4 text-sm text-warning-600">Payment gateway belum dikonfigurasi. Hubungi administrator platform.</p>
            @endunless
        </section>
    </div>
</x-filament-panels::page>
