{{--
    Shared frame for error pages. They can render before the session starts (an unknown address, a server error),
    so nothing here may need the session or a signed-in user: no CSRF token, no account menu.
--}}

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <x-lifna::theme-script />
    @vite('resources/css/app.css')
</head>

<body class="h-full bg-canvas text-sm text-fg antialiased">
    <main class="flex min-h-full flex-col items-center justify-center px-4 py-12" data-error-page="{{ $code }}">
        <a href="{{ url('/') }}"
            class="mb-8 rounded-control focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent">
            <x-lifna-brand::logo product="cloud" />
        </a>
        <div class="w-full max-w-md rounded-card border border-line bg-surface p-6 text-center shadow-surface">
            <p class="font-mono text-xs text-fg-muted">Error {{ $code }}</p>
            <h1 class="mt-1 text-xl font-semibold tracking-tight text-fg">{{ $title }}</h1>
            <p class="mt-2 text-fg-muted">{{ $message }}</p>
            <div class="mt-6 flex flex-wrap justify-center gap-2">
                <x-lifna::button variant="secondary" :href="url('/sites')">Go to your sites</x-lifna::button>
                <x-lifna::button variant="ghost" :href="url('/support')">Help and support</x-lifna::button>
            </div>
        </div>
    </main>
</body>

</html>
