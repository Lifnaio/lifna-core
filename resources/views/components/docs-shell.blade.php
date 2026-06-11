@props(['title' => 'Docs', 'description' => null])
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — Lifna Docs</title>
    @if ($description)
        <meta name="description" content="{{ $description }}">
    @endif
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=forms,typography"></script>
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

        .docs-prose pre {
            background: #0f172a;
            border: 1px solid #1e293b;
            border-radius: 0.75rem;
            color: #e2e8f0;
        }

        .docs-prose pre code {
            background: transparent;
            border-radius: 0;
            color: inherit;
            padding: 0;
        }

        .docs-prose pre code::before,
        .docs-prose pre code::after {
            content: none;
        }
    </style>
</head>

<body class="text-slate-900 antialiased">
    <header class="sticky top-0 z-40 border-b border-slate-200 bg-white/90 backdrop-blur-xl">
        <div class="mx-auto flex h-16 max-w-7xl items-center gap-4 px-5 sm:px-6 lg:px-8">
            <a href="{{ route('docs.index') }}" class="flex items-center gap-2">
                <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-xl font-extrabold text-slate-950" />
                <span class="hidden rounded-full border border-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-500 sm:inline-flex">Docs</span>
            </a>
            <nav class="hidden items-center gap-5 text-sm font-medium text-slate-600 md:flex">
                <a href="{{ route('docs.index') }}" class="hover:text-slate-950">Home</a>
                <a href="{{ route('docs.setting-up-a-site') }}" class="hover:text-slate-950">Guides</a>
                <a href="{{ route('docs.php') }}" class="hover:text-slate-950">PHP</a>
                <a href="{{ route('welcome') }}#pricing" class="hover:text-slate-950">Pricing</a>
            </nav>
            <div class="ml-auto hidden min-w-0 max-w-sm flex-1 lg:block">
                <div class="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-500">
                    <iconify-icon icon="lucide:search" class="text-base"></iconify-icon>
                    <span>Search docs</span>
                    <span class="ml-auto rounded border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-semibold text-slate-400">Soon</span>
                </div>
            </div>
            <div class="ml-auto flex items-center gap-2 lg:ml-0">
                <a href="{{ route('login') }}" class="px-2 py-2 text-sm font-semibold text-slate-600 hover:text-slate-950">Console</a>
                <a href="{{ route('interest.create') }}"
                    class="rounded-lg bg-purple-700 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-purple-800">Free trial</a>
            </div>
        </div>
    </header>

    <main>
        {{ $slot }}
    </main>

    <footer class="border-t border-slate-200 bg-white px-5 py-10 sm:px-6 lg:px-8">
        <div class="mx-auto flex max-w-7xl flex-col gap-6 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <div class="flex items-center gap-2">
                    <x-application-logo markClass="w-7 h-7 rounded-lg" textClass="text-lg font-extrabold text-slate-950" />
                </div>
                <p class="mt-2 text-sm text-slate-500">Drupal hosting docs for teams that want calmer deploys.</p>
            </div>
            <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-slate-500">
                <a href="{{ route('privacy') }}" class="hover:text-slate-950">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-slate-950">Terms</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-slate-950">Subprocessors</a>
                <a href="{{ route('support.create') }}" class="hover:text-slate-950">Support</a>
            </div>
        </div>
    </footer>
</body>

</html>
