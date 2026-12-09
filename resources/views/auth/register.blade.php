<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Daftar Pemilik Laundry — {{ config('app.name', 'Laundry App') }}</title>
    @vite('resources/css/filament/app/theme.css')
    @filamentStyles
</head>
<body class="min-h-screen bg-gray-50 font-sans text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
    <main class="mx-auto flex min-h-screen max-w-3xl items-center justify-center px-4 py-10">
        <div class="w-full rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-10 dark:border-gray-800 dark:bg-gray-900">
            <a href="{{ route('home') }}" class="text-sm font-semibold text-primary-600 hover:text-primary-700 dark:text-primary-400">← Laundry App</a>

            <div class="mt-6">
                <p class="text-sm font-semibold uppercase tracking-wider text-primary-600 dark:text-primary-400">Mulai kelola bisnis Anda</p>
                <h1 class="mt-2 text-3xl font-bold tracking-tight">Daftar pemilik laundry</h1>
                <p class="mt-2 text-sm leading-6 text-gray-600 dark:text-gray-400">
                    Buat akun usaha. Tenant dan outlet pertama disiapkan otomatis. Masa trial dimulai setelah email Anda diverifikasi.
                </p>
            </div>

            @if ($errors->any())
                <div class="mt-6 rounded-lg border border-danger-200 bg-danger-50 p-4 text-sm text-danger-700 dark:border-danger-800 dark:bg-danger-950/30 dark:text-danger-300" role="alert">
                    <p class="font-semibold">Periksa kembali data pendaftaran:</p>
                    <ul class="mt-2 list-inside list-disc space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('register.store') }}" class="mt-8 space-y-6">
                @csrf

                <section class="space-y-4">
                    <h2 class="border-b border-gray-100 pb-2 text-sm font-semibold dark:border-gray-800">Informasi pemilik</h2>
                    <div class="space-y-2">
                        <label for="owner_name" class="text-sm font-medium">Nama lengkap</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="owner_name" name="owner_name" type="text" value="{{ old('owner_name') }}" required autocomplete="name" />
                        </x-filament::input.wrapper>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <label for="email" class="text-sm font-medium">Email</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email" />
                            </x-filament::input.wrapper>
                        </div>
                        <div class="space-y-2">
                            <label for="phone" class="text-sm font-medium">No. WhatsApp (opsional)</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="phone" name="phone" type="tel" value="{{ old('phone') }}" autocomplete="tel" />
                            </x-filament::input.wrapper>
                        </div>
                    </div>
                </section>

                <section class="space-y-4">
                    <h2 class="border-b border-gray-100 pb-2 text-sm font-semibold dark:border-gray-800">Informasi usaha</h2>
                    <div class="space-y-2">
                        <label for="business_name" class="text-sm font-medium">Nama usaha / laundry</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="business_name" name="business_name" type="text" value="{{ old('business_name') }}" required />
                        </x-filament::input.wrapper>
                    </div>
                    <div class="space-y-2">
                        <label for="branch_name" class="text-sm font-medium">Nama outlet pertama (opsional)</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="branch_name" name="branch_name" type="text" value="{{ old('branch_name', 'Outlet Utama') }}" />
                        </x-filament::input.wrapper>
                    </div>
                    <div class="space-y-2">
                        <label for="address" class="text-sm font-medium">Alamat outlet (opsional)</label>
                        <x-filament::input.wrapper>
                            <textarea id="address" name="address" rows="2" class="fi-input block w-full border-none bg-transparent px-3 py-2 text-base text-gray-950 outline-none transition placeholder:text-gray-400 focus:ring-0 sm:text-sm dark:text-white">{{ old('address') }}</textarea>
                        </x-filament::input.wrapper>
                    </div>
                </section>

                <section class="space-y-4">
                    <h2 class="border-b border-gray-100 pb-2 text-sm font-semibold dark:border-gray-800">Keamanan akun</h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-2">
                            <label for="password" class="text-sm font-medium">Password</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="password" name="password" type="password" required autocomplete="new-password" />
                            </x-filament::input.wrapper>
                            <p class="text-xs text-gray-500 dark:text-gray-400">Minimal 8 karakter.</p>
                        </div>
                        <div class="space-y-2">
                            <label for="password_confirmation" class="text-sm font-medium">Konfirmasi password</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" />
                            </x-filament::input.wrapper>
                        </div>
                    </div>
                </section>

                <x-filament::button type="submit" class="w-full">
                    Buat akun dan outlet pertama
                </x-filament::button>
            </form>

            <p class="mt-6 text-center text-sm text-gray-600 dark:text-gray-400">
                Sudah punya akun?
                <a href="{{ route('filament.app.auth.login') }}" class="font-semibold text-primary-600 hover:text-primary-700 dark:text-primary-400">Masuk di sini</a>
            </p>
        </div>
    </main>
    @filamentScripts
</body>
</html>
