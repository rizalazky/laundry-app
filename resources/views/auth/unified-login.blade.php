<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Masuk · Laundry App</title>
    @vite('resources/css/filament/app/theme.css')
    @filamentStyles
</head>
<body class="min-h-screen bg-gray-50 dark:bg-gray-950">
    <main class="flex min-h-screen items-center justify-center px-4 py-12">
        <div class="w-full max-w-md space-y-8">
            <div class="text-center">
                <h1 class="text-3xl font-bold tracking-tight text-gray-950 dark:text-white">Laundry App</h1>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">Masuk ke portal perusahaan dan operasional</p>
            </div>

            <x-filament::section>
                <form method="POST" action="{{ route('login.store') }}" class="space-y-6">
                    @csrf

                    <div>
                        <label for="email" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">Email</label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="email"
                                name="email"
                                type="email"
                                autocomplete="username"
                                required
                                autofocus
                                value="{{ old('email') }}"
                            />
                        </x-filament::input.wrapper>
                        @error('email')
                            <p class="mt-2 text-sm text-danger-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="password" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">Password</label>
                        <x-filament::input.wrapper>
                            <x-filament::input
                                id="password"
                                name="password"
                                type="password"
                                autocomplete="current-password"
                                required
                            />
                        </x-filament::input.wrapper>
                        @error('password')
                            <p class="mt-2 text-sm text-danger-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="flex items-center justify-between gap-4">
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <x-filament::input.checkbox name="remember" value="1" />
                            Ingat saya
                        </label>

                        <a href="{{ route('filament.app.auth.password-reset.request') }}"
                            class="text-sm font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300">
                            Lupa kata sandi?
                        </a>
                    </div>

                    <x-filament::button type="submit" class="w-full">
                        Masuk
                    </x-filament::button>
                </form>
            </x-filament::section>

            <p class="text-center text-xs text-gray-500 dark:text-gray-400">Akses khusus pemilik usaha dan karyawan terdaftar.</p>
        </div>
    </main>
    @filamentScripts
</body>
</html>
