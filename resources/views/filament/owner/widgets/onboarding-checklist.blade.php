<x-filament-widgets::widget>
    @if ($visible)
    <x-filament::section>
        <x-slot name="heading">
            Mulai dalam beberapa langkah
        </x-slot>

        <x-slot name="description">
            Selesaikan langkah inti berikut agar {{ $tenant->name }} siap menerima order. Langkah selesai tercentang otomatis.
        </x-slot>

        <x-slot name="headerEnd">
            <x-filament::button
                color="gray"
                size="sm"
                outlined
                wire:click="dismiss"
                wire:confirm="Sembunyikan checklist ini? Anda tetap bisa mengatur semuanya dari menu di samping."
            >
                Sembunyikan
            </x-filament::button>
        </x-slot>

        <div class="space-y-5">
            <div>
                <div class="mb-2 flex items-center justify-between text-sm">
                    <span class="font-medium text-gray-950 dark:text-white">Progress langkah inti</span>
                    <span class="font-semibold text-gray-950 dark:text-white">{{ $progress }}%</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-800">
                    <div
                        class="h-full rounded-full bg-primary-500 transition-all"
                        style="width: {{ $progress }}%"
                    ></div>
                </div>
            </div>

            <ol class="space-y-3">
                @foreach ($steps as $step)
                    <li class="flex flex-col gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-800 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-start gap-3">
                            @if ($step['completed'])
                                <x-filament::icon
                                    icon="heroicon-o-check-circle"
                                    class="mt-0.5 h-6 w-6 shrink-0 text-success-500"
                                />
                            @else
                                <x-filament::icon
                                    icon="heroicon-o-clock"
                                    class="mt-0.5 h-6 w-6 shrink-0 text-gray-400"
                                />
                            @endif

                            <div>
                                <p class="font-medium text-gray-950 dark:text-white">
                                    {{ $step['title'] }}
                                    @if ($step['optional'])
                                        <x-filament::badge color="gray" class="ml-2">Opsional</x-filament::badge>
                                    @endif
                                    @if ($step['completed'])
                                        <x-filament::badge color="success" class="ml-2">Selesai</x-filament::badge>
                                    @endif
                                </p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    {{ $step['description'] }}
                                </p>
                            </div>
                        </div>

                        @unless ($step['completed'])
                            <x-filament::button tag="a" :href="$step['url']" size="sm" class="shrink-0">
                                {{ $step['action_label'] }}
                            </x-filament::button>
                        @endunless
                    </li>
                @endforeach
            </ol>
        </div>
    </x-filament::section>
    @endif
</x-filament-widgets::widget>
