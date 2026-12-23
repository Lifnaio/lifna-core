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
    <x-app-notifications />
</head>

{{-- Signed-out pages on Lifna UI's auth-shell: the product mark, one heading, the form in a card. --}}

<body class="h-full text-sm text-fg antialiased">
    <a href="#main"
        class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-control focus:bg-surface focus:px-3 focus:py-2 focus:text-fg focus:shadow-surface">Skip
        to content</a>
    <x-lifna::auth-shell :title="$title" :subtitle="$subtitle" :home="route('welcome')" label="Lifna Cloud home">
        <x-slot:mark><x-lifna-brand::logo product="cloud" /></x-slot:mark>
        @isset($notice)
            <x-slot:notice>{{ $notice }}</x-slot:notice>
        @endisset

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

        @if ($footer)
            <x-slot:after>{{ $footer }}</x-slot:after>
        @endif
        <x-slot:footer>
            <x-lifna::link :href="route('terms')" :subtle="true">Terms</x-lifna::link>
            ·
            <x-lifna::link :href="route('privacy')" :subtle="true">Privacy</x-lifna::link>
        </x-slot:footer>
    </x-lifna::auth-shell>
</body>

</html>
