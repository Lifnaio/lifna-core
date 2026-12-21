@props(['title' => '', 'subtitle' => null, 'footer' => null])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <x-lifna::theme-script />
</head>

{{-- Signed-out pages: one narrow column, the product mark, the form in a card. --}}

<body class="h-full bg-canvas text-sm text-fg antialiased">
    <main class="flex min-h-full flex-col items-center px-4 py-12 sm:py-20">
        <a href="{{ route('welcome') }}"
            class="mb-8 rounded-control focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent">
            <x-lifna-brand::logo product="cloud" />
        </a>
        <div class="w-full max-w-sm">
            <h1 class="text-center text-xl font-semibold tracking-tight text-fg">{{ $title }}</h1>
            @if ($subtitle)
                <p class="mt-1 text-center text-fg-muted">{{ $subtitle }}</p>
            @endif

            <div class="mt-6 rounded-card border border-line bg-surface p-5 shadow-surface sm:p-6">
                @if ($errors->any())
                    <x-lifna::alert tone="danger" class="mb-4">
                        <ul class="list-inside list-disc space-y-1">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </x-lifna::alert>
                @endif

                @if (session('success'))
                    <x-lifna::alert tone="success" class="mb-4">{{ session('success') }}</x-lifna::alert>
                @endif

                @if (session('error'))
                    <x-lifna::alert tone="danger" class="mb-4">{{ session('error') }}</x-lifna::alert>
                @endif

                {{ $slot }}
            </div>

            @if ($footer)
                <p class="mt-6 text-center text-fg-muted">{{ $footer }}</p>
            @endif
        </div>
        <p class="mt-auto pt-12 text-xs text-fg-subtle">
            <x-lifna::link :href="route('terms')" :subtle="true">Terms</x-lifna::link>
            ·
            <x-lifna::link :href="route('privacy')" :subtle="true">Privacy</x-lifna::link>
        </p>
    </main>
</body>

</html>
