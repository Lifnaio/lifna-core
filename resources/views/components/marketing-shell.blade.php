@props(['title' => '', 'lastUpdated' => null])
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — Lifna</title>
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <x-lifna::theme-script />
    @guest
        <x-app-notifications />
    @endguest
</head>

<body class="bg-canvas text-fg antialiased">

    <nav class="sticky top-0 z-40 bg-surface/85 backdrop-blur-md border-b border-line">
        <div class="max-w-6xl mx-auto px-6 h-16 flex items-center justify-between">
            <a href="{{ route('welcome') }}" class="flex items-center gap-2">
                <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-xl font-semibold text-fg" />
            </a>
            <div class="flex items-center gap-2">
                <a href="{{ route('login') }}" class="text-sm font-medium text-fg-muted hover:text-fg px-2">Sign in</a>
                <a href="{{ route('interest.create') }}"
                    class="px-4 py-2 bg-accent-solid hover:bg-accent-solid-hover text-accent-on text-sm font-semibold rounded-2xl shadow-sm transition-colors">Register
                    interest</a>
            </div>
        </div>
    </nav>

    <main class="max-w-3xl mx-auto px-6 py-12">
        <a href="{{ route('welcome') }}" class="inline-flex items-center gap-1.5 text-sm text-fg-muted hover:text-fg mb-6">
            <iconify-icon icon="lucide:arrow-left"></iconify-icon> Back to Lifna
        </a>

        <article class="bg-surface rounded-2xl border border-line shadow-sm p-8 sm:p-10">
            <header class="mb-8 pb-6 border-b border-line">
                <h1 class="text-3xl font-extrabold text-fg tracking-tight">{{ $title }}</h1>
                @if ($lastUpdated)
                    <p class="text-sm text-fg-muted mt-2">Last updated: {{ $lastUpdated }}</p>
                @endif
            </header>

            <div
                class="prose prose-slate dark:prose-invert max-w-none prose-headings:font-semibold prose-headings:text-fg prose-h2:text-xl prose-h2:mt-8 prose-h2:mb-3 prose-a:text-accent-fg prose-a:no-underline hover:prose-a:underline prose-code:bg-subtle prose-code:px-1 prose-code:rounded prose-code:before:content-none prose-code:after:content-none">
                {{ $slot }}
            </div>
        </article>
    </main>

    <footer class="py-10 px-6 bg-slate-900 text-slate-400 text-sm mt-16">
        <div class="max-w-6xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-4">
            <div class="flex items-center gap-2">
                <div class="w-6 h-6 bg-accent-solid rounded flex items-center justify-center">
                    <span class="text-white font-bold text-xs">L</span>
                </div>
                <span class="font-semibold text-white">Lifna</span>
            </div>
            <div class="flex flex-wrap gap-x-6 gap-y-2">
                <a href="{{ route('privacy') }}" class="hover:text-white transition-colors">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-white transition-colors">Terms</a>
                <a href="{{ route('dpa') }}" class="hover:text-white transition-colors">DPA</a>
                <a href="{{ route('cookies') }}" class="hover:text-white transition-colors">Cookies</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-white transition-colors">Subprocessors</a>
                <a href="{{ route('access') }}" class="hover:text-white transition-colors">What Lifna can access</a>
                @if (config('lifna.uptime.status_page_url'))
                    <a href="{{ config('lifna.uptime.status_page_url') }}" class="hover:text-white transition-colors">Status</a>
                @endif
            </div>
        </div>
    </footer>

</body>

</html>
