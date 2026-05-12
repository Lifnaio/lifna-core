@props(['title' => '', 'lastUpdated' => null])
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — Lifna</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=typography"></script>
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'sans-serif']
                    },
                    colors: {
                        purple: {
                            50: '#faf5ff',
                            100: '#f3e8ff',
                            200: '#e9d5ff',
                            300: '#d8b4fe',
                            400: '#c084fc',
                            500: '#a855f7',
                            600: '#9333ea',
                            700: '#6D28D9',
                            800: '#5b21b6',
                            900: '#4c1d95'
                        }
                    }
                }
            }
        }
    </script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F8FAFC;
        }
    </style>
</head>

<body>

    <nav class="sticky top-0 z-40 bg-white/85 backdrop-blur-md border-b border-slate-200">
        <div class="max-w-6xl mx-auto px-6 h-16 flex items-center justify-between">
            <a href="{{ route('welcome') }}" class="flex items-center gap-2">
                <div class="w-8 h-8 bg-purple-700 rounded-lg flex items-center justify-center">
                    <span class="text-white font-bold text-sm">L</span>
                </div>
                <span class="text-xl font-bold text-slate-900">Lifna</span>
            </a>
            <div class="flex items-center gap-2">
                <a href="{{ route('login') }}" class="text-sm font-medium text-slate-600 hover:text-slate-900 px-2">Sign in</a>
                <a href="{{ route('interest.create') }}"
                    class="px-4 py-2 bg-purple-700 hover:bg-purple-800 text-white text-sm font-semibold rounded-2xl shadow-sm transition-colors">Register
                    interest</a>
            </div>
        </div>
    </nav>

    <main class="max-w-3xl mx-auto px-6 py-12">
        <a href="{{ route('welcome') }}" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-900 mb-6">
            <iconify-icon icon="lucide:arrow-left"></iconify-icon> Back to Lifna
        </a>

        <article class="bg-white rounded-2xl border border-slate-200 shadow-sm p-8 sm:p-10">
            <header class="mb-8 pb-6 border-b border-slate-100">
                <h1 class="text-3xl font-extrabold text-slate-900 tracking-tight">{{ $title }}</h1>
                @if ($lastUpdated)
                    <p class="text-sm text-slate-500 mt-2">Last updated: {{ $lastUpdated }}</p>
                @endif
            </header>

            <div
                class="prose prose-slate max-w-none prose-headings:font-semibold prose-headings:text-slate-900 prose-h2:text-xl prose-h2:mt-8 prose-h2:mb-3 prose-a:text-purple-700 prose-a:no-underline hover:prose-a:underline prose-code:bg-slate-100 prose-code:px-1 prose-code:rounded prose-code:before:content-none prose-code:after:content-none">
                {{ $slot }}
            </div>
        </article>
    </main>

    <footer class="py-10 px-6 bg-slate-900 text-slate-400 text-sm mt-16">
        <div class="max-w-6xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-4">
            <div class="flex items-center gap-2">
                <div class="w-6 h-6 bg-purple-700 rounded flex items-center justify-center">
                    <span class="text-white font-bold text-xs">L</span>
                </div>
                <span class="font-semibold text-white">Lifna</span>
            </div>
            <div class="flex gap-6">
                <a href="{{ route('privacy') }}" class="hover:text-white transition-colors">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-white transition-colors">Terms</a>
                <a href="{{ route('dpa') }}" class="hover:text-white transition-colors">DPA</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-white transition-colors">Subprocessors</a>
            </div>
        </div>
    </footer>

</body>

</html>
